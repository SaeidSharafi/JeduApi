<?php

declare(strict_types=1);

namespace App\Data\Admin\Settings\Sms;

use Spatie\LaravelData\Data;

/**
 * Admin test-send request for one SMS notification option.
 *
 * Variables are optional overrides for the sample values the option declares;
 * the point is verifying the pattern code and its variable order before the
 * option is enabled, not composing a real notification.
 */
final class SendTestSmsData extends Data
{
    /**
     * @param  array<string, int|string>  $variables
     */
    public function __construct(
        public string $phone,
        public array $variables = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'phone'     => ['required', 'string', 'regex:/^09\d{9}$/'],
            'variables' => ['sometimes', 'array'],
        ];
    }
}
