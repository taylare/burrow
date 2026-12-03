<?php

declare(strict_types=1);

namespace Burrow\Core;

use RuntimeException;

/**
 * Thrown from a controller to stop and show an error page with a given
 * status, e.g. throw new HttpException(404, 'Book not found').
 */
final class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message, $status);
    }
}
