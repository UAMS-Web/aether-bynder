<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Tests\TestCase;

pest()->extend(TestCase::class)->in('Integration');

// The API client's test helpers, declared once for every worker
require_once __DIR__.'/Integration/Api/helpers.php';
