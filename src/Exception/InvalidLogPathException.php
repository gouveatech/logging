<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Exception;

use InvalidArgumentException;

/** The configured log directory or file name is unsafe or unusable. */
final class InvalidLogPathException extends InvalidArgumentException
{
}
