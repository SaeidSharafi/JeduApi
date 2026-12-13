<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Search Engine
    |--------------------------------------------------------------------------
    |
    | This option controls the default search connection that gets used while
    | using Laravel Scout. This connection is used when syncing all models
    | to the search service. You should adjust this based on your needs.
    |
    | Supported: "algolia", "meilisearch", "typesense",
    |            "database", "collection", "null"
    |
    */

    'driver' => env('SCOUT_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Index Prefix
    |--------------------------------------------------------------------------
    |
    | Here you may specify a prefix that will be applied to all search index
    | names used by Scout. This prefix may be useful if you have multiple
    | "tenants" or applications sharing the same search infrastructure.
    |
    */

    'prefix' => env('SCOUT_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue Data Syncing
    |--------------------------------------------------------------------------
    |
    | This option allows you to control if the operations that sync your data
    | with your search engines are queued. When this is set to "true" then
    | all automatic data syncing will get queued for better performance.
    |
    */

    'queue' => env('SCOUT_QUEUE', false),

    /*
    |--------------------------------------------------------------------------
    | Database Transactions
    |--------------------------------------------------------------------------
    |
    | This configuration option determines if your data will only be synced
    | with your search indexes after every open database transaction has
    | been committed, thus preventing any discarded data from syncing.
    |
    */

    'after_commit' => false,

    /*
    |--------------------------------------------------------------------------
    | Chunk Sizes
    |--------------------------------------------------------------------------
    |
    | These options allow you to control the maximum chunk size when you are
    | mass importing data into the search engine. This allows you to fine
    | tune each of these chunk sizes based on the power of the servers.
    |
    */

    'chunk' => [
        'searchable'   => 500,
        'unsearchable' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Soft Deletes
    |--------------------------------------------------------------------------
    |
    | This option allows to control whether to keep soft deleted records in
    | the search indexes. Maintaining soft deleted records can be useful
    | if your application still needs to search for the records later.
    |
    */

    'soft_delete' => false,

    /*
    |--------------------------------------------------------------------------
    | Identify User
    |--------------------------------------------------------------------------
    |
    | This option allows you to control whether to notify the search engine
    | of the user performing the search. This is sometimes useful if the
    | engine supports any analytics based on this application's users.
    |
    | Supported engines: "algolia"
    |
    */

    'identify' => env('SCOUT_IDENTIFY', false),

    /*
    |--------------------------------------------------------------------------
    | Algolia Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Algolia settings. Algolia is a cloud hosted
    | search engine which works great with Scout out of the box. Just plug
    | in your application ID and admin API key to get started searching.
    |
    */

    'algolia' => [
        'id'             => env('ALGOLIA_APP_ID', ''),
        'secret'         => env('ALGOLIA_SECRET', ''),
        'index-settings' => [
            // 'users' => [
            //     'searchableAttributes' => ['id', 'name', 'email'],
            //     'attributesForFaceting'=> ['filterOnly(email)'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Meilisearch Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Meilisearch settings. Meilisearch is an open
    | source search engine with minimal configuration. Below, you can state
    | the host and key information for your own Meilisearch installation.
    |
    | See: https://www.meilisearch.com/docs/learn/configuration/instance_options#all-instance-options
    |
    */

    'meilisearch' => [
        'host'           => env('MEILISEARCH_HOST', 'http://localhost:7700'),
        'key'            => env('MEILISEARCH_KEY'),
        'index-settings' => [
            // 'users' => [
            //     'filterableAttributes'=> ['id', 'name', 'email'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Typesense Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Typesense settings. Typesense is an open
    | source search engine using minimal configuration. Below, you will
    | state the host, key, and schema configuration for the instance.
    |
    */

    'typesense' => [
        'client-settings' => [
            'api_key' => env('TYPESENSE_API_KEY', 'xyz'),
            'nodes'   => [
                [
                    'host'     => env('TYPESENSE_HOST', 'localhost'),
                    'port'     => env('TYPESENSE_PORT', '8108'),
                    'path'     => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
                ],
            ],
            'nearest_node' => [
                'host'     => env('TYPESENSE_HOST', 'localhost'),
                'port'     => env('TYPESENSE_PORT', '8108'),
                'path'     => env('TYPESENSE_PATH', ''),
                'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
            ],
            'connection_timeout_seconds'   => env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS', 2),
            'healthcheck_interval_seconds' => env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS', 30),
            'num_retries'                  => env('TYPESENSE_NUM_RETRIES', 3),
            'retry_interval_seconds'       => env('TYPESENSE_RETRY_INTERVAL_SECONDS', 1),
        ],
        // 'max_total_results' => env('TYPESENSE_MAX_TOTAL_RESULTS', 1000),
        'model-settings' => [
            App\Models\Product::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'name', 'type' => 'string', 'locale' => 'fa', 'sort' => true],
                        // nullable columns: Typesense rejects a null value on a
                        // required field, so optional mirrors the database.
                        ['name' => 'short_name', 'type' => 'string', 'locale' => 'fa', 'sort' => true, 'optional' => true],
                        ['name' => 'short_description', 'type' => 'string', 'locale' => 'fa', 'optional' => true],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'productable_full_name', 'type' => 'string', 'optional' => true, 'locale' => 'fa'],
                        ['name' => 'productable_short_name', 'type' => 'string', 'optional' => true, 'locale' => 'fa'],

                        ['name' => 'productable_description', 'type' => 'string', 'optional' => true, 'locale' => 'fa'],

                        // --- Filterable Fields (Facets) ---
                        ['name' => 'productable_type', 'type' => 'string', 'facet' => true],
                        ['name' => 'has_discount', 'type' => 'bool', 'facet' => true],
                        ['name' => 'category_ids', 'type' => 'int32[]', 'facet' => true, 'optional' => true],
                        ['name' => 'category_slugs', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                        ['name' => 'difficulty_level', 'type' => 'string', 'facet' => true, 'optional' => true],
                        ['name' => 'fulfillment_types', 'type' => 'string[]', 'facet' => true, 'optional' => true],

                        // --- Sortable Fields ---
                        // IRR amounts exceed the int32 ceiling (2,147,483,647);
                        // an int32 field makes any larger filter_by value fail.
                        ['name' => 'price', 'type' => 'int64', 'sort' => true],
                        ['name' => 'created_at', 'type' => 'int64', 'sort' => true],
                        ['name' => 'updated_at', 'type' => 'int64', 'sort' => true, 'optional' => true],

                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'is_visible', 'type' => 'bool', 'facet' => true],
                        ['name' => 'productable_status', 'type' => 'string', 'facet' => true, 'optional' => true],
                        ['name' => 'has_published_delivery_option', 'type' => 'bool', 'facet' => true],
                        ['name' => 'is_term_active', 'type' => 'bool', 'facet' => true],
                        ['name' => 'near_capacity', 'type' => 'bool', 'facet' => true],
                        ['name' => 'max_capacity_utilization', 'type' => 'float', 'facet' => true, 'sort' => true],
                        ['name' => 'earliest_registration_start_ts', 'type' => 'int64', 'sort' => true],
                        ['name' => 'latest_registration_end_ts', 'type' => 'int64', 'sort' => true],
                        ['name' => 'earliest_availability_start_ts', 'type' => 'int64', 'sort' => true],
                        ['name' => 'latest_availability_end_ts', 'type' => 'int64', 'sort' => true],
                        ['name' => 'earliest_event_start_ts', 'type' => 'int64', 'sort' => true],
                        ['name' => 'latest_event_ended_ts', 'type' => 'int64', 'sort' => true],
                        [
                            'name'  => 'embedding',
                            'type'  => 'float[]',
                            'embed' => [
                                'from' => [
                                    'short_name',
                                    'short_description',
                                    'productable_full_name',
                                    'productable_short_name',
                                    'productable_description',
                                ],
                                'model_config' => [
                                    'model_name' => 'ts/multilingual-e5-small',
                                ],
                            ],
                        ],
                    ],
                    'default_sorting_field' => 'created_at',
                ],
                'search-parameters' => [
                    'query_by'              => 'name, short_name, productable_full_name, productable_short_name, short_description, productable_description',
                    'prefix'                => 'true,true,true,true,false,false',
                    'num_typos'             => '2,2,2,2,1,1',
                    'drop_tokens_threshold' => 10,
                    'typo_tokens_threshold' => 1,
                ],
            ],
            App\Models\Blog\BlogPost::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'title', 'type' => 'string', 'locale' => 'fa'],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'body', 'type' => 'string', 'locale' => 'fa'],
                        ['name' => 'excerpt', 'type' => 'string', 'locale' => 'fa'],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'published_at', 'type' => 'int64', 'optional' => true],
                        ['name' => 'created_at', 'type' => 'int64'],
                        [
                            'name'  => 'embedding',
                            'type'  => 'float[]',
                            'embed' => [
                                'from' => [
                                    'title',
                                    'body',
                                    'excerpt',
                                ],
                                'model_config' => [
                                    'model_name' => 'ts/multilingual-e5-small',
                                ],
                            ],
                        ],
                    ],
                    'default_sorting_field' => 'created_at',
                ],
                'search-parameters' => [
                    'query_by'              => 'title, body, excerpt',
                    'prefix'                => 'true,false,false',
                    'num_typos'             => '2,1,1',
                    'drop_tokens_threshold' => 10,
                    'typo_tokens_threshold' => 1,
                ],
            ],
        ],
    ],

];
