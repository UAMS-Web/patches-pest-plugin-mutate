<?php

declare(strict_types=1);

// Drives the patched MutationTest through launches that pass the child's limit. Process::start() ends by checking the limit and
// throws when it has passed, which a loaded machine can do. A test cannot slow proc_open() itself, so this loads Symfony's own
// Process with one line added before that last check: a launch picked to overrun has its start time moved back past the limit.
// Run by tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise. Three
// cases also wait out a real 5 s limit.
// See UAMS-Web/patches-pest-plugin-mutate#204.

use Composer\Autoload\ClassLoader;
use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

/** Which of the launches to come pass their limit, oldest first. A launch beyond the list does not. */
final class LaunchClock
{
    /** @var array<int, bool> */
    public static array $overruns = [];
}

$source = null;
foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $file = $loader->findFile(Process::class);
    if ($file !== false) {
        $source = (string) file_get_contents($file);
        break;
    }
}

// Anchored on the check alone: what sits before it differs between symfony/process releases (8.2.3 wrapped updateStatus() in a try).
$last = '/(\$this->checkTimeout\(\);\s+\}\s+\/\*\*[^\/]*?Restarts the process)/';
$patched = preg_replace($last, 'if (\array_shift(\LaunchClock::$overruns)) { $this->starttime -= $this->timeout + 1; } $1', (string) $source, -1, $count);

if (class_exists(Process::class, false) || $count !== 1) {
    fwrite(STDOUT, "FAIL  could not add the clock to Symfony's Process::start()\n");
    exit(1);
}

eval('?>'.$patched);

$failures = 0;

$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

/** How the mutant is scored when its child runs $code and the launches in $overruns pass their limit: the result's name, or the error. */
$scored = static function (string $code, array $overruns): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(0.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $script = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-launch-'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($script, '<?php '.$code);

    LaunchClock::$overruns = $overruns;

    try {
        $test = new MutationTest($mutation);
        $test->start([realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]], $configuration, [PHP_BINARY, $script]);

        for ($i = 0; $i < 800 && ! $test->hasFinished(); $i++) {
            usleep(50_000);
        }

        return $test->result()->name;
    } catch (Throwable $e) {
        return $e::class;
    } finally {
        LaunchClock::$overruns = [];
        @unlink($script);
    }
};

// Each child lasts long enough to still be running when its launch is checked.
$passes = 'usleep(1_500_000); foreach ($argv as $a) { if (str_starts_with($a, "--log-junit=")) { file_put_contents(substr($a, 12), "<testsuites><testsuite><testcase name=\\"t\\"/></testsuite></testsuites>"); } } exit(0);';
$fails = 'usleep(1_500_000); echo "  Tests:    1 failed\n"; exit(1);';
$hangsWhileMutated = 'if (getenv("PEST_MUTATION_TESTING") !== false) { sleep(30); } '.$passes;

$expect('control: no launch overruns', 'Tested', $scored($fails, []));
$expect('first launch overruns, the second attempt kills the mutant', 'Tested', $scored($fails, [true]));
$expect('first launch overruns, the second attempt passes', 'Untested', $scored($passes, [true]));
$expect('both mutated launches overrun, the run without the mutation passes', 'Untested', $scored($passes, [true, true]));
$expect('all three launches overrun', 'Untested', $scored($passes, [true, true, true]));
$expect('first launch overruns, the second attempt hangs, the run without the mutation passes', 'Untested', $scored($hangsWhileMutated, [true]));
$expect('only the second launch overruns, the run without the mutation passes', 'Untested', $scored($hangsWhileMutated, [false, true]));

// The first attempt writes a report with a testcase and then runs past the limit; the second ends without opening it. The second
// must not be scored from the first one's report, so it ran no test and is untested, not a kill.
$marker = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-launch-marker-'.getmypid();
@unlink($marker);
$expect('report of a timed out attempt is not read by the next attempt', 'Untested', $scored(
    '$m = '.var_export($marker, true).'; if (! file_exists($m)) { touch($m); foreach ($argv as $a) { if (str_starts_with($a, "--log-junit=")) { file_put_contents(substr($a, 12), "<testsuites><testsuite><testcase name=\\"t\\"/></testsuite></testsuites>"); } } sleep(30); } exit(255);',
    []
));
@unlink($marker);

exit($failures === 0 ? 0 : 1);
