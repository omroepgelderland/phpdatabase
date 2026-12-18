<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Result;
use OmroepGelderland\Database\Database;
use OmroepGelderland\Database\NoResultException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    private Connection&MockObject $connection;
    private Database $db;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->db = new Database($this->connection);
    }

    private function mockResult(): Result&MockObject
    {
        $result = $this->createMock(Result::class);
        $this->connection->expects(self::once())->method('executeQuery')->willReturn($result);
        $result->expects(self::once())->method('free');
        return $result;
    }

    public function testSelectSingleForwardsParametersAndPreservesNull(): void
    {
        $sql = 'SELECT label FROM examples WHERE id = :id';
        $params = ['id' => 42];
        $types = ['id' => ParameterType::INTEGER];
        $this->connection->expects(self::once())->method('fetchNumeric')
            ->with($sql, $params, $types)->willReturn([null, 'ignored']);

        self::assertNull($this->db->selectSingle($sql, $params, $types));
    }

    public function testMissingScalarThrows(): void
    {
        $this->connection->method('fetchNumeric')->willReturn(false);
        $this->expectException(NoResultException::class);
        $this->db->selectSingle('SELECT label FROM examples');
    }

    public function testMissingRequiredRowThrows(): void
    {
        $this->connection->method('fetchAssociative')->willReturn(false);
        $this->expectException(NoResultException::class);
        $this->db->selectRow('SELECT * FROM examples');
    }

    public function testMissingOptionalRowReturnsNull(): void
    {
        $this->connection->method('fetchAssociative')->willReturn(false);
        self::assertNull($this->db->selectRowOrNull('SELECT * FROM examples'));
    }

    public function testExistsDistinguishesNullFromMissingRow(): void
    {
        $this->connection->method('fetchNumeric')->willReturn([null], false);
        self::assertTrue($this->db->exists('SELECT NULL'));
        self::assertFalse($this->db->exists('SELECT NULL WHERE 1 = 0'));
    }

    public function testEmptyRowSetReturnsEmptyList(): void
    {
        $this->mockResult()->method('iterateAssociative')->willReturn(new \EmptyIterator());
        self::assertSame([], $this->db->selectRows('SELECT * FROM examples'));
    }

    public function testEmptyColumnDoesNotInvokeMapper(): void
    {
        $this->mockResult()->method('iterateNumeric')->willReturn(new \EmptyIterator());
        self::assertSame([], $this->db->selectColumn(
            'SELECT id FROM examples',
            mapper: static fn (?string $value): never => self::fail('Unexpected mapper call'),
        ));
    }

    public function testColumnMapsOnlyFirstValueAndPreservesNullableIntegers(): void
    {
        $this->mockResult()->method('iterateNumeric')->willReturn(new \ArrayIterator([
            ['0', 'ignored'], [null, 'ignored'], ['42', 'ignored'],
        ]));
        self::assertSame([0, null, 42], $this->db->selectColumn(
            'SELECT id, label FROM examples',
            mapper: static fn (?string $value): ?int => $value === null ? null : (int)$value,
        ));
    }

    public function testMappedRowsPreserveOrder(): void
    {
        $this->mockResult()->method('iterateAssociative')->willReturn(new \ArrayIterator([
            ['label' => "O'Brien"], ['label' => 'two'],
        ]));
        self::assertSame(["O'Brien", 'two'], $this->db->selectMapped(
            'SELECT label FROM examples',
            [],
            static fn (array $row): ?string => $row['label'],
        ));
    }

    public function testMapperFailurePropagatesAndFreesResult(): void
    {
        $this->mockResult()->method('iterateAssociative')->willReturn(new \ArrayIterator([['id' => '1']]));
        $error = new \DomainException();
        $this->expectExceptionObject($error);
        $this->db->selectMapped('SELECT id FROM examples', [], static fn (array $row): never => throw $error);
    }

    public function testRejectsNativeIntegerScalar(): void
    {
        $this->connection->method('fetchNumeric')->willReturn([1]);
        $this->expectException(\UnexpectedValueException::class);
        $this->db->selectSingle('SELECT 1');
    }

    public function testRejectsNativeIntegerInLaterRow(): void
    {
        $this->mockResult()->method('iterateAssociative')->willReturn(new \ArrayIterator([
            ['id' => '1'], ['id' => '2', 'other' => 3],
        ]));
        $this->expectException(\UnexpectedValueException::class);
        $this->db->selectRows('SELECT * FROM examples');
    }

    public function testRejectsNativeIntegerColumn(): void
    {
        $this->mockResult()->method('iterateNumeric')->willReturn(new \ArrayIterator([[1]]));
        $this->expectException(\UnexpectedValueException::class);
        $this->db->selectColumn('SELECT 1');
    }

    public function testDeleteRequiresCriteria(): void
    {
        $this->connection->expects(self::never())->method('delete');
        $this->expectException(\InvalidArgumentException::class);
        $this->db->delete('examples', []);
    }

    public function testUpdateRequiresCriteria(): void
    {
        $this->connection->expects(self::never())->method('update');
        $this->expectException(\InvalidArgumentException::class);
        $this->db->update('examples', ['label' => 'x'], []);
    }

    public function testUpdateRequiresData(): void
    {
        $this->connection->expects(self::never())->method('update');
        $this->expectException(\InvalidArgumentException::class);
        $this->db->update('examples', [], ['id' => 1]);
    }

    public function testUpsertRequiresMariaDB(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $this->connection->expects(self::never())->method('executeStatement');
        $this->expectException(\LogicException::class);
        $this->db->upsert('examples', ['id' => 1], ['id']);
    }

    public function testUpsertRejectsUnknownUpdateColumns(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->connection->expects(self::never())->method('executeStatement');
        $this->expectException(\InvalidArgumentException::class);
        $this->db->upsert('examples', ['id' => 1], ['label']);
    }

    public function testColumnIsLazyAndFreesAnAbandonedResult(): void
    {
        $values = $this->db->iterateColumn('SELECT id FROM examples', mapper: \intval(...));
        $this->mockResult()->method('iterateNumeric')->willReturnCallback(
            static function (): \Generator {
                yield ['42'];
                self::fail('The second row should not be fetched.');
            },
        );
        self::assertSame(42, $values->current());
        unset($values);
    }

    public function testColumnFreesResultAfterMapperFailure(): void
    {
        $this->mockResult()->method('iterateNumeric')->willReturn(new \ArrayIterator([['1']]));
        $this->expectException(\DomainException::class);
        iterator_to_array($this->db->iterateColumn(
            'SELECT 1',
            mapper: static fn (?string $value): never => throw new \DomainException(),
        ));
    }

    public function testEmptyBatchesSkipPreparation(): void
    {
        $this->connection->expects(self::never())->method('prepare');
        self::assertSame(0, $this->db->executeMultiple('DELETE FROM examples WHERE id = ?', []));
        $this->connection->expects(self::never())->method('lastInsertId');
        self::assertSame([], $this->db->insertMultiple('examples', []));
    }

    public function testExecuteReturnsIntegerCountsIncludingMaximum(): void
    {
        $this->connection->method('executeStatement')->willReturn(3, '0', (string)\PHP_INT_MAX);
        self::assertSame(3, $this->db->execute('DELETE FROM examples'));
        self::assertSame(0, $this->db->execute('DELETE FROM examples'));
        self::assertSame(\PHP_INT_MAX, $this->db->execute('DELETE FROM examples'));
    }

    public function testUpdateAndDeleteConvertStringCounts(): void
    {
        $this->connection->method('update')->willReturn('12');
        $this->connection->method('delete')->willReturn('0');
        self::assertSame(12, $this->db->update('examples', ['label' => 'new'], ['label' => 'old']));
        self::assertSame(0, $this->db->delete('examples', ['id' => 1]));
    }

    public function testExecuteMultiplePreparesOnceAndReturnsTotal(): void
    {
        $statement = $this->createMock(\Doctrine\DBAL\Statement::class);
        $this->connection->expects(self::once())->method('prepare')->willReturn($statement);
        $this->connection->expects(self::never())->method('lastInsertId');
        $statement->expects(self::exactly(3))->method('bindValue');
        $statement->expects(self::exactly(3))->method('executeStatement')->willReturn('2', 0, 3);
        $sql = 'DELETE FROM examples WHERE label = ?';
        self::assertSame(5, $this->db->executeMultiple($sql, [['a'], ['b'], ['c']]));
    }

    public function testExecuteRejectsOverflow(): void
    {
        $this->connection->method('executeStatement')->willReturn(\PHP_INT_MAX . '0');
        $this->expectException(\OverflowException::class);
        $this->db->execute('DELETE FROM examples');
    }

    public function testUpdateRejectsOverflow(): void
    {
        $this->connection->method('update')->willReturn(\PHP_INT_MAX . '0');
        $this->expectException(\OverflowException::class);
        $this->db->update('examples', ['label' => 'new'], ['label' => 'old']);
    }

    public function testDeleteRejectsOverflow(): void
    {
        $this->connection->method('delete')->willReturn(\PHP_INT_MAX . '0');
        $this->expectException(\OverflowException::class);
        $this->db->delete('examples', ['label' => 'old']);
    }

    public function testExecuteMultipleStopsAtOverflowingDriverCount(): void
    {
        $statement = $this->createMock(\Doctrine\DBAL\Statement::class);
        $this->connection->method('prepare')->willReturn($statement);
        $statement->expects(self::exactly(2))->method('executeStatement')->willReturn(1, \PHP_INT_MAX . '0');
        $this->expectException(\OverflowException::class);
        $this->db->executeMultiple('DELETE FROM examples WHERE label = ?', [['a'], ['b'], ['c']]);
    }

    public function testInsertPreservesLargeStringId(): void
    {
        $this->connection->expects(self::once())->method('insert')->willReturn(1);
        $this->connection->expects(self::once())->method('lastInsertId')->willReturn('18446744073709551615');
        self::assertSame('18446744073709551615', $this->db->insert('examples', ['label' => 'a']));
    }

    public function testInsertMultiplePreservesIdOrderAndTypes(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $statement = $this->createMock(\Doctrine\DBAL\Statement::class);
        $this->connection->expects(self::once())->method('prepare')->willReturn($statement);
        $statement->expects(self::exactly(2))->method('bindValue');
        $statement->expects(self::exactly(2))->method('executeStatement')->willReturn(1);
        $this->connection->expects(self::exactly(2))->method('lastInsertId')->willReturn(42, '107');
        $rows = [['label' => 'a'], ['label' => 'b']];
        self::assertSame([42, '107'], $this->db->insertMultiple('examples', $rows));
    }

    public function testUpsertOnlyReadsIdentityAfterInsert(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->connection->expects(self::exactly(3))->method('executeStatement')->willReturn(1, 2, 0);
        $this->connection->expects(self::once())->method('lastInsertId')->willReturn(42);
        $row = ['label' => 'a'];
        self::assertSame(['action' => 'insert', 'id' => 42], $this->db->upsert('examples', $row, ['label']));
        $row['label'] = 'b';
        self::assertSame(['action' => 'update', 'updated' => true], $this->db->upsert('examples', $row, ['label']));
        self::assertSame(['action' => 'update', 'updated' => false], $this->db->upsert('examples', $row, ['label']));
    }

    public function testMissingParameterCannotReuseEarlierBinding(): void
    {
        $statement = $this->createMock(\Doctrine\DBAL\Statement::class);
        $this->connection->method('prepare')->willReturn($statement);
        $statement->expects(self::once())->method('executeStatement')->willReturn(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->db->executeMultiple('UPDATE examples SET label = :label WHERE id = :id', [
            ['label' => 'first', 'id' => 1],
            ['label' => 'second'],
        ]);
    }

    public function testExecuteMultipleRejectsOverflowingTotal(): void
    {
        $statement = $this->createMock(\Doctrine\DBAL\Statement::class);
        $connection = $this->createMock(Connection::class);
        $connection->method('prepare')->willReturn($statement);
        $statement->expects(self::exactly(2))->method('executeStatement')->willReturn(\PHP_INT_MAX, 1);
        $this->expectException(\OverflowException::class);
        (new Database($connection))->executeMultiple('DELETE FROM examples WHERE label = ?', [['a'], ['b']]);
    }

    public function testBatchInsertRejectsEmptyRow(): void
    {
        $this->connection->expects(self::never())->method('prepare');
        $this->expectException(\InvalidArgumentException::class);
        $this->db->insertMultiple('examples', [[]]);
    }
}
