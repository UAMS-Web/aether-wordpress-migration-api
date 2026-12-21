<?php

/**
 * Base REST controller.
 */

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\MigrationApi\REST;

use UAMSWeb\Aether\WordPressImporter\MigrationApi\Auth;
use UAMSWeb\Aether\WordPressImporter\MigrationApi\Site;
use WP_Error;
use WP_REST_Request;

use const UAMSWeb\Aether\WordPressImporter\MigrationApi\REST_NAMESPACE;

/**
 * Shared plumbing for every controller in this namespace.
 *
 * Subclasses declare routes; authentication and the `site` parameter are wired
 * here so no route can accidentally ship without them.
 */
abstract class Controller
{
    /**
     * Register this controller's routes.
     */
    abstract public function registerRoutes(): void;

    /**
     * The REST namespace every route lives under.
     *
     * @return non-falsy-string
     */
    protected function namespace(): string
    {
        return REST_NAMESPACE;
    }

    /**
     * Permission callback applied to every route.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request  Incoming request.
     * @return true|WP_Error
     */
    public function authorize(WP_REST_Request $request): bool|WP_Error
    {
        return Auth::authorize($request);
    }

    /**
     * Register a read-only route with auth and the site parameter attached.
     *
     * @param  non-falsy-string  $route  Route pattern, relative to the namespace.
     * @param  callable  $handler  Request handler.
     * @param  array<string, array<string,mixed>>  $args  Additional parameter definitions.
     */
    protected function registerReadRoute(
        string $route,
        callable $handler,
        array $args = [],
    ): void {
        register_rest_route(
            $this->namespace(),
            $route,
            [
                [
                    'methods' => 'GET',
                    'callback' => $handler,
                    'permission_callback' => [$this, 'authorize'],
                    'args' => array_merge(
                        ['site' => Site::param()],
                        $args
                    ),
                ],
            ]
        );
    }

    /*
     * Request narrowing, shared by every controller rather than copied into
     * each. `WP_REST_Request::offsetGet()` hands back `mixed` whatever the
     * route pattern promised, so each of these turns an unusable value into
     * one that fails downstream rather than a plausible one.
     */

    /**
     * A path parameter as a string: the `<type>` or `<taxonomy>` in the route.
     *
     * Read from the URL parameters alone. `$request[$key]` reads the query
     * string first, so `/posts/page/4?type=post` would otherwise serve a
     * `post` through the `page` route (#231). The route regex already
     * constrains the value, but a request object hands back `mixed` and the
     * analyzer is right not to take the pattern's word for it. An unusable
     * value becomes the empty string, which fails every check downstream
     * rather than being coerced into a plausible one.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request  Incoming request.
     */
    protected static function pathString(WP_REST_Request $request, string $key): string
    {
        $value = $request->get_url_params()[$key] ?? null;

        return \is_string($value) ? $value : '';
    }

    /**
     * A path parameter as an integer: the `<id>` in the route.
     *
     * From the URL parameters alone, for the reason `pathString()` gives:
     * `/posts/page/4?id=5` would otherwise serve record 5 (#231).
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request  Incoming request.
     */
    protected static function pathInt(WP_REST_Request $request, string $key): int
    {
        $value = $request->get_url_params()[$key] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * A query parameter as an integer, such as `site`.
     *
     * Reads `$request[$key]`, which takes the query string before the URL
     * parameters, so it is never used for a parameter in the route's path:
     * that is `pathInt()`.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request  Incoming request.
     */
    protected static function intParam(WP_REST_Request $request, string $key): int
    {
        $value = $request[$key];

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * A request parameter as a list of positive integers.
     *
     * @return list<int>
     */
    protected static function intList(mixed $value): array
    {
        if (! \is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $item) {
            $id = is_numeric($item) ? (int) $item : 0;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
