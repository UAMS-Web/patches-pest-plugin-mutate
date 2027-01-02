<?php

declare(strict_types=1);

// Drives the real limit, the parallel loop of the patched MutationTestRunner, and the printer's summary. Run by tests/check.sh
// with the patched tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise. A limit is at least 5 s, so the
// cases take about 35 s together. See UAMS-Web/patches-pest-plugin-mutate#262.

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationSuite;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Mutate\Support\Printers\DefaultPrinter;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Tester\MutationTestRunner;
use Pest\Support\Container;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

/** The limit under a multiplier: $value null leaves the variable unset. */
$limit = static function (?string $value, float $duration, bool $widened): string {
    putenv('PEST_MUTATE_TIMEOUT_MULTIPLIER'.($value === null ? '' : '='.$value));
    $limit = (string) MutationTest::childTimeout($duration, $widened);
    putenv('PEST_MUTATE_TIMEOUT_MULTIPLIER');

    return $limit;
};

$expect('unset, short suite', '6', $limit(null, 1.0, false));
$expect('unset, long suite', '120', $limit(null, 100.0, false));
$expect('unset, widened', '300', $limit(null, 100.0, true));
$expect('empty', '120', $limit('', 100.0, false));
$expect('2', '240', $limit('2', 100.0, false));
$expect('1.5, short suite', '9', $limit('1.5', 1.0, false));
$expect('below 1 is not used', '120', $limit('0.5', 100.0, false));
$expect('a word is not used', '120', $limit('twice', 100.0, false));
$expect('above 100 is not used', '120', $limit('1e300', 100.0, false));

/**
 * How a parallel run scores one mutant whose child, counting every launch with the mutation on, sleeps past its limit for the
 * first $overruns of them and passes after that. The run without the mutation always passes.
 */
$run = static function (int $overruns, float $budget = 600.0): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(0.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $counter = tempnam(sys_get_temp_dir(), 'alone');
    $code = strtr(<<<'PHP'
        $mutated = getenv(%ENV%) !== false;
        $n = 0;
        if ($mutated) {
            file_put_contents(%COUNTER%, 'x', FILE_APPEND);
            clearstatcache();
            $n = filesize(%COUNTER%);
        }
        if ($mutated && $n <= %OVERRUNS%) {
            sleep(60);
        }
        foreach ($argv as $argument) {
            if (str_starts_with($argument, '--log-junit=')) {
                file_put_contents(substr($argument, 12), '<testsuites><testsuite tests="1"><testcase name="t"/></testsuite></testsuites>');
            }
        }
        PHP, ['%ENV%' => var_export(Mutate::ENV_MUTATION_TESTING, true), '%COUNTER%' => var_export($counter, true), '%OVERRUNS%' => (string) $overruns]);

    $script = tempnam(sys_get_temp_dir(), 'alone').'.php';
    file_put_contents($script, '<?php '.$code);

    $path = __FILE__;
    $test = new MutationTest(new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path));
    $configuration = new Configuration(false, [], [], [], [], true, 1, false, null, false, false, false, null, false, false);
    $repository = new class($configuration) extends ConfigurationRepository
    {
        public function __construct(private readonly Configuration $configuration) {}

        public function mergedConfiguration(): Configuration
        {
            return $this->configuration;
        }
    };
    Container::getInstance()->add(ConfigurationRepository::class, $repository);

    $suite = new MutationSuite;
    $suite->repository->add($test->mutation);
    $test = current($suite->repository->all())->tests()[0];

    $runner = new MutationTestRunner;
    $runner->aloneBudget = $budget;
    (new ReflectionProperty($runner, 'originalArguments'))->setValue($runner, [PHP_BINARY, $script]);
    (new ReflectionMethod($runner, 'runTestsInParallel'))->invoke($runner, $suite, [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]], 2);

    clearstatcache();
    $launches = filesize($counter);
    unlink($counter);
    unlink($script);

    return $test->result()->name.' after '.$launches;
};

// Two overruns with the other children running, then a pass alone: not a timeout.
$expect('overruns only under load', 'Untested after 3', $run(2));
$expect('a mutant that loops', 'Timeout after 3', $run(99));
// No time left for a run alone: the mutant keeps the verdict it was held with, and is not run again.
$expect('the runs alone are out of time', 'Timeout after 2', $run(99, 0.0));

// A timed-out mutant is named after the run, as an untested one is; a tested one is not.
$summary = static function (MutationTestResult $result): string {
    $path = __FILE__;
    $test = new MutationTest(new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'Pest\Mutate\Mutators\Logical\TrueToFalse', 7, 7, '-true +false', $path));
    $test->updateResult($result);
    $output = new BufferedOutput;
    Termwind\renderUsing($output);
    (new ReflectionMethod(DefaultPrinter::class, 'writeMutationTestSummary'))->invoke(new DefaultPrinter($output), $test);
    Termwind\renderUsing(null);
    $text = $output->fetch();

    return str_contains($text, 'TIMEOUT') && str_contains($text, basename($path)) && str_contains($text, '> Line 7: TrueToFalse') && str_contains($text, '-true +false') ? 'named' : (trim($text) === '' ? 'silent' : 'other: '.trim($text));
};

$expect('a timed-out mutant', 'named', $summary(MutationTestResult::Timeout));
$expect('a tested mutant', 'silent', $summary(MutationTestResult::Tested));

return $failures === 0 ? 0 : 1;
