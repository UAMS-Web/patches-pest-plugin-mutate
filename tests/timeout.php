<?php

declare(strict_types=1);

// Drives the real MutationTest::start() of the patched tree and reads the time limit it gave
// the mutant child, then the worker count it sized the limit from. Run by tests/check.sh with the
// patched tree's autoloader already loaded. Exits 0 when every figure holds, 1 otherwise. See
// UAMS-Web/patches-pest-plugin-mutate#126.

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

$expect = static function (string $what, int $want, mixed $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %d, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, var_export($got, true)));
};

/**
 * The limit MutationTest::start() gives a child, for an initial suite of $seconds, Mutate's
 * $processes setting, the run's own $arguments and $tests covering tests.
 *
 * @param  array<int, string>  $arguments
 */
$limit = static function (float $seconds, bool $parallel, int $processes, array $arguments = [], int $tests = 1): mixed {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration($seconds);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], $parallel, $parallel ? $processes : 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $names = array_map(static fn (int $i): string => '\Tests\ExampleTest::test_it_does_thing_'.$i, range(1, $tests));
    $covered = [realpath($path) => [1 => $names]];
    $test->start($covered, $configuration, [PHP_BINARY, '-r', 'sleep(30);', ...$arguments]);

    $process = (new ReflectionProperty(MutationTest::class, 'process'))->getValue($test);
    $timeout = $process->getTimeout();
    $process->stop(0);

    return $timeout === null ? null : (int) $timeout;
};

// 3.9 s initial suite: the plugin's limit is 3.9 + max(5, 0.78) = 8 s.
$expect('serial run keeps the plugin limit (1 process)', 8, $limit(3.9, false, 1));
// 12 workers stand for 46.8 s of serial work: 46.8 + max(5, 9.36) = 56 s; 4 stand for 15.6 + 5 = 20 s.
$expect('parallel run sized from serial work (12 processes)', 56, $limit(3.9, true, 12));
$expect('parallel run sized from serial work (4 processes)', 20, $limit(3.9, true, 4));

// Mutate's `processes` is the CPU count (12 here), but `--max-processes=2` makes the parallel
// runner start two workers, so the initial run measured two workers' time: 7.8 s of serial work,
// and 7.8 + max(5, 1.56) = 12 s. Sized from 12 it was 56 s.
$expect('--max-processes=2 sizes the limit from two workers', 12, $limit(3.9, true, 12, ['--parallel', '--max-processes=2']));
$expect('--max-processes 2 (two arguments) sizes it from two workers', 12, $limit(3.9, true, 12, ['--parallel', '--max-processes', '2']));
$expect('--max-processes above the CPU count changes nothing', 56, $limit(3.9, true, 12, ['--parallel', '--max-processes=20']));
// An explicit --processes wins over the cap, as it does in the runner (Mutate reads it too: 4).
$expect('--processes wins over --max-processes', 20, $limit(3.9, true, 4, ['--parallel', '--processes=4', '--max-processes=2']));
$expect('a --max-processes that is not a number is ignored', 56, $limit(3.9, true, 12, ['--parallel', '--max-processes=many']));
$expect('a run that is not parallel ignores --max-processes', 8, $limit(3.9, false, 12, ['--max-processes=2']));
// max(1, $processes): a parallel run that reports no process is sized as one worker, not zero.
$expect('0 processes is sized as one worker', 8, $limit(3.9, true, 0));
// A filter PCRE cannot compile is widened to the covering classes, which the plugin gives
// max(limit, 3 x the basis): 3 x 46.8 = 140 s for 12 workers, 3 x 3.9 = 11 s for a serial run.
$expect('widened filter, parallel run (12 processes)', 140, $limit(3.9, true, 12, [], 2000));
$expect('widened filter, serial run', 11, $limit(3.9, false, 1, [], 2000));
$expect('widened filter, --max-processes=2', 23, $limit(3.9, true, 12, ['--max-processes=2'], 2000));

// The basis itself: max(1, $processes) keeps a count of 0 from zeroing the duration.
$expect('serialBasis: 0 processes keeps the duration', 39, (int) round(MutationTest::serialBasis(3.9, 0) * 10));
$expect('serialBasis: 12 processes multiplies it', 468, (int) round(MutationTest::serialBasis(3.9, 12) * 10));

// The worker count itself.
$workers = static fn (bool $parallel, int $processes, array $arguments): int => MutationTest::workerCount($parallel, $processes, $arguments);
$expect('workerCount: no option', 12, $workers(true, 12, ['pest', '--parallel']));
$expect('workerCount: cap below the count', 2, $workers(true, 12, ['pest', '--parallel', '--max-processes=2']));
$expect('workerCount: the last cap wins', 3, $workers(true, 12, ['pest', '--max-processes=2', '--max-processes', '3']));
$expect('workerCount: cap of 0 is ignored', 12, $workers(true, 12, ['pest', '--max-processes=0']));
$expect('workerCount: --processes wins', 4, $workers(true, 4, ['pest', '--processes', '4', '--max-processes=2']));
$expect('workerCount: not parallel', 1, $workers(false, 12, ['pest', '--max-processes=2']));
$expect('workerCount: 0 processes', 1, $workers(true, 0, ['pest']));

exit($failures === 0 ? 0 : 1);
