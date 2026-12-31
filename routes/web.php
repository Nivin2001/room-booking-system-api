<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Web\WebAuthController;
use App\Http\Controllers\Web\EmailVerificationController;
use App\Http\Controllers\Web\SpacePageController;
use App\Http\Controllers\Web\BookingPageController;
use App\Http\Controllers\Web\MyBookingsPageController;
use App\Http\Controllers\Web\StaffDashboardPageController;
use App\Http\Controllers\Web\StaffBookingPageController;
use App\Http\Controllers\Web\AdminDashboardPageController;
use App\Http\Middleware\WebAuthRateLimit;
use App\Http\Controllers\Web\DemoSessionController;
use App\Http\Controllers\Web\NotificationController;

Route::get('/', [SpacePageController::class, 'index'])->name('spaces.index');
Route::get('/spaces/{space}', [SpacePageController::class, 'show'])->name('spaces.show');
Route::post('/demo/session', [DemoSessionController::class, 'start'])
    ->middleware(['demo:start', 'throttle:demo-start'])
    ->name('demo.session');

Route::middleware('guest:web')->group(function () {
    Route::get('/login', [WebAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [WebAuthController::class, 'login'])->middleware(WebAuthRateLimit::class)->name('login.store');
    Route::get('/register', [WebAuthController::class, 'showRegister'])->middleware('demo:registration')->name('register');
    Route::post('/register', [WebAuthController::class, 'register'])->middleware([WebAuthRateLimit::class, 'demo:registration'])->name('register.store');
    Route::get('/forgot-password', [\App\Http\Controllers\Web\PasswordManagementController::class, 'showForgotPasswordForm'])->middleware('demo:password-management')->name('password.request');
    Route::post('/forgot-password', [\App\Http\Controllers\Web\PasswordManagementController::class, 'sendResetLink'])->middleware(['throttle:password-forgot', 'demo:password-management'])->name('password.email');
    Route::get('/reset-password/{token}', [\App\Http\Controllers\Web\PasswordManagementController::class, 'showResetForm'])->middleware('demo:password-management')->name('password.reset');
    Route::post('/reset-password', [\App\Http\Controllers\Web\PasswordManagementController::class, 'resetPassword'])->middleware(['throttle:password-reset', 'demo:password-management'])->name('password.update');
});

Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::middleware(['auth:web', 'auth.session', 'demo:identity', 'role:customer'])->group(function () {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware(['throttle:verification-resend', 'demo:verification-resend'])
        ->name('verification.send');
});

       Route::middleware(['auth:web', 'auth.session', 'demo:identity'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->name('notifications.open');

    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');
});

Route::middleware(['auth:web', 'auth.session'])->group(function () {
    Route::post('/logout', [WebAuthController::class, 'logout'])->name('logout');

    Route::middleware('demo:identity')->group(function () {
        Route::get('/change-password', [\App\Http\Controllers\Web\PasswordManagementController::class, 'showChangePasswordForm'])->middleware('demo:demo-account-password')->name('password.change');
        Route::put('/change-password', [\App\Http\Controllers\Web\PasswordManagementController::class, 'changePassword'])->middleware(['throttle:password-change', 'demo:demo-account-password'])->name('password.change.update');
        Route::get('/my-bookings', [MyBookingsPageController::class, 'index'])->name('customer.bookings.index');
        Route::get('/my-bookings/{booking}', [MyBookingsPageController::class, 'show'])->name('customer.bookings.show');
        Route::post('/my-bookings/{booking}/cancel', [MyBookingsPageController::class, 'cancel'])->name('customer.bookings.cancel');
        Route::get('/spaces/{space}/book', [BookingPageController::class, 'create'])->middleware(['role:customer', 'verified'])->name('spaces.bookings.create');
        Route::post('/spaces/{space}/book', [BookingPageController::class, 'store'])->middleware(['role:customer', 'verified'])->name('spaces.bookings.store');
        Route::get('/booking-confirmation/{booking}', [BookingPageController::class, 'confirmation'])->name('spaces.bookings.confirmation');
        Route::post('/booking-confirmation/{booking}/checkout', [BookingPageController::class, 'startCheckout'])->middleware(['role:customer', 'verified'])->name('spaces.bookings.checkout');
        Route::post('/booking-confirmation/{booking}/check-payment-status', [BookingPageController::class, 'checkPaymentStatus'])->name('spaces.bookings.check-payment-status');
        Route::get('/booking-confirmation/{booking}/payment-success', [BookingPageController::class, 'paymentSuccess'])->name('spaces.bookings.payment-success');
        Route::get('/booking-confirmation/{booking}/payment-cancelled', [BookingPageController::class, 'paymentCancelled'])->name('spaces.bookings.payment-cancelled');
    });
});

Route::middleware(['auth:web', 'auth.session', 'demo:identity', 'role:staff'])->prefix('staff')->name('staff.')->group(function () {
    Route::get('/dashboard', [StaffDashboardPageController::class, 'index'])->name('dashboard');
    Route::get('/spaces', [StaffBookingPageController::class, 'spaces'])->name('spaces.index');
    Route::get('/bookings', [StaffBookingPageController::class, 'index'])->name('bookings.index');
    Route::get('/bookings/{booking}', [StaffBookingPageController::class, 'show'])->name('bookings.show');
    Route::post('/bookings/{booking}/approve', [StaffBookingPageController::class, 'approve'])->name('bookings.approve');
    Route::post('/bookings/{booking}/reject', [StaffBookingPageController::class, 'reject'])->name('bookings.reject');
});

Route::middleware(['auth:web', 'auth.session', 'demo:identity', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [AdminDashboardPageController::class, 'index'])->name('dashboard');
    Route::get('/spaces', [AdminDashboardPageController::class, 'spaces'])->name('spaces.index');
    Route::get('/spaces/create', [AdminDashboardPageController::class, 'createSpace'])->name('spaces.create');
    Route::post('/spaces', [AdminDashboardPageController::class, 'storeSpace'])->name('spaces.store');
    Route::get('/spaces/{space}/edit', [AdminDashboardPageController::class, 'editSpace'])->name('spaces.edit');
    Route::put('/spaces/{space}', [AdminDashboardPageController::class, 'updateSpace'])->name('spaces.update');
    Route::patch('/spaces/{space}/availability', [AdminDashboardPageController::class, 'toggleSpace'])->name('spaces.toggle');
    Route::delete('/spaces/{space}', [AdminDashboardPageController::class, 'deleteSpace'])->name('spaces.delete');
    Route::get('/categories', [AdminDashboardPageController::class, 'categories'])->name('categories.index');
    Route::post('/categories', [AdminDashboardPageController::class, 'storeCategory'])->name('categories.store');
    Route::put('/categories/{category}', [AdminDashboardPageController::class, 'updateCategory'])->name('categories.update');
    Route::delete('/categories/{category}', [AdminDashboardPageController::class, 'deleteCategory'])->name('categories.delete');
    Route::get('/bookings', [AdminDashboardPageController::class, 'bookings'])->name('bookings.index');
    Route::get('/bookings/{booking}', [AdminDashboardPageController::class, 'showBooking'])->name('bookings.show');
    Route::get('/payments', [AdminDashboardPageController::class, 'payments'])->name('payments.index');
});
