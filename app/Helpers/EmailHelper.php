<?php

declare(strict_types=1);

namespace App\Helpers;

final class EmailHelper
{
    /**
     * Build the deterministic, non-deliverable email used when a user has no
     * real address: "<phone>@<configured fake domain>".
     */
    public static function fakeForPhone(string $phone): string
    {
        return $phone.'@'.config('services.email.fake_email_domain');
    }
}
