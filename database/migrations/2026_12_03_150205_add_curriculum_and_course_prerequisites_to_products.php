<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['courses', 'seminars', 'digital_assets'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->jsonb('curriculum')->nullable();
            });
        }

        Schema::table('courses', function (Blueprint $table): void {
            $table->text('prerequisites')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn(['curriculum', 'prerequisites']);
        });

        foreach (['seminars', 'digital_assets'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('curriculum');
            });
        }
    }
};
