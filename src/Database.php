<?php

declare(strict_types=1);

namespace OmroepGelderland\Database;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use OmroepGelderland\Database\Driver\MySQLExceptionMiddleware;

/**
 * @phpstan-import-type WrapperParameterTypeArray from Connection as ParameterTypes
 * @phpstan-import-type Params from DriverManager as ConnectionParams
 * @phpstan-type Params list<mixed>|array<string, mixed>
 * @phpstan-type WriteTypes array<int<0,max>, string|\Doctrine\DBAL\ParameterType|\Doctrine\DBAL\Types\Type>|array<string, string|\Doctrine\DBAL\ParameterType|\Doctrine\DBAL\Types\Type>
 * @phpstan-type Input array<string, mixed>
 * @phpstan-type Row array<string, string|null>
 */
final class Database
{
    /**
     * Wrap an existing DBAL connection without changing its configuration.
     */
    public function __construct(public readonly Connection $connection)
    {
    }

    /**
     * Create a connection with MySQL exception conversion and the supplied DBAL settings.
     *
     * @param ConnectionParams $params
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function connect(
        #[\SensitiveParameter]
        array $params,
        ?Configuration $config = null,
    ): self {
        $config = $config === null ? new Configuration() : clone $config;
        $config->setMiddlewares([new MySQLExceptionMiddleware(), ...$config->getMiddlewares()]);

        return new self(DriverManager::getConnection($params, $config));
    }

    private static function readValue(mixed $value): ?string
    {
        if ($value !== null && !\is_string($value)) {
            throw new \UnexpectedValueException(
                'Expected string or NULL, got ' . get_debug_type($value)
                . '. Enable PDO::ATTR_STRINGIFY_FETCHES in driverOptions.',
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @phpstan-assert Row $row
     */
    private static function checkRow(array $row): void
    {
        foreach ($row as $value) {
            self::readValue($value);
        }
    }

    /**
     * Return the first associative row or null when the query matches no rows.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @return Row|null
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function selectRowOrNull(string $sql, array $params = [], array $types = []): ?array
    {
        $row = $this->connection->fetchAssociative($sql, $params, $types);
        if ($row === false) {
            return null;
        }

        self::checkRow($row);
        return $row;
    }

    /**
     * Return the first associative row or throw NoResultException when none exists.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @return Row
     *
     * @throws \Doctrine\DBAL\Exception|NoResultException
     */
    public function selectRow(string $sql, array $params = [], array $types = []): array
    {
        return $this->selectRowOrNull($sql, $params, $types)
            ?? throw new NoResultException('Expected a row, but the query returned none.');
    }

    /**
     * Return the first field of the first row, preserving SQL NULL. A missing row raises NoResultException.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @throws \Doctrine\DBAL\Exception|NoResultException
     */
    public function selectSingle(string $sql, array $params = [], array $types = []): ?string
    {
        $row = $this->connection->fetchNumeric($sql, $params, $types);
        if ($row === false) {
            throw new NoResultException('Expected a value, but the query returned no rows.');
        }

        return self::readValue($row[0]);
    }

    /**
     * Collect all associative rows in result order, returning an empty list for no matches.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @return list<Row>
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function selectRows(string $sql, array $params = [], array $types = []): array
    {
        return iterator_to_array($this->iterateRows($sql, $params, $types), false);
    }

    /**
     * Yield associative rows on demand and free the result when the generator closes.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @return \Generator<int, Row>
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function iterateRows(string $sql, array $params = [], array $types = []): \Generator
    {
        $result = $this->connection->executeQuery($sql, $params, $types);
        try {
            foreach ($result->iterateAssociative() as $row) {
                self::checkRow($row);
                yield $row;
            }
        } finally {
            $result->free();
        }
    }

    /**
     * Map each associative row to a value and return the values in result order.
     *
     * @template T
     *
     * @param Params $params
     * @param callable(Row): T $mapper
     * @param ParameterTypes $types
     *
     * @return list<T>
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function selectMapped(string $sql, array $params, callable $mapper, array $types = []): array
    {
        $items = [];
        foreach ($this->iterateRows($sql, $params, $types) as $row) {
            $items[] = $mapper($row);
        }

        return $items;
    }

    /**
     * Collect the first column, optionally mapping each value including SQL NULL.
     *
     * @template T = string|null
     *
     * @param Params $params
     * @param (callable(string|null): T)|null $mapper
     * @param ParameterTypes $types
     *
     * @return ($mapper is null ? list<string|null> : list<T>)
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function selectColumn(
        string $sql,
        array $params = [],
        ?callable $mapper = null,
        array $types = [],
    ): array {
        return iterator_to_array($this->iterateColumn($sql, $params, $mapper, $types), false);
    }

    /**
     * Yield the first column on demand, optionally mapping each value including SQL NULL.
     *
     * @template T = string|null
     *
     * @param Params $params
     * @param (callable(string|null): T)|null $mapper
     * @param ParameterTypes $types
     *
     * @return ($mapper is null ? \Generator<int, string|null> : \Generator<int, T>)
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function iterateColumn(
        string $sql,
        array $params = [],
        ?callable $mapper = null,
        array $types = [],
    ): \Generator {
        $result = $this->connection->executeQuery($sql, $params, $types);
        try {
            foreach ($result->iterateNumeric() as $row) {
                $value = self::readValue($row[0]);
                yield $mapper === null ? $value : $mapper($value);
            }
        } finally {
            $result->free();
        }
    }

    /**
     * True when the query returned a row, even if its first value is NULL.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function exists(string $sql, array $params = [], array $types = []): bool
    {
        return $this->connection->fetchNumeric($sql, $params, $types) !== false;
    }

    /**
     * Execute a statement and return the affected-row count reported by the driver.
     *
     * @param Params $params
     * @param ParameterTypes $types
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \OverflowException If the number of affected rows exceeds \PHP_INT_MAX
     */
    public function execute(string $sql, array $params = [], array $types = []): int
    {
        return self::affectedRows(
            $this->connection->executeStatement($sql, $params, $types),
        );
    }

    /**
     * Prepare one SQL statement and execute it for each parameter set in order.
     * Supply identical parameter keys for every execution. Array expansion is unavailable.
     *
     * @param iterable<Params> $params
     * @param WriteTypes $types
     *
     * @return int Total affected-row count.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \InvalidArgumentException
     * @throws \OverflowException If the number of affected rows exceeds \PHP_INT_MAX
     */
    public function executeMultiple(string $sql, iterable $params = [], array $types = []): int
    {
        $count = 0;
        $statement = null;
        $first = [];
        foreach ($params as $set) {
            if (!array_is_list($set) && array_filter(array_keys($set), \is_int(...)) !== []) {
                throw new \InvalidArgumentException('Use a positional list or a named map.');
            }
            if ($statement === null) {
                $first = array_fill_keys(array_keys($set), true);
                $statement = $this->connection->prepare($sql);
            } elseif (array_diff_key($first, $set) !== [] || array_diff_key($set, $first) !== []) {
                throw new \InvalidArgumentException('Every execution must supply the same parameter keys.');
            }

            foreach ($set as $key => $value) {
                $statement->bindValue(\is_int($key) ? $key + 1 : $key, $value, $types[$key] ?? ParameterType::STRING);
            }
            $affected = self::affectedRows($statement->executeStatement());

            if ($affected > \PHP_INT_MAX - $count) {
                throw new \OverflowException(
                    'Total affected row count exceeds the integer range.',
                );
            }

            $count += $affected;
        }

        return $count;
    }

    /**
     * Run the callback with this wrapper, committing on success and rolling back on failure.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     *
     * @throws \Throwable
     */
    public function transaction(callable $callback): mixed
    {
        return $this->connection->transactional(fn () => $callback($this));
    }

    /**
     * Insert one associative row and return its generated ID.
     *
     * @param Input $data
     * @param WriteTypes $types
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function insert(string $table, array $data, array $types = []): int|string|null
    {
        $this->connection->insert($table, $data, $types);

        return $this->lastInsertId();
    }

    /**
     * Insert rows with the same columns using one prepared statement.
     *
     * @param iterable<Input> $data
     * @param WriteTypes $types
     *
     * @return list<int|string|null> Generated IDs in input order.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \InvalidArgumentException
     */
    public function insertMultiple(string $table, iterable $data, array $types = []): array
    {
        $statement = null;
        $columns = [];
        $ids = [];
        foreach ($data as $row) {
            if ($statement === null) {
                if ($row === []) {
                    throw new \InvalidArgumentException('Each row must contain at least one column.');
                }

                $columns = array_keys($row);
                $quote = $this->connection->getDatabasePlatform()->quoteSingleIdentifier(...);
                $statement = $this->connection->prepare(\sprintf(
                    'INSERT INTO %s (%s) VALUES (%s)',
                    $quote($table),
                    implode(', ', array_map($quote, $columns)),
                    implode(', ', array_fill(0, \count($columns), '?')),
                ));
            }

            if (\count($row) !== \count($columns)) {
                throw new \InvalidArgumentException('All rows must have the same columns.');
            }

            foreach ($columns as $position => $column) {
                if (!\array_key_exists($column, $row)) {
                    throw new \InvalidArgumentException('All rows must have the same columns.');
                }
                $type = $types[$column] ?? $types[$position] ?? ParameterType::STRING;
                $statement->bindValue($position + 1, $row[$column], $type);
            }
            $statement->executeStatement();
            $ids[] = $this->lastInsertId();
        }

        return $ids;
    }

    /**
     * Update matching rows using non-empty data and equality criteria.
     *
     * @param Input $data
     * @param Input $criteria
     * @param WriteTypes $types
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \OverflowException If the number of affected rows exceeds \PHP_INT_MAX
     */
    public function update(string $table, array $data, array $criteria, array $types = []): int
    {
        if ($criteria === [] || $data === []) {
            throw new \InvalidArgumentException('Update requires data and criteria.');
        }

        return self::affectedRows(
            $this->connection->update($table, $data, $criteria, $types),
        );
    }

    /**
     * Delete matching rows, rejecting empty criteria to prevent an unfiltered delete.
     *
     * @param Input $criteria
     * @param WriteTypes $types
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \OverflowException If the number of affected rows exceeds \PHP_INT_MAX
     */
    public function delete(string $table, array $criteria, array $types = []): int
    {
        if ($criteria === []) {
            throw new \InvalidArgumentException('Delete requires criteria.');
        }

        return self::affectedRows(
            $this->connection->delete($table, $criteria, $types),
        );
    }

    /**
     * Insert one MariaDB row, updating only the specified columns on a duplicate key.
     *
     * @param Input $data
     * @param list<string> $updateColumns
     * @param list<\Doctrine\DBAL\ParameterType|\Doctrine\DBAL\Types\Type|string> $types In insertion order.
     *
     * @return array{
     *     action: "update",
     *     updated: bool,
     * }|array{
     *     action: "insert",
     *     id: int|string|null,
     * } Wether an INSERT or UPDATE was executed, and the generated ID in case
     * an INSERT was executed.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \OverflowException If the number of affected rows exceeds \PHP_INT_MAX
     */
    public function upsert(string $table, array $data, array $updateColumns, array $types = []): array
    {
        $platform = $this->connection->getDatabasePlatform();
        if (!$platform instanceof \Doctrine\DBAL\Platforms\MariaDBPlatform) {
            throw new \LogicException('The upsert helper requires MariaDB.');
        }
        if ($updateColumns === [] || array_diff($updateColumns, array_keys($data)) !== []) {
            throw new \InvalidArgumentException('Choose at least one column from the inserted row.');
        }

        $columns = array_map($platform->quoteSingleIdentifier(...), array_keys($data));
        $updates = [];
        foreach (array_unique($updateColumns) as $column) {
            $name = $platform->quoteSingleIdentifier($column);
            $updates[] = "{$name} = VALUES({$name})";
        }

        $sql = \sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            $platform->quoteSingleIdentifier($table),
            implode(', ', $columns),
            implode(', ', array_fill(0, \count($columns), '?')),
            implode(', ', $updates),
        );

        $affected = self::affectedRows(
            $this->execute($sql, array_values($data), $types),
        );
        if ($affected === 1) {
            return [
                'action' => 'insert',
                'id' => $this->lastInsertId(),
            ];
        }
        return [
            'action' => 'update',
            'updated' => $affected > 0,
        ];
    }

    /**
     * Converts an affected row count to an integer.
     *
     * @param int|numeric-string $count
     *
     * @throws \OverflowException
     */
    private static function affectedRows(int|string $count): int
    {
        if (\is_int($count)) {
            return $count;
        }

        $value = (int)$count;

        if ((string)$value !== $count) {
            throw new \OverflowException(
                "Affected row count {$count} cannot be represented as an integer.",
            );
        }

        return $value;
    }

    /**
     * Returns the ID of the last inserted row.
     *
     * If the underlying driver does not support identity columns, null is
     * returned.
     */
    private function lastInsertId(): int|string|null
    {
        try {
            return $this->connection->lastInsertId();
        } catch (DriverException) {
            return null;
        }
    }
}
