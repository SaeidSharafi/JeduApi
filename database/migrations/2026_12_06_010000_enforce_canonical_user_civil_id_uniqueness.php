<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The expression index and canonicalization function are
        // PostgreSQL-only. On other drivers the application-level
        // UniqueCivilIdRule still canonicalizes, but there is no database
        // uniqueness guard; keep the migration a no-op instead of failing.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Match CanonicalCivilId for valid identifier characters. Keep the
        // original user input and provider identity records untouched.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION jedu_canonical_civil_id(value text) RETURNS text
                LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
            AS $$
                SELECT btrim(
                    translate(value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹-', 'abcdefghijklmnopqrstuvwxyz01234567890123456789'),
                    U&'\0009\000A\000B\000C\000D\0020\0085\00A0\1680\2000\2001\2002\2003\2004\2005\2006\2007\2008\2009\200A\2028\2029\202F\205F\3000'
                )
            $$
            SQL);

        if (DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM users
                WHERE civil_id IS NOT NULL AND civil_id_type IS NOT NULL
                GROUP BY civil_id_type, jedu_canonical_civil_id(civil_id)
                HAVING count(*) > 1
            )
            SQL)) {
            throw new RuntimeException('Canonical civil IDs already collide. Resolve the conflicting user records before retrying this migration.');
        }

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX users_canonical_civil_id_unique
                ON users (civil_id_type, jedu_canonical_civil_id(civil_id))
                WHERE civil_id IS NOT NULL AND civil_id_type IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX users_canonical_civil_id_unique');
        DB::statement('DROP FUNCTION jedu_canonical_civil_id(text)');
    }
};
