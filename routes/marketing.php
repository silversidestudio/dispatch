<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AudienceController as A;
use App\Http\Controllers\BiIntegrationController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\ContactController as C;
use App\Http\Controllers\DataExportController as E;
use App\Http\Controllers\ContactPrivacyController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\ImportController as I;
use App\Http\Controllers\ProviderController;
use App\Http\Controllers\SendGridWebhookController;
use App\Http\Controllers\SmtpWebhookController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SuppressionController;
use App\Http\Controllers\UnsubscribeController;
use App\Services\UnsubscribeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/subscribe/{token}', [SubscriptionController::class, 'show'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:60,1')->name('subscriptions.show');
Route::post('/subscribe/{token}', [SubscriptionController::class, 'store'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:10,1')->name('subscriptions.store');
Route::get('/subscribe/confirm/{token}', [SubscriptionController::class, 'confirmation'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1')->name('subscriptions.confirm');
Route::post('/subscribe/confirm/{token}', [SubscriptionController::class, 'confirm'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:10,1')->name('subscriptions.confirm.store');

Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}')->group(function () {
    Route::patch('sendgrid-credentials', [ProviderController::class, 'credentials'])->middleware('throttle:10,1');
    Route::post('templates/basic', [ContentController::class, 'basic']);
    Route::post('email-plain-text', [ContentController::class, 'plainText'])->middleware('throttle:30,1');
    Route::patch('email-branding', [ContentController::class, 'branding']);
    Route::get('starter-previews/{starter}', [ContentController::class, 'starterPreview'])->whereNumber('starter');
    Route::get('contacts', [C::class, 'index']);
    Route::get('contacts/export', [C::class, 'export']);
    Route::post('contacts/exports', [E::class, 'contacts'])->middleware('throttle:10,1');
    Route::post('contacts', [C::class, 'store']);
    Route::post('contacts/bulk', [C::class, 'bulk']);
    Route::post('contacts/{contact}/restore', [C::class, 'restore']);
    Route::get('contacts/{contact}', [C::class, 'show']);
    Route::patch('contacts/{contact}', [C::class, 'update']);
    Route::post('contacts/{contact}/eligibility', [C::class, 'eligibility']);
    Route::post('contacts/{contact}/resubscribe', [C::class, 'resubscribe']);
    Route::post('contacts/{contact}/suppress', [C::class, 'suppress']);
    Route::get('audiences', [A::class, 'index']);
    Route::post('lists', [A::class, 'listStore']);
    Route::get('lists/{list}', [A::class, 'show']);
    Route::get('lists/{list}/export', [A::class, 'export']);
    Route::post('lists/{list}/exports', [E::class, 'mailingList'])->middleware('throttle:10,1');
    Route::patch('lists/{list}', [A::class, 'listUpdate']);
    Route::post('lists/{list}/archive', [A::class, 'listArchive']);
    Route::post('lists/{list}/restore', [A::class, 'listRestore']);
    Route::delete('lists/{list}', [A::class, 'listDelete']);
    Route::post('lists/{list}/members', [A::class, 'membership']);
    Route::post('segments', [A::class, 'segment']);
    Route::patch('segments/{segment}', [A::class, 'segment']);
    Route::get('segments/{segment}/preview', [A::class, 'preview']);
    Route::get('imports', [I::class, 'index']);
    Route::post('imports', [I::class, 'upload'])->middleware('throttle:10,1');
    Route::get('imports/{import}', [I::class, 'show']);
    Route::post('imports/{import}/start', [I::class, 'start']);
    Route::get('imports/{import}/errors', [I::class, 'errors']);
    Route::get('suppressions', [SuppressionController::class, 'index']);
    Route::get('suppressions/export', [SuppressionController::class, 'export']);
    Route::post('suppressions/exports', [E::class, 'suppressions'])->middleware('throttle:10,1');
    Route::get('exports/{export}/download', [E::class, 'download']);
    Route::post('suppressions/imports', [SuppressionController::class, 'upload'])->middleware('throttle:10,1');
    Route::get('suppressions/imports/{import}', [SuppressionController::class, 'show']);
    Route::post('suppressions/imports/{import}/start', [SuppressionController::class, 'start']);
    Route::get('suppressions/imports/{import}/errors', [SuppressionController::class, 'errors']);
});
Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}')->group(function () {
    $c = ContentController::class;
    Route::get('identities', [$c, 'identities']);
    Route::post('identities', [$c, 'identitySave']);
    Route::patch('identities/{identity}', [$c, 'identitySave']);
    Route::post('identities/{identity}/archive', [$c, 'identityArchive']);
    Route::post('identities/{identity}/restore', [$c, 'identityRestore']);
    Route::post('identities/{identity}/verify', [ProviderController::class, 'verify']);
    Route::post('identities/{identity}/dmarc-review', [ProviderController::class, 'reviewDmarc']);
    Route::get('templates', [$c, 'templates']);
    Route::post('templates', [$c, 'templateSave']);
    Route::post('templates/starter', [$c, 'starter']);
    Route::get('templates/{template}', [$c, 'templateShow']);
    Route::patch('templates/{template}', [$c, 'templateSave']);
    Route::post('templates/{template}/duplicate', [$c, 'duplicate']);
    Route::get('templates/{template}/preview', [$c, 'preview']);
    Route::delete('templates/{template}', [$c, 'templateDelete']);
});
Route::get('/unsubscribe/{token}', [UnsubscribeController::class, 'show'])->middleware(['signed:relative', 'throttle:30,1'])->name('unsubscribe.show');
Route::post('/unsubscribe/{token}', [UnsubscribeController::class, 'store'])->middleware(['signed:relative', 'throttle:30,1']);
Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}')->group(function () {
    Route::get('bi/lists', [BiIntegrationController::class, 'lists']);
    Route::post('campaigns/{campaign}/bi-imports', [BiIntegrationController::class, 'startImport']);
    Route::get('campaigns/{campaign}/bi-imports', [BiIntegrationController::class, 'importStatus']);
    $c = CampaignController::class;
    Route::get('campaigns', [$c, 'index']);
    Route::get('campaigns/create', [$c, 'create']);
    Route::post('campaigns', [$c, 'save']);
    Route::get('campaigns/{campaign}', [$c, 'show']);
    Route::get('campaigns/{campaign}/edit', [$c, 'edit']);
    Route::patch('campaigns/{campaign}', [$c, 'save']);
    Route::post('campaigns/{campaign}/ready', [$c, 'ready']);
    Route::post('campaigns/{campaign}/schedule', [$c, 'schedule']);
    Route::post('campaigns/{campaign}/cancel', [$c, 'cancel']);
    Route::post('campaigns/{campaign}/archive', [$c, 'archive']);
    Route::post('campaigns/{campaign}/restore', [$c, 'restore']);
    Route::delete('campaigns/{campaign}', [$c, 'delete']);
    Route::post('campaigns/{campaign}/prepare-test', [$c, 'prepareTest'])->middleware('throttle:10,1');
    Route::post('campaigns/{campaign}/duplicate', [$c, 'duplicate']);
    Route::post('campaigns/{campaign}/send-to-remaining', [$c, 'sendToRemaining']);
    Route::get('campaigns/{campaign}/preview', [$c, 'preview']);
    Route::get('campaigns/{campaign}/recipients/{recipient}/unsubscribe', [$c, 'unsubscribe']);
    Route::get('audience-preview', [$c, 'audience']);
    Route::get('reports', [$c, 'reporting']);
});
Route::post('/webhooks/sendgrid/{organisation}', SendGridWebhookController::class)->middleware('throttle:300,1');
Route::post('/webhooks/smtp/{organisation}', SmtpWebhookController::class)->middleware('throttle:120,1');
Route::get('/one-click/{token}', fn () => response('Use the visible unsubscribe link to confirm your preference.', 200))->middleware(['signed:relative', 'throttle:30,1'])->name('unsubscribe.oneclick');
Route::post('/one-click/{token}', function (Request $request, string $token) {
    abort_unless($request->input('List-Unsubscribe') === 'One-Click', 422);
    try {
        app(UnsubscribeService::class)->apply($token);
    } catch (Throwable) {
        abort(404);
    }

    return response('', 204);
})->middleware(['signed:relative', 'throttle:30,1']);
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/organisations/{organisation}/tracking-review', [ProviderController::class, 'tracking']);
    Route::post('/organisations/{organisation}/attempts/{attempt}/reconcile', [ProviderController::class, 'reconcile']);
});
Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}')->group(function () {
    $a = AnalyticsController::class;
    Route::get('campaign-comparison', [$a, 'comparison']);
    Route::get('campaigns/{campaign}/analytics', [$a, 'show']);
    Route::get('campaigns/{campaign}/analytics/export', [$a, 'export']);
    Route::get('campaigns/{campaign}/activity/{recipient}', [$a, 'recipient']);
});
Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}')->group(function () {
    Route::post('campaigns/{campaign}/pause', [CampaignController::class, 'pause']);
    Route::post('campaigns/{campaign}/resume', [CampaignController::class, 'resume']);
});
Route::middleware(['auth', 'verified'])->prefix('organisations/{organisation}/contacts/{contact}')->group(function () {
    Route::get('privacy-export', [ContactPrivacyController::class, 'export']);
    Route::post('erase', [ContactPrivacyController::class, 'erase']);
});
