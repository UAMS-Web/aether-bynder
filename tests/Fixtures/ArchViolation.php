<?php

declare(strict_types=1);

namespace UAMSWeb\AddonTemplate\Tests\Fixtures;

/**
 * A class that makes the call `tests/Unit/ArchitectureTest.php` forbids in `src/`.
 *
 * It exists so the rule's control has a known violation to see, and is never
 * loaded by the add-on.
 */
final class ArchViolation
{
    /**
     * Dump a value, which the architecture rule must be able to see.
     */
    public function dump(mixed $value): void
    {
        var_dump($value);
    }
}
