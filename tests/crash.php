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

// Drives the real MutationTest::hasFinished() of the patched tree with a child that exits as a
// crashed or an empty one does, and reads how the mutant is scored. Run by tests/check.sh with
// the patched tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise.
// See UAMS-Web/patches-pest-plugin-mutate#27.

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The initial suite duration every case here gives the plugin. A child's time limit is derived from it (36 seconds), so a real PHPUnit
 * or Pest child slowed by a loaded machine stays inside it; with the 3.9 seconds used before, the limit was 8 seconds, and a slow child
 * was scored a timeout or, after the plugin's retries, untested. See UAMS-Web/patches-pest-plugin-mutate#216.
 */
const PEST_MUTATE_CRASH_SUITE_DURATION = 30.0;

/**
 * What to report for a child that exited with $status without ever running, or null for a status that is a run's own. Windows exits
 * 0xC0000142 (-1073741502) when it cannot initialize a new process, which a loaded machine produces and the patch scores untested.
 */
function pest_mutate_child_not_run(?int $status): ?string
{
    return $status === -1073741502 ? 'a child that Windows could not start (exit -1073741502)' : null;
}

/**
 * Waits for the child of $test to be scored and returns the result's name. A child not scored by the time the plugin's own retries
 * could all have run out is reported as not finished, and one that never started as such, so a busy machine fails a case with that
 * message and not with a scoring result. Lets whatever hasFinished() throws through.
 */
function pest_mutate_scored_result(MutationTest $test): string
{
    $wait = 4 * MutationTest::childTimeout(PEST_MUTATE_CRASH_SUITE_DURATION, false);
    $deadline = microtime(true) + $wait;
    while (! $test->hasFinished()) {
        if (microtime(true) >= $deadline) {
            return sprintf('a child that did not finish within %d seconds', $wait);
        }
        usleep(50_000);
    }

    $process = (new ReflectionProperty(MutationTest::class, 'process'))->getValue($test);

    return pest_mutate_child_not_run($process->getExitCode()) ?? $test->result()->name;
}

$failures = 0;

$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

// The harness's own reading of a child that never ran, as a value so it is checked on every platform, with a run's statuses as controls.
$expect('a status Windows gives a process it cannot start is reported as one', 'a child that Windows could not start (exit -1073741502)', pest_mutate_child_not_run(-1073741502) ?? 'a run');
foreach ([0, 1, 2, 137, 255, -1073741571] as $status) {
    $expect('exit status '.$status.' is read as a run', 'a run', pest_mutate_child_not_run($status) ?? 'a run');
}

/** How the mutant is scored when its child runs $code and writes no junit report: the result's name, or "refused" when hasFinished() throws, which the patch no longer does. */
$scored = static function (string $code): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(PEST_MUTATE_CRASH_SUITE_DURATION);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $covered = [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]];
    $test->start($covered, $configuration, [PHP_BINARY, pest_mutate_php_script($code)]);

    try {
        return pest_mutate_scored_result($test);
    } catch (RuntimeException) {
        return 'refused';
    }
};

// A child that crashes after printing a failed test: a kill (`Tested`), not an aborted run.
$expect('crash that printed a failed test (scored a kill)', 'Tested', $scored('echo "  \033[90mTests:\033[39m    \033[31;1m1 failed\033[39;22m, 122 pending\n"; exit(1);'));
// A child that fails without printing a failed test ran no test: untested.
$expect('failure that printed no failed test', 'Untested', $scored('echo "boot failure\n"; exit(1);'));
// A child killed by a fatal error (memory exhausted by the mutant) prints no summary, only PHPUnit's
// premature-end line naming the test it was running: a kill. See #34.
$expect('fatal error naming the test it was running (scored a kill)', 'Tested', $scored('fwrite(STDERR, "Fatal error: Allowed memory size of 1073741824 bytes exhausted (tried to allocate 671088640 bytes) in /x.php on line 493\nFatal error: Premature end of PHP process when running P\\Tests\\Unit\\FooTest::__pest_evaluable_it_x@dataset \"a\" with data (1).\n"); exit(255);'));
// A child that dies before any test starts (a missing dataset while collecting tests) names no test: untested.
$expect('fatal error before any test started', 'Untested', $scored('fwrite(STDERR, "Fatal error: Uncaught Pest\\Exceptions\\DatasetMissing: A test with the name `x` does not have a dataset named `y`.\n"); exit(255);'));
// A child that dies of a compile-time fatal error in the mutated file (`[] = $x;` from `[$a] = $x;`) names that
// file and cannot have passed: a kill. A fatal error in any other file is a boot failure: untested. See #40.
$mutated = var_export(realpath(__FILE__), true);
$expect('compile error in the mutated file (scored a kill)', 'Tested', $scored('fwrite(STDERR, "PHP Fatal error:  Cannot use empty list in ".'.$mutated.'." on line 199\n"); exit(255);'));
$expect('compile error in another file', 'Untested', $scored('fwrite(STDERR, "PHP Fatal error:  Cannot use empty list in /elsewhere/Other.php on line 199\n"); exit(255);'));
// A child that runs past PHP's time limit (a mutant that never leaves a loop, under a test suite that calls set_time_limit())
// did not pass: a kill. See #41.
$expect('time limit exceeded (scored a kill)', 'Tested', $scored('fwrite(STDERR, "PHP Fatal error:  Maximum execution time of 2 seconds exceeded in /x/Foo.php on line 12\n"); exit(255);'));
$expect('time limit exceeded, plain fatal line', 'Tested', $scored('echo "Fatal error: Maximum execution time of 1 second exceeded in /x/Foo.php on line 12\n"; exit(255);'));
// A child that exhausts the hard memory limit (a mutant that makes a loop grow an array without end) did not pass: a kill. See #45.
$expect('hard memory limit exhausted (scored a kill)', 'Tested', $scored('echo "Hard memory limit of 3221225472 bytes exhausted (tried to allocate 262144 bytes) in /x/Foo.php on line 12\n"; exit(137);'));
// A child that overflows the stack on Windows exits 0xC00000FD (-1073741571) and prints nothing: a kill. See #58.
// PHP truncates an exit status above 255 on Linux and macOS, so the case runs only where a child can report it.
if (DIRECTORY_SEPARATOR === '\\') {
    $expect('silent Windows stack-overflow exit (scored a kill)', 'Tested', $scored('exit(-1073741571);'));
} else {
    fwrite(STDOUT, "skip  silent Windows stack-overflow exit (scored a kill): Windows only\n");
}
// Any other silent failure ran no test, so matching the exit code and not the empty output keeps these untested.
$expect('silent exit 1', 'Untested', $scored('exit(1);'));
$expect('silent exit 255', 'Untested', $scored('exit(255);'));
if (DIRECTORY_SEPARATOR === '\\') {
    $expect('silent exit with another Windows status', 'Untested', $scored('exit(-1073741819);'));
} else {
    fwrite(STDOUT, "skip  silent exit with another Windows status: Windows only\n");
}
// A child that ends through the code's own `exit` while a test runs (a mutant removes the call before an `exit;`) prints nothing and
// writes no report, and PHPUnit's events log is what shows a test was running. See #60.
$events = static fn (string $lines): string => 'foreach ($argv as $a) { if (str_starts_with($a, "--log-events-text=")) { file_put_contents(substr($a, 18), '.var_export($lines, true).'); } }';
$started = "Test Runner Started\nTest Prepared (Tests\ExampleTest::test_it)\n";
$expect('silent exit while a test runs (scored a kill)', 'Tested', $scored($events($started).' exit(2);'));
// The same with `--with-telemetry` given to the run, which puts the times and the memory in front of each line. See #250.
$telemetryStarted = "[00:00:00.041 / 00:00:00.041] [12582912 bytes] Test Runner Started\n[00:00:00.052 / 00:00:00.011] [12582912 bytes] Test Prepared (Tests\ExampleTest::test_it)\n";
$expect('silent exit while a test runs, with telemetry (scored a kill)', 'Tested', $scored($events($telemetryStarted).' exit(2);'));
$expect('silent exit after every test finished, with telemetry', 'Untested', $scored($events($telemetryStarted."[00:00:00.060 / 00:00:00.008] [12582912 bytes] Test Finished (Tests\ExampleTest::test_it)\n").' exit(2);'));
// A control: the same silent exit before any test started names no test, so it stays untested.
$expect('silent exit before any test started', 'Untested', $scored($events("Test Runner Started\nTest Suite Loaded (1 tests)\n").' exit(2);'));
// The events file is removed as soon as it has been read, while the mutant still exists, and not left for the
// destructor: a run that ends without destructors (a cancelled CI job) would otherwise leave one per mutant scored.
$eventsFileAfterScoring = static function (string $code): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(PEST_MUTATE_CRASH_SUITE_DURATION);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $covered = [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]];
    $test->start($covered, $configuration, [PHP_BINARY, pest_mutate_php_script($code)]);

    $result = pest_mutate_scored_result($test);
    if (str_starts_with($result, 'a child that ')) {
        return $result;
    }

    $events = (new ReflectionProperty(MutationTest::class, 'reportPath'))->getValue($test).'.events';

    return file_exists($events) ? 'left behind' : 'removed';
};
$expect('the events file is removed once read', 'removed', $eventsFileAfterScoring($events($started).' exit(2);'));

// Every test that started also finished, so the silent exit is not inside one: untested.
$expect('silent exit after every test finished', 'Untested', $scored($events($started."Test Finished (Tests\ExampleTest::test_it)\n").' exit(2);'));

// Which accepted forms rest on fabricated child output: the failed-test summary, the fatal error naming the mutated file, PHP's time
// limit, the hard memory limit and the Windows stack-overflow exit are only ever fed to hasFinished() as strings or an exit status
// above. The events-log line format is fabricated above and also read from a real Pest child below (#130); the premature-end line
// is also read from a real PHPUnit child.
//
// The same through a real PHPUnit child, which checks that it accepts the `--log-events-text` option the patched command line now carries.
// PHPUnit's own output for a child that exits mid-test already names the test, so these two do not need the events log to pass; the
// fixtures above are what do.
$phpunit = dirname((new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName(), 2).'/phpunit/phpunit/phpunit';
$fixtureDir = sys_get_temp_dir().'/exit-fixture-'.getmypid();
@mkdir($fixtureDir);
$fixture = $fixtureDir.'/ExampleTest.php';
// The child is given Pest's `--bail`, which PHPUnit does not know, so a wrapper drops it and runs PHPUnit.
$wrapper = sys_get_temp_dir().'/exit-wrapper-'.getmypid().'.php';
file_put_contents($wrapper, '<?php $_SERVER["argv"] = array_values(array_filter($_SERVER["argv"], static fn (string $a): bool => $a !== "--bail")); $argv = $_SERVER["argv"]; require '.var_export($phpunit, true).';');
$real = static function (string $body, ?string $file = null) use ($wrapper, $fixture): string {
    file_put_contents($fixture, $file ?? "<?php\nnamespace Tests;\nfinal class ExampleTest extends \PHPUnit\Framework\TestCase\n{\n    public function test_it(): void\n    {\n        ".$body."\n    }\n}\n");

    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(PEST_MUTATE_CRASH_SUITE_DURATION);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $covered = [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]];
    $test->start($covered, $configuration, [PHP_BINARY, $wrapper, '--no-configuration', $fixture]);

    try {
        return pest_mutate_scored_result($test);
    } catch (RuntimeException) {
        return 'refused';
    }
};
$expect('real PHPUnit child that calls exit in a test (scored a kill)', 'Tested', $real('exit;'));
$expect('real PHPUnit child whose test passes', 'Untested', $real('$this->assertTrue(true);'));
// A mutant that breaks the test file while it loads (a throw at load time, as an emptied dataset does) ran no test, so it is untested and
// the run goes on; it used to end the run. See UAMS-Web/patches-pest-plugin-mutate#124 and #128.
$expect('real PHPUnit child that fails while the test file loads', 'Untested', $real('', "<?php\nnamespace Tests;\nthrow new \\RuntimeException('failed while loading');\n"));
@unlink($fixture);
@rmdir($fixtureDir);
@unlink($wrapper);

// A real Pest child that ends through `exit` in a test prints no premature-end line (only PHPUnit's own runner does) and writes no
// report, so the events log is the only thing that shows a test was running: with that check disabled the mutant is scored untested.
// This case therefore fails when `$endedMidTest` is forced to false, which no case above does. It runs in the tree that holds the
// patched vendor directory, where Pest takes its project root from, and needs that tree to carry no tests of its own. See #130.
$vendor = dirname((string) $GLOBALS['argv'][1]);
$project = dirname($vendor);
$pest = $vendor.'/bin/pest';
if (is_file($pest) && ! file_exists($project.'/tests') && ! file_exists($project.'/phpunit.xml')) {
    // Pest finds its plugins, and with them the default `tests` directory, in vendor/pest-plugins.json, which pestphp/pest-plugin
    // writes when Composer runs with plugins. tests/check.sh installs without them, so write the file the way that plugin does:
    // every installed package's extra.pest.plugins.
    $pluginList = $vendor.'/pest-plugins.json';
    $wrotePluginList = false;
    if (! is_file($pluginList)) {
        $installed = json_decode((string) file_get_contents($vendor.'/composer/installed.json'), true);
        $plugins = [];
        foreach ($installed['packages'] ?? [] as $package) {
            $plugins = array_merge($plugins, $package['extra']['pest']['plugins'] ?? []);
        }
        $wrotePluginList = file_put_contents($pluginList, json_encode($plugins)) !== false;
    }
    mkdir($project.'/tests', 0777, true);
    // A configuration of its own, so Pest does not generate one (that path failed on a Linux runner).
    file_put_contents($project.'/phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit colors="false" cacheDirectory=".phpunit.cache">
  <testsuites><testsuite name="t"><directory>tests</directory></testsuite></testsuites>
</phpunit>
XML);
    $pestTest = $project.'/tests/ExitTest.php';
    $runPest = static function (string $body) use ($pest, $project, $pestTest): array {
        file_put_contents($pestTest, "<?php\n\ndeclare(strict_types=1);\n\nit('ends in a test', function (): void {\n    ".$body."\n});\n");

        $log = $project.'/pest-events.txt';
        @unlink($log);
        $process = proc_open([PHP_BINARY, $pest, '--log-events-text='.$log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project);
        $output = (string) preg_replace("/\x1b\[[0-9;]*m/", '', stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $events = (string) @file_get_contents($log);
        @unlink($log);

        return [$status, $output, $events];
    };

    // What the real child leaves behind, so the case below is known to rest on the events log and not on the output.
    [$status, $output, $events] = $runPest('exit;');
    $expect('real Pest child that exits in a test prints no premature-end line', 'yes', preg_match('/Premature end/', $output) === 1 ? 'no' : 'yes');
    $expect('real Pest child that exits in a test leaves a test prepared and not finished', '1 prepared, 0 finished', sprintf('%d prepared, %d finished', preg_match_all('/^Test Prepared \(/m', $events), preg_match_all('/^Test Finished \(/m', $events)));
    $expect('real Pest child that exits in a test exits non-zero, not with the Windows stack-overflow status', 'yes', $status !== 0 && $status !== -1073741571 ? 'yes' : 'no');

    $pestScored = static function (string $body) use ($runPest, $pest, $project): string {
        $runPest($body);

        $telemetry = new TelemetryRepository;
        $telemetry->initialTestSuiteDuration(PEST_MUTATE_CRASH_SUITE_DURATION);
        Container::getInstance()->add(TelemetryRepository::class, $telemetry);

        $path = __FILE__;
        $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
        $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

        $test = new MutationTest($mutation);
        $covered = [realpath($path) => [1 => ['P\Tests\ExitTest::__pest_evaluable_it_ends_in_a_test']]];
        $previous = getcwd();
        chdir($project);

        try {
            $test->start($covered, $configuration, [PHP_BINARY, $pest]);

            return pest_mutate_scored_result($test);
        } catch (RuntimeException) {
            return 'refused';
        } finally {
            chdir((string) $previous);
        }
    };
    $expect('real Pest child that calls exit in a test (scored a kill, by the events log)', 'Tested', $pestScored('exit;'));
    $expect('real Pest child whose test passes', 'Untested', $pestScored('expect(true)->toBeTrue();'));

    @unlink($pestTest);
    @unlink($project.'/phpunit.xml');
    foreach (glob($project.'/.phpunit.cache/*') ?: [] as $cacheFile) {
        @unlink($cacheFile);
    }
    @rmdir($project.'/.phpunit.cache');
    @rmdir($project.'/tests');
    if ($wrotePluginList) {
        @unlink($pluginList);
    }
} else {
    $expect('a real Pest child can be run here', 'yes', 'no: '.$pest.' is missing, or the tree already has tests/ or phpunit.xml');
}

// A child that exits 0 with no report ran no test: untested.
$expect('success that wrote no report', 'Untested', $scored('exit(0);'));

exit($failures === 0 ? 0 : 1);
