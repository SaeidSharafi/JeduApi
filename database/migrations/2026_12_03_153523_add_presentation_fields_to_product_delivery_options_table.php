<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_delivery_options', function (Blueprint $table): void {
            $table->string('short_label', 20)->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_recommended')->default(false);
            $table->index(['product_id', 'sort_order'], 'idx_pdo_product_sort_order');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE UNIQUE INDEX pdo_single_recommended_per_product ON product_delivery_options (product_id) WHERE is_recommended = true'
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS pdo_single_recommended_per_product');
        }

        Schema::table('product_delivery_options', function (Blueprint $table): void {
            $table->dropIndex('idx_pdo_product_sort_order');
            $table->dropColumn(['short_label', 'sort_order', 'is_recommended']);
        });
    }
};
