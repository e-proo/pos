<?php

namespace App\Models\Tokens;

/**
 * An already reserved value; rendering must not allocate a second number.
 */
final class Token_fixed extends Token
{
    public function __construct(private readonly string $id, string $value)
    {
        parent::__construct($value);
    }

    public function token_id(): string
    {
        return $this->id;
    }

    public function get_value(): string
    {
        return $this->value;
    }
}
