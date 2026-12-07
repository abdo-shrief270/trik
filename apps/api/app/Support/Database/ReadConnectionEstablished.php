<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Connection;
use PDO;

/** A connection's read replica PDO has just opened (Laravel opens it lazily, on the first replica read). */
final readonly class ReadConnectionEstablished
{
    public function __construct(public Connection $connection, public PDO $pdo) {}
}
