<?php

/**
 * The shared-secret authentication path.
 */

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\MigrationApi\Auth;

/*
 * `UAMSWP_MIGRATION_API_SECRET` is a constant, so its two states cannot coexist in
 * one process. Each test below declares which process it belongs to and skips in
 * the other — a skip is visible in the output, where a silently-inverted branch is
 * not. `composer test` runs both processes.
 */

const SECRET_HEADER = 'X-UAMSWP-Migration-Key';

/**
 * Dispatch an otherwise-anonymous request carrying a secret header.
 */
function requestWithSecret(?string $secret): WP_REST_Response
{
    wp_set_current_user(0);

    $request = new WP_REST_Request('GET', '/uamswp-migration/v1/');

    if ($secret !== null) {
        $request->set_header(SECRET_HEADER, $secret);
    }

    return rest_do_request($request);
}

/**
 * The secret this process was configured with.
 */
function configuredSecret(): string
{
    $secret = constant('UAMSWP_MIGRATION_API_SECRET');

    assert(is_string($secret), 'the test secret must be a string');

    return $secret;
}

// ── Process A: no secret configured ──────────────────────────────────────────

/*
 * The failure this guards against is a presented header being trusted because
 * something upstream went wrong — an unset constant read as an empty string, then
 * compared against an empty header. `Auth::secretMatches()` returns early on
 * `! defined()` for exactly that reason, and this is the only process in which
 * that branch is reachable.
 */
it('authorizes nothing when no secret is configured', function (): void {
    expect(requestWithSecret('any-value-at-all')->get_status())->toBe(401)
        ->and(requestWithSecret('')->get_status())->toBe(401)
        ->and(requestWithSecret(null)->get_status())->toBe(401);
})->skip(
    defined('UAMSWP_MIGRATION_API_SECRET'),
    'Runs in the process where no secret is configured.'
);

// ── Process B: secret configured ─────────────────────────────────────────────

/*
 * A secret defined as `''` is a third process, `EmptySecretTest.php`'s (D-098),
 * and one defined as a non-string a fourth, `NonStringSecretTest.php`'s (#138).
 * These skip in both: neither is a configured secret.
 */

it('admits a request carrying the correct secret, with no WordPress user', function (): void {
    expect(requestWithSecret(configuredSecret())->get_status())->toBe(200);
})->skip(
    ! defined('UAMSWP_MIGRATION_API_SECRET') || ! is_string(constant('UAMSWP_MIGRATION_API_SECRET')) || constant('UAMSWP_MIGRATION_API_SECRET') === '',
    'Runs in the process where a secret is configured.'
);

it('refuses a wrong, empty or absent secret even when one is configured', function (): void {
    $correct = configuredSecret();

    expect(requestWithSecret('wrong')->get_status())->toBe(401)
        ->and(requestWithSecret('')->get_status())->toBe(401)
        ->and(requestWithSecret(null)->get_status())->toBe(401)
        // A prefix or an extension must not pass. `hash_equals()` is length-aware,
        // but a hand-rolled `str_starts_with` refactor would not be.
        ->and(requestWithSecret(substr($correct, 0, -1))->get_status())->toBe(401)
        ->and(requestWithSecret($correct.'x')->get_status())->toBe(401);
})->skip(
    ! defined('UAMSWP_MIGRATION_API_SECRET') || ! is_string(constant('UAMSWP_MIGRATION_API_SECRET')) || constant('UAMSWP_MIGRATION_API_SECRET') === '',
    'Runs in the process where a secret is configured.'
);

// ── Process B: the secret as `rest_authentication_errors` reads it (#216) ─────

/*
 * `Auth::answerAuthenticationErrors()` has no `WP_REST_Request` to ask, so it
 * reads the header from `$_SERVER`, which `wp_magic_quotes()` has already
 * slashed by the time any REST request is authorized. The request path above
 * never sees that: core strips those slashes from `$_SERVER` before building
 * the request's headers. So these put the header where the filter reads it,
 * in the form WordPress leaves it there.
 *
 * The configured secret holds a quote and a backslash (`scripts/pest-suites.php`)
 * so that the slashed form differs from the secret. A plain secret would pass
 * with or without the unslash, and the first assertion below says so.
 */

/**
 * Put a credential where the filter reads it, slashed as WordPress leaves it,
 * on a route in this namespace, and return the filter's verdict.
 */
function filterVerdictForHeader(?string $headerAsSent): mixed
{
    $wp = $GLOBALS['wp'] ?? null;

    assert($wp instanceof WP, 'the suite boots WordPress, so the route is read from WP');

    $wp->query_vars['rest_route'] = '/uamswp-migration/v1/';

    if ($headerAsSent === null) {
        unset($_SERVER['HTTP_X_UAMSWP_MIGRATION_KEY']);
    } else {
        $_SERVER['HTTP_X_UAMSWP_MIGRATION_KEY'] = wp_slash($headerAsSent);
    }

    try {
        return Auth::answerAuthenticationErrors(null);
    } finally {
        unset($_SERVER['HTTP_X_UAMSWP_MIGRATION_KEY'], $wp->query_vars['rest_route']);
    }
}

it('accepts a secret holding a quote and a backslash from the slashed header', function (): void {
    $correct = configuredSecret();

    // The control: slashing changes this secret, so the filter is reading a
    // value that differs from the constant until it strips the slashes.
    expect(wp_slash($correct))->not->toBe($correct)
        ->and(filterVerdictForHeader($correct))->toBeTrue();
})->skip(
    ! defined('UAMSWP_MIGRATION_API_SECRET') || ! is_string(constant('UAMSWP_MIGRATION_API_SECRET')) || constant('UAMSWP_MIGRATION_API_SECRET') === '',
    'Runs in the process where a secret is configured.'
);

it('still reports nothing for a wrong, empty, absent or doubly slashed secret', function (): void {
    $correct = configuredSecret();

    expect(filterVerdictForHeader('wrong'))->toBeNull()
        ->and(filterVerdictForHeader(''))->toBeNull()
        ->and(filterVerdictForHeader(null))->toBeNull()
        ->and(filterVerdictForHeader(substr($correct, 0, -1)))->toBeNull()
        // Sent already slashed, the header is slashed again on arrival and
        // stripped once: it must not match. Stripping twice would accept it.
        ->and(filterVerdictForHeader(wp_slash($correct)))->toBeNull();
})->skip(
    ! defined('UAMSWP_MIGRATION_API_SECRET') || ! is_string(constant('UAMSWP_MIGRATION_API_SECRET')) || constant('UAMSWP_MIGRATION_API_SECRET') === '',
    'Runs in the process where a secret is configured.'
);
