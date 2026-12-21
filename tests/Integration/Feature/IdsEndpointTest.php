<?php

/**
 * `GET /ids/<id>`: which post an id belongs to (#229).
 */

declare(strict_types=1);

/**
 * Dispatch a GET against `/ids/<id>`, optionally scoped to a site.
 */
function idsGet(int $id, ?int $site = null): WP_REST_Response
{
    $request = new WP_REST_Request('GET', '/uamswp-migration/v1/ids/'.$id);

    if ($site !== null) {
        $request->set_param('site', $site);
    }

    return rest_do_request($request);
}

/**
 * Create a post of the given type and edit it once, so WordPress stores a real
 * revision, and return both ids.
 *
 * The revision is read back through `wp_get_post_revisions()` rather than
 * assumed, and its absence fails here: without that positive control every
 * revision test below could pass against a row that was never a revision.
 *
 * @return array{post: int, revision: int}
 */
function makeRevisedPost(string $type = 'page'): array
{
    $post = makePost(['post_type' => $type, 'post_title' => 'Original title', 'post_content' => 'First body']);

    wp_update_post(['ID' => $post, 'post_title' => 'Revised title', 'post_content' => 'Second body']);

    $revisions = wp_get_post_revisions($post);

    assert($revisions !== [], "WordPress stored no revision for {$type} {$post}");

    $revision = array_key_first($revisions);

    assert(is_int($revision), 'the revision list was not keyed by id');
    assert(get_post_type($revision) === 'revision', "row {$revision} is not a revision");

    return ['post' => $post, 'revision' => $revision];
}

beforeEach(function (): void {
    actAsSuperAdmin();
});

it('answers a revision id with the id and type of the post it belongs to', function (): void {
    ['post' => $post, 'revision' => $revision] = makeRevisedPost('page');

    $response = idsGet($revision);

    expect($response->get_status())->toBe(200)
        ->and($response->get_data())->toBe([
            'id' => $revision,
            'kind' => 'revision',
            'post' => ['id' => $post, 'type' => 'page'],
        ]);
});

it('answers a post id as a post, naming itself', function (): void {
    $post = makePost(['post_type' => 'post']);

    expect(idsGet($post)->get_data())->toBe([
        'id' => $post,
        'kind' => 'post',
        'post' => ['id' => $post, 'type' => 'post'],
    ]);
});

it('answers an id with no row as missing, not as an error', function (): void {
    /*
     * A `200`, so it cannot be mistaken for the `404` a deployment without
     * this route gives (`rest_no_route`). The id is past the highest one in
     * the table, and the control below shows the table has rows to be past.
     */
    $highest = makePost();
    $absent = $highest + 1000;

    expect(get_post($absent))->toBeNull()
        ->and(idsGet($highest)->get_data())->toMatchArray(['kind' => 'post']);

    $response = idsGet($absent);

    expect($response->get_status())->toBe(200)
        ->and($response->get_data())->toBe(['id' => $absent, 'kind' => 'missing', 'post' => null]);
});

it('answers a revision with no parent as a revision with no post', function (): void {
    // Told apart from `missing`: the row exists and is a revision; only the
    // post it belonged to is gone.
    $orphan = wp_insert_post([
        'post_type' => 'revision',
        'post_status' => 'inherit',
        'post_parent' => 0,
        'post_title' => 'Orphaned revision',
    ]);

    assert($orphan > 0, 'the orphaned revision row was not created');

    expect(idsGet($orphan)->get_data())->toBe(['id' => $orphan, 'kind' => 'revision', 'post' => null]);
});

it('names no post for a revision whose parent is itself a revision', function (): void {
    ['revision' => $revision] = makeRevisedPost('page');

    // WordPress never stores this; only a hand-made row can name a revision as
    // its parent, and answering with it would hand back another revision id.
    $nested = wp_insert_post([
        'post_type' => 'revision',
        'post_status' => 'inherit',
        'post_parent' => $revision,
        'post_title' => 'Revision of a revision',
    ]);

    assert($nested > 0, 'the nested revision row was not created');

    expect(idsGet($nested)->get_data())->toBe(['id' => $nested, 'kind' => 'revision', 'post' => null]);
});

it('never answers with the global post', function (): void {
    /*
     * `get_post(0)` returns `$GLOBALS['post']`. With a global set, an id of 0
     * and a revision naming no parent must still name no post.
     */
    $global = makePost();
    $orphan = wp_insert_post(['post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 0]);

    assert($orphan > 0, 'the orphaned revision row was not created');

    $GLOBALS['post'] = get_post($global);

    try {
        expect(get_post(0))->toBeInstanceOf(WP_Post::class)
            ->and(idsGet(0)->get_data())->toBe(['id' => 0, 'kind' => 'missing', 'post' => null])
            ->and(idsGet($orphan)->get_data())->toBe(['id' => $orphan, 'kind' => 'revision', 'post' => null]);
    } finally {
        unset($GLOBALS['post']);
    }
});

it('answers for the id in the path, not a query parameter of the same name', function (): void {
    ['post' => $post, 'revision' => $revision] = makeRevisedPost('page');
    $other = makePost();

    $request = new WP_REST_Request('GET', '/uamswp-migration/v1/ids/'.$revision);
    $request->set_query_params(['id' => (string) $other]);

    expect(rest_do_request($request)->get_data())->toBe([
        'id' => $revision,
        'kind' => 'revision',
        'post' => ['id' => $post, 'type' => 'page'],
    ]);
});

it('answers for a post type this deployment does not serve', function (): void {
    $cache = makePost(['post_type' => 'oembed_cache']);

    expect(idsGet($cache)->get_data())->toBe([
        'id' => $cache,
        'kind' => 'post',
        'post' => ['id' => $cache, 'type' => 'oembed_cache'],
    ]);
});

it('carries nothing from the revision beyond its id', function (): void {
    ['revision' => $revision] = makeRevisedPost('page');

    $data = idsGet($revision)->get_data();
    $json = wp_json_encode($data);

    assert(is_array($data), 'the lookup did not answer with an object');

    expect(array_keys($data))->toBe(['id', 'kind', 'post'])
        ->and(is_array($data['post']) ? array_keys($data['post']) : null)->toBe(['id', 'type'])
        ->and($json)->toBeString()
        ->and($json)->not->toContain('Revised title')
        ->and($json)->not->toContain('Second body')
        ->and($json)->not->toContain('inherit');
});

it('reads the site named by `site`', function (): void {
    $site = makeSite();

    switch_to_blog($site);

    try {
        ['post' => $post, 'revision' => $revision] = makeRevisedPost('page');
    } finally {
        restore_current_blog();
    }

    expect(idsGet($revision, $site)->get_data())->toBe([
        'id' => $revision,
        'kind' => 'revision',
        'post' => ['id' => $post, 'type' => 'page'],
    ]);
});

it('refuses an anonymous caller', function (): void {
    ['revision' => $revision] = makeRevisedPost('page');

    wp_set_current_user(0);

    $response = idsGet($revision);

    expect($response->get_status())->toBe(401)
        ->and(errorCode($response))->toBe('uamswp_migration_api_unauthorized');
});

it('lists the route in the namespace index', function (): void {
    $index = rest_do_request(new WP_REST_Request('GET', '/uamswp-migration/v1/'));

    expect(payload($index, 'endpoints', 'ids'))->toBe(['single' => '/ids/<id>', 'params' => []]);
});
