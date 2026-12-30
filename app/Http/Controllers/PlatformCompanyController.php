<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\Organisation;
use App\Models\SendingIdentity;
use App\Models\User;
use App\Services\MembershipService;
use App\Services\SendGridWarmupGuard;
use App\Services\SendGridWarmupHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PlatformCompanyController extends Controller
{
    public function sendCurrentHoldAlert(Request $request, Organisation $organisation)
    {
        Gate::authorize('platform');
        abort_unless($request->user()->email_verified_at, 403);
        abort_unless($organisation->status === 'active' && $organisation->sendgrid_health_hold_at, 422, 'There is no current health hold.');
        $campaign = \App\Models\Campaign::where('organisation_id', $organisation->id)->where('delivery_mode', 'sendgrid_live')
            ->whereIn('status', ['scheduled', 'processing', 'paused'])->latest('id')->first();
        if (! $campaign) {
            throw \Illuminate\Validation\ValidationException::withMessages(['hold_alert' => 'There is no active live campaign on hold.']);
        }
        $id = DB::table('campaign_notification_outbox')->insertGetId([
            'campaign_id' => $campaign->id, 'organisation_id' => $organisation->id, 'user_id' => $request->user()->id,
            'event' => 'held:manual:'.\Illuminate\Support\Str::uuid(), 'status' => 'queued', 'attempts' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Jobs\SendCampaignStatusEmail::dispatch($id)->afterCommit();

        return back()->with('success', 'Current hold alert queued for your configured alert address.');
    }

    public function store(Request $r)
    {
        Gate::authorize('platform');
        $d = $r->validate(['name' => 'required|string|max:120', 'owner_email' => 'required|email|max:255', 'website' => 'nullable|url:http,https|max:255', 'postal_address' => 'nullable|string|max:2000']);
        $url = null;
        $o = DB::transaction(function () use ($d, &$url) {
            $o = Organisation::create(collect($d)->except('owner_email')->all());
            $u = User::where('email', strtolower($d['owner_email']))->where('status', 'active')->first();
            if ($u) {
                $o->members()->attach($u->id, ['role' => 'owner']);
            } else {
                $url = app(MembershipService::class)->invite($o, $d['owner_email'], 'owner');
            }
            AuditLog::record('platform.company_created', $o->id);

            return $o;
        });

        return redirect('/platform/companies/'.$o->id)->with('success', 'Company created.')->with('invitation_url', $url);
    }

    public function show(Organisation $organisation)
    {
        Gate::authorize('platform');

        return Inertia::render('platform-company', ['sendingIdentities' => SendingIdentity::where('organisation_id', $organisation->id)->get(), 'company' => $organisation, 'blockedEvents' => $organisation->sendgrid_warmup_ip_type === 'shared' ? DeliveryEvent::where('organisation_id', $organisation->id)->where('provider', 'sendgrid')->where('simulated', false)->where('type', 'blocked')->where('event_key', 'like', 'sg-event-%')->where('occurred_at', '>=', now('UTC')->subDays(config('dispatch.sendgrid_warmup.health.window_days', 7)))->latest('id')->limit(30)->get()->map(fn ($event) => ['id' => $event->id, 'campaign_id' => $event->campaign_id, 'occurred_at' => $event->occurred_at, 'category' => $event->metadata['block_category'] ?? null]) : [], 'sendGridWarmup' => app(SendGridWarmupGuard::class)->summary($organisation), 'counts' => ['contacts' => Contact::where('organisation_id', $organisation->id)->count(), 'campaigns' => Campaign::where('organisation_id', $organisation->id)->count(), 'simulated_attempts' => DeliveryAttempt::where('organisation_id', $organisation->id)->where('provider', 'simulation')->count()], 'deliveryActivity' => DeliveryEvent::where('organisation_id', $organisation->id)->selectRaw('type, provider, simulated, COUNT(*) as total')->groupBy('type', 'provider', 'simulated')->get(), 'members' => $organisation->members()->get(['users.id', 'name', 'email', 'status'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status, 'role' => $u->pivot->role]), 'invites' => DB::table('organisation_invitations')->where('organisation_id', $organisation->id)->get(['id', 'email', 'role', 'expires_at']), 'audit' => AuditLog::where('organisation_id', $organisation->id)->latest('id')->limit(30)->get(), 'userOptions' => User::where('status', 'active')->orderBy('name')->get(['id', 'name', 'email'])]);
    }

    public function update(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $d = $r->validate(['name' => 'required|string|max:120', 'website' => 'nullable|url:http,https|max:255', 'postal_address' => 'nullable|string|max:2000']);
        DB::transaction(function () use ($organisation, $d) {
            $organisation->update($d);
            AuditLog::record('platform.company_updated', $organisation->id);
        });

        return back()->with('success', 'Company updated.');
    }

    public function updateSendGridWarmup(Request $request, Organisation $organisation)
    {
        Gate::authorize('platform');
        $data = $request->validate([
            'account_started_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'warmup_started_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'ip_type' => ['required', Rule::in(['shared', 'dedicated'])],
            'native_ip_warmup_confirmed' => ['required', 'boolean'],
            'paused' => ['required', 'boolean'],
            'pause_reason' => ['nullable', 'string', 'max:500', 'required_if:paused,1'],
            'clear_health_hold' => ['sometimes', 'boolean'],
            'notify_hold_cleared' => ['sometimes', 'boolean'],
            'health_review_note' => ['nullable', 'string', 'min:10', 'max:500', 'required_if:clear_health_hold,1'],
        ]);

        DB::transaction(function () use ($organisation, $data) {
            $locked = Organisation::whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            $warmupDate = $data['warmup_started_at'] ?? null;
            $warmupStartedAt = $warmupDate
                ? ($locked->sendgrid_warmup_started_at?->toDateString() === $warmupDate
                    ? $locked->sendgrid_warmup_started_at->copy()
                    : Carbon::parse($warmupDate, 'UTC')->startOfDay())
                : null;
            $stageStartedAt = $locked->sendgrid_warmup_stage_started_at;
            if ($locked->sendgrid_warmup_paused_at && ! $data['paused']) {
                // Paused time does not count toward the current stage.
                $pausedSeconds = max(0, now('UTC')->timestamp - $locked->sendgrid_warmup_paused_at->timestamp);
                $warmupStartedAt?->addSeconds($pausedSeconds);
                $stageStartedAt?->addSeconds($pausedSeconds);
            }
            if ($data['clear_health_hold'] ?? false) {
                if (! $locked->sendgrid_health_hold_at) {
                    throw ValidationException::withMessages(['clear_health_hold' => 'There is no health hold to clear.']);
                }
                $health = app(SendGridWarmupHealth::class)->assess($locked);
                if ($health['status'] === 'unhealthy') {
                    throw ValidationException::withMessages(['clear_health_hold' => 'Feedback still exceeds a health threshold. '.implode(' ', $health['reasons'])]);
                }
                $holdTimestamp = $locked->sendgrid_health_hold_at->timestamp;
                if ($data['notify_hold_cleared'] ?? false) {
                    DB::afterCommit(fn () => app(\App\Services\InAppNotificationService::class)->healthHoldCleared($locked, $holdTimestamp, trim($data['health_review_note'])));
                }
                $locked->forceFill([
                    'sendgrid_health_hold_at' => null,
                    'sendgrid_health_hold_reason' => null,
                    'sendgrid_health_summary' => $health,
                    'sendgrid_health_checked_at' => now('UTC'),
                ]);
                $stageStartedAt = now('UTC');
                AuditLog::record('sendgrid.warmup_health_hold_cleared', $locked->id, ['note' => $data['health_review_note']]);
            }
            $locked->forceFill([
                'sendgrid_account_started_at' => $data['account_started_at'] ?? null,
                'sendgrid_warmup_ip_type' => $data['ip_type'],
                'sendgrid_native_warmup_confirmed_at' => $data['ip_type'] === 'dedicated' && $data['native_ip_warmup_confirmed'] ? now() : null,
                'sendgrid_warmup_started_at' => $warmupStartedAt ?? $locked->sendgrid_warmup_started_at,
                'sendgrid_warmup_stage_started_at' => $stageStartedAt,
                'sendgrid_warmup_paused_at' => $data['paused'] ? ($locked->sendgrid_warmup_paused_at ?? now('UTC')) : null,
                'sendgrid_warmup_pause_reason' => $data['paused'] ? trim($data['pause_reason']) : null,
                'sendgrid_warmup_reviewed_at' => now(),
            ])->save();
            AuditLog::record('platform.sendgrid_warmup_updated', $locked->id, [
                'account_started_at' => $data['account_started_at'] ?? null,
                'ip_type' => $data['ip_type'],
                'native_ip_warmup_confirmed' => (bool) $data['native_ip_warmup_confirmed'],
                'warmup_started_at' => $data['warmup_started_at'] ?? null,
                'paused' => (bool) $data['paused'],
            ]);
        });

        return back()->with('success', 'SendGrid warm-up settings updated.');
    }

    public function reviewSharedIpBlock(Request $request, Organisation $organisation, DeliveryEvent $event)
    {
        Gate::authorize('platform');
        $data = $request->validate(['note' => ['required', 'string', 'min:10', 'max:500'], 'confirmed' => ['required', 'accepted']]);

        DB::transaction(function () use ($organisation, $event, $data) {
            $company = Organisation::whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            abort_unless($company->sendgrid_warmup_ip_type === 'shared', 422, 'This review applies only to shared IP accounts.');
            $block = DeliveryEvent::where('organisation_id', $company->id)->where('provider', 'sendgrid')
                ->where('simulated', false)->where('type', 'blocked')->where('event_key', 'like', 'sg-event-%')
                ->where('occurred_at', '>=', now('UTC')->subDays(config('dispatch.sendgrid_warmup.health.window_days', 7)))
                ->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $metadata = $block->metadata ?? [];
            abort_if(($metadata['block_category'] ?? null) === 'shared_ip_reputation', 422, 'This block has already been classified.');
            $metadata['block_category'] = 'shared_ip_reputation';
            $block->update(['metadata' => $metadata]);
            AuditLog::record('sendgrid.shared_ip_block_reviewed', $company->id, ['delivery_event_id' => $block->id, 'note' => $data['note']]);
        });

        return back()->with('success', 'Shared IP block classified. Review the health hold before resuming.');
    }

    public function member(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $d = $r->validate(['user_id' => 'required|integer|exists:users,id', 'role' => 'required|in:administrator,campaign_manager,viewer']);
        DB::transaction(function () use ($organisation, $d) {
            Organisation::whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            $u = User::whereKey($d['user_id'])->where('status', 'active')->firstOrFail();
            abort_if($organisation->members()->whereKey($u->id)->exists(), 422, 'Already a member.');
            $organisation->members()->attach($u->id, ['role' => $d['role']]);
            AuditLog::record('platform.member_added', $organisation->id, ['member_id' => $u->id, 'role' => $d['role']]);
        });

        return back()->with('success', 'Member added.');
    }

    public function invite(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $d = $r->validate(['email' => 'required|email|max:255', 'role' => 'required|in:administrator,campaign_manager,viewer']);
        $url = app(MembershipService::class)->invite($organisation, $d['email'], $d['role']);

        return back()->with('success', 'Invitation ready.')->with('invitation_url', $url);
    }

    public function role(Request $r, Organisation $organisation, int $member)
    {
        Gate::authorize('platform');
        $d = $r->validate(['role' => 'required|in:administrator,campaign_manager,viewer']);
        app(MembershipService::class)->change($organisation, $member, $d['role']);

        return back()->with('success', 'Role updated.');
    }

    public function remove(Organisation $organisation, int $member)
    {
        Gate::authorize('platform');
        app(MembershipService::class)->change($organisation, $member, null);

        return back()->with('success', 'Member removed.');
    }

    public function transfer(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $d = $r->validate(['member_id' => 'required|integer', 'confirmation' => 'required|in:TRANSFER']);
        app(MembershipService::class)->transfer($organisation, $d['member_id']);

        return back()->with('success', 'Ownership transferred.');
    }

    public function users(Request $r)
    {
        Gate::authorize('platform');
        $d = $r->validate(['search' => 'nullable|string|max:120', 'status' => 'nullable|in:active,suspended']);
        $q = User::query();
        if ($s = $d['search'] ?? null) {
            $q->where(fn ($q) => $q->where('name', 'like', "%$s%")->orWhere('email', 'like', "%$s%"));
        }if ($s = $d['status'] ?? null) {
            $q->where('status', $s);
        }

        return Inertia::render('platform-users', ['accounts' => $q->with('organisations:id,name')->orderBy('name')->paginate(15)->withQueryString(), 'filters' => $d, 'invitations' => DB::table('organisation_invitations')->latest('id')->limit(30)->get(['id', 'organisation_id', 'email', 'role', 'expires_at']), 'audit' => AuditLog::whereIn('action', ['platform.account_status_changed', 'platform.account_updated', 'platform.admin_promoted', 'platform.initial_admin_created'])->latest('id')->limit(30)->get()]);
    }

    public function userStatus(Request $r, User $user)
    {
        Gate::authorize('platform');
        $d = $r->validate(['status' => 'required|in:active,suspended']);
        DB::transaction(function () use ($user, $d) {
            $admins = User::where('is_platform_admin', true)->orderBy('id')->lockForUpdate()->get();
            $target = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($target->is_platform_admin && $d['status'] === 'suspended') {
                abort_if($admins->where('status', 'active')->count() <= 1, 422, 'The final active platform administrator cannot be suspended.');
            }$target->status = $d['status'];
            $target->save();
            if ($d['status'] === 'suspended') {
                DB::table('sessions')->where('user_id', $target->id)->delete();
            }AuditLog::record('platform.account_status_changed', null, ['account_id' => $target->id, 'status' => $d['status']]);
        });

        return back()->with('success', 'Account status updated.');
    }

    public function updateUser(Request $request, User $user)
    {
        Gate::authorize('platform');
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $emailChanged = false;
        DB::transaction(function () use ($user, $data, &$emailChanged) {
            $target = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $emailChanged = strtolower($target->email) !== strtolower($data['email']);
            $target->name = $data['name'];
            $target->email = strtolower($data['email']);
            if ($emailChanged) {
                $target->email_verified_at = null;
            }
            $target->save();
            if ($emailChanged) {
                DB::table('sessions')->where('user_id', $target->id)->delete();
            }
            AuditLog::record('platform.account_updated', null, ['account_id' => $target->id, 'email_changed' => $emailChanged]);
        });

        if ($emailChanged) {
            $user->fresh()->sendEmailVerificationNotification();
        }

        return back()->with('success', $emailChanged ? 'Account details updated. A verification email was sent to the new address.' : 'Account details updated.');
    }
}
