<?php

declare(strict_types=1);

// Checks that the mutation stream wrapper is back after a call that passes through it throws.
// An error handler that turns a warning into an exception (Laravel, Collision and PHPUnit
// configurations do) makes the inner fopen() of stream_open() throw out of withOriginalWrapper(),
// which used to leave the wrapper disabled for the rest of the process, so every later include read
// the original source and the mutant was scored as if nothing had been mutated. Run by
// tests/check.sh with the patched tree's autoloader already loaded; Patchwork is not loaded, so
// this is the branch that re-enables the wrapper itself. Exits 0 when every check holds, 1
// otherwise. See UAMS-Web/patches-pest-plugin-mutate#170.

use Pest\Mutate\Support\StreamWrapper;

$original = tempnam(sys_get_temp_dir(), 'mutate-original-');
$override = tempnam(sys_get_temp_dir(), 'mutate-override-');
$missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mutate-missing-'.bin2hex(random_bytes(4)).'.php';

file_put_contents($original, '<?php return "original";');
file_put_contents($override, '<?php return "mutated";');

StreamWrapper::start($original, $override);

$failures = 0;
$expect = static function (string $what, string $want, string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

$expect('include before the throw', 'mutated', (string) include $original);

set_error_handler(static function (int $number, string $message): never {
    throw new ErrorException($message, 0, $number);
});

$caught = 'nothing';

try {
    include $missing;
} catch (Throwable $exception) {
    $caught = $exception::class;
}

restore_error_handler();

$expect('the missing file throws through the wrapper', ErrorException::class, $caught);
$expect('include after the throw', 'mutated', (string) include $original);

StreamWrapper::disable();
unlink($original);
unlink($override);

exit($failures === 0 ? 0 : 1);
