<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['courses', 'seminars', 'digital_assets'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->jsonb('outcomes')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['courses', 'seminars', 'digital_assets'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('outcomes');
            });
        }
    }
};
