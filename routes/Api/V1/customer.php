<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Shop\AvatarController;
use App\Http\Controllers\Api\Shop\Notification\CustomerNotificationController;
use App\Http\Controllers\Api\Shop\Profile\CustomerChangePasswordController;
use App\Http\Controllers\Api\Shop\Profile\ProfileController;
use App\Http\Controllers\Api\Shop\Student\CancelOrderController;
use App\Http\Controllers\Api\Shop\Student\CourseController as StudentCourseController;
use App\Http\Controllers\Api\Shop\Student\DigitalAssetDownloadController;
use App\Http\Controllers\Api\Shop\Student\DigitalAssetEnrollmentController;
use App\Http\Controllers\Api\Shop\Student\JoinUrlController;
use App\Http\Controllers\Api\Shop\Student\OrderController;
use App\Http\Controllers\Api\Shop\Student\ProductAccessController;
use App\Http\Controllers\Api\Shop\Student\QuizController;
use App\Http\Controllers\Api\Shop\Student\RetryPaymentController;
use App\Http\Controllers\Api\Shop\Student\SeminarController as StudentSeminarController;
use App\Http\Controllers\Api\Shop\Student\ShowPaymentController;
use App\Http\Controllers\Api\Shop\Student\StudentCourseLmsEightSsoController;
use App\Http\Controllers\Api\Shop\Student\StudentCourseMoodleSsoController;
use App\Http\Controllers\Api\Shop\Student\StudentLmsEightSsoController;
use App\Http\Controllers\Api\Shop\Student\StudentQuizMoodleSsoController;
use App\Http\Controllers\Api\Shop\Student\SubmitReviewController;
use App\Http\Controllers\Api\Shop\Teacher\AttendanceController;
use App\Http\Controllers\Api\Shop\Teacher\CourseController as TeacherCourseController;
use App\Http\Controllers\Api\Shop\Teacher\GradeController;
use App\Http\Controllers\Api\Shop\Teacher\QuizController as TeacherQuizController;
use App\Http\Controllers\Api\Shop\Teacher\SeminarController as TeacherSeminarController;
use App\Http\Controllers\Api\Shop\Teacher\TeacherCourseMoodleSsoController;
use App\Http\Controllers\Api\Shop\Teacher\TeacherJoinUrlController;
use App\Http\Controllers\Api\Shop\Teacher\TeacherQuizMoodleSsoController;
use App\Http\Controllers\Api\Shop\Wallet\WalletInfoController;
use App\Http\Controllers\Api\Shop\Wallet\WalletTopupController;

Route::middleware(['auth.cookie:user', 'auth:user'])
    ->prefix('shop')
    ->name('shop.')
    ->group(function (): void {

        // Profile remains top-level as it applies to any authenticated user
        Route::singleton('profile', ProfileController::class)
            ->only(['show', 'update']);
        Route::put('change-password', CustomerChangePasswordController::class)->name('customer.change-password');
        Route::post('customer/avatar', [AvatarController::class, 'update'])->name('profile.avatar.update');
        Route::delete('customer/avatar', [AvatarController::class, 'destroy'])->name('profile.avatar.destroy');
        // ==========================================
        // 1. STUDENT DASHBOARD
        // ==========================================
        Route::prefix('student')->name('student.')->group(function (): void {

            Route::post('product-access', ProductAccessController::class)
                ->name('product-access');

            Route::post('lms-eight/sso', StudentLmsEightSsoController::class)
                ->middleware('profile.check:sso')
                ->name('lms-eight.sso');

            // Enrolled Courses
            Route::prefix('courses')->name('courses.')->group(function (): void {
                Route::get('/', [StudentCourseController::class, 'index'])
                    ->name('index');

                Route::get('/{enrollment:uuid}', [StudentCourseController::class, 'show'])
                    ->name('show');

                Route::post('/{enrollment:uuid}/review', SubmitReviewController::class)
                    ->name('review');

                Route::post('/{enrollment:uuid}/moodle/sso', StudentCourseMoodleSsoController::class)
                    ->name('moodle.sso');

                Route::post('/{enrollment:uuid}/lms-eight/sso', StudentCourseLmsEightSsoController::class)
                    ->name('lms-eight.sso');
            });

            // Enrolled Seminars
            Route::prefix('seminars')->name('seminars.')->group(function (): void {
                Route::get('/', [StudentSeminarController::class, 'index'])
                    ->name('index');

                Route::get('/{enrollment:uuid}', [StudentSeminarController::class, 'show'])
                    ->name('show');

                Route::get('/{enrollment:uuid}/join', JoinUrlController::class)
                    ->name('join');
            });

            Route::get('quizzes', QuizController::class)->name('quizzes');
            Route::post('quizzes/{courseModuleId}/moodle/sso', StudentQuizMoodleSsoController::class)
                ->middleware('profile.check:sso')
                ->whereNumber('courseModuleId')->name('quizzes.moodle.sso');

            // Enrolled Digital Assets
            Route::prefix('digital-assets')->name('digital-assets.')->group(function (): void {
                Route::get('/', DigitalAssetEnrollmentController::class)
                    ->name('index');

                Route::get('/{enrollment:uuid}/download/{digitalAsset:uuid}', DigitalAssetDownloadController::class)
                    ->withoutScopedBindings()
                    ->name('download');
            });

            // Orders & Payments
            Route::prefix('orders')->name('orders.')->group(function (): void {
                Route::get('/', [OrderController::class, 'index'])
                    ->name('index');

                Route::get('/{order:increment_id}', [OrderController::class, 'show'])
                    ->name('show');

                Route::post('/{order:increment_id}/cancel', CancelOrderController::class)
                    ->name('cancel');

                Route::post('/{increment_id}/retry-payment', RetryPaymentController::class)
                    ->middleware('throttle:10,1')
                    ->name('retry-payment');

            });
            Route::prefix('payments')->name('payments.')->group(function (): void {
                Route::get('/', [ShowPaymentController::class, 'index'])
                    ->name('index');
                Route::get('/{uuid}', [ShowPaymentController::class, 'show'])
                    ->name('show');
            });
        });

        // ==========================================
        // 2. TEACHER DASHBOARD
        // ==========================================
        Route::prefix('teacher')->name('teacher.')->group(function (): void {
            Route::prefix('courses')->name('courses.')->group(function (): void {
                Route::get('/', [TeacherCourseController::class, 'index'])
                    ->name('index');

                Route::get('/by-code/{courseCode}', [TeacherCourseController::class, 'showByCode'])
                    ->name('show-by-code');

                Route::get('/{deliveryOption}', [TeacherCourseController::class, 'show'])
                    ->whereUuid('deliveryOption')
                    ->name('show');

                Route::post('/{deliveryOption:uuid}/moodle/sso', TeacherCourseMoodleSsoController::class)
                    ->middleware('profile.check:sso')
                    ->name('moodle.sso');

                Route::apiResource('/{courseCode}/attendances', AttendanceController::class)->except('destroy');
                Route::delete('/{courseCode}/attendances', [AttendanceController::class, 'destroy']);
                Route::post('/{courseCode}/attendances/early-leave', [AttendanceController::class, 'storeEarlyLeave'])
                    ->name('attendances.early-leave');
                Route::apiResource('/{courseCode}/grades', GradeController::class);
                Route::post('/{courseCode}/grades/bulk', [GradeController::class, 'storeBulk']);

            });
            Route::get('/quizzes', TeacherQuizController::class)->name('quizzes');
            Route::post('/quizzes/{courseModuleId}/moodle/sso', TeacherQuizMoodleSsoController::class)
                ->middleware('profile.check:sso')
                ->whereNumber('courseModuleId')->name('quizzes.moodle.sso');
            Route::prefix('seminars')->name('seminars.')->group(function (): void {
                Route::get('/', TeacherSeminarController::class)->name('seminars');
                Route::get('/{deliveryOption:uuid}/join', TeacherJoinUrlController::class)
                    ->name('join');
            });
        });

        // ==========================================
        // 3. WALLET
        // ==========================================
        Route::prefix('wallet')->name('wallet.')->group(function (): void {
            Route::get('/', WalletInfoController::class)
                ->name('info');
            Route::post('topup', [WalletTopupController::class, 'topup'])
                ->middleware('throttle:5,1')
                ->name('topup');
        });

        // ==========================================
        // 4. NOTIFICATIONS
        // ==========================================
        Route::prefix('notifications')->name('notifications.')->group(function (): void {
            Route::get('/', [CustomerNotificationController::class, 'index'])
                ->name('index');
            Route::get('unread-count', [CustomerNotificationController::class, 'unreadCount'])
                ->name('unread-count');
            Route::patch('read-all', [CustomerNotificationController::class, 'readAll'])
                ->name('read-all');
            Route::patch('{notification}/read', [CustomerNotificationController::class, 'read'])
                ->name('read');
        });
    });
