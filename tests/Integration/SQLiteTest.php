<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use OmroepGelderland\Database\Database;

final class SQLiteTest extends DatabaseTestCase
{
    protected function connect(): Database
    {
        return new Database(DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
            'driverOptions' => [\PDO::ATTR_STRINGIFY_FETCHES => true],
        ]));
    }

    public function testInsertsReturnGeneratedIdsInInputOrder(): void
    {
        $this->checkGeneratedIds('examples');
    }
}
