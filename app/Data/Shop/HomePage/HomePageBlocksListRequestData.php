<?php

declare(strict_types=1);

namespace App\Data\Shop\HomePage;

use Spatie\LaravelData\Data;

/** Query parameters for the home page block list. */
final class HomePageBlocksListRequestData extends Data
{
    public function __construct(
        public bool $include_content = false,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'include_content' => ['sometimes', 'boolean'],
        ];
    }

    /** @codeCoverageIgnore */
    public function queryParameters(): array
    {
        return [
            'include_content' => [
                'description' => 'Include each active block’s full hydrated detail payload.',
                'example'     => 1,
            ],
        ];
    }
}
