<?php

declare(strict_types=1);

use App\Models\Bundle;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;
use Illuminate\Testing\Fluent\AssertableJson;

uses(Tests\Support\Traits\AuthTestTrait::class);
describe('User with permissions', function (): void {
    beforeEach(function (): void {
        $this->product    = App\Models\Product::factory()->create();
        $this->simpleData = ProductDeliveryOption::factory()
            ->make(
                [
                    'product_id'       => $this->product->id,
                    'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                    'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
                    'details_json'     => [
                        'lm',
                    ],
                    'access_days' => 12,
                ]
            )->toArray();
        $this->simpleData['details'] = [
            'moodle_course_id' => 120,
            'ims_course_code'  => 'course-id-123',
            'activity_id'      => null,
        ];
        $this->teachers               = Teacher::factory()->count(3)->create();
        $this->simpleData['teachers'] = $this->teachers->pluck('id')->toArray();
    });
    it('should return a list of delivery options for a product', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_VIEW_ANY,
        ]);
        $product = App\Models\Product::factory()->create();
        ProductDeliveryOption::factory()
            ->withTeachers(3, true)
            ->count(3)
            ->create(['product_id' => $product->id]);
        $deliveryOptions = ProductDeliveryOption::query()
            ->with('teachers', fn ($q) => $q->orderBy('id'))
            ->get();
        $response = $this->getJson(route('api.v1.admin.delivery-options.index', ['product' => $product->id]));
        $response->assertOk()
            ->assertJsonCount(3, 'data');
        $actualDataItems = collect($response->json('data'));
        foreach ($deliveryOptions as $expectedDeliveryOption) {
            $match = $actualDataItems->first(function (array $actualItem) use ($expectedDeliveryOption): bool {
                return $actualItem['id'] === $expectedDeliveryOption->id;
            });
            expect($match)->not->toBeNull("Expected PDO with id '{$expectedDeliveryOption->id}' not found or properties mismatch.");

            $teachers = data_get($match, 'teachers');
            expect(count($teachers))->toBe($expectedDeliveryOption->teachers->count());
            foreach ($teachers as $teacherData) {
                $expectedTeacher = $expectedDeliveryOption->teachers->firstWhere('id', $teacherData['id']);
                expect($teacherData['id'])->toBe($expectedTeacher->id)
                    ->and($teacherData['first_name'])->toBe($expectedTeacher->first_name)
                    ->and($teacherData['last_name'])->toBe($expectedTeacher->last_name)
                    ->and($teacherData['avatar_url'])->toBe($expectedTeacher->avatar_url)
                    ->and((float) $teacherData['rate'])->toBe((float) $expectedTeacher->rate)
                    ->and($teacherData['email'])->toBe($expectedTeacher->email)
                    ->and($teacherData['phone'])->toBe($expectedTeacher->phone)
                    ->and($teacherData['gender']['value'])->toBe($expectedTeacher->gender->value)
                    ->and($teacherData['gender']['label'])->toBe($expectedTeacher->gender->translate())
                    ->and($teacherData['birth_date'])->toBe($this->toJalalitString($expectedTeacher->birth_date, 'Y-m-d'))
                    ->and($teacherData['social_links'])->toBe($expectedTeacher->social_links)
                    ->and($teacherData['user'])->toBe(null);
            }
            if ($match) {
                AssertableJson::fromArray($match)
                    ->where('sku', $expectedDeliveryOption->sku)
                    ->where('id', $expectedDeliveryOption->id)
                    ->where('name', $expectedDeliveryOption->name)
                    ->where('fulfillment_type.value', $expectedDeliveryOption->fulfillment_type->value)
                    ->where('fulfillment_type.label', $expectedDeliveryOption->fulfillment_type->translate())
                    ->where('delivery_method.value', $expectedDeliveryOption->delivery_method->value)
                    ->where('delivery_method.label', $expectedDeliveryOption->delivery_method->translate())
                    ->where('price', $expectedDeliveryOption->price)
                    ->where('capacity', $expectedDeliveryOption->capacity)
                    ->where('status.value', $expectedDeliveryOption->status->value)
                    ->where('status.label', $expectedDeliveryOption->status->translate())
                    ->where('is_prepayment_available', $expectedDeliveryOption->is_prepayment_available)
                    ->where('prepayment_amount', $expectedDeliveryOption->prepayment_amount)
                    ->where('is_featured', $expectedDeliveryOption->is_featured)
                    ->where('featured_price', $expectedDeliveryOption->featured_price)
                    ->where('featured_price_start_date',
                        $this->toJalalitString($expectedDeliveryOption->featured_price_start_date))
                    ->where('featured_price_end_date',
                        $this->toJalalitString($expectedDeliveryOption->featured_price_end_date))
                    ->where('registration_start_date',
                        $this->toJalalitString($expectedDeliveryOption->registration_start_date))
                    ->where('registration_end_date',
                        $this->toJalalitString($expectedDeliveryOption->registration_end_date))
                    ->where('available_from',
                        $this->toJalalitString($expectedDeliveryOption->available_from))
                    ->where('available_to',
                        $this->toJalalitString($expectedDeliveryOption->available_to))
                    ->where('access_days',
                        $this->toJalalitString($expectedDeliveryOption->access_days))
                    ->where('created_at', $this->toJalalitString($expectedDeliveryOption->created_at))
                    ->where('updated_at', $this->toJalalitString($expectedDeliveryOption->updated_at))
                    ->etc();
            }
        }
    });

    it('should create a new delivery option for a product', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $this->simpleData['teachers'] = array_reverse($this->simpleData['teachers']);

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
            $this->simpleData);

        $response->assertCreated()
            ->assertJsonFragment(['name' => $this->simpleData['name']]);

        $this->assertDatabaseHas('product_delivery_options', [
            'product_id'       => $this->product->id,
            'name'             => $this->simpleData['name'],
            'sku'              => $this->simpleData['sku'],
            'fulfillment_type' => $this->simpleData['fulfillment_type'],
            'delivery_method'  => $this->simpleData['delivery_method'],
            'price'            => $this->simpleData['price'],
            'capacity'         => $this->simpleData['capacity'],
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $response->json('data.id'),
            'teacher_id'                 => $this->teachers[0]->id,
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $response->json('data.id'),
            'teacher_id'                 => $this->teachers[1]->id,
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $response->json('data.id'),
            'teacher_id'                 => $this->teachers[2]->id,
            'sort_order'                 => 0,
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $response->json('data.id'),
            'teacher_id'                 => $this->teachers[0]->id,
            'sort_order'                 => 2,
        ]);
    });

    it('defaults new Course PDOs to a required survey and exposes its settings', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $product = App\Models\Product::factory()->withCourse()->create();
        $data    = ProductDeliveryOption::factory()->make([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
        ])->toArray();
        unset($data['survey_required']);
        $data['teachers'] = [Teacher::factory()->create()->id];
        $data['details']  = ['moodle_course_id' => 123];

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertCreated()
            ->assertJsonPath('data.survey_required', true)
            ->assertJsonPath('data.survey_url', null);
        $this->assertDatabaseHas('product_delivery_options', [
            'id'              => $response->json('data.id'),
            'survey_required' => true,
            'survey_url'      => null,
        ]);
    });

    it('defaults new Seminar PDOs to a required survey', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $product = App\Models\Product::factory()->withSeminar()->create();
        $data    = ProductDeliveryOption::factory()->make([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
        ])->toArray();
        unset($data['survey_required']);
        $data['teachers'] = [Teacher::factory()->create()->id];
        $data['details']  = ['nili_room_id' => 'demo-room'];

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertCreated()
            ->assertJsonPath('data.survey_required', true)
            ->assertJsonPath('data.survey_url', null);
    });

    it('updates the survey requirement and URL independently on a PDO', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withCourse()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'survey_required'  => false,
            'survey_url'       => 'https://survey.example.test/existing-course',
            'details_json'     => ['moodle_course_id' => 123],
        ]);
        $data                    = $deliveryOption->toArray();
        $data['details']         = ['moodle_course_id' => 123];
        $data['teachers']        = [Teacher::factory()->create()->id];
        $data['survey_required'] = true;
        $data['survey_url']      = 'https://survey.example.test/course';

        $omittedSurveySettings = $data;
        unset($omittedSurveySettings['survey_required'], $omittedSurveySettings['survey_url']);

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $omittedSurveySettings)
            ->assertOk()
            ->assertJsonPath('data.survey_required', false)
            ->assertJsonPath('data.survey_url', 'https://survey.example.test/existing-course');

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)
            ->assertOk()
            ->assertJsonPath('data.survey_required', true)
            ->assertJsonPath('data.survey_url', 'https://survey.example.test/course');

        $data['survey_required'] = false;
        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)
            ->assertOk()
            ->assertJsonPath('data.survey_required', false)
            ->assertJsonPath('data.survey_url', 'https://survey.example.test/course');

        $data['survey_required'] = true;
        $data['survey_url']      = null;
        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)
            ->assertOk()
            ->assertJsonPath('data.survey_required', true)
            ->assertJsonPath('data.survey_url', null);
    });

    it('should store the Niliroom room id on a BBB seminar delivery option', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $this->simpleData['fulfillment_type'] = App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value;
        $this->simpleData['delivery_method']  = App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_NILIROOM->value;
        $this->simpleData['details']          = ['nili_room_id' => 'nili-room-1404'];

        $response = $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
            $this->simpleData
        );

        $response->assertCreated()
            ->assertJsonPath('data.details.nili_room_id', 'nili-room-1404');
        $this->assertDatabaseHas('product_delivery_options', [
            'id'                         => $response->json('data.id'),
            'details_json->nili_room_id' => 'nili-room-1404',
        ]);
    });

    it('should update the Niliroom room id on a BBB seminar delivery option', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE,
        ]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $this->product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
            'details_json'     => ['nili_room_id' => 'nili-room-old'],
        ])->fresh();
        $data             = $deliveryOption->toArray();
        $data['details']  = ['nili_room_id' => 'nili-room-new'];
        $data['teachers'] = $this->teachers->pluck('id')->toArray();
        if (in_array($deliveryOption->product->productable_type, [
            App\Enums\Product\ProductableEnum::BUNDLE->value,
            App\Enums\Product\ProductableEnum::DIGITAL_ASSET->value,
        ], true)) {
            unset($data['survey_required'], $data['survey_url']);
        }

        $response = $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $deliveryOption->product_id,
            'delivery_option' => $deliveryOption->id,
        ]), $data);

        $response->assertOk()
            ->assertJsonPath('data.details.nili_room_id', 'nili-room-new');
        $this->assertDatabaseHas('product_delivery_options', [
            'id'                         => $deliveryOption->id,
            'details_json->nili_room_id' => 'nili-room-new',
        ]);
    });

    it('changes the delivery method and details when the option has no order history', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withCourse()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::IN_PERSON_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::IN_PERSON,
            'details_json'     => ['address' => 'تهران، خیابان ولیعصر'],
        ])->fresh();
        $teacher = Teacher::factory()->create();

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), [
            'name'                    => $deliveryOption->name,
            'sku'                     => $deliveryOption->sku,
            'price'                   => $deliveryOption->price,
            'status'                  => $deliveryOption->status->value,
            'capacity'                => $deliveryOption->capacity,
            'is_featured'             => false,
            'is_prepayment_available' => false,
            'teachers'                => [$teacher->id],
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE->value,
            'details'                 => [
                'moodle_course_id' => 123354458744,
                'ims_course_code'  => '122222',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.delivery_method.value', 'lms_moodle')
            ->assertJsonPath('data.details.moodle_course_id', 123354458744)
            ->assertJsonMissingPath('data.details.address');

        $deliveryOption->refresh();
        expect($deliveryOption->delivery_method)->toBe(App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE)
            ->and($deliveryOption->fulfillment_type)->toBe(App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE)
            ->and($deliveryOption->details_json)->toEqual([
                'moodle_course_id' => 123354458744,
                'ims_course_code'  => '122222',
            ]);
    });

    it('rejects a delivery method change when the option has an order item', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withCourse()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'details_json'     => ['moodle_course_id' => 120],
        ])->fresh();
        $teacher = Teacher::factory()->create();
        App\Models\OrderItem::factory()->create(['product_delivery_option_id' => $deliveryOption->id]);

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), [
            'name'                    => $deliveryOption->name,
            'sku'                     => $deliveryOption->sku,
            'price'                   => $deliveryOption->price,
            'status'                  => $deliveryOption->status->value,
            'capacity'                => $deliveryOption->capacity,
            'is_featured'             => false,
            'is_prepayment_available' => false,
            'teachers'                => [$teacher->id],
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::IN_PERSON_SERVICE->value,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::IN_PERSON->value,
            'details'                 => [
                'address'         => 'تهران، خیابان ولیعصر',
                'map_url'         => 'https://maps.example.test/venue',
                'additional_info' => 'لطفاً لپ‌تاپ همراه داشته باشید',
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery_method']);

        $deliveryOption->refresh();
        expect($deliveryOption->delivery_method)->toBe(App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE)
            ->and($deliveryOption->details_json)->toBe(['moodle_course_id' => 120]);
    });

    it('validates details against the newly selected delivery method', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withCourse()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::IN_PERSON_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::IN_PERSON,
            'details_json'     => ['address' => 'تهران، خیابان ولیعصر'],
        ])->fresh();
        $teacher = Teacher::factory()->create();

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), [
            'name'                    => $deliveryOption->name,
            'sku'                     => $deliveryOption->sku,
            'price'                   => $deliveryOption->price,
            'status'                  => $deliveryOption->status->value,
            'capacity'                => $deliveryOption->capacity,
            'is_featured'             => false,
            'is_prepayment_available' => false,
            'teachers'                => [$teacher->id],
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE->value,
            'details'                 => ['ims_course_code' => 'course-1'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['details.moodle_course_id'])
            ->assertJsonMissingValidationErrors(['details.address']);

        expect($deliveryOption->fresh()->delivery_method)->toBe(App\Enums\Product\DeliveryMethodEnum::IN_PERSON);
    });

    it('rejects a delivery method that does not belong to the requested fulfillment type', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withCourse()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'details_json'     => ['moodle_course_id' => 120],
        ])->fresh();
        $teacher = Teacher::factory()->create();

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), [
            'name'                    => $deliveryOption->name,
            'sku'                     => $deliveryOption->sku,
            'price'                   => $deliveryOption->price,
            'status'                  => $deliveryOption->status->value,
            'capacity'                => $deliveryOption->capacity,
            'is_featured'             => false,
            'is_prepayment_available' => false,
            'teachers'                => [$teacher->id],
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::IN_PERSON->value,
            'details'                 => ['address' => 'تهران، خیابان ولیعصر'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery_method']);

        expect($deliveryOption->fresh()->delivery_method)->toBe(App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE);
    });

    it('should create a composite delivery option for a Bundle product', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component = ProductDeliveryOption::factory()->create();
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);

        $response = $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $bundleProduct->id]),
            [
                'name'       => 'Bundle Option',
                'price'      => $component->price,
                'status'     => 'published',
                'details'    => [],
                'components' => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        );

        $response->assertCreated();
        $this->assertDatabaseHas('product_delivery_options', [
            'id'                      => $response->json('data.id'),
            'product_id'              => $bundleProduct->id,
            'fulfillment_type'        => 'composite',
            'delivery_method'         => 'bundle',
            'is_prepayment_available' => false,
            'prepayment_amount'       => null,
        ]);
        $this->assertDatabaseHas('bundle_components', [
            'bundle_product_delivery_option_id'    => $response->json('data.id'),
            'component_product_delivery_option_id' => $component->id,
            'allocation'                           => $component->price,
        ]);
    });

    it('rejects survey settings when creating a Bundle delivery option', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component = ProductDeliveryOption::factory()->create();
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $bundleProduct->id]), [
            'name'       => 'Invalid Bundle survey option',
            'price'      => $component->price,
            'status'     => 'published',
            'details'    => [],
            'components' => [[
                'product_delivery_option_id' => $component->id,
                'allocation'                 => $component->price,
            ]],
            'survey_required' => true,
            'survey_url'      => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['survey_required', 'survey_url']);

        expect(ProductDeliveryOption::query()->where('product_id', $bundleProduct->id)->exists())->toBeFalse();
    });

    it('should reject fulfilment fields on a Bundle delivery option', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component = ProductDeliveryOption::factory()->create();
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);

        $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $bundleProduct->id]),
            [
                'name'                    => 'Invalid Bundle Option',
                'fulfillment_type'        => 'online_service',
                'delivery_method'         => 'lms_moodle',
                'price'                   => $component->price,
                'status'                  => 'published',
                'details'                 => [],
                'is_prepayment_available' => false,
                'is_featured'             => false,
                'components'              => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fulfillment_type', 'delivery_method']);
    });

    it('should reject is_featured on Bundle delivery option create requests', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component = ProductDeliveryOption::factory()->create();
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);

        $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $bundleProduct->id]),
            [
                'name'                    => 'Bundle Option With Featured Price',
                'price'                   => $component->price,
                'status'                  => 'published',
                'details'                 => [],
                'is_featured'             => true,
                'featured_price'          => 123,
                'is_prepayment_available' => false,
                'components'              => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_featured', 'featured_price']);
    });

    it('prohibits teachers on Bundle delivery option requests', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component = ProductDeliveryOption::factory()->create();
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);

        $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $bundleProduct->id]),
            [
                'name'                    => 'Invalid Teacher Bundle Option',
                'price'                   => $component->price,
                'status'                  => 'published',
                'details'                 => [],
                'teachers'                => [999999],
                'is_prepayment_available' => false,
                'is_featured'             => false,
                'components'              => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['teachers']);
    });
    it('should store detail dates as Gregorian and return them as Jalali', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);

        $jalaliDate                                = '1405-05-19';
        $gregorianDate                             = Hekmatinasser\Verta\Facades\Verta::parseFormat('Y-m-d', $jalaliDate)->toCarbon()->format('Y-m-d');
        $this->simpleData['details']['start_date'] = $jalaliDate;

        $response = $this->postJson(
            route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
            $this->simpleData
        );

        $response->assertCreated()
            ->assertJsonPath('data.details.start_date', $jalaliDate);

        $deliveryOption = ProductDeliveryOption::query()->findOrFail($response->json('data.id'));

        expect($deliveryOption->details_json['start_date'])->toBe($gregorianDate);
    });
    it('stores shared venue and includes for any delivery method', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $this->simpleData['details']['venue']    = 'Studio A';
        $this->simpleData['details']['includes'] = ['Workbook', 'Recording'];

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]), $this->simpleData);

        $response->assertCreated()
            ->assertJsonPath('data.details.venue', 'Studio A')
            ->assertJsonPath('data.details.includes', ['Workbook', 'Recording']);
        expect(ProductDeliveryOption::query()->findOrFail($response->json('data.id'))->details_json)
            ->toMatchArray(['venue' => 'Studio A', 'includes' => ['Workbook', 'Recording']]);
    });

    it('should create a new delivery option for a product without providing sku', function (?string $sku): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        if ($sku !== null) {
            $this->simpleData['sku'] = $sku;
        } else {
            unset($this->simpleData['sku']);
        }

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $this->product->id]),
            $this->simpleData);

        $response->assertCreated()
            ->assertJsonFragment(['name' => $this->simpleData['name']]);

        $this->assertDatabaseHas('product_delivery_options', [
            'product_id'       => $this->product->id,
            'name'             => $this->simpleData['name'],
            'sku'              => $response->json('data.sku'),
            'fulfillment_type' => $this->simpleData['fulfillment_type'],
            'delivery_method'  => $this->simpleData['delivery_method'],
            'price'            => $this->simpleData['price'],
            'capacity'         => $this->simpleData['capacity'],
        ]);
    })->with([
        [''],
        [null],
    ]);
    it('should return the specified delivery option details', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_VIEW,
        ]);
        $deliveryOption = ProductDeliveryOption::factory()
            ->withTeachers(3, true)
            ->create();

        $response = $this->getJson(route('api.v1.admin.delivery-options.show',
            ['product' => $deliveryOption->product_id, 'delivery_option' => $deliveryOption->id]));

        $response->assertOk();
        $teachers = $response->json('data.teachers');
        expect(count($teachers))->toBe(3);
        foreach ($teachers as $teacherData) {
            $expectedTeacher = $deliveryOption->teachers->firstWhere('id', $teacherData['id']);
            expect($teacherData['id'])->toBe($expectedTeacher->id)
                ->and($teacherData['first_name'])->toBe($expectedTeacher->first_name)
                ->and($teacherData['last_name'])->toBe($expectedTeacher->last_name)
                ->and((float) $teacherData['rate'])->toBe((float) $expectedTeacher->rate)
                ->and($teacherData['avatar_url'])->toBe($expectedTeacher->avatar_url)
                ->and($teacherData['email'])->toBe($expectedTeacher->email)
                ->and($teacherData['phone'])->toBe($expectedTeacher->phone)
                ->and($teacherData['gender']['value'])->toBe($expectedTeacher->gender->value)
                ->and($teacherData['gender']['label'])->toBe($expectedTeacher->gender->translate())
                ->and($teacherData['birth_date'])->toBe($this->toJalalitString($expectedTeacher->birth_date, 'Y-m-d'))
                ->and($teacherData['social_links'])->toBe($expectedTeacher->social_links)
                ->and($teacherData['user'])->toBe(null);
        }

        $response->assertJson(function (AssertableJson $json) use ($deliveryOption): void {
            $json->where('data.sku', $deliveryOption->sku)
                ->where('data.id', $deliveryOption->id)
                ->where('data.name', $deliveryOption->name)
                ->where('data.fulfillment_type.value', $deliveryOption->fulfillment_type->value)
                ->where('data.fulfillment_type.label', $deliveryOption->fulfillment_type->translate())
                ->where('data.delivery_method.value', $deliveryOption->delivery_method->value)
                ->where('data.delivery_method.label', $deliveryOption->delivery_method->translate())
                ->where('data.price', $deliveryOption->price)
                ->where('data.capacity', $deliveryOption->capacity)
                ->where('data.status.value', $deliveryOption->status->value)
                ->where('data.status.label', $deliveryOption->status->translate())
                ->where('data.is_prepayment_available', $deliveryOption->is_prepayment_available)
                ->where('data.prepayment_amount', $deliveryOption->prepayment_amount)
                ->where('data.is_featured', $deliveryOption->is_featured)
                ->where('data.featured_price', $deliveryOption->featured_price)
                ->where('data.featured_price_start_date',
                    $this->toJalalitString($deliveryOption->featured_price_start_date))
                ->where('data.featured_price_end_date',
                    $this->toJalalitString($deliveryOption->featured_price_end_date))
                ->where('data.registration_start_date',
                    $this->toJalalitString($deliveryOption->registration_start_date))
                ->where('data.registration_end_date',
                    $this->toJalalitString($deliveryOption->registration_end_date))
                ->where('data.available_from',
                    $this->toJalalitString($deliveryOption->available_from))
                ->where('data.available_to',
                    $this->toJalalitString($deliveryOption->available_to))
                ->where('data.access_days',
                    $this->toJalalitString($deliveryOption->access_days))
                ->where('data.created_at', $this->toJalalitString($deliveryOption->created_at))
                ->where('data.updated_at', $this->toJalalitString($deliveryOption->updated_at))
                ->etc();
        });
    });
    it('should update the specified delivery option', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE,
        ]);
        $deliveryOption = ProductDeliveryOption::factory()->create(
            [
                'product_id'       => $this->product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            ]
        )->fresh();
        $data            = $deliveryOption->toArray();
        $data['name']    = $this->simpleData['name'];
        $data['details'] = [
            'moodle_course_id' => 120,
            'ims_course_code'  => 'course-id-123',
            'activity_id'      => null,
        ];
        if (in_array($deliveryOption->product->productable_type, [
            App\Enums\Product\ProductableEnum::BUNDLE->value,
            App\Enums\Product\ProductableEnum::DIGITAL_ASSET->value,
        ], true)) {
            unset($data['survey_required'], $data['survey_url']);
        }
        $newTeachers      = Teacher::factory(2)->create();
        $data['teachers'] = $newTeachers->reverse()->pluck('id')->values()->toArray();

        $response = $this->putJson(route('api.v1.admin.delivery-options.update',
            ['product' => $deliveryOption->product_id, 'delivery_option' => $deliveryOption->id]), $data);

        $response->assertOk()
            ->assertJsonFragment(['id' => $deliveryOption->id, 'name' => $data['name']]);
        $this->assertDatabaseHas('product_delivery_options', [
            'id'               => $deliveryOption->id,
            'product_id'       => $this->product->id,
            'name'             => $data['name'],
            'sku'              => $deliveryOption->sku,
            'fulfillment_type' => $deliveryOption->fulfillment_type,
            'delivery_method'  => $deliveryOption->delivery_method,
            'price'            => $deliveryOption->price,
            'capacity'         => $deliveryOption->capacity,
            'access_days'      => $deliveryOption->access_days,
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $deliveryOption->id,
            'teacher_id'                 => $newTeachers[1]->id,
            'sort_order'                 => 0,
        ]);
        $this->assertDatabaseHas('product_delivery_option_teacher', [
            'product_delivery_option_id' => $deliveryOption->id,
            'teacher_id'                 => $newTeachers[0]->id,
            'sort_order'                 => 1,
        ]);

    });

    it('should update a Bundle composite delivery option', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component      = ProductDeliveryOption::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $bundleProduct->id,
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::COMPOSITE,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::BUNDLE,
            'is_prepayment_available' => false,
            'prepayment_amount'       => null,
            'price'                   => $component->price,
            'details_json'            => [],
        ]);
        $deliveryOption->bundleComponents()->attach($component->id, ['allocation' => $component->price]);
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);

        $response = $this->putJson(
            route('api.v1.admin.delivery-options.update', [
                'product'         => $bundleProduct->id,
                'delivery_option' => $deliveryOption->id,
            ]),
            [
                'name'                    => 'Updated Bundle Option',
                'sku'                     => $deliveryOption->sku,
                'price'                   => $component->price,
                'status'                  => 'published',
                'details'                 => [],
                'capacity'                => null,
                'registration_start_date' => null,
                'registration_end_date'   => null,
                'available_from'          => null,
                'available_to'            => null,
                'access_days'             => null,
                'components'              => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        );

        $response->assertSuccessful();

        $this->assertDatabaseHas('product_delivery_options', [
            'id'                      => $deliveryOption->id,
            'name'                    => 'Updated Bundle Option',
            'is_prepayment_available' => false,
            'prepayment_amount'       => null,
        ]);
    });

    it('rejects survey settings when updating a Bundle delivery option without changing it', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component      = ProductDeliveryOption::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $bundleProduct->id,
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::COMPOSITE,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::BUNDLE,
            'is_prepayment_available' => false,
            'prepayment_amount'       => null,
            'details_json'            => [],
            'survey_required'         => true,
            'survey_url'              => 'https://survey.example.test/existing',
        ]);
        $deliveryOption->bundleComponents()->attach($component->id, ['allocation' => $component->price]);
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $bundleProduct->id,
            'delivery_option' => $deliveryOption->id,
        ]), [
            'name'       => 'Bundle option',
            'sku'        => $deliveryOption->sku,
            'price'      => $component->price,
            'status'     => 'published',
            'details'    => [],
            'capacity'   => null,
            'components' => [[
                'product_delivery_option_id' => $component->id,
                'allocation'                 => $component->price,
            ]],
            'survey_required' => false,
            'survey_url'      => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['survey_required', 'survey_url']);

        $this->assertDatabaseHas('product_delivery_options', [
            'id'              => $deliveryOption->id,
            'name'            => $deliveryOption->name,
            'survey_required' => true,
            'survey_url'      => 'https://survey.example.test/existing',
        ]);
    });

    it('rejects survey settings when updating a Digital Asset delivery option without changing it', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product        = App\Models\Product::factory()->withDigitalAsset()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::DIGITAL,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD,
            'details_json'     => ['max_downloads' => 5],
            'survey_required'  => true,
            'survey_url'       => 'https://survey.example.test/existing-digital',
        ]);
        $data                    = $deliveryOption->toArray();
        $data['details']         = ['max_downloads' => 5];
        $data['teachers']        = [$this->teachers[0]->id];
        $data['survey_required'] = false;
        $data['survey_url']      = null;

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)->assertUnprocessable()->assertJsonValidationErrors(['survey_required', 'survey_url']);

        $this->assertDatabaseHas('product_delivery_options', [
            'id'              => $deliveryOption->id,
            'name'            => $deliveryOption->name,
            'survey_required' => true,
            'survey_url'      => 'https://survey.example.test/existing-digital',
        ]);
    });

    it('should reject is_featured on Bundle delivery option update requests', function (): void {
        $bundle        = Bundle::factory()->create();
        $bundleProduct = App\Models\Product::factory()->create([
            'productable_type' => App\Enums\Product\ProductableEnum::BUNDLE->value,
            'productable_id'   => $bundle->id,
        ]);
        $component      = ProductDeliveryOption::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'              => $bundleProduct->id,
            'fulfillment_type'        => App\Enums\Product\FulfillmentTypeEnum::COMPOSITE,
            'delivery_method'         => App\Enums\Product\DeliveryMethodEnum::BUNDLE,
            'is_prepayment_available' => false,
            'prepayment_amount'       => null,
            'price'                   => $component->price,
            'details_json'            => [],
        ]);
        $deliveryOption->bundleComponents()->attach($component->id, ['allocation' => $component->price]);
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);

        $this->putJson(
            route('api.v1.admin.delivery-options.update', [
                'product'         => $bundleProduct->id,
                'delivery_option' => $deliveryOption->id,
            ]),
            [
                'name'                    => 'Bundle Option With Featured Price',
                'sku'                     => $deliveryOption->sku,
                'price'                   => $component->price,
                'status'                  => 'published',
                'details'                 => [],
                'capacity'                => null,
                'is_featured'             => true,
                'featured_price'          => 123,
                'registration_start_date' => null,
                'registration_end_date'   => null,
                'available_from'          => null,
                'available_to'            => null,
                'access_days'             => null,
                'components'              => [[
                    'product_delivery_option_id' => $component->id,
                    'allocation'                 => $component->price,
                ]],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_featured']);
    });
    it('should convert detail dates when updating a delivery option', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE,
        ]);
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $this->product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
        ]);
        $data            = $deliveryOption->toArray();
        $jalaliDate      = '1405-05-19';
        $gregorianDate   = Hekmatinasser\Verta\Facades\Verta::parseFormat('Y-m-d', $jalaliDate)->toCarbon()->format('Y-m-d');
        $data['details'] = [
            'moodle_course_id' => 120,
            'activity_id'      => null,
            'start_date'       => $jalaliDate,
        ];
        $data['teachers'] = Teacher::factory()->count(2)->create()->pluck('id')->all();

        $response = $this->putJson(
            route('api.v1.admin.delivery-options.update', [
                'product'         => $deliveryOption->product_id,
                'delivery_option' => $deliveryOption->id,
            ]),
            $data
        );

        $response->assertOk()
            ->assertJsonPath('data.details.start_date', $jalaliDate);

        $details = $deliveryOption->fresh()->details_json;

        expect($details['start_date'])->toBe($gregorianDate);
    });
    it('should delete the specified delivery option', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_DELETE,
        ]);
        $deliveryOption = ProductDeliveryOption::factory()->create();

        $response = $this->deleteJson(route('api.v1.admin.delivery-options.destroy',
            ['product' => $deliveryOption->product_id, 'delivery_option' => $deliveryOption->id]));

        $response->assertNoContent();
    });
});
describe('User without permissions', function (): void {
    beforeEach(function (): void {
        $this->product    = App\Models\Product::factory()->create();
        $this->simpleData = ProductDeliveryOption::factory()
            ->make(
                [
                    'product_id'       => $this->product->id,
                    'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                    'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
                ]
            )->toArray();
        $this->simpleData['details'] = [
            'moodle_course_id' => 120,
            'ims_course_code'  => 'course-id-123',
            'activity_id'      => null,
        ];
        $this->teachers               = Teacher::factory()->count(3)->create();
        $this->simpleData['teachers'] = $this->teachers->pluck('id')->toArray();
        $this->unauthorized_user();
    });
    it('should return 403 if user does not have permission to view delivery options', function (): void {

        $product = App\Models\Product::factory()->create();

        $response = $this->getJson(route('api.v1.admin.delivery-options.index', ['product' => $product->id]));

        $response->assertForbidden();
    });
    it('should return 403 if user does not have permission to create delivery options', function (): void {

        $product  = App\Models\Product::factory()->create();
        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]),
            $this->simpleData);

        $response->assertForbidden();
    });
    it('should return 403 if user does not have permission to update delivery options', function (): void {

        $deliveryOption = ProductDeliveryOption::factory()->create(
            [
                'product_id'       => $this->product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
                'details_json'     => [
                    'moodle_course_id' => 120,
                ],
            ]
        );
        $response = $this->putJson(route('api.v1.admin.delivery-options.update',
            ['product' => $deliveryOption->product_id, 'delivery_option' => $deliveryOption->id]), $this->simpleData);

        $response->assertForbidden();
    });
    it('should return 403 if user does not have permission to delete delivery options', function (): void {

        $deliveryOption = ProductDeliveryOption::factory()->create();

        $response = $this->deleteJson(route('api.v1.admin.delivery-options.destroy',
            ['product' => $deliveryOption->product_id, 'delivery_option' => $deliveryOption->id]));

        $response->assertForbidden();
    });

});

describe('validation', function (): void {
    it('rejects survey settings when creating a Digital Asset delivery option', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $product = App\Models\Product::factory()->withDigitalAsset()->create();
        $teacher = Teacher::factory()->create();
        $data    = ProductDeliveryOption::factory()->make([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::DIGITAL->value,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD->value,
        ])->toArray();
        $data['teachers']        = [$teacher->id];
        $data['details']         = ['max_downloads' => 5];
        $data['survey_required'] = true;
        $data['survey_url']      = 'https://survey.example.test/digital-asset';

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['survey_required', 'survey_url']);

        expect(ProductDeliveryOption::query()->where('product_id', $product->id)->exists())->toBeFalse();
    });

    it('distinguishes an invalid Jalali date from an invalid date format', function (): void {
        $this->app->setLocale('fa');
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $teacher = Teacher::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make([
                'product_id'       => $product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            ])->toArray();
        $data['teachers'] = [$teacher->id];
        $data['details']  = [
            'moodle_course_id' => 120,
            'activity_id'      => null,
        ];
        $data['available_from'] = '1405-12-31';

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonPath('errors.available_from.0', 'تاریخ انتشار یک تاریخ جلالی معتبر نیست.');

        $data['available_from'] = '1405-12';

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonPath('errors.available_from.0', 'تاریخ انتشار با فرمت Y-m-d مطابقت ندارد.');
    });

    it('should return validation error for required fields', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make(['product_id' => $product->id, 'name' => null])->toArray();

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });
    it('should return error if delivery option doesn\'t belong to fulfillment type', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make([
                'product_id'       => $product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::OFFLINE_SERVICE->value,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD->value,
            ])->toArray();
        $data['details'] = [
            'file_id' => 'file-id-123',
        ];
        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery_method']);
    });

    it('should return correct validation errors for each delivery option details', function (): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $teacher = Teacher::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make([
                'product_id'       => $product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::DIGITAL->value,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::DIRECT_DOWNLOAD->value,
            ])->toArray();
        $data['teachers'] = [$teacher->id];
        $data['details']  = [];

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['details.max_downloads']);

        $data['fulfillment_type'] = App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value;
        $data['delivery_method']  = App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE->value;

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['details.moodle_course_id']);

        $data['fulfillment_type'] = App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE->value;
        $data['delivery_method']  = App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE->value;

        $response = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        $data['delivery_method'] = App\Enums\Product\DeliveryMethodEnum::LIVE_SESSION_SKYROOM->value;
        $response                = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        $data['fulfillment_type'] = App\Enums\Product\FulfillmentTypeEnum::OFFLINE_SERVICE->value;
        $data['delivery_method']  = App\Enums\Product\DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER->value;
        $response                 = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['details.spot_id']);

        $data['fulfillment_type'] = App\Enums\Product\FulfillmentTypeEnum::IN_PERSON_SERVICE->value;
        $data['delivery_method']  = App\Enums\Product\DeliveryMethodEnum::IN_PERSON->value;
        $response                 = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(
                [
                    'details.address',
                ]);
    });

    it('rejects absolute enrollment dates in details on create', function (string $field): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make([
                'product_id'       => $product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            ])->toArray();
        $data['teachers'] = [Teacher::factory()->create()->id];
        $data['details']  = [
            'moodle_course_id' => 120,
            $field             => '1405-05-19',
        ];

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        expect(ProductDeliveryOption::query()->where('product_id', $product->id)->exists())->toBeFalse();
    })->with(['enrollment_start_date', 'enrollment_end_date']);

    it('rejects absolute enrollment dates in details on update', function (string $field): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE,
        ]);
        $product        = App\Models\Product::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'details_json'     => ['moodle_course_id' => 120],
        ]);
        $data             = $deliveryOption->toArray();
        $data['teachers'] = Teacher::factory()->count(2)->create()->pluck('id')->all();
        $data['details']  = [
            'moodle_course_id' => 120,
            $field             => '1405-05-19',
        ];

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        expect($deliveryOption->fresh()->details_json)->toBe(['moodle_course_id' => 120]);
    })->with(['enrollment_start_date', 'enrollment_end_date']);

    it('rejects absolute enrollment dates in lms_eight details on create', function (string $field): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE,
        ]);
        $product = App\Models\Product::factory()->create();
        $data    = ProductDeliveryOption::factory()
            ->make([
                'product_id'       => $product->id,
                'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
                'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_EIGHT,
            ])->toArray();
        $data['teachers'] = [Teacher::factory()->create()->id];
        $data['details']  = [
            'lms_course_id' => 88,
            $field          => '1405-05-19',
        ];

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        expect(ProductDeliveryOption::query()->where('product_id', $product->id)->exists())->toBeFalse();
    })->with(['enrollment_start_date', 'enrollment_end_date']);

    it('rejects absolute enrollment dates in lms_eight details on update', function (string $field): void {
        $this->authorized_user([
            App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE,
        ]);
        $product        = App\Models\Product::factory()->create();
        $deliveryOption = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_EIGHT,
            'details_json'     => ['lms_course_id' => 88],
        ]);
        $data             = $deliveryOption->toArray();
        $data['teachers'] = Teacher::factory()->count(2)->create()->pluck('id')->all();
        $data['details']  = [
            'lms_course_id' => 88,
            $field          => '1405-05-19',
        ];

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $deliveryOption->id,
        ]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['details']);

        expect($deliveryOption->fresh()->details_json)->toBe(['lms_course_id' => 88]);
    })->with(['enrollment_start_date', 'enrollment_end_date']);

    it('validates delivery option presentation fields', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $product = App\Models\Product::factory()->withCourse()->create();
        $data    = ProductDeliveryOption::factory()->make([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
        ])->toArray();
        unset($data['details_json']);
        $data['details']        = ['moodle_course_id' => 130];
        $data['teachers']       = [Teacher::factory()->create()->id];
        $data['short_label']    = str_repeat('x', 21);
        $data['sort_order']     = -1;
        $data['is_recommended'] = 'yes';

        $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['short_label', 'sort_order', 'is_recommended']);
    });

    it('demotes the existing recommendation when creating another recommended option', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_CREATE]);
        $product   = App\Models\Product::factory()->withCourse()->create();
        $firstData = ProductDeliveryOption::factory()->make([
            'product_id'       => $product->id,
            'sku'              => 'recommendation-first',
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
        ])->toArray();
        unset($firstData['details_json']);
        $firstData['details']        = ['moodle_course_id' => 130];
        $firstData['teachers']       = [Teacher::factory()->create()->id];
        $firstData['short_label']    = 'Early access';
        $firstData['sort_order']     = 7;
        $firstData['is_recommended'] = true;
        $first                       = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $firstData);
        $first->assertCreated()
            ->assertJsonPath('data.short_label', 'Early access')
            ->assertJsonPath('data.sort_order', 7)
            ->assertJsonPath('data.is_recommended', true);

        $secondData         = $firstData;
        $secondData['name'] = 'Second recommendation';
        $secondData['sku']  = 'recommendation-second';
        $second             = $this->postJson(route('api.v1.admin.delivery-options.store', ['product' => $product->id]), $secondData);
        $second->assertCreated()->assertJsonPath('data.is_recommended', true);

        expect(ProductDeliveryOption::query()->where('product_id', $product->id)->where('is_recommended', true)->value('id'))
            ->toBe($second->json('data.id'));
        $this->assertDatabaseHas('product_delivery_options', ['id' => $first->json('data.id'), 'is_recommended' => false]);
    });

    it('demotes a sibling when an option becomes recommended on update', function (): void {
        $this->authorized_user([App\Enums\PermissionEnum::PRODUCT_DELIVERY_OPTION_UPDATE]);
        $product = App\Models\Product::factory()->withCourse()->create();
        $first   = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'is_recommended'   => true,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'details_json'     => ['moodle_course_id' => 130],
        ]);
        $second = ProductDeliveryOption::factory()->create([
            'product_id'       => $product->id,
            'fulfillment_type' => App\Enums\Product\FulfillmentTypeEnum::ONLINE_SERVICE,
            'delivery_method'  => App\Enums\Product\DeliveryMethodEnum::LMS_MOODLE,
            'details_json'     => ['moodle_course_id' => 131],
        ]);
        $data = $second->toArray();
        unset($data['details_json']);
        $data['details']        = ['moodle_course_id' => 131];
        $data['teachers']       = [Teacher::factory()->create()->id];
        $data['is_recommended'] = true;

        $this->putJson(route('api.v1.admin.delivery-options.update', [
            'product'         => $product->id,
            'delivery_option' => $second->id,
        ]), $data)->assertOk()->assertJsonPath('data.is_recommended', true);

        expect($first->fresh()->is_recommended)->toBeFalse()
            ->and($second->fresh()->is_recommended)->toBeTrue();
    });

    it('rejects a second recommended option written directly to the database', function (): void {
        $product = App\Models\Product::factory()->create();
        ProductDeliveryOption::factory()->create(['product_id' => $product->id, 'is_recommended' => true]);

        expect(fn () => ProductDeliveryOption::factory()->create([
            'product_id'     => $product->id,
            'is_recommended' => true,
        ]))->toThrow(Illuminate\Database\QueryException::class);
    });
});
