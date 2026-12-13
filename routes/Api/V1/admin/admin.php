<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\Forms\AdviceRequest\AdviceRequestController;
use App\Http\Controllers\Api\Admin\Forms\AdviceRequest\AdviceRequestUpdateStatusController;
use App\Http\Controllers\Api\Admin\Forms\CollaborationRequest\CollaborationRequestController;
use App\Http\Controllers\Api\Admin\Forms\ContactRequest\ContactRequestController;
use App\Http\Controllers\Api\Admin\LandingPage\OrganizationPageController;
use App\Http\Controllers\Api\Admin\LearningPath\ArchiveLearningPathController;
use App\Http\Controllers\Api\Admin\LearningPath\LearningPathController;
use App\Http\Controllers\Api\Admin\LmsEightSsoController;
use App\Http\Controllers\Api\Admin\MoodleSsoController;
use App\Http\Controllers\Api\Admin\Notifications\StaffNotificationController;
use App\Http\Controllers\Api\Admin\OrganizationTrainingRequest\OrganizationTrainingRequestAttachmentDownloadController;
use App\Http\Controllers\Api\Admin\OrganizationTrainingRequest\OrganizationTrainingRequestController;
use App\Http\Controllers\Api\Admin\Profile\StaffChangePasswordController;
use App\Http\Controllers\Api\Admin\Profile\StaffProfileController;
use App\Http\Controllers\Api\Admin\Review\ApproveReviewController;
use App\Http\Controllers\Api\Admin\Review\RejectReviewController;
use App\Http\Controllers\Api\Admin\Review\ReviewController;
use App\Http\Controllers\Api\Admin\Review\UpdateReviewFeaturedStatusController;
use App\Http\Controllers\Api\Admin\SsoProvidersController;
use App\Http\Controllers\Api\Admin\System\PermissionController;
use App\Http\Controllers\Api\Admin\System\RoleController;
use App\Http\Controllers\Api\Admin\TermController;
use App\Http\Controllers\Api\Admin\User\BanStaffController;
use App\Http\Controllers\Api\Admin\User\BanUserController;
use App\Http\Controllers\Api\Admin\User\StaffController;
use App\Http\Controllers\Api\Admin\User\TeacherController;
use App\Http\Controllers\Api\Admin\User\UnbanStaffController;
use App\Http\Controllers\Api\Admin\User\UnbanUserController;
use App\Http\Controllers\Api\Admin\User\UpdateUserAvatarController;
use App\Http\Controllers\Api\Admin\User\UserController;
use App\Http\Controllers\Api\Admin\VendorController;
use App\Http\Controllers\Api\Admin\Wallet\AdjustWalletController;
use App\Http\Controllers\Api\Admin\Wallet\AdminWalletController;
use App\Http\Controllers\Api\Admin\Wallet\DepositToWalletController;
use App\Http\Controllers\Api\Admin\Wallet\WithdrawFromWalletController;

require __DIR__.'/blog.php';
require __DIR__.'/catalog.php';
require __DIR__.'/dashboard.php';
require __DIR__.'/import.php';
require __DIR__.'/select_option.php';
require __DIR__.'/file.php';
require __DIR__.'/sale.php';
require __DIR__.'/setting.php';
require __DIR__.'/wallet.php';

Route::prefix('landing-pages')->name('landing-pages.')->group(function (): void {
    Route::get('organization', [OrganizationPageController::class, 'show'])
        ->name('organization.show');
    Route::put('organization', [OrganizationPageController::class, 'update'])
        ->name('organization.update');
});

Route::apiResource('staff', StaffController::class);
Route::prefix('staff/{staff}')->name('staff.')->group(function (): void {
    Route::post('ban', BanStaffController::class)->name('ban');
    Route::post('unban', UnbanStaffController::class)->name('unban');
});
Route::apiResource('roles', RoleController::class);
Route::get('permissions', PermissionController::class)->name('permissions.index');

Route::apiResource('vendors', VendorController::class);
Route::apiResource('teachers', TeacherController::class);
Route::apiResource('terms', TermController::class);
Route::apiResource('users', UserController::class);
Route::apiResource('learning-paths', LearningPathController::class);
Route::post('learning-paths/{learning_path}/archive', ArchiveLearningPathController::class)
    ->name('learning-paths.archive');

Route::prefix('users/{user}')->name('users.')->group(function (): void {
    Route::apiSingleton('wallet', AdminWalletController::class)->creatable()->only('show', 'store');
    Route::prefix('wallet')->name('wallet.')->group(function (): void {
        Route::post('deposit', DepositToWalletController::class)->name('deposit');
        Route::post('withdrawal', WithdrawFromWalletController::class)->name('withdrawal');
        Route::post('adjustment', AdjustWalletController::class)->name('adjustment');
    });
    Route::post('ban', BanUserController::class)->name('ban');
    Route::post('unban', UnbanUserController::class)->name('unban');
    Route::post('avatar', UpdateUserAvatarController::class)->name('avatar');
});
Route::apiResource('reviews', ReviewController::class)
    ->except(['store', 'update']);
Route::post('reviews/{review}/approve', ApproveReviewController::class)->name('reviews.approve');
Route::post('reviews/{review}/reject', RejectReviewController::class)->name('reviews.reject');
Route::patch('reviews/{review}/featured', UpdateReviewFeaturedStatusController::class)
    ->name('reviews.update-featured-status');

// Advice Request Management
Route::apiResource('advice-requests', AdviceRequestController::class)->except(['store']);
Route::patch('advice-requests/{adviceRequest}/status', AdviceRequestUpdateStatusController::class)
    ->name('advice-requests.update-status');

Route::apiResource('collaboration-requests', CollaborationRequestController::class)->only(['index', 'show']);
Route::prefix('collaboration-requests/{collaborationRequest}')->name('collaboration-requests.')->group(function (): void {
    Route::patch('status', [CollaborationRequestController::class, 'status'])->name('update-status');
    Route::patch('assignment', [CollaborationRequestController::class, 'assignment'])->name('update-assignment');
    Route::patch('note', [CollaborationRequestController::class, 'note'])->name('update-note');
});

Route::apiResource('organization-training-requests', OrganizationTrainingRequestController::class)
    ->only(['index', 'show']);
Route::prefix('organization-training-requests/{organizationTrainingRequest}')
    ->name('organization-training-requests.')
    ->group(function (): void {
        Route::patch('status', [OrganizationTrainingRequestController::class, 'status'])->name('update-status');
        Route::patch('assignment', [OrganizationTrainingRequestController::class, 'assignment'])->name('update-assignment');
        Route::get('attachment/download', OrganizationTrainingRequestAttachmentDownloadController::class)
            ->name('attachment.download');
    });

Route::apiResource('contact-requests', ContactRequestController::class)->only(['index', 'show']);
Route::prefix('contact-requests/{contactRequest}')->name('contact-requests.')->group(function (): void {
    Route::patch('status', [ContactRequestController::class, 'status'])->name('update-status');
    Route::patch('assignment', [ContactRequestController::class, 'assignment'])->name('update-assignment');
    Route::patch('note', [ContactRequestController::class, 'note'])->name('update-note');
});

Route::get('notifications', [StaffNotificationController::class, 'index'])->name('notifications.index');
Route::get('notifications/unread-count', [StaffNotificationController::class, 'unreadCount'])->name('notifications.unread-count');
Route::patch('notifications/read-all', [StaffNotificationController::class, 'readAll'])->name('notifications.read-all');
Route::patch('notifications/{notification}/read', [StaffNotificationController::class, 'read'])->name('notifications.read');

Route::singleton('profile', StaffProfileController::class)
    ->only(['show', 'update']);
Route::put('change-password', StaffChangePasswordController::class)->name('change-password');
Route::get('sso/providers', SsoProvidersController::class)->name('sso.providers');
Route::post('moodle/sso', MoodleSsoController::class)->name('moodle.sso');
Route::post('lms-eight/sso', LmsEightSsoController::class)->name('lms-eight.sso');
