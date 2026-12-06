<?php

namespace App\Exceptions;

use RuntimeException;

final class SetupException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
