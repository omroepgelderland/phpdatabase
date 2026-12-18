# omroepgelderland/database

A small SQL-first wrapper for Doctrine DBAL. PHP 8.2+ and a driver for your database are required. The application owns the connection settings.

## Local installation

Extract this directory next to the consuming project. In that project run:

```sh
composer config repositories.gld-db path ../database
composer require 'omroepgelderland/database:@dev'
```

For a private Composer repository, use the version constraint matching your release instead.

```php
use Doctrine\DBAL\ArrayParameterType;
use OmroepGelderland\Database\Database;

// Supply database credentials from application configuration.
$db = Database::connect([
    'driver' => 'pdo_mysql',
    'host' => $host,
    'dbname' => $schema,
    'user' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'driverOptions' => [
        \PDO::ATTR_STRINGIFY_FETCHES => true,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_FOUND_ROWS => false,
    ],
]);

$ids = $db->selectColumn(
    'SELECT id FROM users WHERE active = ? ORDER BY id',
    [1],
    mapper: intval(...),
);

$users = $ids === [] ? [] : $db->selectMapped(
    'SELECT id, name FROM users WHERE id IN (?)',
    [$ids],
    User::fromDatabaseRow(...),
    [ArrayParameterType::INTEGER],
);
```

## Read types and upgrading

Set PDO::ATTR_STRINGIFY_FETCHES to true in driverOptions when creating the connection, as above. This setting also affects other readers sharing that connection. The wrapper does not change an injected connection. All raw field values must be strings or SQL NULL. If the driver delivers another type, including a stream, the read throws UnexpectedValueException. Use $db->connection directly for native values or stream-specific reads.

- selectSingle() returns ?string.
- selectRow() returns array<string, string|null>. Give expressions unique, nonnumeric column aliases. selectRowOrNull() may also return null for a missing row.
- selectRows() and iterateRows() return a list and a generator of those rows respectively.
- selectMapped() supplies each row to your factory and infers list<T> from its return type.
- selectColumn() returns list<string|null> with no mapper. Its optional mapper receives ?string and determines the result element type.

Strict comparisons with integers will change. Convert values in the consuming project where the column's meaning and range are known. Keep exact decimal amounts and oversized integer IDs as strings. intval(null) yields zero. For a known nullable integer column within PHP's integer range:

```php
$parentIds = $db->selectColumn(
    'SELECT parent_id FROM articles',
    mapper: static fn (?string $id): ?int => $id === null ? null : (int) $id,
);
```

## Contracts

Read methods take SQL, parameters and DBAL types. For selectMapped(), selectColumn() and iterateColumn() the mapper precedes types. Use named arguments to skip optional arguments. Use positional lists or named maps consistently.

| Method | Result |
| --- | --- |
| selectRow / selectSingle | First row / its first value. Throws NoResultException on zero rows. No uniqueness check. |
| selectRowOrNull | First row or null |
| selectRows / iterateRows | Associative rows as a list / generator |
| selectColumn / iterateColumn | First column as a list / generator, optionally mapped |
| executeMultiple / insertMultiple | List of affected-row counts in execution order |
| selectMapped | List of callback results, one per associative row |
| exists | Whether a row was returned. Use SELECT 1 FROM ... WHERE ... LIMIT 1. SELECT COUNT(*) always produces a row without grouping. |
| execute / insert / update / delete | Driver affected-row count (int or numeric string) |
| transaction | Callback result. Callback receives the wrapper. Exceptions trigger rollback and propagate. |
| $db->connection | Original DBAL connection for query builders, lastInsertId and advanced operations |

Doctrine exceptions propagate unchanged. Catch Doctrine\DBAL\Exception\UniqueConstraintViolationException for duplicate keys. Catch OmroepGelderland\Database\NoResultException for missing required rows.

Only use trusted, application-defined table and column names. Bind data values. The DBAL write helpers accept SQL identifiers directly. Empty update/delete criteria are rejected. Use explicit SQL for intentional unfiltered writes and SQL expressions such as NOW(). Strings are data.

```php
$db->transaction(static function (Database $db) use ($id, $name): void {
    $db->update('users', ['name' => $name], ['id' => $id]);
    $db->insert('audit_log', ['user_id' => $id, 'event' => 'renamed']);
});

// MariaDB only, single table name without schema prefix.
// Only name changes on a primary or unique key conflict.
$db->upsert('users', ['id' => $id, 'name' => $name], ['name']);
```

upsert() accepts optional positional binding types in insertion order. It returns the driver's affected-row count. Connection options can change the count for unchanged records. Avoid inferring insert/update from it.

## Iterating a column

The generator starts the query on first iteration. It passes each first-column value, including null, to the optional mapper. The driver may still buffer rows. If you retain a generator after breaking out of a loop, release it with unset() when done so the result can be freed.

```php
foreach ($db->iterateColumn('SELECT id FROM users ORDER BY id', mapper: intval(...)) as $id) {
    // $id is an int.
}
```

## Reusing prepared statements

Each non-empty batch prepares one statement, binds every value again for each execution and returns a list of affected-row counts in input order. Empty batches return an empty list. Input can be an array or a generator. Only the result counts grow with the number of executions in the wrapper. Set PDO::ATTR_EMULATE_PREPARES to false in pdo_mysql driverOptions for native prepares where supported.

```php
$db->insertMultiple('users', [
    ['id' => 1, 'name' => 'Alice'],
    ['id' => 2, 'name' => 'Bob'],
], ['id' => \Doctrine\DBAL\ParameterType::INTEGER]);

$counts = $db->executeMultiple(
    'UPDATE users SET name = :name WHERE id = :id',
    [['name' => 'Eva', 'id' => 1], ['name' => 'Sam', 'id' => 2]],
    ['id' => \Doctrine\DBAL\ParameterType::INTEGER],
);
```

- For executeMultiple(), supply the same named keys or zero-based positional list on every execution. Types use the same keys. DBAL array-parameter expansion is unavailable with a fixed statement.
- For insertMultiple(), use trusted, unqualified table and column names. Rows must have identical column sets. Key order can vary. Specify types by column name or zero-based binding position (first row's column order).
- Batches stop at the first failure. Earlier writes may already be committed. To make a batch atomic on transactional tables, wrap the call in transaction():

```php
$counts = $db->transaction(
    static fn (Database $tx): array => $tx->insertMultiple('users', $rows),
);
```

## MySQL and MariaDB exceptions

Use Database::connect($params) as above to install the converter. An optional second argument accepts a DBAL Configuration. The factory clones that configuration and prepends the middleware. The existing constructor accepts a prebuilt connection unchanged. For externally managed connections, register OmroepGelderland\Database\Driver\MySQLExceptionMiddleware first in the DBAL middleware list before calling DriverManager::getConnection().

| Server error | OmroepGelderland\Database\Exception class |
| --- | --- |
| 1406 | DataTooLongException |
| 1264 | ValueOutOfRangeException |
| 1366 | IncorrectValueException |

Catch these before Doctrine\DBAL\Exception\DriverException. Each preserves the numeric code, SQLSTATE, query and original driver exception. Other errors follow DBAL's normal mapping, including UniqueConstraintViolationException for duplicate keys. Non-MySQL drivers keep their existing converters.

Enable strict SQL mode in the application database session for invalid writes to raise errors. The wrapper does not change SQL mode or convert warnings. The MariaDB integration tests enable strict mode on their own sessions.

## Development and testing

Run `composer install` from the project root. PHPUnit 10.5 discovers two suites through `phpunit.xml.dist`.

| Command | Scope | Dependencies |
| --- | --- | --- |
| `composer test:unit` | `tests/Unit/` | PHPUnit and DBAL test doubles. No database connection. |
| `composer test:integration` | `tests/Integration/` | In-memory SQLite and optionally a MariaDB test schema |
| `composer test` | Both PHPUnit suites | Same as integration |
| `composer analyse` | PHPStan level 9 on src and tests, including `tests/PHPStan/types.php` | No database connection |
| `composer check` | Both suites and PHPStan | Same as integration |

### Unit tests

Use unit tests for decisions made by the wrapper. Mock the DBAL connection and result to control returned rows, invalid values and exceptions. These tests cover mapping, result cleanup, no-row behaviour and guards on writes. They never execute SQL. The project's development dependencies still require pdo_sqlite at installation time.

### Integration tests

Use integration tests for SQL execution, PDO stringification, binding and array expansion, database exceptions, commits, rollbacks and MariaDB upserts. Each test opens its own connection and uses a temporary table. Shared cases live in DatabaseTestCase and run once per configured driver.

SQLite runs automatically. Without DB_PORT, PHPUnit marks the MariaDB cases as skipped. To enable them, install pdo_mysql, set DB_PASS securely in the environment and run:

```sh
DB_PORT=3306 DB_USER=tester DB_NAME=test composer test:integration
```

Use a dedicated local test schema on 127.0.0.1 with temporary table privileges. Do not use production credentials. When DB_PORT is set, connection errors fail the suite.

### Static type checks

The PHPStan assertions check inferred return types, including nullable columns and generic callbacks. They are analysed by PHPStan and are outside PHPUnit discovery.
