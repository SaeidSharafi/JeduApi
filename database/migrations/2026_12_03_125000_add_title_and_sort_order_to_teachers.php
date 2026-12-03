<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table): void {
            $table->string('title', 100)->nullable();
        });

        Schema::table('product_delivery_option_teacher', function (Blueprint $table): void {
            $table->integer('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('product_delivery_option_teacher', function (Blueprint $table): void {
            $table->dropColumn('sort_order');
        });

        Schema::table('teachers', function (Blueprint $table): void {
            $table->dropColumn('title');
        });
    }
};
