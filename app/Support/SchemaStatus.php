<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * User notes (Dec 26, 2026): after an update whose database step did not run,
 * vouchers, purchase orders and restock requests all failed with a bare
 * "Server Error". This tells that case apart, so the app can say what to do.
 */
final class SchemaStatus
{
    public const ERROR_CODE = 'DATABASE_UPDATE_REQUIRED';

    public const MESSAGE = 'قاعدة بيانات الخادم أقدم من إصدار البرنامج، فلا يمكن إتمام هذه العملية. شغّل update_backend.bat على جهاز الخادم ثم أعد المحاولة.';

    /** SQLSTATEs for a missing table or column (MySQL, PostgreSQL). */
    private const MISSING_SCHEMA_STATES = ['42S02', '42S22', '42P01', '42703'];

    /** How many of the code's migrations this database has not run. */
    public static function pendingMigrations(): int
    {
        try {
            $migrator = app('migrator');
            $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));

            return $migrator->repositoryExists()
                ? count(array_diff($files, $migrator->getRepository()->getRan()))
                : count($files);
        } catch (Throwable) {
            // An unreachable database is its own problem, not an outdated one.
            return 0;
        }
    }

    /** The query failed because the database lacks a table or column the code expects. */
    public static function isOutdatedDatabaseError(QueryException $e): bool
    {
        $missing = in_array((string) $e->getCode(), self::MISSING_SCHEMA_STATES, true)
            || preg_match('/no such (table|column)|has no column named/i', $e->getPrevious()?->getMessage() ?? $e->getMessage()) === 1;

        return $missing && self::pendingMigrations() > 0;
    }
}
