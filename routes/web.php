<?php

use App\Filament\Auth\Pages\EmailLogin;
use App\Filament\Auth\Pages\PhoneLogin;
use App\Http\Controllers\AppEmailLoginController;
use App\Http\Controllers\AttendancePhotoController;
use App\Http\Controllers\CoreSsoController;
use App\Http\Controllers\GoogleMapsCheckController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\PanduanVideoController;
use App\Http\Controllers\TeamRecapDownloadController;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Public privacy policy: the URL given in the Google Play and App Store listings.
Route::view('kebijakan-privasi', 'privacy-policy')->name('privacy-policy');

// Passwordless login, the same pages as gais-web, dnd-web and helpdesk-web.
Route::get('phone-login', PhoneLogin::class)
    ->middleware([
        DisableBladeIconComponents::class,
        DispatchServingFilamentEvent::class,
    ])
    ->name('phone-login');

Route::get('email-login', EmailLogin::class)
    ->middleware([
        DisableBladeIconComponents::class,
        DispatchServingFilamentEvent::class,
    ])
    ->name('email-login');

// Magic link from the login email. Opening the URL alone does not use the token; see EmailLogin::$magicToken.
Route::get('email-login/link/{token}', EmailLogin::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware([
        DisableBladeIconComponents::class,
        DispatchServingFilamentEvent::class,
    ])
    ->name('email-login.link');

// Magic link from the mobile app's login email: hands the token to the app; see AppEmailLoginController.
Route::get('app/email-login/{token}', AppEmailLoginController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('app-login.link');

Route::get('/auth/redirect', [CoreSsoController::class, 'redirect'])->name('sso.redirect');
Route::get('/auth/callback', [CoreSsoController::class, 'callback'])->name('sso.callback');

// Selfies for the panel's "Presensi Mandiri": the controller requires the panel (web guard) login and
// answers with an upload token instead of the storage path (see App\Support\SelfieUploadToken).
Route::post('/upload-selfie', [AttendancePhotoController::class, 'upload'])->name('upload.selfie');

// Tutorial videos and posters of the panel's Panduan page. The controller checks panel access itself:
// there is no "login" route for the auth middleware to send a guest to.
Route::get('/admin/panduan/video/{file}', PanduanVideoController::class)
    ->where('file', '[a-z0-9]+(?:-[a-z0-9]+)*\.(?:mp4|jpg)')
    ->name('panduan.video');

// "Kembali ke akun saya" from the impersonation banner; see App\Services\ImpersonationService. The
// controller checks the login itself: there is no "login" route for the auth middleware to send a guest to.
Route::post('/impersonate/leave', [ImpersonationController::class, 'leave'])->name('impersonate.leave');

// Hidden page where Pengaturan Sistem tries a Google Maps key from the panel's own address. The controller
// checks the permission itself: there is no "login" route for the auth middleware to send a guest to.
Route::get('/admin/pengaturan-sistem/tes-google-maps', GoogleMapsCheckController::class)->name('google-maps-check');

// Monthly team recap for the app: a signed, short-lived link the phone's browser can open.
Route::get('/exports/team-recap/{user}', TeamRecapDownloadController::class)
    ->middleware('signed')
    ->name('exports.team-recap');
