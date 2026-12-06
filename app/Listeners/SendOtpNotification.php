<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OtpPrepared;
use App\Helpers\EmailHelper;
use App\Helpers\PhoneNumberHelper;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\Auth\OtpEmailNotification;
use App\Notifications\Auth\OtpSmsNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

final class SendOtpNotification
{
    /**
     * Handle the event.
     */
    public function handle(OtpPrepared $event): void
    {
        $identifier = $event->identifier;
        $guard      = $event->guard;

        $model = $guard === 'staff' ? Staff::class : User::class;
        $user  = $model::when(
            filter_var($identifier, FILTER_VALIDATE_EMAIL),
            fn (Builder $q) => $q->where('email', $identifier),
            fn (Builder $q) => $q->whereIn('phone', PhoneNumberHelper::lookupVariants($identifier))
        )->first();

        if (! $user) {
            Log::warning('OTP notification skipped because user was not found.', [
                'identifier' => $identifier,
                'guard'      => $guard,
            ]);

            return;
        }

        if (
            ! $user->email
            && (config('services.email.use_fake_email'))
        ) {
            $user->email = EmailHelper::fakeForPhone((string) $user->phone);
            $user->save();
        }
        $user->notify(new OtpSmsNotification($event));
        if ($user->email) {
            $user->notify(new OtpEmailNotification($event));
        }
    }
}
