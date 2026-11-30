<?php

declare(strict_types=1);

use App\Http\Controllers\PublicMediaController;
use Illuminate\Support\Facades\Storage;

mutates(PublicMediaController::class);

beforeEach(function (): void {
    config(['mediable.default_disk' => 's3-public']);
    Storage::fake('s3-public');
});

it('serves a public object from the configured disk', function (): void {
    Storage::disk('s3-public')->put('jamohtava/products/3166/cover.jpg', 'image-bytes');

    $response = $this->get('/storage/jamohtava/products/3166/cover.jpg');

    $response->assertOk();
    expect($response->streamedContent())->toBe('image-bytes');
    expect($response->headers->get('Cache-Control'))->toContain('public');
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('serves from whichever disk is configured as public', function (): void {
    config(['mediable.default_disk' => 'public']);
    Storage::fake('public');
    Storage::disk('public')->put('jamohtava/cover.jpg', 'local-bytes');

    $response = $this->get('/storage/jamohtava/cover.jpg');

    $response->assertOk();
    expect($response->streamedContent())->toBe('local-bytes');
});

it('accepts the disk-root segment that url() prepends', function (): void {
    config(['filesystems.disks.s3-public.root' => 'public']);
    Storage::disk('s3-public')->put('jamohtava/cover.jpg', 'rooted-bytes');

    $response = $this->get('/storage/public/jamohtava/cover.jpg');

    $response->assertOk();
    expect($response->streamedContent())->toBe('rooted-bytes');
});

it('returns 404 for a missing object', function (): void {
    $this->get('/storage/jamohtava/missing.jpg')->assertNotFound();
});

it('rejects traversal and malformed paths', function (string $path): void {
    $this->get($path)->assertNotFound();
})->with([
    'parent segment' => '/storage/../.env',
    'encoded parent' => '/storage/%2e%2e/.env',
    'nested parent'  => '/storage/jamohtava/../../.env',
]);

it('builds public urls under the /storage path instead of the bucket host', function (): void {
    $url = Storage::disk('s3-public')->url('jamohtava/cover.jpg');

    expect(parse_url($url, PHP_URL_PATH))->toBe('/storage/jamohtava/cover.jpg')
        ->and($url)->not->toContain('s3.')->not->toContain('jamohtava.com/public');
});
