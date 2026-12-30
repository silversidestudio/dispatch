<?php

use App\Delivery\SubmissionResult;
use App\Jobs\ProcessSendGridWebhook;
use App\Jobs\PumpCampaigns;
use App\Jobs\SendBiDeliveryFeedback;
use App\Jobs\SendBiSuppressionFeedback;
use App\Jobs\SendCampaignStatusEmail;
use App\Jobs\SyncBiChangeFeed;
use App\Models\AuditLog;
use App\Models\BiDeliveryOutbox;
use App\Models\BiFeedbackOutbox;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\DataExport;
use App\Models\MailingListSubscription;
use App\Models\Organisation;
use App\Models\User;
use App\Models\WebhookBatch;
use App\Services\BiIntegrationAccess;
use App\Services\SendGridSubmissionService;
use App\Services\SendGridWarmupHealth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

Artisan::command('platform:bootstrap', function () {
    if (User::where('is_platform_admin', true)->exists()) {
        $this->error('A platform administrator already exists.');

        return 1;
    }
    $data = validator([
        'name' => $this->ask('Administrator name'),
        'email' => strtolower(trim((string) $this->ask('Administrator email'))),
        'password' => $this->secret('Password (at least 12 characters)'),
        'password_confirmation' => $this->secret('Confirm password'),
    ], [
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255|unique:users,email',
        'password' => 'required|string|min:12|confirmed',
    ])->validate();
    $u = new User;
    $u->forceFill(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'], 'email_verified_at' => now(), 'is_platform_admin' => true])->save();
    AuditLog::create(['user_id' => $u->id, 'action' => 'platform.admin_bootstrapped']);
    $this->info('Initial platform administrator created. Sign in to provision the company.');
})->purpose('Create the first platform administrator interactively');
Artisan::command('platform:promote {email}', function () {
    $u = User::where('email', $this->argument('email'))->first();
    if (! $u) {
        $this->error('No account exists for that email. Use an invitation or bootstrap the first administrator.');

        return 1;
    }
    $u->is_platform_admin = true;
    $u->save();
    AuditLog::create(['user_id' => $u->id, 'action' => 'platform.admin_promoted']);
    $this->info('Platform administrator enabled. Email verification remains required.');
})->purpose('Promote an existing local user without exposing a password');
Artisan::command('development:verify {email}', function () {
    if (! app()->environment('local')) {
        $this->error('Local environment only.');

        return 1;
    }
    $u = User::where('email', $this->argument('email'))->firstOrFail();
    $u->markEmailAsVerified();
    AuditLog::create(['user_id' => $u->id, 'action' => 'development.email_verified']);
    $this->info('Local account verified.');
})->purpose('Verify a local development account without sending email');

Artisan::command('dispatch:review-sendgrid-health', function () {
    Organisation::whereNotNull('sendgrid_warmup_started_at')->orderBy('id')->chunkById(100, function ($organisations) {
        foreach ($organisations as $organisation) {
            app(SendGridWarmupHealth::class)->refresh($organisation->id);
        }
    });
    $this->info('SendGrid warm-up health reviews completed.');
})->purpose('Review live SendGrid feedback and advance or hold warm-up stages');
Schedule::command('dispatch:review-sendgrid-health')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('dispatch:tick', function () {
    app(PumpCampaigns::class)->handle();
    $this->info('Due campaign work dispatched.');
})->purpose('Recover due campaigns and queue a bounded batch of recipient work');
Schedule::command('dispatch:tick')->everyMinute()->withoutOverlapping();

Artisan::command('dispatch:recover-submissions', function () {
    DeliveryAttempt::where('provider', 'sendgrid')->where('outcome', 'submitting')->where('started_at', '<', now()->subMinutes(5))->orderBy('id')->chunkById(100, function ($attempts) {
        foreach ($attempts as $a) {
            app(SendGridSubmissionService::class)->finish($a, new SubmissionResult('uncertain', '', null, 'worker_acknowledgement_missing'));
        }
    });
    WebhookBatch::whereIn('status', ['queued', 'failed'])->where('created_at', '<', now()->subMinute())->limit(100)->get()->each(fn ($b) => ProcessSendGridWebhook::dispatch($b->id));
    $this->info('Uncertain submissions held; pending webhook batches requeued.');
});
Schedule::command('dispatch:recover-submissions')->everyMinute()->withoutOverlapping();
Artisan::command('dispatch:retry-campaign-notifications', function () {
    $pendingBefore = now()->subMinute();
    $queued = DB::table('campaign_notification_outbox')
        ->where('status', 'pending')
        ->where('updated_at', '<=', $pendingBefore)
        ->orderBy('id')->limit(100)->pluck('id');
    foreach ($queued as $id) {
        DB::table('campaign_notification_outbox')->where('id', $id)->update(['status' => 'queued', 'updated_at' => now()]);
        SendCampaignStatusEmail::dispatch((int) $id);
    }
    $this->info('Queued '.$queued->count().' campaign status email(s) for delivery or retry.');
});
Schedule::command('dispatch:retry-campaign-notifications')->everyMinute()->withoutOverlapping();
Artisan::command('dispatch:process-queue-summaries', function () {
    app(\App\Services\CampaignQueueSummaryService::class)->processDue();
    $this->info('Campaign queue summaries checked.');
})->purpose('Prepare delayed queue-run summaries and dispatch due email notifications');
Schedule::command('dispatch:process-queue-summaries')->everyMinute()->withoutOverlapping();
Artisan::command('dispatch:prune-feedback', function () {
    $b = WebhookBatch::where('status', 'completed')->where('created_at', '<', now()->subDays(max(1, config('dispatch.retention.webhook_days'))))->delete();
    $e = DeliveryEvent::whereIn('type', ['open', 'click'])->where('created_at', '<', now()->subDays(max(1, config('dispatch.retention.engagement_days'))))->delete();
    $this->info("Pruned $b completed webhook envelopes and $e expired engagement events. Historical engagement metrics may decrease after retention expiry.");
});
Schedule::command('dispatch:prune-feedback')->daily();

Artisan::command('dispatch:prune-data-exports', function () {
    $expiredFiles = 0;
    DataExport::where('status', 'completed')->whereNotNull('expires_at')->where('expires_at', '<=', now())
        ->orderBy('id')->chunkById(100, function ($exports) use (&$expiredFiles) {
            foreach ($exports as $export) {
                if ($export->file_path) {
                    Storage::disk('local')->delete($export->file_path);
                    $expiredFiles++;
                }
                $export->update(['status' => 'expired', 'file_path' => null]);
            }
        });
    $oldRows = DataExport::whereIn('status', ['expired', 'failed'])->where('created_at', '<', now()->subDays(30))->delete();
    $this->info("Expired $expiredFiles export file(s) and removed $oldRows old export record(s).");
})->purpose('Remove expired private export files and old export status records');
Schedule::command('dispatch:prune-data-exports')->daily();

Artisan::command('dispatch:prune-subscription-requests', function () {
    $deleted = MailingListSubscription::where('status', 'pending')
        ->where('expires_at', '<', now()->subDays(30))
        ->delete();
    $this->info("Removed $deleted expired, unconfirmed subscription requests.");
})->purpose('Remove expired unconfirmed public subscription requests after 30 days');
Schedule::command('dispatch:prune-subscription-requests')->daily();

Artisan::command('dispatch:bi-sync', function () {
    $ids = array_map('intval', config('dispatch.bi.organisation_ids', []));
    $queued = 0;
    foreach (Organisation::whereIn('id', $ids)->get() as $organisation) {
        if (app(BiIntegrationAccess::class)->allows($organisation->id)) {
            SyncBiChangeFeed::dispatch($organisation->id);
            $queued++;
        }
    }
    $this->info("Queued BI change-feed sync for $queued authorised workspace(s).");
})->purpose('Queue change-feed sync only for explicitly enabled BI workspaces');
Schedule::command('dispatch:bi-sync')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('dispatch:bi-feedback-retry', function () {
    $ids = array_map('intval', config('dispatch.bi.organisation_ids', []));
    $queued = 0;
    BiFeedbackOutbox::whereIn('organisation_id', $ids)->where('status', 'pending')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->limit(200)->pluck('id')->each(function ($id) use (&$queued) {
        SendBiSuppressionFeedback::dispatch($id);
        $queued++;
    });
    BiDeliveryOutbox::whereIn('organisation_id', $ids)->where('status', 'pending')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->limit(200)->pluck('id')->each(function ($id) use (&$queued) {
        SendBiDeliveryFeedback::dispatch($id);
        $queued++;
    });
    $this->info("Queued $queued pending BI feedback item(s).");
})->purpose('Retry pending BI feedback without exposing stored event payloads');
Schedule::command('dispatch:bi-feedback-retry')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('dispatch:launch-check', function () {
    $checks = [
        'Production environment' => app()->isProduction(),
        'HTTPS application URL' => str_starts_with((string) config('app.url'), 'https://'),
        'Debug disabled' => ! config('app.debug'),
        'Application key configured' => filled(config('app.key')),
        'Secure encrypted sessions' => config('session.secure') && config('session.encrypt'),
        'Redis queue selected' => config('queue.default') === 'redis',
        'Queue retry window exceeds worker timeout' => config('queue.connections.redis.retry_after') > config('horizon.defaults.supervisor-1.timeout'),
    ];
    try {
        DB::select('select 1');
        $checks['Database reachable'] = true;
    } catch (Throwable) {
        $checks['Database reachable'] = false;
    }
    try {
        Redis::connection(config('queue.connections.redis.connection'))->ping();
        $checks['Redis reachable'] = true;
        $masters = collect(app(MasterSupervisorRepository::class)->all());
        $checks['Horizon running'] = $masters->isNotEmpty() && $masters->every(fn ($master) => $master->status === 'running');
    } catch (Throwable) {
        $checks['Redis or Horizon status unavailable'] = false;
    }
    $this->table(['Check', 'Result'], collect($checks)->map(fn ($ok, $name) => [$name, $ok ? 'PASS' : 'CHECK'])->values()->all());
    $this->line('Live sending: '.(config('dispatch.sendgrid.live_enabled') ? 'enabled' : 'disabled'));
    $this->line('Restricted pilot: '.(config('dispatch.pilot.enabled') ? 'enabled' : 'disabled'));
    $this->line('Account mail transport: '.config('mail.default'));
    $this->comment('Check the scheduler, external HTTPS/webhooks, backups, monitoring and real mail separately.');

    return in_array(false, $checks, true) ? 1 : 0;
})->purpose('Check local deployment prerequisites without sending email or printing credentials');
