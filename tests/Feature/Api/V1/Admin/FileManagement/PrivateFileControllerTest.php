<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Plank\Mediable\Media;

uses(Tests\Support\Traits\AuthTestTrait::class);
beforeEach(function (): void {
    Storage::fake('local');
    Storage::disk('local')->makeDirectory('forms');
});
describe('Admin Private File', function (): void {
    it('can upload a private file and returns correct structure', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);
        $file     = UploadedFile::fake()->image('test-image.jpg');
        $response = $this->postJson(route('api.v1.admin.private-upload.upload'), [
            'file' => $file,
            'alt'  => 'Test Alt Text',
        ]);
        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'url',
                    'size',
                    'file_name',
                    'alt',
                    'mime_type',
                    'extension',
                    'tag',
                ],
            ]);
        $fileId = $response->json('data.id');
        expect($fileId)->not()->toBeNull();

        $file = Media::find($fileId);
        expect($file)->not()->toBeNull()
            ->and($file->getAttribute('alt'))->toBe('Test Alt Text');

        $response = $this->getJson(route('api.v1.admin.private-upload.view', ['file' => $file->id]));
        $response->assertStatus(200)
            ->assertJson(function (Illuminate\Testing\Fluent\AssertableJson $json) use ($fileId): void {
                $json
                    ->has('data')
                    ->where('data.id', $fileId)
                    ->where('data.alt', 'Test Alt Text')
                    ->has('data.url')
                    ->has('data.size')
                    ->has('data.file_name')
                    ->has('data.mime_type')
                    ->has('data.extension')
                    ->has('data.tag')
                    ->etc();
            });
    });
    it('stores private uploads on the selected disk without exposing an object URL', function (): void {
        config(['mediable.private_disk' => 's3-private']);
        $disk = Storage::fake('s3-private');
        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);

        $response = $this->postJson(route('api.v1.admin.private-upload.upload'), [
            'file' => UploadedFile::fake()->image('private.jpg'),
        ])->assertCreated();

        $file = Media::findOrFail($response->json('data.id'));
        expect($file->disk)->toBe('s3-private')
            ->and($disk->getVisibility($file->getDiskPath()))->toBe('private');
        $response->assertJsonPath('data.url', route('api.v1.admin.private-upload.download', ['file' => $file->id]));
        $this->getJson(route('api.v1.admin.media.view', ['media' => $file->id]))->assertNotFound();
        $this->get(route('api.v1.admin.private-upload.download', ['file' => $file->id]))->assertDownload();
    });

    it('rejects a private upload above the configured private limit', function (): void {
        config(['mediable.private_max_size' => 1024]);
        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.private-upload.upload'), [
            'file' => UploadedFile::fake()->create('requirements.pdf', 2, 'application/pdf'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        expect(Media::count())->toBe(0);
    });

    it('allows a private upload above the general limit when the private limit permits it', function (): void {
        config(['mediable.max_size' => 1024, 'mediable.private_max_size' => 4096]);
        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);

        $this->postJson(route('api.v1.admin.private-upload.upload'), [
            'file' => UploadedFile::fake()->create('requirements.pdf', 2, 'application/pdf'),
        ])->assertCreated();
    });

    it('can download a private file', function (): void {
        $file = MediaUploader::fromSource(UploadedFile::fake()->image('course.jpg'))
            ->toDisk('local')
            ->upload();

        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);
        $response = $this->get(route('api.v1.admin.private-upload.download', ['file' => $file->id]));
        $response->assertStatus(200)
            ->assertDownload("{$file->filename}.{$file->extension}");
    });

    it('return 404 if file doesn\'t exist', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::FILE_VIEW_ANY->value]);
        $file = MediaUploader::fromSource(UploadedFile::fake()->image('course.jpg'))
            ->toDisk('local')
            ->upload();
        Storage::disk('local')->delete("{$file->filename}.{$file->extension}");
        $response = $this->get(route('api.v1.admin.private-upload.download', ['file' => $file->id]));
        $response->assertStatus(404);
    });

    it('cannot download a private file without permission', function (): void {
        $file = MediaUploader::fromSource(UploadedFile::fake()->image('course.jpg'))
            ->toDisk('local')
            ->upload();

        $this->unauthorized_user();
        $response = $this->get(route('api.v1.admin.private-upload.download', ['file' => $file->id]));
        $response->assertStatus(403);
    });
});
