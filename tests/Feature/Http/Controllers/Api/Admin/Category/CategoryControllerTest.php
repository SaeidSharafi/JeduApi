<?php

declare(strict_types=1);

uses(Tests\Support\Traits\AuthTestTrait::class);
it('can get list of categories', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_VIEW_ANY->value]);
    App\Models\Course::factory()->count(10)->create();
    $response = $this->getJson(route('api.v1.admin.categories.index'));
    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'slug',
                        'description',
                        'image_url',
                        'icon_url',
                        'educational_calendar_url',
                        'color_scheme',
                        'status',
                        'created_by',
                        'created_at',
                        'updated_at',
                        'parent' => [
                            'id',
                            'name',
                            'slug',
                            'description',
                            'image_url',
                            'icon_url',
                            'educational_calendar_url',
                            'color_scheme',
                            'status',
                            'created_by',
                            'created_at',
                            'updated_at',
                            'parent',
                        ],
                    ],
                ],
            ],
        ]);
});

it('can get single category', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_VIEW->value]);
    $category = App\Models\Category::factory()->create();
    $response = $this->getJson(route('api.v1.admin.categories.show', ['category' => $category->id]));
    $response->assertStatus(200)
        ->assertJson(function (Illuminate\Testing\Fluent\AssertableJson $json) use ($category): void {
            $json->where('data.id', $category->id)
                ->where('data.name', $category->name)
                ->where('data.slug', $category->slug)
                ->where('data.description', $category->description)
                ->where('data.color_scheme', $category->color_scheme)
                ->where('data.status', [
                    'value' => $category->status->value,
                    'label' => $category->status->translate(),
                ])
                ->etc();
        });
});

it('can create category', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_CREATE->value]);
    Storage::fake('public');
    $icon = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('icon.jpg'))
        ->toDisk('public')
        ->upload();
    $image = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('image.jpg'))
        ->toDisk('public')
        ->upload();
    $educationalCalendar = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()
        ->create('calendar.pdf', 100, 'application/pdf'))
        ->toDisk('public')
        ->upload();
    $category = App\Models\Category::factory()->make();
    $response = $this->postJson(route('api.v1.admin.categories.store'), [
        'name'             => $category->name,
        'slug'             => $category->slug,
        'status'           => $category->status,
        'parent_id'        => $category->parent_id,
        'description'      => $category->description,
        'color_scheme'     => $category->color_scheme,
        'meta_title'       => $category->meta_title,
        'meta_description' => $category->meta_description,
        'meta_keywords'    => $category->meta_keywords,
        'properties'       => $category->properties,
        'additional_info'  => $category->additional_info,
        'media'            => [
            'icon'                 => $icon->id,
            'image'                => $image->id,
            'educational_calendar' => $educationalCalendar->id,
        ],
    ]);
    $response->assertCreated()
        ->assertJsonPath('data', __('messages.created', ['model' => __('messages.models.category')]));

    $this->assertDatabaseHas('categories', [
        'name'                     => $category->name,
        'slug'                     => $category->slug,
        'status'                   => $category->status->value,
        'image_url'                => $image->getUrl(),
        'icon_url'                 => $icon->getUrl(),
        'educational_calendar_url' => $educationalCalendar->getUrl(),
        'parent_id'                => $category->parent_id,
        'description'              => $category->description,
        'color_scheme'             => $category->color_scheme,
        'meta_title'               => $category->meta_title,
        'meta_description'         => $category->meta_description,
        'meta_keywords'            => $category->meta_keywords,
    ]);
});

it('round-trips a multi-paragraph category description on create and update', function (): void {
    $this->authorized_user([
        App\Enums\PermissionEnum::CATEGORY_CREATE->value,
        App\Enums\PermissionEnum::CATEGORY_UPDATE->value,
    ]);

    $first       = str_repeat('پاراگراف اول ', 11).'پایان اول';
    $second      = str_repeat('پاراگراف دوم ', 11).'پایان دوم';
    $description = "<p>{$first}</p><p>{$second}</p>";

    $payload = [
        'name'             => 'Rich description category',
        'slug'             => 'rich-description-category',
        'status'           => App\Enums\Content\PublicationStatusEnum::PUBLISHED,
        'parent_id'        => null,
        'description'      => $description,
        'color_scheme'     => null,
        'meta_title'       => 'Rich description category',
        'meta_description' => 'A meta description long enough to satisfy the minimum length rule of seventy characters.',
        'meta_keywords'    => null,
        'properties'       => null,
        'additional_info'  => null,
        'media'            => [],
    ];

    $response = $this->postJson(route('api.v1.admin.categories.store'), $payload);
    $response->assertStatus(201);
    $this->assertDatabaseHas('categories', [
        'slug'        => 'rich-description-category',
        'description' => $first.'<br />'.$second,
    ]);

    $category = App\Models\Category::query()->where('slug', 'rich-description-category')->firstOrFail();
    $response = $this->putJson(route('api.v1.admin.categories.update', ['category' => $category->id]), [
        ...$payload,
        'name'        => 'Updated rich description category',
        'slug'        => 'updated-rich-description-category',
        'description' => '<p>خط اول</p><p>خط دوم</p>',
    ]);
    $response->assertStatus(200);
    $this->assertDatabaseHas('categories', [
        'id'          => $category->id,
        'description' => 'خط اول<br />خط دوم',
    ]);
});

it('can update category', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_UPDATE->value]);
    Storage::fake('public');
    $icon = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('icon.jpg'))
        ->toDisk('public')
        ->upload();
    $image = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('image.jpg'))
        ->toDisk('public')
        ->upload();
    $educationalCalendar = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()
        ->create('calendar.pdf', 100, 'application/pdf'))
        ->toDisk('public')
        ->upload();
    $category = App\Models\Category::factory()->create();
    $response = $this->putJson(route('api.v1.admin.categories.update', ['category' => $category->id]), [
        'name'             => 'Updated Category',
        'slug'             => 'updated-category',
        'status'           => App\Enums\Content\PublicationStatusEnum::DRAFT,
        'parent_id'        => null,
        'description'      => 'Updated description',
        'color_scheme'     => '#000000',
        'meta_title'       => 'Updated meta title',
        'meta_description' => 'Updated meta description lorem ipsum dolor sit amet, consectetur adipiscing elit.',
        'meta_keywords'    => 'updated,meta,keywords',
        'properties'       => ['key1' => 'value1'],
        'additional_info'  => ['info1' => 'value1'],
        'media'            => [
            'icon'                 => $icon->id,
            'image'                => $image->id,
            'educational_calendar' => $educationalCalendar->id,
        ],
    ]);
    $response->assertOk()
        ->assertJsonPath('message', __('messages.updated', ['model' => __('messages.models.category')]));

    $this->assertDatabaseHas('categories', [
        'name'                     => 'Updated Category',
        'slug'                     => 'updated-category',
        'status'                   => App\Enums\Content\PublicationStatusEnum::DRAFT->value,
        'image_url'                => $image->getUrl(),
        'icon_url'                 => $icon->getUrl(),
        'educational_calendar_url' => $educationalCalendar->getUrl(),
        'parent_id'                => null,
        'description'              => 'Updated description',
        'color_scheme'             => '#000000',
        'meta_title'               => 'Updated meta title',
        'meta_description'         => 'Updated meta description lorem ipsum dolor sit amet, consectetur adipiscing elit.',
        'meta_keywords'            => 'updated,meta,keywords',
    ]);
});

it('can delete category', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_DELETE->value]);
    Storage::fake('public');
    $icon = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('icon.jpg'))
        ->toDisk('public')
        ->upload();
    $image = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()->image('image.jpg'))
        ->toDisk('public')
        ->upload();
    $educationalCalendar = MediaUploader::fromSource(Illuminate\Http\UploadedFile::fake()
        ->create('calendar.pdf', 100, 'application/pdf'))
        ->toDisk('public')
        ->upload();
    $category = App\Models\Category::factory()->create();
    $category->syncMedia($icon, 'icon');
    $category->syncMedia($image, 'image');
    $category->syncMedia($educationalCalendar, 'educational_calendar');

    $response = $this->deleteJson(route('api.v1.admin.categories.destroy', ['category' => $category->id]));
    $response->assertStatus(204);
    $this->assertDatabaseMissing('categories', [
        'id' => $category->id,
    ]);

    $this->assertDatabaseMissing('media', [
        'id' => $icon->id,
    ]);
    $this->assertDatabaseMissing('media', [
        'id' => $image->id,
    ]);
    $this->assertDatabaseMissing('media', [
        'id' => $educationalCalendar->id,
    ]);
});
it('can not delete category if there is related data', function (): void {
    $this->authorized_user([App\Enums\PermissionEnum::CATEGORY_DELETE->value]);
    $category = App\Models\Category::factory()->create();
    $product  = App\Models\Product::factory()->create();
    $product->categories()->attach($category->id);
    $response = $this->deleteJson(route('api.v1.admin.categories.destroy', ['category' => $category->id]));
    $response->assertStatus(422)
        ->assertJsonFragment(['message' => __('messages.errors.model_has_relationship_data_without_related_model')]);
    $this->assertDatabaseHas('categories', [
        'id' => $category->id,
    ]);
});
it('can not access category without auth', function (): void {
    $this->unauthorized_user();
    $category = App\Models\Category::factory()->create();
    $response = $this->getJson(route('api.v1.admin.categories.show', ['category' => $category->id]));
    $response->assertStatus(403);

    $response = $this->postJson(route('api.v1.admin.categories.store'), [
        'name'             => 'Test Category',
        'slug'             => 'test-category',
        'status'           => App\Enums\Content\PublicationStatusEnum::DRAFT,
        'parent_id'        => null,
        'description'      => 'Test description',
        'color_scheme'     => '#000000',
        'meta_title'       => 'Test meta title',
        'meta_description' => 'Updated meta description lorem ipsum dolor sit amet, consectetur adipiscing elit.',
        'meta_keywords'    => 'test,meta,keywords',
        'properties'       => ['key1' => 'value1'],
        'additional_info'  => ['info1' => 'value1'],
    ]);
    $response->assertStatus(403);
    $response = $this->putJson(route('api.v1.admin.categories.update', ['category' => $category->id]), [
        'name'             => 'Updated Category',
        'slug'             => 'updated-category',
        'status'           => App\Enums\Content\PublicationStatusEnum::DRAFT,
        'parent_id'        => null,
        'description'      => 'Updated description',
        'color_scheme'     => '#000000',
        'meta_title'       => 'Updated meta title',
        'meta_description' => 'Updated meta description lorem ipsum dolor sit amet, consectetur adipiscing elit.',
        'meta_keywords'    => 'updated,meta,keywords',
        'properties'       => ['key1' => 'value1'],
        'additional_info'  => ['info1' => 'value1'],
    ]);
    $response->assertStatus(403);
    $response = $this->deleteJson(route('api.v1.admin.categories.destroy', ['category' => $category->id]));
    $response->assertStatus(403);

});
