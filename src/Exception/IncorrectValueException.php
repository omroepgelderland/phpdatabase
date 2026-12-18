<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Exception;

use Doctrine\DBAL\Exception\DriverException;

final class IncorrectValueException extends DriverException
{
}
