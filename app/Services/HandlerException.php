<?php

namespace App\Services;

use RuntimeException;

/**
 * A buddy-system rule was not met; carries the HTTP status (422 with the request field it belongs to, or 409).
 */
class HandlerException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
