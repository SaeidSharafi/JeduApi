<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the deprecated `full_value_grand_total` alias.
     *
     * No client consumes it: `subtotal` is the single receipt value for the
     * pre-discount catalogue total, and a second copy of the same number only
     * invites drift. The column therefore has no reason to stay on a live
     * table once nothing reads or writes it.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('full_value_grand_total');
        });
    }

    /**
     * Re-create the column shape only. The historical values are not
     * recoverable: nothing stored a copy of the dropped column, and every row
     * it held was the same number as `subtotal`.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('full_value_grand_total')
                ->default(0)
                ->comment('Deprecated alias of subtotal; historical values are not recoverable.');
        });
    }
};
