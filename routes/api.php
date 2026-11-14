<?php

use App\Http\Controllers\Api\AnnouncementApiController;
use App\Http\Controllers\Api\EntitlementApiController;
use App\Http\Controllers\Api\HouseholdApiController;
use App\Http\Controllers\Api\InfoController;
use App\Http\Controllers\Api\QuittoWebhookController;
use App\Http\Controllers\Api\ServiceUserApiController;
use App\Http\Middleware\AuthenticateService;
use Illuminate\Support\Facades\Route;

// Public: the portal's name and households page for the apps' UI (no secrets, no user data).
Route::get('info', InfoController::class)->middleware('throttle:60,1')->name('api.info');

// Webhooks of Quitto, signed with QUITTO_WEBHOOK_SECRET (docs/QUITTO.md); API routes have no CSRF check.
Route::post('quitto/webhook', QuittoWebhookController::class)->middleware('throttle:120,1')->name('api.quitto.webhook');

// Apps authenticate with HTTP Basic: service key and service secret (docs/HOUSEHOLDS-API.md, docs/ENTITLEMENTS-API.md,
// docs/SERVICE-USERS-API.md, docs/ANNOUNCEMENTS-API.md).
Route::middleware(['throttle:120,1', AuthenticateService::class])->group(function () {
    Route::get('households', [HouseholdApiController::class, 'index'])->name('api.households.index');
    Route::get('households/import', [HouseholdApiController::class, 'importStatus'])->name('api.households.import.status');
    Route::post('households/import', [HouseholdApiController::class, 'import'])->name('api.households.import');
    Route::get('households/{uuid}', [HouseholdApiController::class, 'show'])->whereUuid('uuid')->name('api.households.show');
    Route::put('households/{uuid}/shares', [HouseholdApiController::class, 'shares'])->whereUuid('uuid')->name('api.households.shares');
    Route::get('entitlements/{sub}', [EntitlementApiController::class, 'show'])->where('sub', '[^/]{1,255}')->name('api.entitlements.show');
    Route::put('service-users', [ServiceUserApiController::class, 'sync'])->name('api.service-users.sync');
    Route::post('service-users', [ServiceUserApiController::class, 'upsert'])->name('api.service-users.upsert');
    Route::delete('service-users/{id}', [ServiceUserApiController::class, 'destroy'])->where('id', '[^/]{1,100}')->name('api.service-users.destroy');
    Route::get('announcements', [AnnouncementApiController::class, 'index'])->name('api.announcements.index');
    Route::post('announcements/{uuid}/deliveries', [AnnouncementApiController::class, 'deliveries'])->whereUuid('uuid')->name('api.announcements.deliveries');
});
