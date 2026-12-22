<?php

namespace Tests\Unit\Database;

use App\Support\Database\RetryingMariaDbConnector;
use App\Support\Database\RetryingMySqlConnector;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;
use Tests\TestCase;

/** A database restart lasts seconds: connecting waits for it (1 s, then 2 s), and nothing else is ever retried. */
class RetryConnectingTest extends TestCase
{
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
