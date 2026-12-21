<?php

/**
 * Which post an id belongs to.
 */

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\MigrationApi\REST;

use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /ids/<id>`: says whether an id is a post, a revision, or neither.
 *
 * Settings on the source sites name posts by id, and some of those ids are
 * revision ids rather than post ids (#229). A revision is never served as a
 * record, so a consumer holding one has no way to learn which post it belongs
 * to. This route answers that one question and nothing else about the row.
 *
 * Every answer is a `200` whose `kind` says which case it is, including an id
 * with no row. A `404` would also be what a deployment without this route
 * answers (`rest_no_route`), so a caller matching on status alone could read
 * "this plugin is too old" as "this id was deleted".
 */
final class IdsController extends Controller
{
    /**
     * The post type WordPress stores revisions and autosaves under.
     */
    private const REVISION_TYPE = 'revision';

    /**
     * Register routes.
     */
    public function registerRoutes(): void
    {
        $this->registerReadRoute(
            '/ids/(?P<id>[\d]+)',
            [$this, 'show']
        );
    }

    /**
     * What one id is, and the post it belongs to.
     *
     * Read through `get_post()`, as `/posts/<type>/<id>` reads, so the site
     * switch applies and no SQL is written here. Nothing from the revision
     * itself is returned beyond its id: not its title, content, status or
     * dates, which would be serving revision content.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request  Incoming request.
     */
    public function show(WP_REST_Request $request): WP_REST_Response
    {
        /*
         * The path's id, not `$request['id']`: a request reads its query
         * string before its URL parameters, so `/ids/9876?id=1234` would
         * otherwise answer for 1234. `get_post(0)` falls back to the global
         * post, so an id of 0 is never passed to it.
         */
        $urlId = $request->get_url_params()['id'] ?? null;
        $id = is_numeric($urlId) ? (int) $urlId : 0;
        $row = $id > 0 ? get_post($id) : null;

        if (! $row instanceof WP_Post) {
            return self::answer($id, 'missing', null);
        }

        if ($row->post_type !== self::REVISION_TYPE) {
            return self::answer($id, 'post', $row);
        }

        /*
         * A revision whose parent row is gone, that names no parent, or whose
         * parent is itself a revision is still a revision: `kind` says so and
         * `post` is `null`, so the caller can tell it from an id with no row
         * at all. WordPress never stores a revision of a revision (the type
         * does not support revisions), so the last case is a hand-made row,
         * and naming it as "the post" would hand back another revision id.
         */
        $parentId = (int) $row->post_parent;
        $parent = $parentId > 0 ? get_post($parentId) : null;
        $owner = $parent instanceof WP_Post && $parent->post_type !== self::REVISION_TYPE ? $parent : null;

        return self::answer($id, 'revision', $owner);
    }

    /**
     * The response body.
     *
     * @param  'post'|'revision'|'missing'  $kind  What the id is.
     * @param  WP_Post|null  $post  The post the id belongs to, if any.
     */
    private static function answer(int $id, string $kind, ?WP_Post $post): WP_REST_Response
    {
        return new WP_REST_Response([
            'id' => $id,
            'kind' => $kind,
            'post' => $post instanceof WP_Post
                ? ['id' => $post->ID, 'type' => $post->post_type]
                : null,
        ]);
    }
}
