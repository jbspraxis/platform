<?php

namespace Tests\Unit\Database;

use App\Support\Database\RetryingMariaDbConnector;
use App\Support\Database\RetryingMySqlConnector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;
use Tests\TestCase;

/** A database restart lasts seconds: connecting waits for it (1 s, then 2 s), and nothing else is ever retried. */
class RetryConnectingTest extends TestCase
{
    private const REFUSED = 'SQLSTATE[HY000] [2003] Can\'t connect to server';

    protected function setUp(): void
    {
        parent::setUp();
        RetryingMySqlConnector::forgetGivingUp();
    }

    protected function tearDown(): void
    {
        RetryingMySqlConnector::forgetGivingUp();
        parent::tearDown();
    }

    /** @param  list<string>  $failures  one message per connection attempt, then it connects */
    private function connector(array $failures): object
    {
        Sleep::fake();

        return new class($failures) extends RetryingMySqlConnector
        {
            public int $attempts = 0;

            public function __construct(private array $failures) {}

            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
            {
                $this->attempts++;
                if ($message = array_shift($this->failures)) {
                    throw new PDOException($message);
                }

                return new PDO('sqlite::memory:');
            }
        };
    }

    private function open(object $connector): mixed
    {
        return $connector->createConnection('mysql:host=x', ['username' => 'u', 'password' => 'p'], []);
    }

    public function test_it_waits_for_a_restart(): void
    {
        // Laravel itself tries twice at once for some of these, so give enough failures for two rounds
        $connector = $this->connector(array_fill(0, 2, 'SQLSTATE[HY000] [2003] Can\'t connect to server'));

        $this->assertInstanceOf(PDO::class, $this->open($connector));

        $this->assertSame(3, $connector->attempts);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
    }

    public function test_it_gives_up_after_three_seconds(): void
    {
        foreach (['[2002] Connection refused', '[2002] No such file or directory', '[2006] MySQL server has gone away', '[2013] Lost connection to server at \'handshake\''] as $why) {
            RetryingMySqlConnector::forgetGivingUp();
            $connector = $this->connector(array_fill(0, 20, "SQLSTATE[HY000] {$why}"));
            try {
                $this->open($connector);
                $this->fail('A database that stays away must fail');
            } catch (PDOException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
            Sleep::assertSleptTimes(2);
        }
    }

    /** One round of connecting that must fail; returns how often it tried. Sleep is faked anew for it. */
    private function failed(): int
    {
        $connector = $this->connector(array_fill(0, 20, self::REFUSED));
        try {
            $this->open($connector);
            $this->fail('A database that stays away must fail');
        } catch (PDOException) {
            return $connector->attempts;
        }
    }

    public function test_after_a_failed_round_the_next_connections_try_once_and_never_wait(): void
    {
        $this->freezeTime();
        $this->assertSame(3, $this->failed());
        Sleep::assertSleptTimes(2);

        foreach ([0, 10, 19] as $later) {
            $this->travel($later)->seconds();
            $this->assertSame(1, $this->failed());
            Sleep::assertNeverSlept();
        }

        // 30 seconds after the round, though connections failed since: a worker that still runs waits again
        $this->travel(1)->seconds();
        $this->assertSame(3, $this->failed());
        Sleep::assertSleptTimes(2);
        $this->assertSame(1, $this->failed(), 'and that round is remembered in its turn');
    }

    public function test_a_connection_that_works_ends_it(): void
    {
        $this->assertSame(3, $this->failed());

        $connector = $this->connector([]);
        $this->assertInstanceOf(PDO::class, $this->open($connector));
        $this->assertSame(1, $connector->attempts);

        $this->assertSame(3, $this->failed());
        Sleep::assertSleptTimes(2);
    }

    public function test_a_page_opened_during_an_outage_waits_once(): void
    {
        // As on a real page: each query asks for a connection of its own after the last one failed
        config(['database.connections.away' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'u', 'password' => 'p']]);
        Sleep::fake();
        for ($query = 0; $query < 4; $query++) {
            try {
                DB::connection('away')->select('select 1');
                $this->fail('Nothing listens there');
            } catch (QueryException) {
                DB::purge('away');
            }
        }
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
    }

    public function test_a_wrong_password_or_a_missing_database_fails_at_once(): void
    {
        foreach (['SQLSTATE[HY000] [1045] Access denied for user', 'SQLSTATE[HY000] [1049] Unknown database', 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'] as $message) {
            try {
                $this->open($this->connector([$message, $message, $message, $message]));
                $this->fail('Must fail');
            } catch (PDOException) {
                Sleep::assertNeverSlept();
            }
        }
    }

    public function test_hq_uses_it(): void
    {
        $this->assertInstanceOf(RetryingMySqlConnector::class, app('db.connector.mysql'));
        $this->assertInstanceOf(RetryingMariaDbConnector::class, app('db.connector.mariadb'));
        $this->assertInstanceOf(RetryingMySqlConnector::class, app('db.factory')->createConnector(['driver' => 'mysql']));
    }
}
