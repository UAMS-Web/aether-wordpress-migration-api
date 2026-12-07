<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\MigrationApi\Tests\Support\ArchDebugCallsFixture;

/*
 * Architecture rules over the shipped classes (#176).
 *
 * One rule, and a control for every name it forbids. The rule asserts an
 * absence, so a matcher that cannot see a name, or a namespace that resolves
 * to no file, passes exactly as a clean tree does. The control asserts the
 * same matcher finds each name in a fixture that makes the call.
 *
 * `die` is not listed: Pint's `no_alias_language_construct_call` rewrites it
 * to `exit` in every file it formats, so `exit` covers both spellings.
 *
 * The bound, stated because the rule cannot: Pest resolves the namespace
 * through Composer's PSR-4 map, which points it at `includes/` alone. The main
 * plugin file (whose `ABSPATH` guard is an intended `exit`) and `config/` are
 * not classes under that map and are not read. And `arch()` reads direct calls
 * only: a function name built in a string and called dynamically is not seen.
 */

arch('shipped classes call no debug output, eval or exit', function (): void {
    expect('UAMSWeb\Aether\WordPressImporter\MigrationApi')
        ->not->toUse(['var_dump', 'print_r', 'eval', 'exit'])
        ->ignoring('UAMSWeb\Aether\WordPressImporter\MigrationApi\Tests');
});

arch('the matcher sees each forbidden call where one is made', function (): void {
    expect(ArchDebugCallsFixture::class)
        ->toUse(['var_dump', 'print_r', 'eval', 'exit']);
});
