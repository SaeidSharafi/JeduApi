<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Prices are IRR, so a legitimate amount can exceed the 32-bit `integer`
     * ceiling (2,147,483,647) — e.g. 100,000,000,000. `product_prices` is the
     * only money table still using `integer`; every other money column
     * (orders, order items, delivery options, wallets) is already bigint.
     */
    public function up(): void
    {
        Schema::table('product_prices', function (Blueprint $table): void {
            // `idx_min_price` and the composite price indexes survive the type
            // change, so they must not be re-declared here.
            $table->unsignedBigInteger('min_price')->change();
            $table->unsignedBigInteger('min_original_price')->change();
            $table->unsignedBigInteger('max_price')->change();
            $table->unsignedBigInteger('max_original_price')->change();
            $table->unsignedBigInteger('highest_discount_amount')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Narrowing back to `integer` fails if any row already holds an IRR amount
     * above 2,147,483,647 — which is expected once this migration has shipped.
     */
    public function down(): void
    {
        Schema::table('product_prices', function (Blueprint $table): void {
            $table->unsignedInteger('min_price')->change();
            $table->unsignedInteger('min_original_price')->change();
            $table->unsignedInteger('max_price')->change();
            $table->unsignedInteger('max_original_price')->change();
            $table->unsignedInteger('highest_discount_amount')->nullable()->change();
        });
    }
};
