<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\EligibilityRecord;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Organisation;
use App\Models\Suppression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;

class SubscriptionController extends Controller
{
    public function show(string $token)
    {
        $list = $this->publishedList($token);
        $organisation = Organisation::findOrFail($list->organisation_id);

        return Inertia::render('public-subscription', [
            'mode' => 'subscribe',
            'organisationName' => $organisation->name,
            'listName' => $list->name,
            'description' => $list->subscriber_page_description ?: $list->description,
            'privacyPolicyUrl' => $organisation->privacy_policy_url,
            'postUrl' => route('subscriptions.store', $token),
        ]);
    }

    public function store(Request $request, string $token)
    {
        $list = $this->publishedList($token);
        $data = $request->validate([
            'email' => 'required|email:rfc|max:254',
            'first_name' => 'nullable|string|max:120',
            'last_name' => 'nullable|string|max:120',
            'website' => 'nullable|string|max:255',
        ]);

        if (filled($data['website'] ?? null)) {
            return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
        }

        $email = mb_strtolower(trim($data['email']));
        $rateKey = 'public-subscription:'.hash('sha256', $list->id.'|'.$email);
        if (RateLimiter::tooManyAttempts($rateKey, 3)) {
            return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
        }
        RateLimiter::hit($rateKey, 600);

        $organisation = Organisation::findOrFail($list->organisation_id);
        $suppression = Suppression::where('organisation_id', $organisation->id)->where('email', $email)->first();
        $canReconsent = $suppression?->reason === 'unsubscribed';
        if ($suppression && ! $canReconsent) {
            return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
        }

        $contact = Contact::withTrashed()->where('organisation_id', $organisation->id)->where('email', $email)->first();
        $blockedEligibility = ['hard_bounce', 'spam_complaint', 'complaint', 'suppressed', 'administratively_blocked'];
        if ($contact?->trashed() || ($contact && $contact->status !== 'active') || in_array($contact?->eligibility, $blockedEligibility, true) || ($contact?->eligibility === 'unsubscribed' && ! $canReconsent)) {
            return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
        }
        $priorConsent = $contact
            ? EligibilityRecord::where('organisation_id', $organisation->id)->where('contact_id', $contact->id)->where('mailing_list_id', $list->id)->where('basis', 'consent')
            : null;
        if ($canReconsent) {
            $priorConsent?->where('recorded_at', '>', $suppression->created_at);
        }
        if ($contact && $list->contacts()->whereKey($contact->id)->exists() && $priorConsent?->exists()) {
            return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
        }

        $subscription = DB::transaction(function () use ($list, $organisation, $email, $data) {
            $subscription = MailingListSubscription::where('organisation_id', $organisation->id)
                ->where('mailing_list_id', $list->id)
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            $token = Str::random(64);
            $subscription ??= new MailingListSubscription;
            $subscription->fill([
                'organisation_id' => $organisation->id,
                'mailing_list_id' => $list->id,
                'email' => $email,
                'first_name' => trim((string) ($data['first_name'] ?? '')) ?: null,
                'last_name' => trim((string) ($data['last_name'] ?? '')) ?: null,
                'status' => 'pending',
                'confirmation_token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(48),
                'requested_at' => now(),
                'notice_version' => 'public-list-subscription-v1',
                'source' => 'hosted_subscription_page',
            ])->save();

            return [$subscription, $token];
        });

        if ($subscription) {
            [$record, $confirmationToken] = $subscription;
            try {
                $url = route('subscriptions.confirm', $confirmationToken);
                Mail::send('emails.list-subscription-confirmation', [
                    'organisationName' => $organisation->name,
                    'listName' => $list->name,
                    'confirmationUrl' => $url,
                    'privacyPolicyUrl' => $organisation->privacy_policy_url,
                ], function ($message) use ($email, $organisation, $list) {
                    $message->to($email)->subject('Confirm your subscription to '.$list->name.' from '.$organisation->name);
                });
            } catch (\Throwable $exception) {
                Log::warning('List subscription confirmation email could not be sent.', ['organisation_id' => $organisation->id, 'mailing_list_id' => $list->id, 'error' => $exception::class]);

                return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
            }
        }

        return back()->with('subscription_notice', 'If this address can subscribe, a confirmation message will arrive shortly.');
    }

    public function confirmation(string $token)
    {
        $subscription = $this->pendingSubscription($token);

        return Inertia::render('public-subscription', [
            'mode' => 'confirm',
            'organisationName' => Organisation::findOrFail($subscription->organisation_id)->name,
            'listName' => MailingList::findOrFail($subscription->mailing_list_id)->name,
            'postUrl' => route('subscriptions.confirm.store', $token),
        ]);
    }

    public function confirm(Request $request, string $token)
    {
        $hash = hash('sha256', $token);
        DB::transaction(function () use ($hash) {
            $subscription = MailingListSubscription::where('confirmation_token_hash', $hash)->lockForUpdate()->firstOrFail();
            abort_unless($subscription->status === 'pending' && $subscription->expires_at?->isFuture(), 410);

            Organisation::whereKey($subscription->organisation_id)->lockForUpdate()->firstOrFail();
            $organisation = Organisation::whereKey($subscription->organisation_id)->where('status', 'active')->firstOrFail();
            $list = MailingList::whereKey($subscription->mailing_list_id)
                ->where('organisation_id', $organisation->id)
                ->whereNull('archived_at')
                ->whereNull('deleted_at')
                ->firstOrFail();
            abort_unless($organisation->public_subscriptions_enabled && $list->subscription_page_enabled, 404);
            $suppression = Suppression::where('organisation_id', $organisation->id)->where('email', $subscription->email)->first();
            abort_if($suppression && $suppression->reason !== 'unsubscribed', 410);

            $contact = Contact::withTrashed()->where('organisation_id', $organisation->id)->where('email', $subscription->email)->first();
            abort_if($contact?->trashed(), 410);
            if (! $contact) {
                $contact = Contact::create([
                    'organisation_id' => $organisation->id,
                    'email' => $subscription->email,
                    'first_name' => $subscription->first_name,
                    'last_name' => $subscription->last_name,
                    'status' => 'active',
                    'source' => 'Public subscription page',
                    'eligibility' => 'unknown',
                ]);
            }

            $list->contacts()->syncWithoutDetaching([$contact->id]);
            $recordedAt = now();
            if ($suppression && $recordedAt->lessThanOrEqualTo($suppression->created_at)) {
                $recordedAt = $suppression->created_at->copy()->addSecond();
            }
            EligibilityRecord::create([
                'organisation_id' => $organisation->id,
                'contact_id' => $contact->id,
                'mailing_list_id' => $list->id,
                'basis' => 'consent',
                'evidence' => 'Subscriber requested this mailing list and confirmed through the emailed double opt-in link.',
                'method' => 'double_opt_in',
                'policy_version' => $subscription->notice_version,
                'metadata' => ['source' => $subscription->source, 'list_id' => $list->id],
                'recorded_at' => $recordedAt,
            ]);

            $subscription->delete();
            AuditLog::record($suppression ? 'contact.list_subscription_reconfirmed' : 'contact.list_subscription_confirmed', $organisation->id, ['contact_id' => $contact->id, 'list_id' => $list->id, 'prior_unsubscribe_retained_for_other_lists' => (bool) $suppression]);
        });

        return Inertia::render('public-subscription', ['mode' => 'success']);
    }

    private function publishedList(string $token): MailingList
    {
        abort_unless(strlen($token) === 64, 404);

        return MailingList::query()
            ->where('subscription_token', $token)
            ->where('subscription_page_enabled', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->whereHas('organisation', fn ($query) => $query->where('status', 'active')->where('public_subscriptions_enabled', true))
            ->firstOrFail();
    }

    private function pendingSubscription(string $token): MailingListSubscription
    {
        abort_unless(strlen($token) === 64, 404);

        return MailingListSubscription::where('confirmation_token_hash', hash('sha256', $token))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->firstOrFail();
    }
}
