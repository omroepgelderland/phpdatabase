<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\Integration;

use OmroepGelderland\Database\Database;
use OmroepGelderland\Database\Exception\DataTooLongException;
use OmroepGelderland\Database\Exception\IncorrectValueException;
use OmroepGelderland\Database\Exception\ValueOutOfRangeException;

final class MariaDBTest extends DatabaseTestCase
{
    protected function connect(): Database
    {
        $port = getenv('DB_PORT');
        if ($port === false || $port === '') {
            self::markTestSkipped('Set DB_PORT to run the MariaDB integration tests.');
        }

        $db = Database::connect([
            'driver' => 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => (int)$port,
            'user' => getenv('DB_USER') ?: 'tester',
            'password' => getenv('DB_PASS') ?: '',
            'dbname' => getenv('DB_NAME') ?: 'test',
            'charset' => 'utf8mb4',
            'driverOptions' => [
                \PDO::ATTR_STRINGIFY_FETCHES => true,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::MYSQL_ATTR_FOUND_ROWS => false,
            ],
        ]);
        $db->execute("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        return $db;
    }

    public function testOversizedLabelThrowsDataTooLong(): void
    {
        $this->expectException(DataTooLongException::class);
        $this->expectExceptionCode(1406);
        $this->db->insert('examples', ['id' => 1, 'label' => str_repeat('x', 101)]);
    }

    public function testOutOfRangeIntegerThroughUnderlyingConnection(): void
    {
        $this->expectException(ValueOutOfRangeException::class);
        $this->expectExceptionCode(1264);
        $this->db->connection->insert('examples', ['id' => '2147483648']);
    }

    public function testNonNumericIntegerThrowsIncorrectValue(): void
    {
        $this->expectException(IncorrectValueException::class);
        $this->expectExceptionCode(1366);
        $this->db->execute('INSERT INTO examples (id) VALUES (?)', ['invalid']);
    }

    public function testInsertsWithoutGeneratedIds(): void
    {
        self::assertNull($this->db->insert('examples', ['id' => 1]));
        self::assertSame([null, null], $this->db->insertMultiple('examples', [['id' => 2], ['id' => 3]]));
        self::assertSame(
            ['action' => 'insert', 'id' => null],
            $this->db->upsert('examples', ['id' => 4, 'label' => 'new'], ['label']),
        );
        self::assertSame(['1', '2', '3', '4'], $this->db->selectColumn('SELECT id FROM examples ORDER BY id'));
    }

    public function testInsertsReturnGeneratedIdsInInputOrder(): void
    {
        $this->db->execute(
            'CREATE TEMPORARY TABLE generated (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(100)) AUTO_INCREMENT=42',
        );
        $this->checkGeneratedIds('generated');
    }

    public function testUpsertInsertsUpdatesAndRepeatsWithoutDuplicates(): void
    {
        $this->db->execute(
            'CREATE TEMPORARY TABLE upserts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) UNIQUE,
                label VARCHAR(100)
            ) AUTO_INCREMENT=42',
        );
        $row = ['name' => 'example', 'label' => 'new'];
        $result = $this->db->upsert('upserts', $row, ['label']);
        self::assertSame('insert', $result['action']);
        self::assertNotNull($result['id']);
        $id = (string)$result['id'];
        $sql = 'SELECT id, label FROM upserts';
        self::assertSame([['id' => $id, 'label' => 'new']], $this->db->selectRows($sql));

        $row['label'] = 'changed';
        foreach ([true, false] as $updated) {
            self::assertSame(
                ['action' => 'update', 'updated' => $updated],
                $this->db->upsert('upserts', $row, ['label']),
            );
            self::assertSame([['id' => $id, 'label' => 'changed']], $this->db->selectRows($sql));
        }
    }
}
