<?php

declare(strict_types=1);

// Checks the behaviors that keep a mutant from being scored killed without a test running: the
// stream wrapper's lock operation (a shared lock denies writes on Windows), the separators of
// argv[0], and the probe that aborts a run whose mutant command cannot be launched. Run by
// tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when every check holds,
// 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#172.

use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Contracts\Printer;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\Printers\DefaultPrinter;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Mutate\Tester\MutationTestRunner;
use Pest\Support\Container;

$failures = 0;

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : ": $detail"));
};

// --- StreamWrapper::stream_lock() -------------------------------------------------------------

$file = tempnam(sys_get_temp_dir(), 'mutate-lock-');

/** A wrapper that holds a handle on $file, as stream_open() leaves it. */
$wrapper = static function () use ($file): array {
    $handle = fopen($file, 'c+');
    $wrapper = new StreamWrapper;
    (new ReflectionProperty(StreamWrapper::class, 'resource'))->setValue($wrapper, $handle);

    return [$wrapper, $handle];
};

/** Whether a second handle on $file can take $operation without blocking. */
$other = static function (int $operation) use ($file): bool {
    $handle = fopen($file, 'c+');
    $taken = flock($handle, $operation | LOCK_NB);
    fclose($handle);

    return $taken;
};

[$locker, $held] = $wrapper();

$expect('the capability probe (operation 0) is answered true', $locker->stream_lock(0) === true);
$expect('the probe takes no lock', $other(LOCK_EX));

$expect('LOCK_EX is taken', $locker->stream_lock(LOCK_EX) === true);
$expect('LOCK_EX is exclusive: another handle cannot take LOCK_SH', ! $other(LOCK_SH));
$expect('a write goes through the handle holding LOCK_EX', fwrite($held, 'locked') === 6);
$expect('LOCK_UN releases it', $locker->stream_lock(LOCK_UN) === true && $other(LOCK_EX));

$expect('LOCK_SH is taken', $locker->stream_lock(LOCK_SH) === true);
$expect('LOCK_SH is shared: another handle can take LOCK_SH', $other(LOCK_SH));
$expect('LOCK_SH excludes: another handle cannot take LOCK_EX', ! $other(LOCK_EX));
$locker->stream_lock(LOCK_UN);

$expect('LOCK_EX | LOCK_NB is taken when free', $locker->stream_lock(LOCK_EX | LOCK_NB) === true);
$blocked = $wrapper();
$expect('LOCK_EX | LOCK_NB fails, without blocking, when another handle holds the lock', $blocked[0]->stream_lock(LOCK_EX | LOCK_NB) === false);
fclose($blocked[1]);

fclose($held);
unlink($file);

// --- MutationTestRunner::setOriginalArguments() and the launch probe ---------------------------------

$arguments = static fn (MutationTestRunner $runner): array => (new ReflectionProperty(MutationTestRunner::class, 'originalArguments'))->getValue($runner);

$runner = new MutationTestRunner;
$runner->setOriginalArguments(['vendor/bin/pest', '--filter=a/b', 'tests/Unit']);
$expect(
    'argv[0] gets the directory separator of the platform, the other arguments are left alone',
    $arguments($runner) === [str_replace('/', DIRECTORY_SEPARATOR, 'vendor/bin/pest'), '--filter=a/b', 'tests/Unit'],
    implode(' ', $arguments($runner)),
);

if (DIRECTORY_SEPARATOR === '/') {
    // The case above compares the argument with itself here, so it can fail only on Windows (UAMS-Web/patches-pest-plugin-mutate#253).
    fwrite(STDOUT, "skip  argv[0] changes its separators: Windows only\n");
}

$runner = new MutationTestRunner;
$runner->setOriginalArguments([]);
$expect('no arguments stay none', $arguments($runner) === []);

$canLaunch = static function (array $argv): bool {
    $runner = new MutationTestRunner;
    $runner->setOriginalArguments($argv);

    return (new ReflectionMethod(MutationTestRunner::class, 'canLaunchMutantProcess'))->invoke($runner);
};

$missing = 'mutate-no-such-executable-'.bin2hex(random_bytes(4));
$expect('the probe accepts a command that launches', $canLaunch([PHP_BINARY]));
$expect('the probe refuses a command that cannot be launched', ! $canLaunch([$missing]));
$expect('the probe accepts a run with no arguments', $canLaunch([]));

// --- run() aborts instead of scoring mutants it cannot run ---------------------------------------

$printer = new class(new Symfony\Component\Console\Output\NullOutput) extends DefaultPrinter
{
    /** @var array<int, string> */
    public array $errors = [];

    public function reportError(string $message): void
    {
        $this->errors[] = $message;
    }
};

$configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);
$repository = new class($configuration) extends ConfigurationRepository
{
    public function __construct(private readonly Configuration $configuration) {}

    public function mergedConfiguration(): Configuration
    {
        return $this->configuration;
    }
};

$telemetry = new TelemetryRepository;
$telemetry->initialTestSuiteDuration(1.0);

$container = Container::getInstance();
$container->add(Printer::class, $printer);
$container->add(ConfigurationRepository::class, $repository);
$container->add(TelemetryRepository::class, $telemetry);
$container->add(Psr\SimpleCache\CacheInterface::class, new NullStore);

// A report that exists, so run() reaches the probe; its contents are never a coverage report.
$report = tempnam(sys_get_temp_dir(), 'mutate-report-');
file_put_contents($report, '<?php return "not a coverage report";');
putenv('PEST_MUTATE_COVERAGE_REPORT='.$report);
putenv('PEST_MUTATE_SUITE_SECONDS=5');

$run = static function (array $argv) use ($printer): array {
    $printer->errors = [];
    $runner = new MutationTestRunner;
    $runner->setOriginalArguments($argv);

    return [$runner->run(), $printer->errors];
};

[$status, $errors] = $run([$missing]);
$expect('run() exits 1 when the mutant command cannot be launched', $status === 1, (string) $status);
$expect(
    'and says so, naming the command, before any mutant is scored',
    count($errors) === 1 && str_starts_with($errors[0], 'Cannot launch the mutant test process ('.$missing.')') && str_contains($errors[0], 'Every mutant would be reported as killed'),
    implode(' | ', $errors),
);

[$status, $errors] = $run([PHP_BINARY]);
$expect(
    'a command that launches passes the probe and goes on to read the report',
    count($errors) === 1 && str_contains($errors[0], 'cannot be loaded') && ! str_contains($errors[0], 'Cannot launch'),
    implode(' | ', $errors),
);

putenv('PEST_MUTATE_COVERAGE_REPORT');
putenv('PEST_MUTATE_SUITE_SECONDS');
unlink($report);

exit($failures === 0 ? 0 : 1);
