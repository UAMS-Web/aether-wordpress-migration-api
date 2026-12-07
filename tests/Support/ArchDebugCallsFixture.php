<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\MigrationApi\Tests\Support;

/**
 * Every call the shipped-code rule in `tests/Unit/ArchitectureTest.php`
 * forbids, in one class nothing ever instantiates or calls.
 *
 * The rule asserts an absence, and an `arch()` rule whose matcher cannot see a
 * name passes exactly as a clean tree does. `exit` and `eval` are language
 * constructs rather than functions, so whether the matcher sees them at all is
 * the question this fixture lets the control answer. No class in `includes/`
 * makes any of these calls, so the control needs a class of its own that does.
 */
final class ArchDebugCallsFixture
{
    /**
     * Never called: it exists to be read by the architecture test.
     */
    public static function calls(): void
    {
        var_dump(1);
        print_r(1);
        eval('return 1;');
    }

    /**
     * Never called: it exists to be read by the architecture test.
     */
    public static function exits(): never
    {
        exit(1);
    }
}
