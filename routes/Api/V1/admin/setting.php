<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\Content\AboutUsInfoController;
use App\Http\Controllers\Api\Admin\Content\CollaborationInfoController;
use App\Http\Controllers\Api\Admin\Content\ContactInfoController;
use App\Http\Controllers\Api\Admin\Content\FaqSettingsController;
use App\Http\Controllers\Api\Admin\Content\FooterController;
use App\Http\Controllers\Api\Admin\Content\HeaderController;
use App\Http\Controllers\Api\Admin\Content\HomePageBlockController;
use App\Http\Controllers\Api\Admin\Content\PartnerController;
use App\Http\Controllers\Api\Admin\Content\Slider\SliderController;
use App\Http\Controllers\Api\Admin\Content\Slider\UpdateSliderStatusController;
use App\Http\Controllers\Api\Admin\Content\StudentStoryController;
use App\Http\Controllers\Api\Admin\Settings\PaymentGatewaySettingsController;
use App\Http\Controllers\Api\Admin\Settings\ProvisioningProviderSettingsController;
use App\Http\Controllers\Api\Admin\Settings\SettingController;
use App\Http\Controllers\Api\Admin\Settings\SiteIdentityController;
use App\Http\Controllers\Api\Admin\Settings\SmsGatewaySettingsController;
use App\Http\Controllers\Api\Admin\Settings\SmsLogController;
use App\Http\Controllers\Api\Admin\Settings\SmsNotificationSettingsController;

Route::prefix('settings')->name('settings.')->group(function (): void {
    Route::get('/', [SettingController::class, 'index'])
        ->name('index');
    Route::get('contact-info', [ContactInfoController::class, 'show'])
        ->name('contact-info.show');
    Route::put('contact-info', [ContactInfoController::class, 'update'])
        ->name('contact-info.update');
    Route::get('faq', [FaqSettingsController::class, 'show'])->name('faq.show');
    Route::put('faq', [FaqSettingsController::class, 'update'])->name('faq.update');
    Route::get('about-us', [AboutUsInfoController::class, 'show'])
        ->name('about-us.show');
    Route::put('about-us', [AboutUsInfoController::class, 'update'])
        ->name('about-us.update');
    Route::get('collaboration', [CollaborationInfoController::class, 'show'])
        ->name('collaboration.show');
    Route::put('collaboration', [CollaborationInfoController::class, 'update'])
        ->name('collaboration.update');

    Route::get('footer', [FooterController::class, 'show'])
        ->name('footer.show');
    Route::put('footer', [FooterController::class, 'update'])
        ->name('footer.update');
    Route::get('header', [HeaderController::class, 'show'])
        ->name('header.show');
    Route::put('header', [HeaderController::class, 'update'])
        ->name('header.update');
    Route::get('site-identity', [SiteIdentityController::class, 'show'])
        ->name('site-identity.show');
    Route::put('site-identity', [SiteIdentityController::class, 'update'])
        ->name('site-identity.update');
    Route::apiResource('slider', SliderController::class);
    Route::patch('slider/{slider}/status', UpdateSliderStatusController::class)
        ->name('slider.status');
    Route::apiResource('partner', PartnerController::class);
    Route::apiResource('home-page-block', HomePageBlockController::class);

    Route::apiResource('student-stories', StudentStoryController::class);

    Route::get('payment-gateways', [PaymentGatewaySettingsController::class, 'index']);
    Route::get('payment-gateways/{gateway}', [PaymentGatewaySettingsController::class, 'show']);
    Route::put('payment-gateways/{gateway}', [PaymentGatewaySettingsController::class, 'update']);

    Route::get('sms-gateways', [SmsGatewaySettingsController::class, 'index'])
        ->name('sms-gateways.index');
    Route::get('sms-gateways/{gateway}', [SmsGatewaySettingsController::class, 'show'])
        ->name('sms-gateways.show');
    Route::put('sms-gateways/{gateway}', [SmsGatewaySettingsController::class, 'update'])
        ->name('sms-gateways.update');

    Route::get('sms-logs', [SmsLogController::class, 'index'])
        ->name('sms-logs.index');

    Route::get('sms-notifications', [SmsNotificationSettingsController::class, 'index'])
        ->name('sms-notifications.index');
    Route::put('sms-notifications', [SmsNotificationSettingsController::class, 'update'])
        ->name('sms-notifications.update');
    Route::post('sms-notifications/{option}/test', [SmsNotificationSettingsController::class, 'test'])
        ->name('sms-notifications.test');

    Route::get('provisioning-providers', [ProvisioningProviderSettingsController::class, 'index'])
        ->name('provisioning-providers.index');
    Route::get('provisioning-providers/{provider}', [ProvisioningProviderSettingsController::class, 'show'])
        ->name('provisioning-providers.show');
    Route::put('provisioning-providers/{provider}', [ProvisioningProviderSettingsController::class, 'update'])
        ->name('provisioning-providers.update');
});
