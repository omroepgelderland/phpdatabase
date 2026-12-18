<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\Unit;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;
use OmroepGelderland\Database\Driver\MySQLExceptionConverter;
use OmroepGelderland\Database\Driver\MySQLExceptionMiddleware;
use OmroepGelderland\Database\Exception\DataTooLongException;
use OmroepGelderland\Database\Exception\IncorrectValueException;
use OmroepGelderland\Database\Exception\ValueOutOfRangeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySQLExceptionConverterTest extends TestCase
{
    /** @return iterable<string, array{int, string, class-string<DriverException>}> */
    public static function errors(): iterable
    {
        yield 'oversized string' => [1406, '22001', DataTooLongException::class];
        yield 'numeric overflow' => [1264, '22003', ValueOutOfRangeException::class];
        yield 'incorrect integer' => [1366, '22007', IncorrectValueException::class];
    }

    /** @param class-string<DriverException> $expected */
    #[DataProvider('errors')]
    public function testConversionPreservesContext(int $code, string $state, string $expected): void
    {
        $fallback = $this->createMock(ExceptionConverter::class);
        $fallback->expects(self::never())->method('convert');
        $error = new class ('Invalid data', $state, $code) extends AbstractException {
        };
        $query = new Query('INSERT INTO examples (id) VALUES (?)', ['x'], []);
        $converted = (new MySQLExceptionConverter($fallback))->convert($error, $query);

        self::assertInstanceOf($expected, $converted);
        self::assertSame($code, $converted->getCode());
        self::assertSame($state, $converted->getSQLState());
        self::assertSame($error, $converted->getPrevious());
        self::assertSame($query, $converted->getQuery());
    }

    public function testOtherErrorsUseOriginalConverter(): void
    {
        $error = new class ('Other error', 'HY000', 9999) extends AbstractException {
        };
        $expected = new DriverException($error, null);
        $fallback = $this->createMock(ExceptionConverter::class);
        $fallback->expects(self::once())->method('convert')->with($error, null)->willReturn($expected);

        self::assertSame($expected, (new MySQLExceptionConverter($fallback))->convert($error, null));
    }

    public function testSQLiteDriverRemainsUnchanged(): void
    {
        $driver = new Driver();
        self::assertSame($driver, (new MySQLExceptionMiddleware())->wrap($driver));
    }
}
