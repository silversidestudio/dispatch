<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Organisation;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class OrganisationController extends Controller
{
    public function index(Request $r)
    {
        $organisations = $r->user()->organisations()->get();
        $activeOrganisations = $organisations->where('status', 'active');
        if (! $r->user()->is_platform_admin && $activeOrganisations->count() === 1) {
            $r->session()->put('organisation_id', $activeOrganisations->first()->id);

            return to_route('dashboard');
        }

        return Inertia::render('organisations', ['canCreate' => Gate::allows('platform'), 'organisationList' => $organisations->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'status' => $o->status, 'role' => $o->pivot->role])]);
    }

    public function store(Request $r)
    {
        Gate::authorize('platform');
        $data = $r->validate(['name' => 'required|string|max:120', 'website' => 'nullable|url:http,https|max:255', 'postal_address' => 'nullable|string|max:2000']);
        $o = DB::transaction(function () use ($r, $data) {
            $o = Organisation::create($data);
            $o->members()->attach($r->user()->id, ['role' => 'owner']);
            AuditLog::record('organisation.created', $o->id);

            return $o;
        });
        $r->session()->put('organisation_id', $o->id);

        return to_route('dashboard')->with('success', 'Organisation created.');
    }

    public function switch(Request $r, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $r->session()->put('organisation_id', $organisation->id);

        return to_route('dashboard')->with('success', 'Organisation switched.');
    }

    public function update(Request $r, Organisation $organisation)
    {
        Gate::authorize('update', $organisation);
        $data = $r->validate(['name' => 'required|string|max:120', 'website' => 'nullable|url:http,https|max:255', 'postal_address' => 'nullable|string|max:2000']);
        DB::transaction(function () use ($organisation, $data) {
            $organisation->update($data);
            AuditLog::record('organisation.updated', $organisation->id);
        });

        return back()->with('success', 'Organisation updated.');
    }

    public function updateWorkspaceBranding(Request $r, Organisation $organisation)
    {
        Gate::authorize('update', $organisation);
        $data = $r->validate(['primary_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);

        $organisation->forceFill(['workspace_branding' => ['primary_color' => strtolower($data['primary_color'])]])->save();
        AuditLog::record('workspace_branding.updated', $organisation->id, ['primary_color' => strtolower($data['primary_color'])]);

        return back()->with('success', 'Workspace appearance saved.');
    }

    public function updateSubscriptionSettings(Request $r, Organisation $organisation)
    {
        Gate::authorize('update', $organisation);
        $data = $r->validate([
            'public_subscriptions_enabled' => 'required|boolean',
            'privacy_policy_url' => 'nullable|url:http,https|max:2048',
        ]);
        $organisation->forceFill($data)->save();
        AuditLog::record('public_subscriptions.settings_updated', $organisation->id, ['enabled' => (bool) $data['public_subscriptions_enabled']]);

        return back()->with('success', 'Subscription page settings saved.');
    }

    public function updateCampaignLimits(Request $r, Organisation $organisation)
    {
        Gate::authorize('update', $organisation);
        $platformMaximum = max(1, (int) config('dispatch.max_recipients'));
        $data = $r->validate([
            'max_campaign_recipients' => ['nullable', 'integer', 'min:1', 'max:'.$platformMaximum],
        ]);
        $organisation->forceFill(['max_campaign_recipients' => $data['max_campaign_recipients'] ?? null])->save();
        AuditLog::record('organisation.campaign_limits_updated', $organisation->id, [
            'max_campaign_recipients' => $organisation->max_campaign_recipients,
        ]);

        return back()->with('success', 'Campaign limits saved. Changes apply to new campaigns.');
    }

    public function updateCampaignPacingSettings(Request $r, Organisation $organisation)
    {
        Gate::authorize('update', $organisation);
        $data = $r->validate([
            'campaign_pacing_interval_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'simulation_pacing_interval_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
        ]);
        $organisation->forceFill($data)->save();
        AuditLog::record('organisation.campaign_pacing_updated', $organisation->id, $data);

        return back()->with('success', 'Campaign pacing settings saved. New campaigns use these intervals; scheduled campaigns keep their saved settings.');
    }

    public function updateCampaignAlerts(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageMembers', $organisation);
        $data = $r->validate(['notify_owners' => ['required', 'boolean'], 'additional_user_ids' => ['present', 'array', 'max:50'],
            'additional_user_ids.*' => ['integer', 'distinct']]);
        $ids = array_map('intval', $data['additional_user_ids']);
        $valid = $organisation->members()->where('users.status', 'active')->whereNotNull('users.email_verified_at')
            ->whereIn('users.id', $ids)->count();
        if ($valid !== count($ids)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['additional_user_ids' => 'Choose active, verified members of this workspace.']);
        }
        $organisation->forceFill(['campaign_alert_preferences' => ['notify_owners' => (bool) $data['notify_owners'], 'additional_user_ids' => $ids]])->save();
        AuditLog::record('organisation.campaign_alerts_updated', $organisation->id);

        return back()->with('success', 'Campaign alert preferences saved.');
    }

    public function show(Request $r, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $owner = Gate::allows('manageMembers', $organisation);

        return Inertia::render('organisation-settings', ['organisation' => ['id' => $organisation->id, 'name' => $organisation->name, 'website' => $organisation->website, 'postal_address' => $organisation->postal_address, 'email_branding' => $organisation->email_branding, 'workspace_branding' => $organisation->workspace_branding, 'campaign_alert_preferences' => $owner ? $organisation->campaign_alert_preferences : null, 'max_campaign_recipients' => $organisation->max_campaign_recipients, 'platform_max_campaign_recipients' => max(1, (int) config('dispatch.max_recipients')), 'campaign_pacing_interval_hours' => (int) ($organisation->campaign_pacing_interval_hours ?? config('dispatch.campaign_queue.pacing_interval_hours', 7)), 'simulation_pacing_interval_minutes' => (int) ($organisation->simulation_pacing_interval_minutes ?? 0), 'tracking' => ['open' => (bool) $organisation->open_tracking_enabled, 'click' => (bool) $organisation->click_tracking_enabled, 'reviewed_at' => $organisation->tracking_reviewed_at], 'public_subscriptions_enabled' => (bool) $organisation->public_subscriptions_enabled, 'privacy_policy_url' => $organisation->privacy_policy_url], 'canUpdate' => Gate::allows('update', $organisation), 'canManageMembers' => $owner, 'members' => $owner ? $organisation->members()->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->pivot->role]) : [], 'invitations' => $owner ? DB::table('organisation_invitations')->where('organisation_id', $organisation->id)->get(['id', 'email', 'role', 'expires_at']) : []]);
    }

    public function invite(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $data = $r->validate(['email' => 'required|email|max:255', 'role' => 'required|in:administrator,campaign_manager,viewer']);
        $url = app(MembershipService::class)->invite($organisation, $data['email'], $data['role']);

        return back()->with('success', 'Invitation created. Share securely.')->with('invitation_url', $url);
    }

    public function invitation(Request $r, string $token)
    {
        $invite = app(MembershipService::class)->pending($token);
        abort_unless($invite, 404);
        if (! $r->user()) {
            if (User::where('email', $invite->email)->exists()) {
                return redirect()->guest(route('login'));
            }
            $r->session()->put('registration_invite', $token);

            return to_route('register');
        }
        abort_unless(strtolower($r->user()->email) === $invite->email, 403);
        if (! $r->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }

        return Inertia::render('accept-invitation', ['token' => $token]);
    }

    public function accept(Request $r, string $token)
    {
        DB::transaction(function () use ($r, $token) {
            $i = DB::table('organisation_invitations')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_unless($i && now()->lt($i->expires_at) && strtolower($r->user()->email) === $i->email, 403);
            $o = Organisation::findOrFail($i->organisation_id);
            abort_unless($o->status === 'active', 403);
            if (! $o->members()->whereKey($r->user()->id)->exists()) {
                $o->members()->attach($r->user()->id, ['role' => $i->role]);
            }
            DB::table('organisation_invitations')->where('id', $i->id)->delete();
            AuditLog::record('invitation.accepted', $o->id);
            $r->session()->put('organisation_id', $o->id);
        });

        return to_route('dashboard')->with('success', 'Invitation accepted.');
    }

    public function remove(Request $r, Organisation $organisation, int $member)
    {
        Gate::authorize('manageMembers', $organisation);
        app(MembershipService::class)->change($organisation, $member, null);

        return back()->with('success', 'Member removed.');
    }

    public function transfer(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageMembers', $organisation);
        $d = $r->validate(['member_id' => 'required|integer', 'confirmation' => 'required|in:TRANSFER']);
        app(MembershipService::class)->transfer($organisation, $d['member_id']);

        return back()->with('success', 'Ownership transferred.');
    }

    public function role(Request $r, Organisation $organisation, int $member)
    {
        Gate::authorize('manageMembers', $organisation);
        $data = $r->validate(['role' => 'required|in:administrator,campaign_manager,viewer']);
        DB::transaction(function () use ($organisation, $member, $data) {
            $m = $organisation->members()->where('users.id', $member)->lockForUpdate()->firstOrFail();
            abort_if($m->pivot->role === 'owner', 422, 'Use the explicit ownership transfer workflow.');
            $organisation->members()->updateExistingPivot($member, $data);
            AuditLog::record('membership.role_updated', $organisation->id, ['member_id' => $member, 'role' => $data['role']]);
        });

        return back()->with('success', 'Role updated.');
    }
}
