<?php

namespace App\Support\Database;

use Illuminate\Support\Sleep;
use PDOException;
use Throwable;

/**
 * The hosting company restarts MariaDB now and then (seconds, unannounced), and every page opened in that moment failed.
 * A connection that is refused is tried again after 1 second, then after 2 more.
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

    public function createConnection($dsn, array $config, array $options)
    {
        foreach (self::WAITS as $seconds) {
            $started = microtime(true);
            try {
                return parent::createConnection($dsn, $config, $options);
            } catch (Throwable $e) {
                if (! self::notConnected($e) || microtime(true) - $started > self::PATIENCE) {
                    throw $e;
                }
            }
            Sleep::for($seconds)->seconds();
        }

        return parent::createConnection($dsn, $config, $options);
    }

    private static function notConnected(Throwable $e): bool
    {
        return $e instanceof PDOException && preg_match('/^SQLSTATE\[\w+\] \[(\d+)\]/', $e->getMessage(), $m)
            && in_array((int) $m[1], self::NOT_CONNECTED, true);
    }
}
