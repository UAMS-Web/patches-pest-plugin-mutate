<?php

declare(strict_types=1);

/**
 * A script file that runs $code, so a command built from it ends in the file and PHP leaves every argument after it to the script.
 * The harness used to end such a command in `-r <code> --`, and a literal `--` in a command is the one thing a mutant child's own
 * options must not follow (UAMS-Web/patches-pest-plugin-mutate#191).
 */
function pest_mutate_php_script(string $code): string
{
    $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-harness-'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($file, '<?php '.$code);
    register_shutdown_function(static function () use ($file): void {
        @unlink($file);
    });

    return $file;
}

// Drives the real MutationTest::hasFinished() of the patched tree with a child that runs past its
// limit, and reads how the mutant is scored. Run by tests/check.sh with the patched tree's
// autoloader already loaded. Exits 0 when every case holds, 1 otherwise. A limit is at least 5 s,
// so the cases take about 85 s together.
// See UAMS-Web/patches-pest-plugin-mutate#30, #56 and #127.

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * A child Windows could not start, which a Linux runner cannot produce: exit status 66 is read as 0xC0000142 (-1073741502).
 * A clone, as a relaunch is, stays one of these.
 */
class UnstartedProcess extends Process
{
    public function getExitCode(): ?int
    {
        $code = parent::getExitCode();

        return $code === 66 ? -1073741502 : $code;
    }
}

$failures = 0;

$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

/** How the mutant is scored when its child runs $code and writes a junit report only if $code does: the result's name, or "refused". */
$scored = static function (string $code): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(0.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $covered = [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]];
    $test->start($covered, $configuration, [PHP_BINARY, pest_mutate_php_script($code)]);

    try {
        for ($i = 0; $i < 800 && ! $test->hasFinished(); $i++) {
            usleep(50_000);
        }
    } catch (RuntimeException) {
        return 'refused';
    }

    return $test->result()->name;
};

$marker = sys_get_temp_dir().'/retry-check-'.getmypid();
@unlink($marker);

/**
 * As $scored, for a child whose first $unstarted launches exit as one Windows could not start and whose later ones run $code:
 * the result's name, then the number of launches. With $whileMutated, that child runs first while the mutation is on, so only
 * the launches without it are counted.
 */
$unstartedScored = static function (int $unstarted, string $code, string $whileMutated = '') use ($marker): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(0.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $script = pest_mutate_php_script($whileMutated.'$m = '.var_export($marker, true).'; $n = (int) @file_get_contents($m) + 1; file_put_contents($m, (string) $n); if ($n <= '.$unstarted.') { exit(66); } '.$code);
    $test = new MutationTest($mutation);
    $test->start([realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]], $configuration, [PHP_BINARY, $script]);

    // The child start() launched is replaced by the same command as one that can report the Windows status.
    $property = new ReflectionProperty(MutationTest::class, 'process');
    $first = $property->getValue($test);
    $first->stop(0);
    @unlink($marker);
    $second = new UnstartedProcess((new ReflectionProperty(Process::class, 'commandline'))->getValue($first), null, $first->getEnv(), null, $first->getTimeout());
    $second->start();
    $property->setValue($test, $second);

    for ($i = 0; $i < 800 && ! $test->hasFinished(); $i++) {
        usleep(50_000);
    }

    $launches = (int) @file_get_contents($marker);
    @unlink($marker);

    return $test->result()->name.' after '.$launches;
};

$kill = 'echo "  Tests:    1 failed\n"; exit(1);';
$pass = 'foreach ($argv as $a) { if (str_starts_with($a, "--log-junit=")) { file_put_contents(substr($a, 12), "<testsuites><testsuite><testcase name=\\"t\\"/></testsuite></testsuites>"); } } exit(0);';
$expect('not started once, then killed', 'Tested after 2', $unstartedScored(1, $kill));
$expect('not started once, then passed', 'Untested after 2', $unstartedScored(1, $pass));
$expect('never started: launched again once only', 'Untested after 2', $unstartedScored(9, $kill));
// The control: any other silent exit is scored from the first launch.
$expect('another silent exit is not launched again', 'Untested after 1', $unstartedScored(0, 'exit(3);'));
// The run without the mutation, not started once, is launched again still without it: it then finishes, so a timeout.
$expect('the run without the mutation not started once', 'Timeout after 2', $unstartedScored(1, $pass, 'if (getenv("PEST_MUTATION_TESTING") !== false) { sleep(30); } '));

// Slow only on the first attempt (the marker does not exist yet), then it fails a test as a kill does: scored by the second attempt.
$expect('timed out once, then killed on the second attempt', 'Tested', $scored(
    '$m = '.var_export($marker, true).'; if (! file_exists($m)) { touch($m); sleep(30); } echo "  Tests:    1 failed\n"; exit(1);'
));
@unlink($marker);

// Slow on the first attempt, then passes: the mutant escaped, which the second attempt decides.
$expect('timed out once, then passed on the second attempt', 'Untested', $scored(
    '$m = '.var_export($marker, true).'; if (! file_exists($m)) { touch($m); sleep(30); } foreach ($argv as $a) { if (str_starts_with($a, "--log-junit=")) { file_put_contents(substr($a, 12), "<testsuites><testsuite><testcase name=\\"t\\"/></testsuite></testsuites>"); } } exit(0);'
));
@unlink($marker);

// Slow on both attempts only while the mutation is on (the child runs again without it, and then finishes): the mutant caused
// the hang, so a timeout.
$expect('timed out twice, finishes without the mutation', 'Timeout', $scored(
    'if (getenv("PEST_MUTATION_TESTING") !== false) { sleep(30); } foreach ($argv as $a) { if (str_starts_with($a, "--log-junit=")) { file_put_contents(substr($a, 12), "<testsuites><testsuite><testcase name=\\"t\\"/></testsuite></testsuites>"); } } exit(0);'
));

// A slow covering file: the fast test passed (printed a dot) and missed the mutant, then the slow file runs past the limit with or
// without the mutation. The slow file caused the timeout, so the mutant escaped and is not scored as caught. See #56.
$expect('timed out twice, and without the mutation (slow covering file)', 'Untested', $scored('echo "."; sleep(30);'));

// The control: the fast test fails with the mutant on, so the child never reaches the slow file, and the mutant is caught.
$expect('fast covering test kills it before the slow file', 'Tested', $scored(
    'if (getenv("PEST_MUTATION_TESTING") !== false) { echo "  Tests:    1 failed
"; exit(1); } sleep(30);'
));

// The run without the mutation must finish a passing report to show the mutant caused the overrun. One that exits non-zero with
// no output, or fails a test, says nothing about the mutant and is not scored a timeout. See #127.
$expect('timed out twice, and the run without the mutation exits with an error and no report', 'Untested', $scored(
    'if (getenv("PEST_MUTATION_TESTING") !== false) { sleep(30); } exit(3);'
));
$expect('timed out twice, and the run without the mutation fails a test', 'Untested', $scored(
    'if (getenv("PEST_MUTATION_TESTING") !== false) { sleep(30); } echo "  Tests:    1 failed\n"; exit(1);'
));

// The first attempt names a running test in the events file and times out; the second ends silently without touching the file.
// The second attempt must not read the first one's file, so the mutant ran no test and is untested, not a kill. See #127.
$expect('events file of a timed out attempt is not read by the next attempt', 'Untested', $scored(
    '$m = '.var_export($marker, true).'; $e = ""; foreach ($argv as $a) { if (str_starts_with($a, "--log-events-text=")) { $e = substr($a, 18); } } if (! file_exists($m)) { touch($m); file_put_contents($e, "Test Runner Started\nTest Prepared (Tests\ExampleTest::test_it)\n"); sleep(30); } exit(2);'
));
@unlink($marker);

exit($failures === 0 ? 0 : 1);
