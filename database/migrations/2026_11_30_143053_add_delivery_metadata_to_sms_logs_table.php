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
        Schema::table('sms_logs', function (Blueprint $table): void {
            $table->string('provider')->nullable()->index()->after('from');
            $table->string('mechanism')->nullable()->after('provider');
            $table->string('provider_message_id')->nullable()->after('mechanism');
            $table->string('delivery_status')->nullable()->after('provider_message_id');
            $table->timestamp('delivered_at')->nullable()->after('delivery_status');
        });

        // Restartable backfill: existing rows predate the provider/mechanism
        // columns, so only fill the ones still empty.
        DB::table('sms_logs')->whereNull('provider')->update(['provider' => 'ippanel']);
        DB::table('sms_logs')
            ->whereNull('mechanism')
            ->update(['mechanism' => DB::raw("CASE WHEN type IN ('REFUND', 'WALLET') THEN 'bulk_text' ELSE 'pattern' END")]);
    }

    public function down(): void
    {
        Schema::table('sms_logs', function (Blueprint $table): void {
            $table->dropColumn(['provider', 'mechanism', 'provider_message_id', 'delivery_status', 'delivered_at']);
        });
    }
};
