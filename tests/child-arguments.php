<?php

declare(strict_types=1);

// Drives the real MutationTest::start() of the patched tree and reads the arguments it gave the
// mutant child, for a run started with each option a child must not inherit and each it must.
// Run by tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when every
// case holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#162.

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

$failures = 0;

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : ": $detail"));
};

/**
 * The arguments a child is given for a run started with $arguments, after the interpreter and
 * the stand-in script that begin every command here.
 *
 * @param  array<int, string>  $arguments
 * @return array<int, string>
 */
$child = static function (array $arguments): array {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(1.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $path = __FILE__;
    $mutation = new Mutation(new SplFileInfo($path, '', basename($path)), 'id', 'mutator', 1, 1, '', $path);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);

    $test = new MutationTest($mutation);
    $covered = [realpath($path) => [1 => ['\Tests\ExampleTest::test_it']]];
    $test->start($covered, $configuration, [PHP_BINARY, '-r', 'sleep(30);', ...$arguments]);

    $process = (new ReflectionProperty(MutationTest::class, 'process'))->getValue($test);
    $command = (new ReflectionProperty(Process::class, 'commandline'))->getValue($process);
    $process->stop(0);

    // The three leading arguments are the interpreter, `-r` and the script, then what the run was given.
    return array_slice($command, 3);
};

// What the run's own arguments leave in the child, ignoring the arguments the plugin adds itself.
$left = static function (array $arguments) use ($child): array {
    $got = $child($arguments);

    return array_values(array_filter($arguments, static fn (string $a): bool => in_array($a, $got, true)));
};

$filters = static fn (array $got): int => count(array_filter($got, static fn (string $a): bool => str_starts_with($a, '--filter')));

// The child's own filter carries its value as it is: a quote around it would be passed on to PHPUnit
// as part of the pattern, and a pattern that begins with a quote is read as a quote-delimited regex.
$own = array_values(array_filter($child([]), static fn (string $a): bool => str_starts_with($a, '--filter')));
$expect('the child filter is `--filter=` and the pattern, without quotes', $own === ['--filter=ExampleTest::(.*)test_it'], implode(' ', $own));

// The run's own filter: the child carries its own, once.
foreach ([['--filter=adds'], ['--filter', 'adds'], ['--filter']] as $given) {
    $got = $child($given);
    $expect('a run given `'.implode(' ', $given).'` leaves the child one --filter of its own', $filters($got) === 1 && ! in_array('adds', $got, true), implode(' ', $got));
}

// --shard and the parallel runner's options, with their value as the next argument or after an equals sign.
foreach ([
    ['--max-batch-size', '10'], ['--max-batch-size=10'], ['--max-processes', '2'], ['--max-processes=2'],
    ['--passthru-php', '-d x=1'], ['--passthru-php=-d x=1'], ['--processes', '4'], ['--processes=4'],
    ['--shard', '1/2'], ['--shard=1/2'],
    ['--runner', 'WrapperRunner'], ['--runner=WrapperRunner'], ['--tmp-dir', 'x'], ['--tmp-dir=x'],
    ['--shard-test-distribution', 'round-robin'], ['--shard-test-distribution=round-robin'],
    ['--shard-test-distribution-seed', '1'], ['--shard-test-distribution-seed=1'],
    ['-m', '3'], ['-m3'], ['--functional'], ['--no-test-tokens'], ['--update-shards'], ['--verbose'],
] as $given) {
    $got = $child([...$given, 'tests/Unit']);
    $expect('the child does not inherit `'.implode(' ', $given).'`, and keeps the path after it', array_values(array_intersect($got, $given)) === [] && in_array('tests/Unit', $got, true), implode(' ', $got));
}

// What it must keep: an option that merely starts like one dropped, a stop option and a path.
foreach ([['--stop-on-failure'], ['--mutate-more'], ['tests/Unit'], ['--min=80']] as $given) {
    $expect('the child keeps `'.implode(' ', $given).'`', $left($given) === $given, implode(' ', $child($given)));
}

// The coverage options: the option goes, and its value goes with it, so the value is not read as a test path.
foreach ([
    ['--coverage'], ['--coverage-text'], ['--coverage-php=r.php'], ['--coverage-html=out'],
    ['--coverage-php', 'r.php'], ['--coverage-html', 'out'], ['--coverage-clover', 'c.xml'], ['--coverage-cobertura', 'c.xml'],
    ['--coverage-crap4j', 'c.xml'], ['--coverage-xml', 'out'], ['--coverage-filter', 'src'],
] as $given) {
    $got = $child([...$given, 'tests/Unit']);
    $expect('the child does not inherit `'.implode(' ', $given).'`, and keeps the path after it', array_values(array_intersect($got, $given)) === [] && in_array('tests/Unit', $got, true), implode(' ', $got));
}

// Every coverage option PHPUnit takes a value for (`name=`, not the optional `name==` of `--coverage-text`),
// read from its own option table, so an option a later PHPUnit adds is caught here and not by a mutant run.
$long = (new ReflectionClassConstant(PHPUnit\TextUI\CliArguments\Builder::class, 'LONG_OPTIONS'))->getValue();
$valued = array_values(array_filter($long, static fn (string $option): bool => preg_match('/^coverage-[a-z0-9-]+=$/', $option) === 1));
$expect('PHPUnit has coverage options that take a value, including openclover', count($valued) >= 7 && in_array('coverage-openclover=', $valued, true), implode(' ', $valued));
foreach ($valued as $option) {
    $name = '--'.rtrim($option, '=');
    foreach ([[$name, 'out.value'], [$name.'=out.value']] as $given) {
        $got = $child([...$given, 'tests/Unit']);
        $expect('the child does not inherit `'.implode(' ', $given).'`, and keeps the path after it', array_values(array_intersect($got, $given)) === [] && ! in_array('out.value', $got, true) && in_array('tests/Unit', $got, true), implode(' ', $got));
    }
}

// The run's own report and event log: the child writes its own of each, and PHPUnit refuses either twice.
foreach (['--log-junit', '--log-events-text'] as $option) {
    foreach ([[$option, 'run.out'], [$option.'=run.out']] as $given) {
        $got = $child([...$given, 'tests/Unit']);
        $ours = array_values(array_filter($got, static fn (string $a): bool => str_starts_with($a, $option.'=') || $a === $option));
        $expect('the child does not inherit `'.implode(' ', $given).'` and has exactly one `'.$option.'` of its own', count($ours) === 1 && ! in_array('run.out', $got, true) && $ours[0] !== $option.'=run.out' && in_array('tests/Unit', $got, true), implode(' ', $got));
    }
}

// PHPUnit's parser accepts any unique prefix of a long option, and counts a repeated option by its full name, so an abbreviated
// form kept in the child would sit beside the child's own. Fixed forms first (`--coverage-jsonl` is only in newer PHPUnit's
// table, so the loop below cannot reach it on an older one), then every unique prefix of each stripped option from the table.
foreach ([
    [['--fi=adds'], 'adds'], [['--fi', 'adds'], 'adds'], [['--fil=adds'], 'adds'], [['--fil', 'adds'], 'adds'],
    [['--log-ju=r.xml'], 'r.xml'], [['--log-ju', 'r.xml'], 'r.xml'],
    [['--log-events-t=run.txt'], 'run.txt'], [['--log-events-t', 'run.txt'], 'run.txt'],
    [['--coverage-htm', 'out.value'], 'out.value'], [['--coverage-jsonl', 'out.value'], 'out.value'], [['--coverage-jsonl=out.value'], 'out.value'],
] as [$given, $value]) {
    $got = $child([...$given, 'tests/Unit']);
    $expect('the child does not inherit `'.implode(' ', $given).'`, and keeps the path after it', array_values(array_intersect($got, $given)) === [] && ! in_array($value, $got, true) && in_array('tests/Unit', $got, true), implode(' ', $got));
}

$names = array_map(static fn (string $option): string => '--'.rtrim($option, '='), $long);
foreach (['--filter', '--log-junit', '--log-events-text'] as $full) {
    for ($length = 3; $length < strlen($full); $length++) {
        $prefix = substr($full, 0, $length);
        $owners = array_filter($names, static fn (string $name): bool => str_starts_with($name, $prefix));
        if ($owners !== [$full] && array_values($owners) !== [$full]) {
            continue;
        }
        foreach ([[$prefix.'=run.out'], [$prefix, 'run.out']] as $given) {
            $got = $child([...$given, 'tests/Unit']);
            $expect('the child does not inherit the abbreviation `'.implode(' ', $given).'`', array_values(array_intersect($got, $given)) === [] && ! in_array('run.out', $got, true) && in_array('tests/Unit', $got, true), implode(' ', $got));
        }
    }
}

// A literal `--` the run was given, with the paths after it, ends the child's command: PHPUnit reads everything after it as a
// path, so the child's own options must come before it and the run's paths stay after it.
$got = $child(['--', 'tests/Unit', '--looks-like-an-option']);
$dash = array_search('--', $got, true);
$ownOptions = array_keys(array_filter($got, static fn (string $a): bool => $a === '--bail' || str_starts_with($a, '--filter=') || str_starts_with($a, '--log-')));
$expect('the child keeps the run\'s `--` and its paths at the end', $dash !== false && array_slice($got, (int) $dash) === ['--', 'tests/Unit', '--looks-like-an-option'], implode(' ', $got));
$expect('every option of the child comes before the `--`', $dash !== false && $ownOptions !== [] && max($ownOptions) < $dash, implode(' ', $got));
$got = $child(['--fil=adds', '--', 'tests/Unit']);
$expect('an option before the `--` is still dropped', array_intersect($got, ['--fil=adds']) === [] && in_array('tests/Unit', $got, true), implode(' ', $got));

// On Windows the command line is limited, and the filter is measured against what room the other arguments leave. What follows a
// `--` is put back after the child's own options, so it must count in that measure as much as what precedes it: a tail that
// leaves no room for any filter is refused, and the same command with a short tail launches.
if (DIRECTORY_SEPARATOR === '\\') {
    $launched = static function (array $arguments) use ($child): string {
        try {
            $child($arguments);

            return 'launched';
        } catch (RuntimeException $e) {
            return 'refused';
        }
    };
    $expect('a short tail after `--` launches', $launched(['--', 'tests/Unit']) === 'launched');
    $expect('a long tail after `--` counts against the Windows filter budget', $launched(['--', str_repeat('a', 7500)]) === 'refused');
} else {
    fwrite(STDOUT, "skip  a tail after `--` counts against the Windows filter budget: Windows only\n");
}

// An argument after a bare `--coverage-text` or `--coverage` is not its value.
foreach (['--coverage', '--coverage-text'] as $bare) {
    $expect('`'.$bare.' tests/Unit` keeps tests/Unit', in_array('tests/Unit', $child([$bare, 'tests/Unit']), true));
}

exit($failures === 0 ? 0 : 1);
