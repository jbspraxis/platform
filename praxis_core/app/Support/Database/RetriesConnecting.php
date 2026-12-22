<?php

namespace App\Support\Database;

use Illuminate\Support\Sleep;
use PDOException;
use Throwable;

/**
 * The hosting company restarts MariaDB now and then (seconds, unannounced), and every page opened in that moment failed.
 * A connection that is refused is tried again after 1 second, then after 2 more.
 *
 * That wait happens once, not once per query. One page connects again for its session, its own query, the error record
 * and the watchdog, and all the account's sites share one limit on running requests: waiting each time held a page for
 * 12 seconds. So after a round that failed, connections in the next 30 seconds try once and don't wait.
 *
 * Only connecting is retried: nothing has been asked of the database yet, so no statement can run twice. A wrong
 * password or a missing database fails at once, and so does a server that took long to not answer: the visitor has
 * waited enough.
 */
trait RetriesConnecting
{
    /** Can't connect (socket, host), server has gone away, connection lost during the handshake */
    private const NOT_CONNECTED = [2002, 2003, 2006, 2013];

    private const WAITS = [1, 2];

    /** Seconds after which an attempt counts as "took long" */
    private const PATIENCE = 5.0;

    /** Seconds after a failed round in which nothing waits. Then a long-running worker waits again, by itself. */
    private const GAVE_UP_FOR = 30;

    private static ?int $gaveUpAt = null;

    public function createConnection($dsn, array $config, array $options)
    {
        $gaveUp = self::$gaveUpAt !== null && now()->getTimestamp() - self::$gaveUpAt < self::GAVE_UP_FOR;
        $waits = $gaveUp ? [] : self::WAITS;

        while (true) {
            $started = microtime(true);
            try {
                $connection = parent::createConnection($dsn, $config, $options);
                self::$gaveUpAt = null;

                return $connection;
            } catch (Throwable $e) {
                if (! self::notConnected($e)) {
                    throw $e;
                }
                if ($waits === [] || microtime(true) - $started > self::PATIENCE) {
                    // Counted from the round that failed: a failure within the 30 seconds doesn't make them longer
                    self::$gaveUpAt = $gaveUp ? self::$gaveUpAt : now()->getTimestamp();

                    throw $e;
                }
            }
            Sleep::for(array_shift($waits))->seconds();
        }
    }

    /** For tests: the memory lasts as long as the process */
    public static function forgetGivingUp(): void
    {
        self::$gaveUpAt = null;
    }

    private static function notConnected(Throwable $e): bool
    {
        return $e instanceof PDOException && preg_match('/^SQLSTATE\[\w+\] \[(\d+)\]/', $e->getMessage(), $m)
            && in_array((int) $m[1], self::NOT_CONNECTED, true);
    }
}
