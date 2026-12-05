<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('user_provider_accounts', 'provider_identities');

        Schema::table('provider_identities', function (Blueprint $table): void {
            $table->string('key')->nullable();
            $table->string('external_id')->nullable();
            $table->string('key_source')->nullable()->index();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('provider_identities', function (Blueprint $table): void {
            $table->dropColumn(['key', 'external_id', 'key_source', 'first_seen_at', 'last_seen_at']);
        });

        Schema::rename('provider_identities', 'user_provider_accounts');
    }
};
