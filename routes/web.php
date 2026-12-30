<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganisationController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\WebManifestController;
use Illuminate\Support\Facades\Route;

Route::get('/site.webmanifest', WebManifestController::class)->name('manifest');

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))->name('home');
Route::get('/invitations/{token}', [OrganisationController::class, 'invitation'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1');
Route::patch('/organisations/{organisation}/subscription-settings', [OrganisationController::class, 'updateSubscriptionSettings'])->middleware(['auth', 'verified'])->name('organisations.subscription-settings');
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/organisations', [OrganisationController::class, 'index'])->name('organisations.index');
    Route::post('/organisations', [OrganisationController::class, 'store'])->middleware('throttle:20,1')->name('organisations.store');
    Route::post('/organisations/{organisation}/switch', [OrganisationController::class, 'switch'])->name('organisations.switch');
    Route::get('/organisations/{organisation}', [OrganisationController::class, 'show'])->name('organisations.show');
    Route::patch('/organisations/{organisation}', [OrganisationController::class, 'update'])->name('organisations.update');
    Route::patch('/organisations/{organisation}/workspace-branding', [OrganisationController::class, 'updateWorkspaceBranding'])->name('organisations.workspace-branding');
    Route::patch('/organisations/{organisation}/campaign-limits', [OrganisationController::class, 'updateCampaignLimits'])->name('organisations.campaign-limits');
    Route::patch('/organisations/{organisation}/campaign-pacing', [OrganisationController::class, 'updateCampaignPacingSettings'])->name('organisations.campaign-pacing');
    Route::patch('/organisations/{organisation}/campaign-alerts', [OrganisationController::class, 'updateCampaignAlerts'])->name('organisations.campaign-alerts');
    Route::post('/organisations/{organisation}/invitations', [OrganisationController::class, 'invite'])->middleware('throttle:10,1')->name('organisations.invite');
    Route::patch('/organisations/{organisation}/members/{member}', [OrganisationController::class, 'role'])->name('organisations.role');
    Route::post('/invitations/{token}', [OrganisationController::class, 'accept'])->middleware('throttle:10,1');
    Route::get('/platform', [PlatformController::class, 'index'])->name('platform.index');
    Route::patch('/platform/organisations/{organisation}', [PlatformController::class, 'status'])->name('platform.status');
    Route::patch('/platform/features', [PlatformController::class, 'updateFeatures'])->name('platform.features');
});
require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
require __DIR__.'/platform.php';
Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('organisations/{organisation}/members/{member}', [OrganisationController::class, 'remove']);
    Route::post('organisations/{organisation}/transfer', [OrganisationController::class, 'transfer']);
});
require __DIR__.'/marketing.php';
