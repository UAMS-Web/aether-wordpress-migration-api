<?php

/**
 * The index lists the parameters each route registers (#243).
 */

declare(strict_types=1);

/**
 * The parameters the index lists for each collection route, keyed by path.
 *
 * @param  array<mixed>  $block  The `endpoints` block, or one nested inside it.
 * @return array<string, list<mixed>>
 */
function indexedParams(array $block): array
{
    $listed = [];
    $path = $block['collection'] ?? null;

    if (is_string($path)) {
        $params = $block['params'] ?? $block['collection_params'] ?? [];
        assert(is_array($params));
        $listed[$path] = array_values($params);
    }

    foreach ($block as $child) {
        if (is_array($child)) {
            $listed += indexedParams($child);
        }
    }

    return $listed;
}

it('lists every parameter each route registers', function (): void {
    actAsSuperAdmin();

    $endpoints = payload(rest_do_request(new WP_REST_Request('GET', '/uamswp-migration/v1/')), 'endpoints');
    assert(is_array($endpoints));
    $listed = indexedParams($endpoints);

    $registered = [];

    foreach (rest_get_server()->get_routes('uamswp-migration/v1') as $pattern => $handlers) {
        // The namespace root in both spellings is the index itself.
        if (rtrim($pattern, '/') === '/uamswp-migration/v1') {
            continue;
        }

        $path = preg_replace('#\(\?P<(\w+)>[^)]*\)#', '<$1>', substr($pattern, strlen('/uamswp-migration/v1')));
        assert(is_string($path) && is_array($handlers));
        $handler = $handlers[0] ?? null;
        assert(is_array($handler));
        $args = $handler['args'] ?? [];
        assert(is_array($args));

        // Every route takes `site`, so the index does not repeat it per route.
        $registered[$path] = array_values(array_diff(array_keys($args), ['site']));
    }

    // Both sides name the posts collection, so neither comparison is empty.
    expect($registered)->toHaveKey('/posts/<type>')
        ->and($listed)->toHaveKey('/posts/<type>');

    // A route the index does not list must register no parameter of its own.
    foreach ($registered as $path => $params) {
        expect($listed[$path] ?? [])->toEqualCanonicalizing($params, $path);
    }

    // And the index names no route that is not registered.
    expect(array_diff(array_keys($listed), array_keys($registered)))->toBe([]);
});
