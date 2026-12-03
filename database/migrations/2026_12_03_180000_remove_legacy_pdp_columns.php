<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn(['outcomes_json', 'curriculum_summary_text', 'default_teacher_info']);
        });

        Schema::table('seminars', function (Blueprint $table): void {
            $table->dropColumn(['outcomes_json', 'curriculum_summary_text']);
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->json('outcomes_json')->nullable();
            $table->text('curriculum_summary_text')->nullable();
            $table->text('default_teacher_info')->nullable();
        });

        Schema::table('seminars', function (Blueprint $table): void {
            $table->jsonb('outcomes_json')->nullable();
            $table->text('curriculum_summary_text')->nullable();
        });
    }
};
