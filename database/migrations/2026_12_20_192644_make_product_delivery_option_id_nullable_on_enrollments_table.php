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
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_delivery_option_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('enrollments')->whereNull('product_delivery_option_id')->exists()) {
            throw new RuntimeException('Cannot restore NOT NULL while enrollments without a delivery option exist.');
        }

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_delivery_option_id')->nullable(false)->change();
        });
    }
};
