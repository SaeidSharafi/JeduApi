<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use App\Data\Shop\Teacher\TeacherListData;
use App\Models\Product;

final class ProductTeachersBuilder
{
    /** @return array<int, TeacherListData> */
    public static function build(Product $product, ?array $deliveryOptions = null): array
    {
        $optionOrder = collect($deliveryOptions ?? [])
            ->pluck('uuid')
            ->flip();
        $options = $product->productDeliveryOptions
            ->filter(fn ($option): bool => $option->status?->value === 'published')
            ->sortBy(fn ($option): int => $optionOrder[$option->uuid] ?? PHP_INT_MAX);
        $teachers = [];

        foreach ($options as $option) {
            foreach ($option->teachers->sort(fn ($left, $right): int => ((int) $left->pivot->sort_order <=> (int) $right->pivot->sort_order)
                ?: ((int) $left->getKey() <=> (int) $right->getKey())
            ) as $teacher) {
                $key = $teacher->getKey();
                if (! isset($teachers[$key])) {
                    $teachers[$key] = new TeacherListData(
                        uuid: (string) $teacher->uuid,
                        first_name: $teacher->first_name,
                        last_name: $teacher->last_name,
                        avatar_url: $teacher->avatar_url,
                        rate: (float) $teacher->rate,
                        gender: $teacher->gender,
                        name: mb_trim($teacher->first_name.' '.$teacher->last_name),
                        title: $teacher->title,
                        bio: $teacher->bio,
                        rating: (float) $teacher->rate,
                        delivery_options: [],
                    );
                }
                $teachers[$key]->delivery_options[] = ['uuid' => (string) $option->uuid, 'name' => $option->name];
            }
        }

        return array_values($teachers);
    }
}
