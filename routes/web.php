<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RfidController;
use App\Http\Controllers\RfidBypassController;
use App\Http\Controllers\FingerprintController;
use App\Http\Controllers\PinController;
use App\Http\Controllers\CameraMonitoringController;
use App\Http\Controllers\DoorLockController;
use App\Http\Controllers\AccessLogController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\FingerprintEnrollmentController;
use App\Http\Controllers\Faculty\FacultyDashboardController;
use App\Http\Controllers\Faculty\FacultyAccountController;
use App\Http\Controllers\Faculty\FacultyRegistrationController;
use App\Http\Controllers\Faculty\FacultyVerificationController;
use App\Http\Controllers\FacultyManagementController;

// Auth Routes
Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Forgot / reset password (active admins and faculty — see PasswordResetController)
Route::get('/forgot-password', [PasswordResetController::class, 'showRequestForm'])->name('password.request');
Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
    ->middleware('throttle:5,1')->name('password.email');
Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:5,1')->name('password.update');

// Privacy Policy and Terms & Conditions - public
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/terms', 'legal.terms')->name('legal.terms');

// Faculty self-registration (new accounts start inactive until an admin approves them)
Route::get('/register', [FacultyRegistrationController::class, 'show'])->name('faculty.register');
Route::post('/register', [FacultyRegistrationController::class, 'store'])
    ->middleware('throttle:5,1')->name('faculty.register.store');
// Email verification for registrants - they can't sign in yet, so the signature is the auth
Route::get('/register/verify/{user}/{hash}', [FacultyVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])->name('faculty.verify-email');
Route::post('/register/verify/resend', [FacultyVerificationController::class, 'resend'])
    ->middleware('throttle:3,1')->name('faculty.verify-email.resend');

// Faculty Dashboard — view door status, unlock the door manually, manage own account
Route::middleware(['auth', 'faculty'])->prefix('faculty')->name('faculty.')->group(function () {
    Route::get('/dashboard', [FacultyDashboardController::class, 'index'])->name('dashboard');
    Route::get('/status', [FacultyDashboardController::class, 'status'])->name('status');
    Route::post('/unlock', [FacultyDashboardController::class, 'unlock'])
        ->middleware('throttle:10,1')->name('unlock');
    Route::get('/account', [FacultyAccountController::class, 'edit'])->name('account');
    Route::put('/account', [FacultyAccountController::class, 'update'])
        ->middleware('throttle:10,1')->name('account.update');
});

// Local Quick Auth for Automated Documentation
if (app()->environment('local')) {
    Route::get('/dev-login', function () {
        $user = \App\Models\User::where('role', 'admin')->first() ?? \App\Models\User::first();
        if ($user) {
            auth()->login($user);
        }
        return redirect()->route('dashboard');
    });

    \Illuminate\Support\Facades\Event::listen(\Illuminate\Routing\Events\RouteMatched::class, function ($event) {
        if (request()->query('doc_auth') === '1' && !auth()->check()) {
            $user = \App\Models\User::where('role', 'admin')->first() ?? \App\Models\User::first();
            if ($user) {
                auth()->login($user);
            }
        }
    });
}

// Authenticated Routes — Restricted to Admin Role Only
Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/status', [\App\Http\Controllers\Api\HardwareApiController::class, 'getStatus'])->name('dashboard.status');
    Route::get('/profile', [AuthController::class, 'profile'])->name('profile');
    Route::put('/profile', [AuthController::class, 'updateProfile'])->name('profile.update');

    // User Management
    Route::resource('users', UserController::class)->except('show');
    Route::patch('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle-status');

    // Manage Faculty: verify + approve/reject self-registrations, suspend / reactivate
    Route::get('/faculty-management', [FacultyManagementController::class, 'index'])->name('faculty-manage.index');
    Route::post('/faculty-management/{user}/approve', [FacultyManagementController::class, 'approve'])->name('faculty-manage.approve');
    Route::post('/faculty-management/{user}/reject', [FacultyManagementController::class, 'reject'])->name('faculty-manage.reject');
    Route::post('/faculty-management/{user}/suspend', [FacultyManagementController::class, 'suspend'])->name('faculty-manage.suspend');
    Route::post('/faculty-management/{user}/reactivate', [FacultyManagementController::class, 'reactivate'])->name('faculty-manage.reactivate');
    Route::post('/faculty-management/{user}/resend-verification', [FacultyManagementController::class, 'resendVerification'])
        ->middleware('throttle:10,1')->name('faculty-manage.resend');

    // ESP32 Device Registry
    Route::get('/devices', [DeviceController::class, 'index'])->name('devices.index');
    Route::get('/devices/create', [DeviceController::class, 'create'])->name('devices.create');
    Route::post('/devices', [DeviceController::class, 'store'])->name('devices.store');
    Route::get('/devices/{device}/edit', [DeviceController::class, 'edit'])->name('devices.edit');
    Route::put('/devices/{device}', [DeviceController::class, 'update'])->name('devices.update');
    Route::post('/devices/{device}/regenerate-token', [DeviceController::class, 'regenerateToken'])->name('devices.regenerate-token');
    Route::delete('/devices/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');

    // Hardware Enrollment Wizard
    Route::get('/enroll', [EnrollmentController::class, 'wizard'])->name('enroll.wizard');
    Route::post('/enroll/session/start', [EnrollmentController::class, 'startSession'])->name('enroll.session.start');
    Route::post('/enroll/user', [EnrollmentController::class, 'saveUser'])->name('enroll.user');
    Route::post('/enroll/pin', [EnrollmentController::class, 'savePin'])->name('enroll.pin');
    Route::post('/enroll/fingerprint/start', [EnrollmentController::class, 'startFingerprint'])->name('enroll.fingerprint.start');
    Route::get('/enroll/fingerprint/status', [EnrollmentController::class, 'fingerprintStatus'])->name('enroll.fingerprint.status');
    Route::post('/enroll/fingerprint/reset', [EnrollmentController::class, 'resetFingerprint'])->name('enroll.fingerprint.reset');
    Route::post('/enroll/rfid/start', [EnrollmentController::class, 'startRfid'])->name('enroll.rfid.start');
    Route::get('/enroll/rfid/status', [EnrollmentController::class, 'rfidStatus'])->name('enroll.rfid.status');
    Route::post('/enroll/commit', [EnrollmentController::class, 'commit'])->name('enroll.commit');
    Route::post('/enroll/cancel', [EnrollmentController::class, 'cancel'])->name('enroll.cancel');
    Route::post('/enroll/pin/start', [EnrollmentController::class, 'startPin'])->name('enroll.pin.start');
    Route::get('/enroll/pin/status', [EnrollmentController::class, 'pinStatus'])->name('enroll.pin.status');

    // RFID Cards Management
    Route::get('/rfid', [RfidController::class, 'index'])->name('rfid.index');
    Route::post('/rfid', [RfidController::class, 'store'])->name('rfid.store');
    Route::post('/rfid/{card}/assign', [RfidController::class, 'assign'])->name('rfid.assign');
    Route::patch('/rfid/{card}/toggle-status', [RfidController::class, 'toggleStatus'])->name('rfid.toggle-status');
    Route::patch('/rfid/{card}/mark-lost', [RfidController::class, 'markLost'])->name('rfid.mark-lost');
    Route::delete('/rfid/{card}', [RfidController::class, 'destroy'])->name('rfid.destroy');

    // RFID Bypass (cards that unlock on a tap alone, skipping fingerprint + PIN)
    Route::get('/rfid-bypass', [RfidBypassController::class, 'index'])->name('bypass.index');
    Route::post('/rfid-bypass', [RfidBypassController::class, 'store'])->name('bypass.store');
    Route::post('/rfid-bypass/enroll', [RfidBypassController::class, 'enroll'])->name('bypass.enroll');
    Route::post('/rfid-bypass/limit', [RfidBypassController::class, 'updateLimit'])->name('bypass.limit');
    Route::delete('/rfid-bypass/{card}', [RfidBypassController::class, 'destroy'])->name('bypass.destroy');

    // Fingerprint Management
    Route::get('/fingerprints', [FingerprintController::class, 'index'])->name('fingerprints.index');
    // Scan both fingers for an existing user (replaces whatever they had)
    Route::get('/users/{user}/fingerprints/enroll', [FingerprintEnrollmentController::class, 'show'])->name('fingerprints.enroll');
    Route::post('/users/{user}/fingerprints/enroll/start', [FingerprintEnrollmentController::class, 'start'])->name('fingerprints.enroll.start');
    Route::post('/fingerprints/enroll/commit', [FingerprintEnrollmentController::class, 'commit'])->name('fingerprints.enroll.commit');
    Route::post('/fingerprints/enroll/cancel', [FingerprintEnrollmentController::class, 'cancel'])->name('fingerprints.enroll.cancel');
    Route::patch('/fingerprints/{fingerprint}/toggle-status', [FingerprintController::class, 'toggleStatus'])->name('fingerprints.toggle-status');
    Route::delete('/fingerprints/{fingerprint}', [FingerprintController::class, 'destroy'])->name('fingerprints.destroy');

    // Keypad PIN Management
    Route::get('/pins', [PinController::class, 'index'])->name('pins.index');
    Route::post('/pins', [PinController::class, 'store'])->name('pins.store');
    Route::patch('/pins/{pin}/toggle-status', [PinController::class, 'toggleStatus'])->name('pins.toggle-status');
    Route::delete('/pins/{pin}', [PinController::class, 'destroy'])->name('pins.destroy');

    // Camera Monitoring & Gallery
    Route::get('/camera', [CameraMonitoringController::class, 'index'])->name('camera.index');
    Route::delete('/camera/{log}', [CameraMonitoringController::class, 'destroy'])->name('camera.destroy');
    Route::delete('/camera', [CameraMonitoringController::class, 'destroyAll'])->name('camera.destroy-all');

    // Door Lock Management
    Route::get('/door', [DoorLockController::class, 'index'])->name('door.index');
    Route::post('/door/unlock', [DoorLockController::class, 'unlock'])->name('door.unlock');
    Route::post('/door/lock',   [DoorLockController::class, 'lock'])->name('door.lock');

    // Access Logs
    Route::get('/access-logs', [AccessLogController::class, 'index'])->name('logs.index');
    Route::delete('/access-logs/{log}', [AccessLogController::class, 'destroy'])->name('logs.destroy');
    Route::delete('/access-logs', [AccessLogController::class, 'destroyAll'])->name('logs.destroy-all');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export-csv', [ReportController::class, 'exportCsv'])->name('reports.export-csv');

    // Settings
    Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
    Route::post('/settings', [SettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/backup', [SettingController::class, 'backupDatabase'])->name('settings.backup');
    Route::get('/settings/backups/{filename}', [SettingController::class, 'downloadBackup'])->name('settings.backup.download');
    Route::post('/settings/restore', [SettingController::class, 'restoreDatabase'])->name('settings.restore');

});
