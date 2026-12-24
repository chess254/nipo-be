<?php

namespace App\Exceptions;

use Exception;

/**
 * Domain error rendered as a JSON {"message": ...} response with the
 * given HTTP status code. Throw from services/controllers instead of
 * using abort() so API errors stay consistent.
 */
class ApiException extends Exception
{
    public function __construct(
        public readonly int $statusCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message = 'Forbidden'): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self(404, $message);
    }

    public static function unprocessable(string $message): self
    {
        return new self(422, $message);
    }
}
