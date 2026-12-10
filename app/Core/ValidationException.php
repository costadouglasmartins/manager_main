<?php

namespace App\Core;

/** Validation failure keyed by the submitted form control names. */
class ValidationException extends \InvalidArgumentException
{
    private array $errors;

    public function __construct(string $field, string $message)
    {
        parent::__construct($message);
        $this->errors = [$field => $message];
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
