<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\MariaDbConnector;

class RetryingMariaDbConnector extends MariaDbConnector
{
    use RetriesConnecting;
}
