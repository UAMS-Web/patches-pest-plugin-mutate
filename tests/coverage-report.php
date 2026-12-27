<?php

declare(strict_types=1);

// Drives a real `pest --mutate` run of a small project against the patched tree, to check what a
// run does when it is given a coverage report (PEST_MUTATE_COVERAGE_REPORT) and when it is not.
// A run given a report must not run the suite, must leave the report in place, and must score the
// same mutants as a run that produced its own report. A run given none must run the suite and
// remove its own report. A report that is missing or cannot be loaded must fail the run, naming
// the path. Run by tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when
// every check holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#138.

use Pest\Mutate\Plugins\Mutate;
use Symfony\Component\Process\Process;

$failures = 0;

$check = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : ': '.$detail));
};

if (! method_exists(Mutate::class, 'coverageReport')) {
    $check('the patched plugin names the report a run was given', false, 'Mutate::coverageReport() does not exist');
    exit(1);
}

// The two environment variables, read as the plugin reads them.
$setEnv = static function (string $name, ?string $value): void {
    putenv($value === null ? $name : $name.'='.$value);
};
$report = Mutate::ENV_COVERAGE_REPORT;
$seconds = Mutate::ENV_SUITE_SECONDS;

$setEnv($report, null);
$check('no report is named when the variable is unset', Mutate::coverageReport() === null);
$setEnv($report, '');
$check('no report is named when the variable is empty', Mutate::coverageReport() === null);
$setEnv($report, __FILE__);
$check('the report is the path the variable names', Mutate::coverageReport() === realpath(__FILE__));
$setEnv($report, 'tests/no-such-report.php');
$check('a path that does not exist is returned as written', Mutate::coverageReport() === 'tests/no-such-report.php');
$setEnv($report, null);

foreach ([[null, null], ['', null], ['abc', null], ['0', null], ['-3', null], ['1e400', null], ['12.5', 12.5], ['90', 90.0]] as [$given, $want]) {
    $setEnv($seconds, $given);
    $got = Mutate::suiteSeconds();
    $check(sprintf('suite seconds %s read as %s', var_export($given, true), var_export($want, true)), $got === $want, 'got '.var_export($got, true));
}

// A parallel run records the time its workers took, and the mutant time limit multiplies it by the
// process count, so a skipped run records the serial seconds divided by that count.
$setEnv($seconds, '60');
foreach ([[1, 60.0], [4, 15.0], [0, 60.0]] as [$processes, $want]) {
    $got = Mutate::skippedSuiteDuration($processes);
    $check(sprintf('60 serial seconds are recorded as %s for %d process(es)', var_export($want, true), $processes), $got === $want, 'got '.var_export($got, true));
}
$setEnv($seconds, null);
$check('no duration is recorded when none was given', Mutate::skippedSuiteDuration(4) === null);

// The rest runs pest, and a report is produced only by a run that collects coverage.
if (! extension_loaded('pcov') && ! extension_loaded('xdebug')) {
    // In CI the case must be built, or the check would pass with the patch left out.
    $ci = getenv('CI') !== false && getenv('CI') !== '';
    $failures += $ci ? 1 : 0;
    fwrite(STDOUT, sprintf("%s  no coverage driver (pcov or xdebug) is loaded, so no report can be produced\n", $ci ? 'FAIL' : 'skip'));
    exit($failures === 0 ? 0 : 1);
}

$vendor = dirname((string) (new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName(), 2);
// The run reports the real path of the directory, which differs from sys_get_temp_dir() where that is reached through a
// symlink (/var/tmp is /private/var/tmp on macOS), so the path the checks look for is built from the real one.
$dir = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/mutate-report-'.bin2hex(random_bytes(4));
$reportFile = $dir.'/report.php';
$marker = $dir.'/suite-ran.txt';
// Where a run that collects its own coverage writes it, and then removes it.
$ownReport = $vendor.'/pestphp/pest/.temp/coverage.php';

/**
 * Runs `php vendor/bin/pest` in the sample project, as a user does.
 *
 * @param  array<int, string>  $arguments
 * @param  array<string, string>  $env
 * @return array{int|null, string}
 */
$pest = static function (array $arguments, array $env = []) use ($dir): array {
    $env = array_merge(['PEST_MUTATE_COVERAGE_REPORT' => false, 'PEST_MUTATE_SUITE_SECONDS' => false, 'CI' => false], $env);
    $process = new Process([PHP_BINARY, 'vendor/bin/pest', ...$arguments], $dir, $env, null, 600);
    $process->run();
    $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput().$process->getErrorOutput());

    return [$process->getExitCode(), $output];
};

/** The lines of a mutation run that say which mutants were scored, and how. */
$scored = static fn (string $output): array => array_values(array_filter(
    array_map('trim', explode("\n", $output)),
    static fn (string $line): bool => preg_match('/Line \d+: |^Mutations:|^Score:|- ID: /', $line) === 1,
));

$suiteRuns = static fn (): int => is_file($marker) ? count(file($marker, FILE_IGNORE_NEW_LINES)) : 0;

$named = static fn (string $output, string $path): bool => str_contains(str_replace('\\', '/', $output), str_replace('\\', '/', $path));

try {
    // Pest takes the project root from where its script sits, and a mutant child is launched from the
    // command the run was started with, so the sample project gets Composer's layout: a copy of Pest's
    // script beside an autoloader that loads the patched tree's, a proxy for it in vendor/bin (with the
    // .bat Windows launches a child through), and the plugin list the install under test, which ran
    // with plugins disabled, never wrote.
    mkdir($dir.'/src', recursive: true);
    mkdir($dir.'/tests');
    mkdir($dir.'/vendor/pestphp/pest/bin', recursive: true);
    mkdir($dir.'/vendor/bin');
    copy($vendor.'/pestphp/pest/bin/pest', $dir.'/vendor/pestphp/pest/bin/pest');
    file_put_contents($dir.'/vendor/autoload.php', "<?php\nreturn require '".addslashes($vendor)."/autoload.php';\n");
    file_put_contents($dir.'/vendor/bin/pest', "#!/usr/bin/env php\n<?php\n\$GLOBALS['_composer_bin_dir'] = __DIR__;\nrequire __DIR__.'/../pestphp/pest/bin/pest';\n");
    chmod($dir.'/vendor/bin/pest', 0o755);
    file_put_contents($dir.'/vendor/bin/pest.bat', "@ECHO OFF\r\nphp \"%~dp0pest\" %*\r\n");
    $plugins = [Mutate::class];
    foreach (glob($vendor.'/pestphp/pest/src/Plugins/*.php') ?: [] as $plugin) {
        $plugins[] = 'Pest\\Plugins\\'.basename($plugin, '.php');
    }
    file_put_contents($dir.'/vendor/pest-plugins.json', json_encode($plugins));

    file_put_contents($dir.'/src/Calc.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Sample;

        final class Calc
        {
            public function add(int $a, int $b): int
            {
                return $a + $b;
            }

            public function weak(int $n): int
            {
                return $n * 2;
            }

            public function never(int $n): int
            {
                return $n - 1;
            }
        }
        PHP);
    file_put_contents($dir.'/bootstrap.php', "<?php\nrequire __DIR__.'/vendor/autoload.php';\nrequire __DIR__.'/src/Calc.php';\n");
    file_put_contents($dir.'/phpunit.xml', <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <phpunit bootstrap="bootstrap.php" colors="false" cacheDirectory=".phpunit.cache">
            <testsuites><testsuite name="sample"><directory>tests</directory></testsuite></testsuites>
            <source><include><directory>src</directory></include></source>
        </phpunit>
        XML);
    // The first test records each time the suite runs outside a mutant child, which carries
    // PEST_MUTATION_TESTING. Loading the files, as a run that skips the suite does, runs no test,
    // so it records nothing. `weak` is asserted too loosely to kill its mutants and `never` is not
    // called, so the run scores killed, escaped and uncovered mutants.
    file_put_contents($dir.'/tests/CalcTest.php', <<<PHP
        <?php

        use Sample\\Calc;

        mutates(Calc::class);

        it('adds', function () {
            if (getenv('PEST_MUTATION_TESTING') === false) {
                file_put_contents('{$marker}', "ran\\n", FILE_APPEND);
            }
            expect((new Calc)->add(1, 2))->toBe(3);
        });

        it('weak', function () {
            expect((new Calc)->weak(0))->toBe(0);
        });
        PHP);

    // 1. A run with no report named runs the suite, collects its own coverage and removes it.
    [$ownStatus, $own] = $pest(['--mutate', '--path=src']);
    $check('a run with no report named runs the suite', $suiteRuns() === 1, 'the suite ran '.$suiteRuns().' times');
    $check('a run with no report named removes the report it wrote', ! is_file($ownReport), $ownReport.' is still there');
    $check('a run with no report named scores mutants', $scored($own) !== [], 'exit '.var_export($ownStatus, true)."\n".$own);

    // 1b. A run given --shard scores the same: one shard of one holds every test. The option reaching a mutant child scored
    // every mutant killed, since Pest adds a --filter for it beside the child's own. See UAMS-Web/patches-pest-plugin-mutate#249.
    foreach ([['--shard=1/1'], ['--shard', '1/1']] as $shard) {
        [$status, $sharded] = $pest(['--mutate', '--path=src', ...$shard]);
        $check('a run given '.implode(' ', $shard).' scores the mutants a run without it scores', $scored($sharded) === $scored($own) && $status === $ownStatus, "sharded:\n".implode("\n", $scored($sharded))."\nown:\n".implode("\n", $scored($own))."\n".$sharded);
    }

    // 2. Produce the report once, as a separate job would.
    [$status] = $pest(['--coverage-php='.$reportFile]);
    $check('a report can be produced', $status === 0 && is_file($reportFile), 'exit '.var_export($status, true));
    $before = $suiteRuns();
    $hash = is_file($reportFile) ? hash_file('sha256', $reportFile) : '';

    // 3. A run given the report does not run the suite, leaves the report, and scores the same mutants.
    [$status, $given] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => $reportFile, 'PEST_MUTATE_SUITE_SECONDS' => '30']);
    $check('a run given a report does not run the suite', $suiteRuns() === $before, 'the suite ran '.($suiteRuns() - $before).' more times');
    $check('a run given a report leaves the report in place, unchanged', is_file($reportFile) && hash_file('sha256', $reportFile) === $hash);
    $check('a run given a report scores the mutants a run with its own report scored', $scored($given) === $scored($own) && $scored($given) !== [], "given:\n".implode("\n", $scored($given))."\nown:\n".implode("\n", $scored($own))."\n".$given);
    $check('a run given a report exits as a run with its own report does', $status === $ownStatus, 'exit '.var_export($status, true));

    // 4. The same report serves a second run, named by a path relative to the working directory.
    [, $again] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => 'report.php', 'PEST_MUTATE_SUITE_SECONDS' => '30']);
    $check('the same report serves a second run, named relative to the working directory', $scored($again) === $scored($own) && is_file($reportFile) && $suiteRuns() === $before, implode("\n", $scored($again))."\n".$again);

    // 4b. The run's own --filter (either form) and --coverage options reach neither the run that loads
    // the test files nor the report: a second --filter is refused, and --coverage-php naming the
    // report would write an empty one over it.
    foreach ([['--filter=adds'], ['--filter', 'adds'], ['--shard=1/1'], ['--shard', '1/1'], ['--update-shards'], ['--coverage-php='.$reportFile], ['--coverage-php', $reportFile], ['--coverage-html', $dir.'/html'], ['--coverage-filter', 'src'], ['--coverage'], ['--fi', 'adds'], ['--fil=adds'], ['--coverage-openclover', $dir.'/openclover.xml'], ['--coverage-htm', $dir.'/html']] as $extra) {
        [$status, $out] = $pest(['--mutate', '--path=src', ...$extra], ['PEST_MUTATE_COVERAGE_REPORT' => $reportFile, 'PEST_MUTATE_SUITE_SECONDS' => '30']);
        $check('a run given a report and '.implode(' ', $extra).' scores the same mutants', $scored($out) === $scored($own) && $status === $ownStatus, 'exit '.var_export($status, true)."\n".$out);
        $check('a run given a report and '.implode(' ', $extra).' leaves the report unchanged', is_file($reportFile) && hash_file('sha256', $reportFile) === $hash);
    }

    // A mutant child that passes, as one no test catches does, wrote the timings of its own few classes when it was given the option.
    $check('no run given a report writes shard timings', ! is_file($dir.'/tests/.pest/shards.json'), (string) @file_get_contents($dir.'/tests/.pest/shards.json'));

    // 4c. A run given a report and no suite duration says the time limit is sized from the wrong figure.
    [, $noSeconds] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => $reportFile]);
    $check('a run given a report and no PEST_MUTATE_SUITE_SECONDS warns, naming the variable', str_contains($noSeconds, 'PEST_MUTATE_SUITE_SECONDS is not a number above zero'), $noSeconds);
    $check('a run given a report and a duration does not warn about it', ! str_contains($given, 'PEST_MUTATE_SUITE_SECONDS is not a number above zero'), $given);

    // 5. A report that does not exist fails the run, naming the path.
    $missing = $dir.'/missing.php';
    [$status, $out] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => $missing]);
    $check('a report that does not exist fails the run', $status !== 0 && $scored($out) === [], 'exit '.var_export($status, true)."\n".$out);
    $check('a report that does not exist is named in the message', $named($out, $missing), $out);

    // 6. A report that cannot be loaded fails the run, naming the path, and is not removed.
    $unloadable = [
        'does not parse' => "<?php\nthis is not php\n",
        'is not a report' => "<?php\nreturn 1;\n",
        'holds no coverage data' => "<?php\nreturn ['basePath' => 'x', 'codeCoverage' => 1];\n",
    ];
    foreach ($unloadable as $why => $contents) {
        $broken = $dir.'/broken.php';
        file_put_contents($broken, $contents);
        [$status, $out] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => $broken]);
        $check('a report that '.$why.' fails the run', $status !== 0 && $scored($out) === [], 'exit '.var_export($status, true)."\n".$out);
        $check('a report that '.$why.' is named in the message and kept', $named($out, $broken) && is_file($broken), $out);
    }

    // 7. A directory is not a report.
    mkdir($dir.'/a-directory');
    [$status, $out] = $pest(['--mutate', '--path=src'], ['PEST_MUTATE_COVERAGE_REPORT' => $dir.'/a-directory']);
    $check('a directory fails the run, naming the path', $status !== 0 && $scored($out) === [] && $named($out, $dir.'/a-directory'), 'exit '.var_export($status, true)."\n".$out);
} finally {
    $remove =static function (string $path) use (&$remove): void {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $remove($path.'/'.$entry);
            }
            rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    };
    $remove($dir);
    if (is_file($ownReport)) {
        unlink($ownReport);
    }
}

exit($failures === 0 ? 0 : 1);
