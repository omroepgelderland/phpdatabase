<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Driver;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class MySQLExceptionMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractMySQLDriver) {
            return $driver;
        }

        return new class ($driver) extends AbstractDriverMiddleware {
            public function getExceptionConverter(): ExceptionConverter
            {
                return new MySQLExceptionConverter(parent::getExceptionConverter());
            }
        };
    }
}
