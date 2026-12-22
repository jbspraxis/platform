<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\MySqlConnector;

class RetryingMySqlConnector extends MySqlConnector
{
    use RetriesConnecting;
}
