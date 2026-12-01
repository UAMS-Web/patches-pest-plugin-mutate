<?php

declare(strict_types=1);

// Checks pest-plugin-mutate-write-mutated-source.patch, the carried copy of the upstream pull request
// pestphp/pest-plugin-mutate#59. Run by tests/check.sh with the patched tree's autoloader already
// loaded. Exits 0 when every check holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#147.
//
// Three behaviors are checked, each by cases that fail when only that behavior is reverted:
//
//   a) the source is written to a file of its own and renamed into place, so the final path is never
//      open for writing and a reader never sees a partly written file; a refused rename (Windows,
//      the file held open) is accepted only when a complete file of that name is already there;
//   b) a cached mutation is reused only while its file is on disk and its contents hash to its name;
//   c) a failed write or rename reports the reason that write or rename gave, not a warning raised
//      by the cleanup after it.
//
// Without the patch Mutation::writeModifiedSource() does not exist, so the whole check fails.

use Pest\Mutate\Cache\FileStore;
use Pest\Mutate\Mutation;
use Pest\Mutate\Mutators\Equality\GreaterOrEqualToGreater;
use Pest\Mutate\Support\MutationCache;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : "\n      ".str_replace("\n", "\n      ", trim($detail))));
};

if (! method_exists(Mutation::class, 'writeModifiedSource') || ! method_exists(Mutation::class, 'modifiedSourcesAreIntact')) {
    fwrite(STDOUT, "FAIL  Mutation has no writeModifiedSource() or modifiedSourcesAreIntact(): the patch is not applied\n");

    exit(1);
}

/**
 * An in-memory stream wrapper that records which paths were opened for writing, and can refuse a
 * rename, fail a write, or raise a warning from unlink() the way a real cleanup can.
 */
final class InMemoryStream
{
    /** @var array<string, string> */
    public static array $files = [];

    /** @var array<int, string> */
    public static array $writes = [];

    public static bool $refuseRename = false;

    public static bool $failWrites = false;

    public static bool $warnOnUnlink = false;

    /** @var resource|null */
    public $context;

    private string $path = '';

    private int $position = 0;

    public function mkdir(string $path): bool
    {
        self::$files[rtrim($path, '/')] = '';

        return true;
    }

    /**
     * @return array<string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        $path = rtrim($path, '/');

        if (! array_key_exists($path, self::$files)) {
            return false;
        }

        return ['mode' => self::$files[$path] === '' ? 0040777 : 0100666, 'size' => strlen(self::$files[$path])];
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->path = $path;

        if ($mode[0] === 'r') {
            return array_key_exists($path, self::$files);
        }

        self::$writes[] = $path;
        self::$files[$path] = '';

        return true;
    }

    public function stream_write(string $data): int
    {
        if (self::$failWrites) {
            self::$files[$this->path] .= substr($data, 0, 1);

            return 0;
        }

        self::$files[$this->path] .= $data;

        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$files[$this->path])];
    }

    public function rename(string $from, string $to): bool
    {
        if (self::$refuseRename) {
            trigger_error('rename refused', E_USER_WARNING);

            return false;
        }

        self::$files[$to] = self::$files[$from];
        unset(self::$files[$from]);

        return true;
    }

    public function unlink(string $path): bool
    {
        if (self::$warnOnUnlink) {
            trigger_error('unlink noise', E_USER_WARNING);
        }

        unset(self::$files[$path]);

        return true;
    }
}

/** The message of the exception $call throws, or null when it throws none. */
$thrown = static function (callable $call): ?string {
    try {
        $call();
    } catch (RuntimeException $exception) {
        return $exception->getMessage();
    }

    return null;
};

$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path.DIRECTORY_SEPARATOR.$entry);
            }
        }

        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
};

$scratch = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-wms-'.bin2hex(random_bytes(6));
mkdir($scratch);
$fresh = static fn (): string => $scratch.DIRECTORY_SEPARATOR.bin2hex(random_bytes(4));

try {
    // --- On the real file system -------------------------------------------------------------
    $directory = $fresh();
    mkdir($directory);
    $path = Mutation::writeModifiedSource($directory, '<?php echo 1;');
    $expect('writes the source at the hash path and returns it', str_starts_with($path, $directory) && basename($path) === hash('xxh3', '<?php echo 1;') && file_get_contents($path) === '<?php echo 1;');
    $expect('leaves no temporary file behind after a write', scandir($directory) === ['.', '..', basename($path)], implode(',', scandir($directory) ?: []));

    $nested = $fresh().DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'mutations';
    $path = Mutation::writeModifiedSource($nested, '<?php echo 2;');
    $expect('creates the directory when it is missing', is_dir($nested) && file_get_contents($path) === '<?php echo 2;');

    $notADirectory = $fresh();
    file_put_contents($notADirectory, 'a regular file where the directory should be');
    $message = $thrown(static fn (): string => Mutation::writeModifiedSource($notADirectory, '<?php echo 3;'));
    $expect('throws when the directory cannot be created', $message !== null, (string) $message);
    $expect('names the directory it could not create', $message !== null && str_contains($message, 'Unable to create the mutations directory'), (string) $message);

    $blocked = $fresh();
    mkdir($blocked);
    mkdir($blocked.DIRECTORY_SEPARATOR.hash('xxh3', '<?php echo 4;'));
    $message = $thrown(static fn (): string => Mutation::writeModifiedSource($blocked, '<?php echo 4;'));
    $expect('throws when the source cannot be moved into place', $message !== null && str_contains($message, 'Unable to write the modified source'), (string) $message);
    $expect('leaves no temporary file behind when the move fails', scandir($blocked) === ['.', '..', hash('xxh3', '<?php echo 4;')], implode(',', scandir($blocked) ?: []));

    $again = $fresh();
    $first = Mutation::writeModifiedSource($again, '<?php echo 7;');
    $second = Mutation::writeModifiedSource($again, '<?php echo 7;');
    $expect('writing the same source twice keeps one complete file', $second === $first && file_get_contents($second) === '<?php echo 7;' && scandir($again) === ['.', '..', basename($first)]);

    // --- On an in-memory file system ---------------------------------------------------------
    $root = 'pestmutate://mutations';
    $reset = static function () use ($root): void {
        InMemoryStream::$files = [$root => ''];
        InMemoryStream::$writes = [];
        InMemoryStream::$refuseRename = false;
        InMemoryStream::$failWrites = false;
        InMemoryStream::$warnOnUnlink = true;
    };
    stream_wrapper_register('pestmutate', InMemoryStream::class);

    try {
        // a) the source is written to a file of its own and renamed into place
        $reset();
        $source = '<?php echo 9;';
        $path = Mutation::writeModifiedSource($root, $source);
        $expect('never opens the final path for writing', InMemoryStream::$files[$path] === $source && ! in_array($path, InMemoryStream::$writes, true) && array_keys(InMemoryStream::$files) === [$root, $path], implode(',', InMemoryStream::$writes));

        $reset();
        InMemoryStream::$failWrites = true;
        $message = $thrown(static fn (): string => Mutation::writeModifiedSource($root, '<?php echo 12;'));
        $expect('removes the temporary file when the write fails part way', $message !== null && str_contains($message, 'Unable to write the modified source') && array_keys(InMemoryStream::$files) === [$root], implode(',', array_keys(InMemoryStream::$files)));

        $reset();
        InMemoryStream::$refuseRename = true;
        $source = '<?php echo 15;';
        InMemoryStream::$files[$root.DIRECTORY_SEPARATOR.hash('xxh3', $source)] = $source;
        Mutation::writeModifiedSource($root, $source);
        Mutation::writeModifiedSource($root, $source);
        $expect('uses a different temporary file for every write', count(InMemoryStream::$writes) === 2 && count(array_unique(InMemoryStream::$writes)) === 2, implode(',', InMemoryStream::$writes));

        $reset();
        $source = '<?php echo 10;';
        $path = $root.DIRECTORY_SEPARATOR.hash('xxh3', $source);
        InMemoryStream::$files[$path] = $source;
        InMemoryStream::$refuseRename = true;
        $result = null;
        $message = $thrown(static function () use ($root, $source, &$result): void {
            $result = Mutation::writeModifiedSource($root, $source);
        });
        $expect('accepts a refused rename when a complete file is already in place', $message === null && $result === $path && array_keys(InMemoryStream::$files) === [$root, $path], (string) $message);

        $reset();
        $source = '<?php echo 11;';
        $path = $root.DIRECTORY_SEPARATOR.hash('xxh3', $source);
        InMemoryStream::$files[$path] = '<?php';
        InMemoryStream::$refuseRename = true;
        $message = $thrown(static fn (): string => Mutation::writeModifiedSource($root, $source));
        $expect('throws when a rename is refused and the file in place is not complete', $message !== null && str_contains($message, 'Unable to write the modified source') && array_keys(InMemoryStream::$files) === [$root, $path], (string) $message);

        $reset();
        $source = '<?php echo 1;';
        InMemoryStream::$files[$root.DIRECTORY_SEPARATOR.hash('xxh3', $source)] = '<?php echo 2;';
        InMemoryStream::$refuseRename = true;
        $message = $thrown(static fn (): string => Mutation::writeModifiedSource($root, $source));
        $expect('throws when a rename is refused and the file in place has the right length but other contents', $message !== null && str_contains($message, 'Unable to write the modified source'), (string) $message);

        // c) the reason is the write's or the rename's, not the cleanup's
        $reset();
        InMemoryStream::$failWrites = true;
        $message = (string) $thrown(static fn (): string => Mutation::writeModifiedSource($root, '<?php echo 13;'));
        $expect('reports why the write failed, not what the cleanup said', str_contains($message, 'Unable to write the modified source') && ! str_contains($message, 'unlink noise'), $message);

        $reset();
        $source = '<?php echo 14;';
        InMemoryStream::$files[$root.DIRECTORY_SEPARATOR.hash('xxh3', $source)] = '<?php';
        InMemoryStream::$refuseRename = true;
        $message = (string) $thrown(static fn (): string => Mutation::writeModifiedSource($root, $source));
        $expect('reports why the rename failed, not what the cleanup said', str_contains($message, 'rename refused') && ! str_contains($message, 'unlink noise'), $message);
    } finally {
        stream_wrapper_unregister('pestmutate');
    }

    // --- b) a cached mutation is reused only while its file is intact -----------------------------
    $intact = $fresh();
    mkdir($intact);
    $source = '<?php echo 20;';
    $present = Mutation::writeModifiedSource($intact, $source);
    $file = new SplFileInfo(__FILE__, '', '');
    $mutation = static fn (string $modified): Mutation => new Mutation($file, 'id', 'mutator', 1, 1, '', $modified);

    $expect('an intact modified source counts as intact', Mutation::modifiedSourcesAreIntact([$mutation($present)]));
    $expect('a missing modified source does not', ! Mutation::modifiedSourcesAreIntact([$mutation($intact.DIRECTORY_SEPARATOR.'missing')]));
    file_put_contents($present, substr($source, 0, 6));
    $expect('a truncated modified source does not', ! Mutation::modifiedSourcesAreIntact([$mutation($present)]));
    file_put_contents($present, $source);
    $other = Mutation::writeModifiedSource($intact, '<?php echo 21;');
    file_put_contents($other, '<?php echo 22;');
    $expect('a modified source with other contents does not', ! Mutation::modifiedSourcesAreIntact([$mutation($present), $mutation($other)]));

    // The generator regenerates a cached mutation whose file is not intact, and reuses an intact one.
    $cacheDirectory = $fresh();
    $container = Container::getInstance();
    $container->add(CacheInterface::class, new FileStore($cacheDirectory));
    $instance = new ReflectionProperty(MutationCache::class, 'instance');
    $instance->setValue(null, null);
    $generator = new MutationGenerator;
    $cached = static function () use ($fresh): SplFileInfo {
        $name = $fresh().'.php';
        file_put_contents($name, "<?php\n\nreturn \$a >= \$b;\n");

        return new SplFileInfo($name, '', '');
    };

    $source = $cached();
    $generated = $generator->generate($source, [GreaterOrEqualToGreater::class]);
    $expect('control: the generator makes one mutation with its source on disk', count($generated) === 1 && is_file($generated[0]->modifiedSourcePath));
    if (count($generated) === 1) {
        unlink($generated[0]->modifiedSourcePath);
        $regenerated = $generator->generate($source, [GreaterOrEqualToGreater::class]);
        $expect('regenerates a cached mutation whose modified source is gone', count($regenerated) === 1 && is_file($regenerated[0]->modifiedSourcePath));

        $complete = $regenerated[0]->modifiedSource();
        file_put_contents($regenerated[0]->modifiedSourcePath, substr($complete, 0, intdiv(strlen($complete), 2)));
        $again = $generator->generate($source, [GreaterOrEqualToGreater::class]);
        $expect('regenerates a cached mutation whose modified source is truncated', count($again) === 1 && $again[0]->modifiedSource() === $complete);

        touch($again[0]->modifiedSourcePath, 1_000_000_000);
        $generator->generate($source, [GreaterOrEqualToGreater::class]);
        clearstatcache();
        $expect('reuses a cached mutation while its modified source is intact', filemtime($again[0]->modifiedSourcePath) === 1_000_000_000);
    }
} finally {
    $remove($scratch);
}

exit($failures === 0 ? 0 : 1);
