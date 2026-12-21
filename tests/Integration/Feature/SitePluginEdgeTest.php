<?php

/**
 * The site switch and the plugin bootstrap, past the paths the endpoint tests take.
 */

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\MigrationApi\Admin\TokenPage;
use UAMSWeb\Aether\WordPressImporter\MigrationApi\Auth;
use UAMSWeb\Aether\WordPressImporter\MigrationApi\Plugin;
use UAMSWeb\Aether\WordPressImporter\MigrationApi\REST\IndexController;
use UAMSWeb\Aether\WordPressImporter\MigrationApi\Site;

/*
 * Pins the branches of `Site` and `Plugin` that the endpoint tests never reach
 * (#363): a site parameter that is not a positive integer, a request another
 * filter has already answered, the `rest_post_dispatch` callbacks, and the
 * bootstrap itself.
 *
 * `Plugin::boot()` and `Site::register()` run while the suite boots, before
 * coverage collection starts, so a test that measures them boots a second
 * instance. Every callback that boot adds is a static method except the new
 * instance's `registerRoutes`, so adding them again changes nothing, and that
 * one is removed afterwards.
 */

/**
 * Dispatch the index route as a super admin with a raw site parameter.
 */
function siteEdgeIndex(mixed $site = null): WP_REST_Response
{
    $request = new WP_REST_Request('GET', '/uamswp-migration/v1/');

    if ($site !== null) {
        $request->set_param('site', $site);
    }

    return rest_do_request($request);
}

/**
 * How many callbacks a hook holds, across every priority.
 */
function siteEdgeCallbackCount(string $hook): int
{
    $count = 0;

    foreach (siteEdgeHook($hook) as $callbacks) {
        $count += is_array($callbacks) ? count($callbacks) : 0;
    }

    return $count;
}

/**
 * A hook's callbacks, keyed by priority.
 *
 * @return array<mixed>
 */
function siteEdgeHook(string $hook): array
{
    $hooks = $GLOBALS['wp_filter'] ?? null;
    $registered = is_array($hooks) ? ($hooks[$hook] ?? null) : null;

    return $registered instanceof WP_Hook ? $registered->callbacks : [];
}

/**
 * Where a hook holds one callback: each `[priority, accepted_args]` pair.
 *
 * @param  array{0: class-string, 1: string}  $callback
 * @return list<array{0: int, 1: mixed}>
 */
function siteEdgeRegistrations(string $hook, array $callback): array
{
    $found = [];

    foreach (siteEdgeHook($hook) as $priority => $callbacks) {
        foreach (is_array($callbacks) ? $callbacks : [] as $entry) {
            if (is_array($entry) && ($entry['function'] ?? null) === $callback) {
                $found[] = [(int) $priority, $entry['accepted_args'] ?? null];
            }
        }
    }

    return $found;
}

/**
 * Take one callback off a hook at every priority it holds.
 *
 * @param  array{0: class-string, 1: string}  $callback
 */
function siteEdgeUnhook(string $hook, array $callback): void
{
    foreach (siteEdgeRegistrations($hook, $callback) as [$priority]) {
        remove_filter($hook, $callback, $priority);
    }
}

/**
 * The ACF object whose `initialize()` is hooked on `rest_pre_dispatch`, if any.
 */
function siteEdgeAcfRestApi(): ?ACF_Rest_Api
{
    $callbacks = siteEdgeHook('rest_pre_dispatch')[10] ?? null;

    foreach (is_array($callbacks) ? $callbacks : [] as $callback) {
        $function = is_array($callback) ? ($callback['function'] ?? null) : null;

        if (is_array($function) && ($function[0] ?? null) instanceof ACF_Rest_Api) {
            return $function[0];
        }
    }

    return null;
}

beforeEach(function (): void {
    actAsSuperAdmin();
});

describe('Site', function (): void {
    it('refuses a site parameter that is not a positive integer', function (string|int $site): void {
        // The control: a real blog id is served.
        expect(siteEdgeIndex(get_current_blog_id())->get_status())->toBe(200);

        $response = siteEdgeIndex($site);

        expect($response->get_status())->toBe(400)
            ->and(errorCode($response))->toBe('uamswp_migration_api_invalid_site');
    })->with([
        'not a number' => ['abc'],
        'negative' => [-3],
        'zero as a string' => ['0'],
    ])->skip(! is_multisite(), networkOnly('a single site refuses every `?site=` before reading its value'));

    it('passes on an answer another filter gave first, without switching', function (): void {
        $original = get_current_blog_id();
        $second = makeSite();
        $ran = 0;

        $answer = static function () use (&$ran): WP_Error {
            $ran++;

            return new WP_Error('earlier_filter', 'Answered before the site switch.', ['status' => 418]);
        };

        // The control: the same request without the earlier answer is served by
        // the second site.
        expect(payload(siteEdgeIndex($second), 'site', 'id'))->toBe($second);

        // ACF PRO's `ACF_Rest_Api::initialize()` is hooked here at priority 10,
        // ahead of the switch, and returns null whatever it was given, so it
        // discards an earlier answer before the switch sees one. It is taken
        // off for this request and put back.
        $acf = siteEdgeAcfRestApi();

        if ($acf instanceof ACF_Rest_Api) {
            remove_filter('rest_pre_dispatch', [$acf, 'initialize'], 10);
        }

        add_filter('rest_pre_dispatch', $answer, 5);

        // Which site is current between the switch (10) and the restore that
        // follows a short-circuit (`PHP_INT_MAX`).
        $during = null;
        $probe = static function (mixed $result) use (&$during): mixed {
            $during = get_current_blog_id();

            return $result;
        };
        add_filter('rest_pre_dispatch', $probe, 12);

        try {
            $response = siteEdgeIndex($second);
        } finally {
            remove_filter('rest_pre_dispatch', $answer, 5);
            remove_filter('rest_pre_dispatch', $probe, 12);

            if ($acf instanceof ACF_Rest_Api) {
                add_filter('rest_pre_dispatch', [$acf, 'initialize'], 10, 3);
            }
        }

        expect($ran)->toBe(1)
            ->and($during)->toBe($original)
            ->and(errorCode($response))->toBe('earlier_filter')
            ->and(Site::isSwitched())->toBeFalse()
            ->and(get_current_blog_id())->toBe($original);
    });

    it('registers each callback at its priority, taking all three arguments', function (): void {
        // Each callback reads all three arguments it is declared with, and
        // `WP_Hook` passes no more than `accepted_args`, so the count is part
        // of the registration, beside the order the priorities set.
        $expected = [
            ['rest_pre_dispatch', 'switchForRequest', 10],
            ['rest_pre_dispatch', 'restoreIfShortCircuited', PHP_INT_MAX],
            ['rest_request_after_callbacks', 'restoreAfterCallbacks', PHP_INT_MAX],
            ['rest_request_after_callbacks', 'stampAfterCallbacks', PHP_INT_MAX],
            ['rest_post_dispatch', 'stampAfterRequest', 9],
            ['rest_post_dispatch', 'restoreAfterRequest', 10],
        ];

        foreach ($expected as [$hook, $method]) {
            siteEdgeUnhook($hook, [Site::class, $method]);
        }

        // The control: nothing is left for the registration to be confused with.
        expect(siteEdgeRegistrations('rest_pre_dispatch', [Site::class, 'switchForRequest']))->toBe([]);

        Site::register();

        foreach ($expected as [$hook, $method, $priority]) {
            expect(siteEdgeRegistrations($hook, [Site::class, $method]))->toBe([[$priority, 3]], $hook.' '.$method);
        }
    });

    it('leaves a request outside its namespace alone, whatever its site parameter', function (): void {
        $outside = new WP_REST_Request('GET', '/wp/v2/types');
        $outside->set_param('site', 'abc');

        // The control: the same parameter on this namespace is refused.
        expect(siteEdgeIndex('abc')->get_status())->toBe(400);

        $response = rest_do_request($outside);

        expect($response->get_status())->toBe(200)
            ->and(Site::isSwitched())->toBeFalse();
    });

    it('treats an empty site parameter as no site parameter', function (): void {
        $response = siteEdgeIndex('');

        expect($response->get_status())->toBe(200)
            ->and(payload($response, 'site', 'id'))->toBe(get_current_blog_id());
    });

    it('reads a site id sent as a string, as a query string sends it', function (): void {
        $second = makeSite();

        $response = siteEdgeIndex((string) $second);

        expect($response->get_status())->toBe(200)
            ->and(payload($response, 'site', 'id'))->toBe($second)
            ->and($response->get_headers()[Site::SITE_HEADER] ?? null)->toBe((string) $second);
    })->skip(! is_multisite(), networkOnly('a single site refuses every `?site=` before reading its value'));

    it('declares the site parameter on each route as a positive integer blog id', function (): void {
        $routes = rest_get_server()->get_routes('uamswp-migration/v1');
        $route = $routes['/uamswp-migration/v1/options'] ?? null;
        $endpoint = is_array($route) ? ($route[0] ?? null) : null;
        $args = is_array($endpoint) && is_array($endpoint['args'] ?? null) ? $endpoint['args'] : [];

        expect($args['site'] ?? null)->toBe([
            'description' => 'Blog id to read, for network installs. Defaults to the site handling the request.',
            'type' => 'integer',
            'minimum' => 1,
            'sanitize_callback' => 'absint',
        ]);
    });

    it('stamps the answering site and restores on rest_post_dispatch', function (): void {
        $original = get_current_blog_id();
        $second = makeSite();

        $request = new WP_REST_Request('GET', '/uamswp-migration/v1/');
        $request->set_param('site', $second);

        // `rest_do_request()` never applies `rest_post_dispatch`, so the filter
        // is applied here as `WP_REST_Server::serve_request()` applies it, with
        // the switch made by the request still in place.
        rest_get_server()->dispatch($request);

        $switchedBefore = Site::isSwitched() || get_current_blog_id() !== $original;

        switch_to_blog($second);
        $reflection = new ReflectionProperty(Site::class, 'switched');
        $reflection->setValue(null, true);

        $response = apply_filters('rest_post_dispatch', new WP_REST_Response([]), rest_get_server(), $request);

        // The control: a route outside this namespace is not stamped.
        $outside = apply_filters('rest_post_dispatch', new WP_REST_Response([]), rest_get_server(), new WP_REST_Request('GET', '/wp/v2/posts'));

        assert($response instanceof WP_REST_Response && $outside instanceof WP_REST_Response);

        expect($switchedBefore)->toBeFalse()
            ->and($response->get_headers()[Site::SITE_HEADER] ?? null)->toBe((string) $second)
            ->and($outside->get_headers())->not->toHaveKey(Site::SITE_HEADER)
            ->and(Site::isSwitched())->toBeFalse()
            ->and(get_current_blog_id())->toBe($original);
    });
});

describe('Plugin', function (): void {
    it('returns one shared instance, and booting it again adds nothing', function (): void {
        $instance = Plugin::instance();

        expect(Plugin::instance())->toBe($instance);

        $before = siteEdgeCallbackCount('rest_api_init');
        $instance->boot();

        expect(siteEdgeCallbackCount('rest_api_init'))->toBe($before);
    });

    it('wires the site switch ahead of the auth gate when it boots', function (): void {
        $fresh = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();

        // Taken off first, so what the fresh boot adds is all that is read.
        siteEdgeUnhook('rest_pre_dispatch', [Auth::class, 'guardNamespace']);
        siteEdgeUnhook('rest_authentication_errors', [Auth::class, 'answerAuthenticationErrors']);
        siteEdgeUnhook('network_admin_menu', [TokenPage::class, 'addPage']);
        siteEdgeUnhook('admin_menu', [TokenPage::class, 'addPage']);
        siteEdgeUnhook('shutdown', [Site::class, 'restore']);

        $before = siteEdgeCallbackCount('rest_api_init');

        $fresh->boot();

        try {
            // The control for the test above: a fresh instance does add its own
            // route registration, so the count can move.
            expect(siteEdgeCallbackCount('rest_api_init'))->toBe($before + 1)
                ->and(has_filter('rest_pre_dispatch', [Site::class, 'switchForRequest']))->toBe(10)
                ->and(has_filter('rest_pre_dispatch', [Auth::class, 'guardNamespace']))->toBe(11)
                ->and(has_filter('rest_pre_dispatch', [Site::class, 'restoreIfShortCircuited']))->toBe(PHP_INT_MAX)
                ->and(has_filter('rest_post_dispatch', [Site::class, 'stampAfterRequest']))->toBe(9)
                ->and(has_filter('rest_post_dispatch', [Site::class, 'restoreAfterRequest']))->toBe(10)
                ->and(siteEdgeRegistrations('rest_pre_dispatch', [Auth::class, 'guardNamespace']))->toBe([[11, 3]])
                ->and(siteEdgeRegistrations('rest_authentication_errors', [Auth::class, 'answerAuthenticationErrors']))->toBe([[10, 1]])
                ->and(siteEdgeRegistrations(is_multisite() ? 'network_admin_menu' : 'admin_menu', [TokenPage::class, 'addPage']))->toBe([[10, 1]])
                ->and(siteEdgeRegistrations('shutdown', [Site::class, 'restore']))->toBe([[0, 1]]);
        } finally {
            remove_action('rest_api_init', [$fresh, 'registerRoutes']);
        }

        expect(siteEdgeCallbackCount('rest_api_init'))->toBe($before);
    });

    it('boots once, so a second boot puts back nothing taken off since', function (): void {
        $fresh = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();

        $fresh->boot();

        try {
            remove_action('shutdown', [Site::class, 'restore'], 0);

            // The control: the removal took.
            expect(has_action('shutdown', [Site::class, 'restore']))->toBeFalse();

            $fresh->boot();

            expect(has_action('shutdown', [Site::class, 'restore']))->toBeFalse();
        } finally {
            remove_action('rest_api_init', [$fresh, 'registerRoutes']);
        }
    });

    it('registers a route from every controller, asking the filter once', function (): void {
        $fresh = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        $asked = 0;
        $count = static function (mixed $controllers) use (&$asked): mixed {
            $asked++;

            return $controllers;
        };

        // A server no `rest_api_init` has run on, so every route on it is the
        // fresh instance's.
        $server = new WP_REST_Server;
        $GLOBALS['wp_rest_server'] = $server;

        add_filter('uamswp_migration_api_controllers', $count);

        try {
            $fresh->registerRoutes();

            // Read before the second call, which takes the controllers the
            // first one kept, so these are the routes the first call made.
            $routes = array_keys($server->get_routes('uamswp-migration/v1'));

            $fresh->registerRoutes();
        } finally {
            remove_filter('uamswp_migration_api_controllers', $count);
        }

        $served = static fn (string $prefix): bool => array_filter($routes, static fn (string $route): bool => str_starts_with($route, $prefix)) !== [];

        expect($asked)->toBe(1)
            ->and($routes)->toContain('/uamswp-migration/v1/');

        foreach (['authors', 'sites', 'forms/gravity', 'ids/', 'options', 'posts/', 'redirects/', 'terms/'] as $path) {
            expect($served('/uamswp-migration/v1/'.$path))->toBeTrue($path);
        }
    });

    it('keeps no controllers when the controllers filter returns something other than a list', function (): void {
        $only = new ReflectionMethod(Plugin::class, 'onlyControllers');
        $index = new IndexController;

        // The control: a list keeps its controllers and drops the rest, and
        // what it keeps is a list again, not the input's keys.
        expect($only->invoke(null, ['not a controller', $index]))->toBe([$index])
            ->and($only->invoke(null, 'not a list'))->toBe([]);
    });
});
