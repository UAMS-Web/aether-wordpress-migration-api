<?php

declare(strict_types=1);

/*
 * Holds `.github/workflows/ci.yml` and `local-ci.json` against each other.
 *
 * The two are hand-maintained mirrors with no shared source of truth: one is the
 * job list GitHub executes, the other the job list the shared local CI runner
 * (`.claude/skills/local-ci/local-ci.mjs`) executes (#366). They are not
 * byte-comparable, and local-ci.json carries local-only jobs with no
 * counterpart on a fresh-checkout runner, named in ciLocalOnlyJobs(). One
 * workflow job, ciCallJob(), calls the shared chain in UAMS-Web/uams-ci-workflows,
 * and the local runner runs the jobs of that chain one by one, named in
 * ciCalledJobs() (#49).
 *
 * What CAN be compared mechanically is compared here, because the alternative is
 * a mirror that drifts in silence. `.githooks/pre-commit` insists the two files
 * change together; this insists the parts that must agree still do.
 */

/**
 * The workflow source.
 */
function ciWorkflowSource(): string
{
    $path = \dirname(__DIR__, 2).'/.github/workflows/ci.yml';

    expect($path)->toBeFile();

    return (string) file_get_contents($path);
}

/**
 * The shared runner's configuration for this repository, with its jobs.
 *
 * @return array{config: array<mixed>, jobs: list<array<mixed>>, names: list<string>}
 */
function ciLocalConfig(): array
{
    $path = \dirname(__DIR__, 2).'/local-ci.json';

    expect($path)->toBeFile();

    $config = json_decode((string) file_get_contents($path), true);

    // A throw rather than a failed expectation: every test below reads a job
    // list out of this, and an unreadable file returning [] would make them all
    // pass by comparing nothing to nothing.
    if (! \is_array($config) || ! isset($config['jobs']) || ! \is_array($config['jobs']) || $config['jobs'] === []) {
        throw new RuntimeException('local-ci.json is not JSON with a non-empty "jobs" list.');
    }

    $jobs = [];
    $names = [];

    foreach ($config['jobs'] as $job) {
        if (! \is_array($job) || ! isset($job['name']) || ! \is_string($job['name'])) {
            throw new RuntimeException('local-ci.json has a job with no string "name".');
        }

        $jobs[] = $job;
        $names[] = $job['name'];
    }

    return ['config' => $config, 'jobs' => $jobs, 'names' => $names];
}

/**
 * The jobs local-ci.json runs, in order, by name.
 *
 * @return list<string>
 */
function ciLocalChain(): array
{
    return ciLocalConfig()['names'];
}

/**
 * Jobs that run only locally, each because a fresh Actions checkout has nothing
 * for it to do or nothing to protect.
 *
 * @return list<string>
 */
function ciLocalOnlyJobs(): array
{
    return [
        // Installs into the runner's reused slot; Actions installs cold every job.
        'dependencies',
    ];
}

/**
 * The workflow job that calls the shared chain (#49).
 */
function ciCallJob(): string
{
    return 'checks';
}

/**
 * The release tag of UAMS-Web/uams-ci-workflows the call pins.
 *
 * ciCalledJobs() was read from the workflow at this tag. Moving the tag in
 * ci.yml fails the call's test until this moves too, which is the point at
 * which the list below is read again against the new tag: a job the new tag
 * adds would otherwise run with no local mirror.
 *
 * From v0.17.0 `linux-only` defaults to true, so only `windows-jobs` gives a
 * called job its Windows leg (#130), and ciWindowsJobs() names the one that
 * keeps it (D-120).
 */
function ciCalledChainTag(): string
{
    return 'v0.41.0';
}

/**
 * The called chain's jobs that run at ciCalledChainTag(), each with the local
 * job that mirrors it, in the order the local runner runs them.
 *
 * The chain's `pest` job is switched off by the call's input and is not listed:
 * this repository runs its Pest suites as its own `pest` job. Its `mutate` job
 * runs (#141) and is not listed either: it runs on Linux alone whatever
 * `windows-jobs` names, and `composer mutate` is outside the local chain. Nor
 * are `mutate-plan` and, from v0.19.0, `mutate-coverage`, which run beside it
 * on Linux alone; with `mutate-shared-coverage` left off, `mutate-coverage`
 * produces no report and runs no test (#167). The chain's optional jobs are
 * off unless an input turns them on, and the call turns on five:
 * `changed-tests` (#124), `floor-lint` and `download-archive` (#210), and
 * `phpcs` and `guard` (#212). `guard` is not listed: the local runner's own
 * `guard` job mirrors it, configured by `guard.deny` rather than by a job
 * entry, and ciGuardPatterns() holds the two pattern lists equal.
 *
 * @return array<string, string>
 */
function ciCalledJobs(): array
{
    return [
        'composer-validate' => 'validate',
        // Steps of the chain's one `tracked-files` job.
        'tracked-files (synced copies)' => 'synced-files',
        'tracked-files (emoji)' => 'no-emoji',
        'tracked-files (em dashes)' => 'no-em-dashes',
        'tracked-files (aggregate needs)' => 'aggregate-needs',
        'floor-lint' => 'floor-lint',
        'download-archive' => 'download-archive',
        'pint' => 'pint',
        'rector' => 'rector',
        'phpstan' => 'phpstan',
        'phpcs' => 'phpcs',
        'mutate-ignore' => 'mutate-ignore',
        'changed-tests' => 'changed-tests',
    ];
}

/**
 * The jobs that keep a Windows leg (#209, D-120): the plain ones as a matrix on
 * `os`, the called one through the call's `windows-jobs` input. Every other
 * job runs on Linux alone, and none on macOS.
 *
 * @return array{plain: list<string>, called: list<string>}
 */
function ciWindowsJobs(): array
{
    return [
        'plain' => ['pest', 'node-test'],
        'called' => ['mutate-ignore'],
    ];
}

/**
 * The built-in patterns of the called `guard` job, read from the shared chain
 * at ciCalledChainTag(), which `guard.deny` in local-ci.json repeats (#212).
 *
 * @return list<string>
 */
function ciGuardPatterns(): array
{
    return ['wp-config\\.php$', '\\.sql(\\.gz)?$', '\\.(csv|tsv|xlsx?)$', '\\.env(\\.|$)', '\\.pem$', '\\.key$'];
}

/**
 * The local job with the given name.
 *
 * @return array<mixed>
 */
function ciLocalJob(string $name): array
{
    foreach (ciLocalConfig()['jobs'] as $job) {
        if ($job['name'] === $name) {
            return $job;
        }
    }

    throw new RuntimeException("local-ci.json has no `{$name}` job.");
}

/**
 * One input of the call, as written after `<name>: `, with YAML quotes removed.
 */
function ciCallInput(string $name): ?string
{
    if (preg_match('/^      '.preg_quote($name, '/').': (.+)$/m', ciChainedJobs()[ciCallJob()], $matches) !== 1) {
        return null;
    }

    $value = trim($matches[1]);

    if (preg_match('/^([\'"])(.*)\1$/', $value, $quoted) === 1) {
        return $quoted[2];
    }

    return $value;
}

/**
 * The files `composer mutate` covers, in the order its commands name them.
 *
 * @return list<string>
 */
function ciMutatedFiles(): array
{
    $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/composer.json'), true);
    $scripts = \is_array($composer) ? ($composer['scripts'] ?? null) : null;
    $commands = \is_array($scripts) ? ($scripts['mutate'] ?? null) : null;

    $files = [];

    foreach (\is_array($commands) ? $commands : [$commands] as $command) {
        if (\is_string($command) && preg_match('/ --path=(\S+)/', $command, $path) === 1) {
            array_push($files, ...explode(',', $path[1]));
        }
    }

    if ($files === []) {
        throw new RuntimeException('composer.json has no "mutate" script that names a --path.');
    }

    return $files;
}

/**
 * Local jobs the runner selects from the diff rather than on every run, each
 * because it reads only what its `paths` name and gates nothing.
 *
 * `changed-tests` runs a pull request's changed unit test files against the
 * base branch's source and reports each one (#124). With no changed unit test
 * file there is nothing for it to compare, and it builds and installs a scratch
 * worktree on every run, so selecting it always would cost every run that time
 * to report nothing.
 *
 * @return list<string>
 */
function ciDiffSelectedJobs(): array
{
    return ['changed-tests'];
}

/**
 * The `--tests` directories a changed-tests command names, in order.
 *
 * @return list<string>
 */
function ciChangedTestsDirectories(string $command): array
{
    preg_match_all('/--tests (\S+)/', $command, $matches);

    return $matches[1];
}

/**
 * Every job in the workflow, in file order, with its body.
 *
 * A job key is the only thing indented exactly two spaces under `jobs:`;
 * everything a job contains sits at four or more.
 *
 * @return array<string, string>
 */
function ciWorkflowJobs(): array
{
    $jobs = [];
    $current = null;
    $body = [];
    $inJobs = false;

    foreach (explode("\n", ciWorkflowSource()) as $line) {
        if ($line === 'jobs:') {
            $inJobs = true;

            continue;
        }

        if (! $inJobs) {
            continue;
        }

        if (preg_match('/^  ([a-z0-9-]+):$/', $line, $matches) === 1) {
            if ($current !== null) {
                $jobs[$current] = implode("\n", $body);
            }

            $current = $matches[1];
            $body = [];

            continue;
        }

        if ($current !== null) {
            $body[] = $line;
        }
    }

    if ($current !== null) {
        $jobs[$current] = implode("\n", $body);
    }

    return $jobs;
}

/**
 * The id of the aggregate job the ruleset requires as `CI` (D-105).
 */
function ciAggregateJob(): string
{
    return 'ci';
}

/**
 * Every workflow job except the aggregate: the chain, each one gated and marked.
 *
 * @return array<string, string>
 */
function ciChainedJobs(): array
{
    $jobs = ciWorkflowJobs();

    // A throw rather than a filter that finds nothing: without the aggregate,
    // the aggregate test below would have nothing to read, and this list would
    // quietly equal every job.
    if (! isset($jobs[ciAggregateJob()])) {
        throw new RuntimeException('ci.yml has no `'.ciAggregateJob().'` job.');
    }

    unset($jobs[ciAggregateJob()]);

    return $jobs;
}

/**
 * The chained jobs that run on a runner of their own: every one but the call.
 *
 * @return array<string, string>
 */
function ciPlainJobs(): array
{
    $jobs = ciChainedJobs();

    // A throw for the reason ciChainedJobs() gives: without the call, the call's
    // test would have nothing to read.
    if (! isset($jobs[ciCallJob()])) {
        throw new RuntimeException('ci.yml has no `'.ciCallJob().'` job.');
    }

    unset($jobs[ciCallJob()]);

    return $jobs;
}

/**
 * The workflow's chain with the call replaced by the local jobs that mirror the
 * jobs it runs, which is the order the local runner must follow.
 *
 * @return list<string>
 */
function ciExpandedWorkflowChain(): array
{
    $chain = [];

    foreach (ciWorkflowChain() as $job) {
        array_push($chain, ...($job === ciCallJob() ? array_values(ciCalledJobs()) : [$job]));
    }

    return $chain;
}

/**
 * The workflow's chain, derived from the `needs:` graph rather than from file
 * order — order in the file is presentation; `needs:` is what GitHub executes.
 *
 * @return list<string>
 */
function ciWorkflowChain(): array
{
    $needs = [];

    foreach (ciChainedJobs() as $job => $body) {
        $needs[$job] = preg_match('/^    needs: (\S+)$/m', $body, $matches) === 1 ? $matches[1] : null;
    }

    // Exactly one head — a job with no `needs:`. A second one is a job that runs
    // concurrently with the chain instead of behind it, which is how an
    // expensive job starts billing even when a cheap one has already failed.
    $heads = array_keys(array_filter($needs, static fn (?string $need): bool => $need === null));

    expect($heads)->toHaveCount(1);

    $chain = [$heads[0] ?? ''];

    while (true) {
        $last = $chain[\count($chain) - 1];
        $next = array_keys(array_filter($needs, static fn (?string $need): bool => $need === $last));

        if ($next === []) {
            break;
        }

        // A fan-out is not a chain, and a cycle would loop here forever.
        expect(\count($next))->toBe(1)
            ->and(\in_array($next[0], $chain, true))->toBeFalse();

        $chain[] = $next[0];
    }

    return $chain;
}

/**
 * The Pest processes `composer test` starts, in order, as ci.yml runs them.
 *
 * Walks the `test` script the way Composer does: an `@name` entry runs that
 * script, `@putenv` sets a variable for every later entry in the same
 * Composer process, and the rest start a Pest process. Each process is reduced
 * to its binary, its arguments, and the two settings that are constants in the
 * suite, so it compares with scripts/pest-suites.php by value. Simulating the
 * carry-over is the point: a script that forgot to reset a variable an earlier
 * one set would run the wrong install shape, and this is where that shows.
 *
 * @return list<array{pest: string, args: string, single_site: bool, secret: bool}>
 */
function ciComposerTestProcesses(): array
{
    $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/composer.json'), true);
    $scripts = \is_array($composer) && \is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [];

    if (! isset($scripts['test'])) {
        throw new RuntimeException('composer.json has no "test" script.');
    }

    $env = [];
    $processes = [];

    $walk = static function (string $name) use (&$walk, &$env, &$processes, $scripts): void {
        $entries = $scripts[$name] ?? null;
        $entries = \is_string($entries) ? [$entries] : $entries;

        if (! \is_array($entries)) {
            throw new RuntimeException("composer.json has no \"{$name}\" script.");
        }

        foreach ($entries as $entry) {
            \assert(\is_string($entry));

            if (str_starts_with($entry, '@putenv ')) {
                [$key, $value] = explode('=', substr($entry, \strlen('@putenv ')), 2);
                $env[$key] = $value;
            } elseif (str_starts_with($entry, '@php ')) {
                $parts = explode(' ', substr($entry, \strlen('@php ')));
                $processes[] = ['pest' => array_shift($parts), 'args' => implode(' ', $parts)] + ciSuiteSettings($env);
            } elseif ($entry === 'pest') {
                $processes[] = ['pest' => 'vendor/bin/pest', 'args' => ''] + ciSuiteSettings($env);
            } elseif (str_starts_with($entry, '@')) {
                $walk(substr($entry, 1));
            } else {
                throw new RuntimeException("composer.json's test chain runs \"{$entry}\", which this walk does not model.");
            }
        }
    };

    $walk('test');

    return $processes;
}

/**
 * The two settings a suite process reads from its environment as constants.
 *
 * @param  array<string, string>  $env
 * @return array{single_site: bool, secret: bool}
 */
function ciSuiteSettings(array $env): array
{
    return [
        // As tests/Integration/wp-tests-config.php reads them.
        'single_site' => ($env['UAMSWP_MIGRATION_API_TESTS_SINGLE_SITE'] ?? '') === '1',
        'secret' => ($env['WP_TESTS_MIGRATION_SECRET'] ?? '') !== '',
    ];
}

/**
 * The Pest processes the local `pest` job starts, from scripts/pest-suites.php.
 *
 * @return list<array{pest: string, args: string, single_site: bool, secret: bool}>
 */
function ciRunnerProcesses(): array
{
    $suites = require \dirname(__DIR__, 2).'/scripts/pest-suites.php';
    \assert(\is_array($suites));

    $processes = [];

    foreach ($suites as $suite) {
        \assert(\is_array($suite) && \is_string($suite['pest'] ?? null) && \is_array($suite['args'] ?? null) && \is_array($suite['env'] ?? null));

        $args = [];
        $env = [];

        foreach ($suite['args'] as $arg) {
            \assert(\is_string($arg));
            $args[] = $arg;
        }

        foreach ($suite['env'] as $key => $value) {
            \assert(\is_string($key) && \is_string($value));
            $env[$key] = $value;
        }

        $processes[] = ['pest' => $suite['pest'], 'args' => implode(' ', $args)] + ciSuiteSettings($env);
    }

    return $processes;
}

it('gates every workflow job on the RUN_REMOTE_CI kill-switch', function (): void {
    // The switch is the whole budget story: Actions minutes bill at the
    // organization level, and a single job missing the gate keeps billing after
    // somebody flips it off — which reads as "the switch does not work".
    // Collected rather than asserted per job: `toContain()` is variadic, so a
    // trailing message string would be read as a second needle — and the
    // offender list is what a failure needs to name anyway.
    $missingGate = [];

    foreach (ciChainedJobs() as $job => $body) {
        if (! str_contains($body, "if: vars.RUN_REMOTE_CI != 'false'")) {
            $missingGate[] = $job;
        }
    }

    expect($missingGate)->toBe([]);
});

it('chains the workflow jobs in one strict sequence', function (): void {
    // A cost-ordered chain is what makes a cheap failure skip the expensive
    // jobs rather than run them in parallel and bill for all of them. A job
    // added without `needs:` silently becomes a second head and runs
    // concurrently — passing, and costing, regardless of what failed.
    expect(ciWorkflowChain())->toHaveCount(\count(ciChainedJobs()));
});

it('aggregates every chained job into the required CI check', function (): void {
    // The ruleset requires `CI` alone. A job missing from its `needs:` list is
    // required by nothing, which reads as a gate and is not one; a gated
    // aggregate would be skipped with the chain and report success (D-101).
    $body = ciWorkflowJobs()[ciAggregateJob()];

    preg_match('/^    needs:\n((?:      - \S+\n?)+)/m', $body, $matches);
    preg_match_all('/^      - (\S+)$/m', $matches[1] ?? '', $needed);

    expect($body)->toMatch('/^    name: CI$/m')
        ->and($body)->toMatch('/^    if: always\(\)$/m')
        ->and($body)->not->toContain('RUN_REMOTE_CI')
        ->and($needed[1])->toBe(ciWorkflowChain());
});

it('starts the shared call and the aggregate, and no plain job, on a schedule', function (): void {
    // A scheduled run is for the full mutation pass (#135), and repeats nothing
    // the push to `main` already ran on the same commit. The head of the chain
    // and the first job after the call are off on a schedule, and the others
    // skip with them. `checks` needs a status function, or the skipped `spell`
    // skips it too, and `CI` reads its result alone, or it fails every run.
    $jobs = ciChainedJobs();
    $workflow = ciWorkflowSource();
    $off = "if: vars.RUN_REMOTE_CI != 'false' && github.event_name != 'schedule'";
    $gated = array_keys(array_filter($jobs, static fn (string $body): bool => str_contains($body, $off)));

    expect($workflow)->toMatch("/^  schedule:\n    - cron: '\\d+ \\d+ \\* \\* [0-6]'$/m")
        ->and($gated)->toBe(['load-guard', 'mutate-ignore-breadth'])
        ->and($jobs[ciCallJob()])->toContain("!cancelled() && (github.event_name == 'schedule' || needs.spell.result == 'success')")
        ->and(ciWorkflowJobs()[ciAggregateJob()])->toContain("RESULTS: \${{ github.event_name == 'schedule' && needs.checks.result || join(needs.*.result, ' ') }}");
});

it('keeps a Windows leg on pest, node-test and the called mutate-ignore alone, and macOS nowhere', function (): void {
    // `CI` needs each job by id, and a matrix job reports `success` only when
    // every leg succeeded, so a leg is required exactly as long as the job keeps
    // it (#25). D-120 keeps Windows on the jobs that run code which behaves
    // differently by platform, and takes it off the rest. A job that drops its
    // Windows leg takes Windows out of the gate with nothing failing; one that
    // gains it costs wall-clock nobody decided to spend. Fail-fast would cancel
    // the other leg on a failure, and `continue-on-error` lets a failed leg pass.
    $wrong = [];

    foreach (ciPlainJobs() as $job => $body) {
        $windows = \in_array($job, ciWindowsJobs()['plain'], true);
        $hasWindowsLeg = str_contains($body, 'windows-latest');

        if ($windows !== $hasWindowsLeg
            || str_contains($body, 'macos')
            || preg_match('/^\s+continue-on-error:/m', $body) === 1
            || ($windows && (preg_match('/^    runs-on: \$\{\{ matrix\.os \}\}$/m', $body) !== 1 || preg_match('/^      fail-fast: false$/m', $body) !== 1))
            || (! $windows && preg_match('/^    runs-on: ubuntu-latest$/m', $body) !== 1)) {
            $wrong[] = $job;
        }
    }

    expect(ciPlainJobs())->not->toBe([])
        ->and($wrong)->toBe([])
        ->and(ciWorkflowJobs()['node-test'] ?? '')->toMatch('/^        os: \[ubuntu-latest, windows-latest\]$/m')
        ->and(ciCallInput('windows-jobs'))->toBe(implode(' ', ciWindowsJobs()['called']));
});

it('runs Pest on the locked WordPress on both operating systems, and on WordPress 7.0 on Linux', function (): void {
    // The locked version is the 6.8 floor wp-phpunit pins; 7.0 is what the
    // largest site the plugin reads runs (#213, D-123). Each leg names the
    // version it boots in its matrix entry, the 7.0 version in that one place.
    preg_match_all('/^          - os: (\S+)\n            wordpress: (\S+)$/m', ciWorkflowJobs()['pest'] ?? '', $legs, PREG_SET_ORDER);

    $pairs = array_map(static fn (array $leg): array => [$leg[1], trim($leg[2], "'")], $legs);

    expect($pairs)->toBe([
        ['ubuntu-latest', 'locked'],
        ['windows-latest', 'locked'],
        ['ubuntu-latest', '7.0.7'],
    ])
        ->and(ciWorkflowJobs()['pest'] ?? '')->toContain('Report the WordPress version the suite boots');
});

it('groups runs so two pushes never share a group and a newer pull-request push cancels the older run', function (): void {
    // A group shared by every push to main let a newer push cancel a waiting
    // run, leaving that commit with no run of its own (#211). A scheduled run
    // keeps a group apart from a push on the same commit.
    expect(ciWorkflowSource())->toContain("  group: \${{ github.workflow }}-\${{ github.event_name == 'pull_request' && github.ref || github.sha }}\${{ github.event_name == 'schedule' && '-schedule' || '' }}\n")
        ->and(ciWorkflowSource())->toContain("  cancel-in-progress: \${{ github.event_name == 'pull_request' }}\n");
});

it('fails the CI job when it has no results to read', function (): void {
    // Without the guard an empty list of results passes on nothing (#211).
    expect(ciWorkflowJobs()[ciAggregateJob()])->toContain("if [ -z \"\$RESULTS\" ]; then\n            echo \"::error::No needed job results to read\"\n            exit 1");
});

it('sets a time limit on every job', function (): void {
    // Without one, a hung step runs to GitHub's six-hour default (#211). The
    // call sets its own jobs' limits, and takes none here.
    $unlimited = [];

    foreach (ciWorkflowJobs() as $job => $body) {
        if ($job !== ciCallJob() && preg_match('/^    timeout-minutes: [1-9]\d*$/m', $body) !== 1) {
            $unlimited[] = $job;
        }
    }

    expect($unlimited)->toBe([]);
});

it('calls the shared chain at a release tag, with its Pest job off and its mutation, plugin and guard jobs on', function (): void {
    // A branch reference would let a change to the shared chain reach this
    // repository without a change here. The call has no matrix of its own: its
    // `windows-jobs` input gives each named job a Linux and a Windows leg and
    // no macOS leg, and the test above holds it to the one job D-120 names.
    // `all-platform-jobs` and `linux-only` would add macOS legs or Windows
    // legs D-120 took away. The chain's `pest` job cannot boot WordPress; its
    // `mutate` job can, with `mutate-wordpress` (#141), and is on by default.
    $body = ciChainedJobs()[ciCallJob()];

    // A path the job selects and `composer mutate` does not cover would be
    // scored on a changed file and left out of every full pass (D-118).
    preg_match('/^      mutate-paths: (.+)$/m', $body, $paths);
    $mutatePaths = explode(' ', trim($paths[1] ?? ''));

    expect($body)->toMatch('#^    uses: UAMS-Web/uams-ci-workflows/\.github/workflows/ci\.yml@'.preg_quote(ciCalledChainTag(), '#').'$#m')
        ->and($body)->toMatch('/^      pest: false$/m')
        ->and($body)->not->toMatch('/^      mutate:/m')
        ->and($body)->toMatch('/^      mutate-wordpress: true$/m')
        ->and($mutatePaths)->toBe(ciMutatedFiles())
        ->and($body)->not->toMatch('/^      (all-platform-jobs|linux-only|encoding-guard|vitest|vite-build|mutation-smoke):/m')
        ->and($body)->toMatch('/^      changed-tests: true$/m')
        ->and(ciCallInput('floor-lint'))->toBe('true')
        ->and(ciCallInput('download-archive'))->toBe('true')
        ->and(ciCallInput('phpcs'))->toBe('true')
        ->and(ciCallInput('guard'))->toBe('true');
});

it('runs each called job with the same command or paths as its local mirror', function (): void {
    // The called floor-lint and download-archive default to paths this
    // repository does not have, so the call names them (#210); mutate-ignore
    // reads the paths the call passes, and read `tests` alone, finding none of
    // the annotations under includes/, until the call named them. phpcs runs
    // the default `composer test:phpcs` on both sides (#212).
    $mutateIgnore = ciLocalJob('mutate-ignore')['run'] ?? null;
    $floorLint = ciLocalJob('floor-lint');

    expect(ciCallInput('mutate-ignore-paths'))->toBe('includes')
        ->and($mutateIgnore)->toBe('php .claude/skills/pest-testing/scripts/check-mutate-ignore.php '.ciCallInput('mutate-ignore-paths'))
        ->and(ciCallInput('download-archive-command'))->toBe(ciLocalJob('download-archive')['run'] ?? null)
        ->and(ciCallInput('phpcs-command'))->toBeNull()
        ->and(ciLocalJob('phpcs')['run'] ?? null)->toBe('composer test:phpcs')
        ->and(ciCallInput('floor-lint-php'))->toBe('8.2')
        ->and($floorLint['php'] ?? null)->toBe('8.2')
        ->and(ciCallInput('floor-lint-command'))->toBe("git ls-files -z -- '*.php' ':!:vendor/**' ':!:tests/**' ':!:node_modules/**' | xargs -0 -n1 php -l")
        ->and($floorLint['run'] ?? null)->toBe('php -l')
        ->and($floorLint['each'] ?? null)->toBe(['**/*.php', '!vendor/**', '!tests/**', '!node_modules/**']);
});

it('guards the same file names locally as the called guard job', function (): void {
    // The runner's `guard` job and the pre-commit hook read `guard.deny`; the
    // called job reads its built-in patterns. A pattern on one side only is a
    // file one side refuses and the other lets through (#212).
    $guard = ciLocalConfig()['config']['guard'] ?? null;

    expect(\is_array($guard) ? ($guard['deny'] ?? null) : null)->toBe(ciGuardPatterns())
        ->and(ciCallInput('guard-patterns'))->toBeNull();
});

it('compares changed tests in the same directories on both sides', function (): void {
    // The called job turns changed-tests-paths into one --tests argument per
    // directory; the local job names them itself. A directory on one side only
    // is a pull request whose report differs between the two runs, and a
    // directory under tests/Integration would be reported as not run, since
    // those tests need WordPress (#124).
    preg_match('/^      changed-tests-paths: (.+)$/m', ciChainedJobs()[ciCallJob()], $paths);
    $remote = explode(' ', trim($paths[1] ?? ''));

    $local = [];

    foreach (ciLocalConfig()['jobs'] as $job) {
        if ($job['name'] === 'changed-tests' && \is_string($job['run'] ?? null)) {
            $local = ciChangedTestsDirectories($job['run']);
        }
    }

    expect($remote)->toBe(['tests/Unit', 'tests/Support'])
        ->and($local)->toBe($remote);
});

it('runs the same jobs, in the same order, locally and remotely', function (): void {
    // The one assertion that actually catches drift: a job added to ci.yml and
    // not to the runner is a job the local gate never runs, and while
    // RUN_REMOTE_CI is off the local gate is the only gate there is.
    // The call counts as the local jobs that mirror the jobs it runs.
    $shared = array_values(array_diff(ciLocalChain(), ciLocalOnlyJobs()));

    expect($shared)->toBe(ciExpandedWorkflowChain());
});

it('names every local-only job, and no workflow job as local-only', function (): void {
    // A stale entry in ciLocalOnlyJobs() would excuse a job the runner no
    // longer has; a workflow job listed there would vanish from the comparison.
    expect(array_values(array_diff(ciLocalOnlyJobs(), ciLocalChain())))->toBe([])
        ->and(array_values(array_intersect(ciLocalOnlyJobs(), ciExpandedWorkflowChain())))->toBe([]);
});

it('runs every local job on every run, stopping at the first failure', function (): void {
    // The shared runner selects jobs from the diff by default. A job whose
    // inputs a diff touches but whose paths do not name them is skipped, and
    // with remote CI off nothing else catches it, so every job here is always
    // selected, except the ones ciDiffSelectedJobs() names, each of which reads
    // only the files its paths select; `chain` mirrors the workflow's `needs:`
    // chain.
    $local = ciLocalConfig();
    $selective = [];
    $withoutPaths = [];

    foreach ($local['jobs'] as $job) {
        if (($job['always'] ?? false) !== true) {
            $selective[] = $job['name'];

            if (! \is_array($job['paths'] ?? null) || $job['paths'] === []) {
                $withoutPaths[] = $job['name'];
            }
        }
    }

    expect($selective)->toBe(ciDiffSelectedJobs())
        ->and($withoutPaths)->toBe([])
        ->and($local['config']['chain'] ?? false)->toBeTrue();
});

it('never skips a job for want of what the dependencies job installs', function (): void {
    // The shared runner checks `requires` before any job runs, so before the
    // dependencies job has run `npm ci`. A job requiring node_modules is then
    // SKIPPED on a fresh slot and the run exits 0 as "PASS (incomplete)". And
    // `prepare` runs before any job too, so prepare.patches would reinstall
    // the slot's old package versions against the commit's patches; the
    // dependencies job re-syncs patches after it installs instead.
    $local = ciLocalConfig();
    $needsInstall = [];

    foreach ($local['jobs'] as $job) {
        $requires = $job['requires'] ?? [];

        if (\is_array($requires) && (\in_array('node_modules', $requires, true) || \in_array('vendor', $requires, true))) {
            $needsInstall[] = $job['name'];
        }
    }

    $prepare = $local['config']['prepare'] ?? [];

    expect($needsInstall)->toBe([])
        ->and(\is_array($prepare) ? ($prepare['patches'] ?? false) : false)->toBeFalse();
});

it('marks the parity-critical run step of every job', function (): void {
    // The markers are how a person editing one file finds the other's
    // counterpart. Unmarked, the mirror is only discoverable by reading both
    // files end to end, which is exactly what does not happen under time
    // pressure.
    $unmarked = [];

    foreach (ciChainedJobs() as $job => $body) {
        if (! str_contains($body, '# PARITY:')) {
            $unmarked[] = $job;
        }
    }

    expect($unmarked)->toBe([]);
});

it('keeps the workflow header documenting the chain it actually runs', function (): void {
    // The header spells the chain out in prose for a reader. Prose goes stale
    // silently, and a stale chain diagram is worse than none: it is read as
    // authoritative.
    expect(ciWorkflowSource())->toContain(implode(' -> ', ciWorkflowChain()));
});

it('pins the same PHP version on both sides', function (): void {
    // A local runner on a different PHP than CI produces a green that does not
    // transfer. The shared runner pins no Node version, so there is no Node pin
    // to compare.
    $php = ciLocalConfig()['config']['php'] ?? null;

    expect($php)->toBe('8.4')
        // The development PHP: Pest 5 requires 8.4, and `config.platform.php`
        // names the latest 8.4 patch, 8.4.27 (#375, #38).
        ->and(ciWorkflowSource())->toContain("php-version: '8.4'");
});

it('checks shipped calls against the PHP 8.2 floor on both sides', function (): void {
    // The guard asks the running PHP whether it has each polyfilled function,
    // so on 8.4 it would pass every 8.4 function the floor lacks (#399). The
    // script refuses to run on any other PHP; this holds the pin that keeps it
    // from refusing on every run.
    $guard = null;

    foreach (ciLocalConfig()['jobs'] as $job) {
        if ($job['name'] === 'floor-functions') {
            $guard = $job;
        }
    }

    $workflow = ciWorkflowJobs()['floor-functions'] ?? '';

    expect($guard)->toBeArray()
        ->and(\is_array($guard) ? ($guard['php'] ?? null) : null)->toBe('8.2')
        ->and(\is_array($guard) ? ($guard['run'] ?? null) : null)->toBe('php scripts/check-floor-functions.php')
        ->and($workflow)->toContain("php-version: '8.2'")
        ->and($workflow)->toContain('php scripts/check-floor-functions.php');
});

it('starts the same Pest processes from `composer test` and the local runner', function (): void {
    // ci.yml's pest job runs `composer test`; local-ci.json's runs
    // scripts/run-pest-suites.php, which starts what scripts/pest-suites.php
    // lists. Neither side can drop, add or reorder a process without the
    // other (#14).
    $local = null;

    foreach (ciLocalConfig()['jobs'] as $job) {
        if ($job['name'] === 'pest') {
            $local = $job;
        }
    }

    expect(ciWorkflowJobs()['pest'] ?? '')->toContain('run: composer test')
        ->and(\is_array($local) ? ($local['run'] ?? null) : null)->toBe('php scripts/run-pest-suites.php')
        ->and(ciComposerTestProcesses())->toBe(ciRunnerProcesses());
});

it('runs the Integration suite on both install shapes, each with and without the secret', function (): void {
    // The comparison above passes on two lists that agree and are both
    // wrong. This names what the list has to contain.
    $integration = [];

    foreach (ciRunnerProcesses() as $process) {
        if ($process['pest'] === 'tests/Integration/vendor/bin/pest') {
            $full = ! str_contains($process['args'], 'SharedSecretTest.php');
            $integration[] = [$process['single_site'], $process['secret'], $full];
        }
    }

    expect($integration)->toBe([
        [false, false, true],
        [false, true, false],
        [true, false, true],
        [true, true, false],
    ]);
});
