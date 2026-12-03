<?php

namespace App\Tests\Session;

/**
 * Stands in for an entity serialized by the old code: untyped, so it can hold either kind of date, with private and
 * protected properties (serialized with NUL bytes in their names).
 */
class SerializationFixture
{
    protected mixed $label = 'fixture';

    public function __construct(private readonly mixed $value, public mixed $other = null)
    {
    }

    public function getValue(): mixed
    {
        return $this->value;
    }
}
