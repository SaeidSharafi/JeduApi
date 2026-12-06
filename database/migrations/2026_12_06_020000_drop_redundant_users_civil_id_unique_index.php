<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The canonical unique index covers every exact duplicate this constraint
     * caught: identical (type, civil_id) pairs canonicalize identically. The
     * app's raw lookups use users_civil_id_index, so this composite index only
     * adds a second uniqueness write on every user change.
     *
     * Only PostgreSQL has the canonical expression index. On other drivers
     * this constraint is the only database uniqueness guard, so keep it and
     * let the application-level canonical rule handle variants.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('users', static function (Blueprint $table): void {
            $table->dropUnique('users_civil_id_type_civil_id_unique');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Restoring the narrower constraint can fail if canonical variants were
        // introduced while it was absent; resolve those before rolling back.
        Schema::table('users', static function (Blueprint $table): void {
            $table->unique(['civil_id_type', 'civil_id'], 'users_civil_id_type_civil_id_unique');
        });
    }
};
