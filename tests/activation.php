<?php

declare(strict_types=1);

// Checks that the patched src/Autoload.php starts the mutation stream wrapper from the mutation
// environment variables, which is what an isolated PHPUnit child (no Pest kernel, so no
// Mutate::boot()) relies on, and does nothing without them. Run by tests/check.sh with the
// patched tree's autoloader already loaded, in a process of its own. Exits 0 when every case
// holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#92 and #125.

use Pest\Mutate\Plugins\Mutate;
use Pest\Support\Container;
use Symfony\Component\Console\Output\NullOutput;

$failures = 0;

$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

// $argv[1] is the patched tree's vendor/autoload.php, as tests/check.sh passes it.
$autoload = dirname((string) $GLOBALS['argv'][1]).'/pestphp/pest-plugin-mutate/src/Autoload.php';
if (! is_file($autoload)) {
    fwrite(STDOUT, "FAIL  the patched tree has no src/Autoload.php\n");

    exit(1);
}

$source = tempnam(sys_get_temp_dir(), 'mutate-source-');
$replacement = tempnam(sys_get_temp_dir(), 'mutate-replacement-');
file_put_contents($source, 'original');
file_put_contents($replacement, 'mutated');

/** What reading the source file gives now. */
$read = static fn (): string => (string) file_get_contents($source);

/** @var list<string> $warnings */
$warnings = [];
set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
    $warnings[] = $message;

    return true;
});

// Control: without the mutation variables the file is loaded and nothing starts.
putenv(Mutate::ENV_MUTATION_TESTING);
putenv(Mutate::ENV_MUTATION_FILE);
require $autoload;
$expect('no mutation variables: wrapper not started', 'no', defined('PEST_MUTATE_STREAM_WRAPPER_STARTED') ? 'yes' : 'no');
$expect('no mutation variables: source read unchanged', 'original', $read());

// A variable that is empty or names a file that does not exist must not stop the process this
// file is loaded in: Composer loads it in every PHP process of the project, whatever it is for.
$missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mutate-missing-'.bin2hex(random_bytes(4));
$bad = [
    'empty source and replacement' => ['', ''],
    'source file missing' => [$missing, $replacement],
    'replacement file missing' => [$source, $missing],
    'replacement variable unset' => [$source, null],
];
foreach ($bad as $what => [$sourceValue, $replacementValue]) {
    putenv(Mutate::ENV_MUTATION_TESTING.'='.$sourceValue);
    putenv($replacementValue === null ? Mutate::ENV_MUTATION_FILE : Mutate::ENV_MUTATION_FILE.'='.$replacementValue);
    $thrown = 'nothing';
    try {
        require $autoload;
    } catch (Throwable $e) {
        $thrown = $e::class;
    }
    $expect("$what: loading the file throws", 'nothing', $thrown);
    $expect("$what: wrapper not started", 'no', defined('PEST_MUTATE_STREAM_WRAPPER_STARTED') ? 'yes' : 'no');
    $expect("$what: source read unchanged", 'original', $read());
}

// With the variables, the wrapper starts and reads of the source return the replacement.
putenv(Mutate::ENV_MUTATION_TESTING.'='.$source);
putenv(Mutate::ENV_MUTATION_FILE.'='.$replacement);
require $autoload;
$expect('mutation variables set: wrapper started', 'yes', defined('PEST_MUTATE_STREAM_WRAPPER_STARTED') ? 'yes' : 'no');
$expect('mutation variables set: source read returns the replacement', 'mutated', $read());

// Loaded again (a second autoloader), it must not start a second wrapper: the constant is
// defined once, and defining it again is a warning.
$other = tempnam(sys_get_temp_dir(), 'mutate-other-');
file_put_contents($other, 'other');
putenv(Mutate::ENV_MUTATION_FILE.'='.$other);
$warnings = [];
require $autoload;
$expect('loaded twice: source still reads the first replacement', 'mutated', $read());
$expect('loaded twice: no warning', '0', (string) count($warnings));

// Mutate::boot() after the file: the other place the wrapper starts, and it must not start it again.
$warnings = [];
(new Mutate(Container::getInstance(), new NullOutput))->boot();
$expect('boot() after the file: source still reads the first replacement', 'mutated', $read());
$expect('boot() after the file: no warning', '0', (string) count($warnings));

@unlink($source);
@unlink($replacement);
@unlink($other);

exit($failures === 0 ? 0 : 1);
