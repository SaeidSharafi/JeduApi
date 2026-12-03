> **Superseded.** The legacy `outcomes_json` column was removed by kuro/Jedu-api#206. This backfill no longer applies; the cutover is a re-seed on the jedu instance and a backup/recreate on the eight instance (kuro/Jedu-api#207).

-- Operator-run, PostgreSQL backfill for the PDP canonical outcomes column.
-- Run once per site inside an explicit transaction; inspect counts and final
-- verification result before COMMIT. The legacy outcomes_json is never changed.

WITH updated AS (
    UPDATE courses
    SET outcomes = CASE
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'array' THEN outcomes_json::jsonb
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'object'
             AND jsonb_typeof(outcomes_json::jsonb -> 'outcomes') = 'array'
            THEN outcomes_json::jsonb -> 'outcomes'
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'object' THEN COALESCE((
            SELECT jsonb_agg(entry.value ORDER BY substring(entry.key FROM '[0-9]+$')::integer)
            FROM jsonb_each(outcomes_json::jsonb) AS entry
            WHERE entry.key ~ '^outcome[0-9]+$'
        ), '[]'::jsonb)
        ELSE '[]'::jsonb
    END
    WHERE outcomes IS NULL AND outcomes_json IS NOT NULL
    RETURNING 1
)
SELECT 'courses' AS table_name, count(*) AS updated_rows FROM updated;

WITH updated AS (
    UPDATE seminars
    SET outcomes = CASE
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'array' THEN outcomes_json::jsonb
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'object'
             AND jsonb_typeof(outcomes_json::jsonb -> 'outcomes') = 'array'
            THEN outcomes_json::jsonb -> 'outcomes'
        WHEN jsonb_typeof(outcomes_json::jsonb) = 'object' THEN COALESCE((
            SELECT jsonb_agg(entry.value ORDER BY substring(entry.key FROM '[0-9]+$')::integer)
            FROM jsonb_each(outcomes_json::jsonb) AS entry
            WHERE entry.key ~ '^outcome[0-9]+$'
        ), '[]'::jsonb)
        ELSE '[]'::jsonb
    END
    WHERE outcomes IS NULL AND outcomes_json IS NOT NULL
    RETURNING 1
)
SELECT 'seminars' AS table_name, count(*) AS updated_rows FROM updated;

-- Must return zero rows before committing.
SELECT 'courses' AS table_name, id
FROM courses
WHERE outcomes_json IS NOT NULL AND outcomes IS NULL
UNION ALL
SELECT 'seminars' AS table_name, id
FROM seminars
WHERE outcomes_json IS NOT NULL AND outcomes IS NULL
ORDER BY table_name, id;
