<?php

namespace ClarionApp\ProjectPortfolio\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A transaction the engine rolled back because of another transaction:
 * a deadlock (1213), or a snapshot conflict (1020, "Record has changed
 * since last read": MariaDB refuses to change a row that another
 * transaction changed after this one first read). Either way nothing of
 * the try is left, so the whole try can run again with fresh reads.
 *
 * Only a try that is not inside a caller's transaction is run again (the
 * engine has rolled back more than the try), and a lock wait timeout is
 * not retried (it has already waited).
 */
final class LockConflicts
{
    public const ATTEMPTS = 3;

    /**
     * Run $try, and run it again (at most ATTEMPTS times in all) while it
     * fails with a lock conflict outside any caller's transaction.
     *
     * @template T
     *
     * @param Closure(): T $try
     *
     * @return T
     */
    public static function retry(Closure $try): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $try();
            } catch (QueryException $e) {
                if ($attempt >= self::ATTEMPTS || ! self::isConflict($e) || DB::transactionLevel() > 0) {
                    throw $e;
                }
            }
        }
    }

    public static function isConflict(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;

        return $code === 1213 || $code === 1020;
    }
}
