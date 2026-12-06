<?php

namespace App\Exceptions;

use RuntimeException;

final class AccessException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
