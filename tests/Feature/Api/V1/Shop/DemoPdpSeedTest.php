<?php

declare(strict_types=1);

use Database\Seeders\DemoSeeder;

it('returns populated PDP fields for each seeded product type', function (): void {
    $this->seed(DemoSeeder::class);

    $assertOptionPresentation = function (array $options): void {
        expect($options)->toHaveCount(2)
            ->and(collect($options)->pluck('short_label')->unique())->toHaveCount(2)
            ->and(collect($options)->where('is_recommended', true))->toHaveCount(1)
            ->and(collect($options)->contains(fn (array $option): bool => $option['unavailable_reason'] === 'full'))->toBeTrue();
    };

    $course = $this->getJson(route('api.v1.shop.courses.show', ['product' => 'python-course-fall-1403']))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'curriculum' => ['*' => ['title', 'lessons' => ['*' => ['title', 'duration_minutes', 'is_preview']]]],
                'prerequisites',
                'outcomes',
                'teachers'         => [['title']],
                'delivery_options' => [['short_label', 'sort_order', 'is_recommended', 'remaining_capacity', 'unavailable_reason']],
            ],
        ]);

    expect($course->json('data.curriculum'))->not->toBeEmpty()
        ->and($course->json('data.prerequisites'))->not->toBeNull()
        ->and($course->json('data.outcomes'))->not->toBeEmpty();
    $assertOptionPresentation($course->json('data.delivery_options'));

    $seminar = $this->getJson(route('api.v1.shop.seminars.show', ['product' => 'ai-webinar-fall-1403']))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'curriculum' => ['*' => ['title', 'lessons' => ['*' => ['title', 'duration_minutes', 'is_preview']]]],
                'outcomes',
                'teachers'         => [['title']],
                'delivery_options' => [['short_label', 'sort_order', 'is_recommended', 'remaining_capacity', 'unavailable_reason']],
            ],
        ]);

    expect($seminar->json('data.curriculum'))->not->toBeEmpty()
        ->and($seminar->json('data.outcomes'))->not->toBeEmpty();
    $assertOptionPresentation($seminar->json('data.delivery_options'));

    $digitalAsset = $this->getJson(route('api.v1.shop.digital-assets.show', ['product' => 'php-design-patterns-book']))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'curriculum',
                'outcomes',
                'teachers'         => [['title']],
                'delivery_options' => [['short_label', 'sort_order', 'is_recommended', 'remaining_capacity', 'unavailable_reason']],
            ],
        ]);

    expect($digitalAsset->json('data.curriculum'))->not->toBeEmpty()
        ->and($digitalAsset->json('data.outcomes'))->not->toBeEmpty();
    $assertOptionPresentation($digitalAsset->json('data.delivery_options'));
});
