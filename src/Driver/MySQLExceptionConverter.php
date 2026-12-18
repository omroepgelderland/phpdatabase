<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Driver;

use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;
use OmroepGelderland\Database\Exception\DataTooLongException;
use OmroepGelderland\Database\Exception\IncorrectValueException;
use OmroepGelderland\Database\Exception\ValueOutOfRangeException;

final class MySQLExceptionConverter implements ExceptionConverter
{
    public function __construct(private readonly ExceptionConverter $fallback)
    {
    }

    public function convert(Exception $exception, ?Query $query): DriverException
    {
        return match ($exception->getCode()) {
            1264 => new ValueOutOfRangeException($exception, $query),
            1366 => new IncorrectValueException($exception, $query),
            1406 => new DataTooLongException($exception, $query),
            default => $this->fallback->convert($exception, $query),
        };
    }
}
