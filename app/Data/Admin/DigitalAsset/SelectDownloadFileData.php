<?php

declare(strict_types=1);

namespace App\Data\Admin\DigitalAsset;

use Spatie\LaravelData\Data;

final class SelectDownloadFileData extends Data
{
    public function __construct(
        public string $path,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:512'],
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function bodyParameters(): array
    {
        return [
            'path' => [
                'description' => 'Library-relative path returned by the download-files listing.',
                'example'     => 'jamohtava/products/3166/download-1.jpg',
            ],
        ];
    }
}
