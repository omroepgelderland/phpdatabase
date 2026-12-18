<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\Integration;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OmroepGelderland\Database\Database;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    abstract protected function connect(): Database;

    protected function setUp(): void
    {
        $this->db = $this->connect();
        $this->db->execute('CREATE TEMPORARY TABLE examples (id INTEGER PRIMARY KEY, label VARCHAR(100))');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->connection->close();
        }
    }

    public function testDriverStringifiesNumbersAndPreservesNull(): void
    {
        $sql = 'SELECT 42 AS id, 1.5 AS amount, NULL AS missing';
        $row = ['id' => '42', 'amount' => '1.5', 'missing' => null];
        self::assertSame('42', $this->db->selectSingle($sql));
        self::assertSame($row, $this->db->selectRow($sql));
        self::assertSame([$row], $this->db->selectRows($sql));
        self::assertSame([$row], iterator_to_array($this->db->iterateRows($sql)));
        self::assertSame(['42'], $this->db->selectColumn($sql));
    }

    public function testWritesRoundTripNullAndQuotes(): void
    {
        $sql = 'SELECT label FROM examples WHERE id = ?';
        $this->db->insert('examples', ['id' => 1, 'label' => null]);
        self::assertSame([null], $this->db->selectColumn($sql, [1]));
        $this->db->update('examples', ['label' => "O'Brien"], ['id' => 1]);
        self::assertSame(['label' => "O'Brien"], $this->db->selectRow($sql, [1]));
    }

    public function testIntegerWriteCounts(): void
    {
        $sql = 'INSERT INTO examples (id, label) VALUES (?, ?)';
        self::assertSame(1, $this->db->execute($sql, [1, 'old']));
        self::assertSame(1, $this->db->execute($sql, [2, 'old']));
        self::assertSame(2, $this->db->update('examples', ['label' => 'new'], ['label' => 'old']));
        self::assertSame(0, $this->db->delete('examples', ['label' => 'old']));
        self::assertSame(2, $this->db->delete('examples', ['label' => 'new']));
        self::assertSame(0, $this->db->execute('DELETE FROM examples'));
    }

    public function testNamedParametersAndIntegerArrayExpansion(): void
    {
        $sql = 'INSERT INTO examples (id, label) VALUES (:id, :label)';
        $this->db->execute($sql, ['id' => 1, 'label' => 'one']);
        $this->db->execute($sql, ['id' => 2, 'label' => 'two']);
        $this->db->execute($sql, ['id' => 3, 'label' => 'three']);
        $list = 'SELECT id FROM examples WHERE id IN (?) ORDER BY id';
        $types = [ArrayParameterType::INTEGER];
        self::assertSame(['1', '2'], $this->db->selectColumn($list, [[2, 1]], types: $types));
        self::assertSame([1, 2], $this->db->selectColumn($list, [[2, 1]], \intval(...), $types));
    }

    public function testDuplicateKeyPropagatesDoctrineException(): void
    {
        $this->db->insert('examples', ['id' => 1]);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->insert('examples', ['id' => 1]);
    }

    public function testFailedTransactionRestoresDeletedRow(): void
    {
        $this->db->insert('examples', ['id' => 2, 'label' => 'two']);
        $error = new \DomainException();
        try {
            $this->db->transaction(static function (Database $tx) use ($error): never {
                $tx->delete('examples', ['id' => 2]);
                throw $error;
            });
        } catch (\DomainException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame('two', $this->db->selectSingle('SELECT label FROM examples WHERE id = 2'));
        self::assertFalse($this->db->connection->isTransactionActive());
    }

    public function testSuccessfulTransactionCommitsAndReturnsValue(): void
    {
        $this->db->insert('examples', ['id' => 2]);
        $value = $this->db->transaction(static function (Database $tx): string {
            $tx->delete('examples', ['id' => 2]);
            return 'ok';
        });
        self::assertSame('ok', $value);
        self::assertFalse($this->db->exists('SELECT id FROM examples WHERE id = 2'));
        self::assertFalse($this->db->connection->isTransactionActive());
    }

    public function testBatchWritesAndLazyColumnReads(): void
    {
        $rows = static function (): \Generator {
            yield ['id' => 1, 'label' => null];
            yield ['label' => 'two', 'id' => 2];
        };
        $this->db->insertMultiple('examples', $rows(), ['id' => \Doctrine\DBAL\ParameterType::INTEGER]);
        $sql = 'SELECT label, id FROM examples ORDER BY id';
        self::assertSame([null, 'two'], iterator_to_array($this->db->iterateColumn($sql)));
        self::assertSame([1, 2], iterator_to_array($this->db->iterateColumn(
            'SELECT id FROM examples WHERE id IN (?) ORDER BY id',
            [[2, 1]],
            \intval(...),
            [ArrayParameterType::INTEGER],
        )));
        self::assertSame(2, $this->db->executeMultiple('UPDATE examples SET label = :label WHERE id = :id', [
            ['id' => 1, 'label' => "O'Brien"],
            ['label' => null, 'id' => 2],
        ]));
        self::assertSame(["O'Brien", null], $this->db->selectColumn($sql));
    }

    public function testNamedAndPositionalBatches(): void
    {
        self::assertSame(2, $this->db->executeMultiple(
            'INSERT INTO examples (id, label) VALUES (:id, :text)',
            [['id' => 1, 'text' => 'a'], ['text' => 'b', 'id' => 2]],
            ['id' => \Doctrine\DBAL\ParameterType::INTEGER],
        ));
        self::assertSame(1, $this->db->executeMultiple('DELETE FROM examples WHERE id = ?', [[1], [3]]));
        self::assertSame(['b'], $this->db->selectColumn('SELECT label FROM examples'));
    }

    public function testMalformedBatchRollsBackInsideTransaction(): void
    {
        try {
            $this->db->transaction(static fn (Database $db) => $db->insertMultiple('examples', [
                ['id' => 1, 'label' => 'a'], ['id' => 2],
            ]));
            self::fail('The missing column should have been rejected.');
        } catch (\InvalidArgumentException) {
            self::assertFalse($this->db->exists('SELECT 1 FROM examples'));
        }
    }

    protected function checkGeneratedIds(string $table): void
    {
        $first = $this->db->insert($table, ['label' => 'first']);
        self::assertNotNull($first);
        $ids = $this->db->insertMultiple($table, [['label' => 'second'], ['label' => 'third']]);
        self::assertCount(2, $ids);
        self::assertNotNull($ids[0]);
        self::assertNotNull($ids[1]);
        self::assertSame([
            ['id' => (string)$first, 'label' => 'first'],
            ['id' => (string)$ids[0], 'label' => 'second'],
            ['id' => (string)$ids[1], 'label' => 'third'],
        ], $this->db->selectRows("SELECT id, label FROM {$table} ORDER BY id"));
    }
}
