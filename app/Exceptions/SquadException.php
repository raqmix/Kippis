<?php

namespace App\Exceptions;

/** A refused squad action that carries its own API error code and status. */
class SquadException extends \DomainException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
