<?php

declare(strict_types=1);

// Checks which stream wrapper is active for file:// after a call that passes through the mutation
// wrapper while Patchwork chains to it. Patchwork must be back in front, or it is left out of every
// later include and cannot redefine a function. Run by tests/check.sh with the patched tree's
// autoloader already loaded. Exits 0 when the check holds, 1 otherwise.
// See UAMS-Web/patches-pest-plugin-mutate#31.

use Pest\Mutate\Support\StreamWrapper;

$source = tempnam(sys_get_temp_dir(), 'mutate-source-');
$override = tempnam(sys_get_temp_dir(), 'mutate-override-');

/** The class of the wrapper that opens a file now, or "native". */
$active = static function (): string {
    $handle = fopen(__FILE__, 'r');
    $data = stream_get_meta_data($handle)['wrapper_data'] ?? null;
    fclose($handle);

    return is_object($data) ? $data::class : 'native';
};

// The order a mutant child has: the mutation wrapper first, then Patchwork loaded by the bootstrap.
StreamWrapper::start($source, $override);
// $argv[1] is the patched tree's vendor/autoload.php, as tests/check.sh passes it.
require_once dirname((string) $GLOBALS['argv'][1]).'/antecedent/patchwork/Patchwork.php';

$before = $active();

// Patchwork delegates a read to the wrapper it chains to by calling its method on an instance, as here.
(new StreamWrapper)->url_stat(__FILE__, 0);
$after = $active();

// A callback that throws must not leave Patchwork out either: the inner fopen() of stream_open() warns
// on a missing file, and an error handler that throws escapes withOriginalWrapper().
set_error_handler(static function (int $number, string $message): never {
    throw new ErrorException($message, 0, $number);
});

try {
    (new StreamWrapper)->stream_open(sys_get_temp_dir().DIRECTORY_SEPARATOR.'mutate-missing-'.bin2hex(random_bytes(4)).'.php', 'r', 0);
} catch (ErrorException) {
    // expected
}

restore_error_handler();
$afterThrow = $active();

// Patchwork forwards stream_cast() and dir_opendir() to a new instance of the wrapper it chains to. mime_content_type()
// casts the stream, here of a passed-through file and of the mutated one, and a directory handle is used by later calls.
$read = static function (callable $call): string {
    try {
        return (string) $call();
    } catch (Throwable $e) {
        return $e::class.': '.$e->getMessage();
    }
};

$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
$image = tempnam(sys_get_temp_dir(), 'mutate-image-');
file_put_contents($image, $jpeg);
file_put_contents($override, $jpeg);
$mime = $read(static fn () => mime_content_type($image));
$mimeMutated = $read(static fn () => mime_content_type($source));

$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mutate-dir-'.bin2hex(random_bytes(4));
mkdir($directory);
file_put_contents($directory.DIRECTORY_SEPARATOR.'entry', '');
$listed = $read(static function () use ($directory): string {
    $names = static function ($handle): string {
        $found = [];
        while (($name = readdir($handle)) !== false) {
            $found[] = $name;
        }
        sort($found);

        return implode(' ', $found);
    };

    $handle = opendir($directory);
    $first = $names($handle);
    rewinddir($handle);
    $second = $names($handle);
    closedir($handle);

    return $first.' / '.$second;
});
$afterHandles = $active();

unlink($directory.DIRECTORY_SEPARATOR.'entry');
rmdir($directory);
unlink($image);

unlink($source);
unlink($override);
StreamWrapper::disable();

$failures = 0;
foreach (['first read' => $before, 'after a pass-through call on the wrapper' => $after, 'after a call that throws' => $afterThrow] as $what => $got) {
    $want = 'Patchwork\CodeManipulation\Stream';
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  active wrapper, %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
}

foreach (['the type of a passed-through file' => ['image/jpeg', $mime], 'the type of the mutated file' => ['image/jpeg', $mimeMutated], 'a directory read, rewound and closed' => ['. .. entry / . .. entry', $listed], 'active wrapper after those' => ['Patchwork\CodeManipulation\Stream', $afterHandles]] as $what => [$want, $got]) {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
}

exit($failures === 0 ? 0 : 1);
