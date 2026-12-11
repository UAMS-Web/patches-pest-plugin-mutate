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

// Drives the real MutationGenerator of the patched tree the way --covered-only does, with the covered lines
// of a class as linesToMutate, and counts the mutants generated for a class constant's initializer. Run by
// tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise.
// See UAMS-Web/patches-pest-plugin-mutate#47.

use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Mutators\Removal\RemoveArrayItem;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

// What --no-cache binds, so a generated population is never read back from an earlier run.
Container::getInstance()->add(Psr\SimpleCache\CacheInterface::class, new NullStore);

$expect = static function (string $what, int $want, int $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %d, got %d\n", $ok ? 'ok  ' : 'FAIL', $what, $want, $got));
};

// Line 3 is the constant array (two items, so two RemoveArrayItem mutants); line 6 is the only line a test covers.
// The method holds no array, so every RemoveArrayItem mutant of this file is a constant mutant.
$source = <<<'PHP'
<?php
class ConstantsFixture {
    public const SECTIONS = ['a', 'b'];

    public function run(): int {
        return 1;
    }
}
PHP;
$path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($path, $source);

$generated = static fn (array $linesToMutate): int => count((new MutationGenerator)->generate(new SplFileInfo($path, '', basename($path)), [RemoveArrayItem::class], $linesToMutate));

// With --covered-only a covered class must still get its constant mutants; an uncovered class must get none; and with no
// line filter the population is the same two.
$expect('covered class, constant array', 2, $generated([6]));
$expect('class with no covered line', 0, $generated([100]));
$expect('no line filter (population unchanged)', 2, $generated([]));

unlink($path);

// A constant mutant keeps its own line for printing and storage, and only the lookup of covering tests widens to the class. The
// class carries an attribute, so its start line (the attribute's) is the line an uncovered attribute argument would also report.
$attributed = <<<'PHP'
<?php
#[Attribute]
class AttributedConstants {
    public const SECTIONS = ['a', 'b'];

    public function run(): int {
        return 1;
    }
}
PHP;
$attributedPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-attr-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($attributedPath, $attributed);
$mutants = (new MutationGenerator)->generate(new SplFileInfo($attributedPath, '', basename($attributedPath)), [RemoveArrayItem::class], [6]);
$expect('attributed class: constant mutants generated', 2, count($mutants));
$expect('attributed class: a constant mutant keeps its own start line', 4, $mutants[0]->startLine);
$expect('attributed class: coverage lookup starts at the class (the attribute line)', 2, (int) $mutants[0]->coverageStartLine);
$expect('attributed class: the serialized form carries the coverage range', 2, (int) unserialize(serialize($mutants[0]))->coverageStartLine);

// The tests covering the class are the ones the mutant runs: with only line 6 covered, start() must find a test and not report the
// mutant uncovered, which is what dropping the lookup range from MutationTest::start() would do.
$started = static function (Mutation $mutation): int {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(3.9);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);
    $test = new MutationTest($mutation);
    $covered = [realpath($mutation->file->getRealPath()) => [6 => ['\Tests\ExampleTest::test_it']]];
    $began = $test->start($covered, $configuration, [PHP_BINARY, pest_mutate_php_script('exit(0);')]);
    for ($i = 0; $began && $i < 200; $i++) {
        try {
            if ($test->hasFinished()) {
                break;
            }
        } catch (Throwable) {
            break;
        }
        usleep(50_000);
    }

    return $began ? 1 : 0;
};
$expect('constant mutant finds the tests covering its class', 1, $started($mutants[0]));
unlink($attributedPath);

// Every kind of declaration that can hold a constant: the walk up to the enclosing class-like must reach each, so a constant
// mutant of an interface, a trait, an enum and an anonymous class is selected by a covered line of its own declaration. The
// second number is a line inside the declaration that a test could cover; line 100 is outside every one of them.
$kinds = [
    'interface' => [['<?php', 'interface IFixture {', "    public const SECTIONS = ['a', 'b'];", '', '    public function run(): int;', '}'], 5],
    'trait' => [['<?php', 'trait TFixture {', "    public const SECTIONS = ['a', 'b'];", '', '    public function run(): int {', '        return 1;', '    }', '}'], 6],
    'enum' => [['<?php', 'enum EFixture {', '    case One;', "    public const SECTIONS = ['a', 'b'];", '', '    public function run(): int {', '        return 1;', '    }', '}'], 7],
    'anonymous class' => [['<?php', '$fixture = new class {', "    public const SECTIONS = ['a', 'b'];", '', '    public function run(): int {', '        return 1;', '    }', '};'], 6],
];
foreach ($kinds as $kind => [$lines, $covered]) {
    $kindPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-kind-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($kindPath, implode("\n", $lines)."\n");
    $count = static fn (array $linesToMutate): int => count((new MutationGenerator)->generate(new SplFileInfo($kindPath, '', basename($kindPath)), [RemoveArrayItem::class], $linesToMutate));
    $expect("$kind: a covered line selects its constant mutants", 2, $count([$covered]));
    $expect("$kind: no covered line selects none", 0, $count([100]));
    // The covering tests are looked up over the declaration, which starts on line 2 in every fixture.
    $made = (new MutationGenerator)->generate(new SplFileInfo($kindPath, '', basename($kindPath)), [RemoveArrayItem::class], [$covered]);
    $expect("$kind: the coverage lookup starts at the declaration", 2, (int) ($made[0]->coverageStartLine ?? 0));
    unlink($kindPath);
}

// A class-constant mutant runs the tests that cover the statements of its class that read the constant, not every test that
// covers the class: in a large class the whole-class selection is too slow for the per-mutant limit
// (UAMS-Web/patches-pest-plugin-mutate#218). Line 4 is the constant. It is read on line 7 (`self::`), 15 (the class name),
// 23 (`static::`) and in the statement on lines 27 to 31, whose line 29 holds the read: a constant fetch can compile to no
// opcode, so that line need not be covered, and every line of the statement counts. Line 19 reads `self::SKIP` of a nested
// class, which is not this constant. Line 11 is a line of the class that does not read it, and line 35 holds an ordinary array.
$reader = <<<'PHP'
<?php
namespace App;
class Reader {
    public const SKIP = ['a', 'b'];

    public function skips(string $type): bool {
        return \in_array($type, self::SKIP, true);
    }

    public function other(): int {
        return 1;
    }

    public function named(): array {
        return Reader::SKIP;
    }

    public function nested(): object {
        return new class { public const SKIP = ['x']; public function get(): array { return self::SKIP; } };
    }

    public function late(): array {
        return static::SKIP;
    }

    public function multi(string $type): bool {
        return \in_array(
            $type,
            self::SKIP,
            true,
        );
    }

    public function ordinary(): array {
        return ['p', 'q'];
    }
}
PHP;
$readerPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-reader-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($readerPath, $reader);
$readerMutants = (new MutationGenerator)->generate(new SplFileInfo($readerPath, '', basename($readerPath)), [RemoveArrayItem::class], []);
$onLine = static fn (int $line): array => array_values(array_filter($readerMutants, static fn (Mutation $m): bool => $m->startLine === $line));
$constantMutant = $onLine(4)[0] ?? null;
$ordinaryMutant = $onLine(35)[0] ?? null;

$check = static function (string $what, bool $ok, string $detail) use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok ? '' : ": $detail"));
};

// The `--filter=` a mutant's child is started with, given which tests cover which lines of the fixture.
$childFilter = static function (Mutation $mutation, array $byLine): string {
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(1.0);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);
    $configuration = new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);
    $test = new MutationTest($mutation);
    if (! $test->start([realpath($mutation->file->getRealPath()) => $byLine], $configuration, [PHP_BINARY, pest_mutate_php_script('sleep(30);')])) {
        return '(not started)';
    }
    $process = (new ReflectionProperty(MutationTest::class, 'process'))->getValue($test);
    $command = (new ReflectionProperty(Symfony\Component\Process\Process::class, 'commandline'))->getValue($process);
    $process->stop(0);

    return implode(' ', array_values(array_filter($command, static fn (string $a): bool => str_starts_with($a, '--filter='))));
};

$check('reading lines: the constant mutant is generated', $constantMutant instanceof Mutation, 'no RemoveArrayItem mutant on line 4');
$check('reading lines: the ordinary mutant is generated', $ordinaryMutant instanceof Mutation, 'no RemoveArrayItem mutant on line 35');
if ($constantMutant instanceof Mutation && $ordinaryMutant instanceof Mutation) {
    $want = [7, 15, 23, 27, 28, 29, 30, 31];
    $lines = $constantMutant->coverageLines;
    $check('reading lines: every line of each statement reading self::, the class name or static::, not a nested class', $lines === $want, json_encode($lines));
    $check('reading lines: the serialized form carries them', unserialize(serialize($constantMutant))->coverageLines === $want, json_encode(unserialize(serialize($constantMutant))->coverageLines));
    $check('reading lines: the class range is still recorded for the fallback', $constantMutant->coverageStartLine === 3 && $constantMutant->coverageEndLine === 37, $constantMutant->coverageStartLine.'..'.$constantMutant->coverageEndLine);

    $got = $childFilter($constantMutant, [7 => ['\Tests\ReaderTest::test_skips'], 11 => ['\Tests\OtherTest::test_other']]);
    $check('a covered reading line selects only its tests', str_contains($got, 'ReaderTest') && ! str_contains($got, 'OtherTest'), $got);

    // Only the first and last lines of the multi-line statement are covered, as when the fetch itself has no opcode.
    $got = $childFilter($constantMutant, [7 => ['\Tests\ReaderTest::test_skips'], 11 => ['\Tests\OtherTest::test_other'], 27 => ['\Tests\MultiTest::test_multi'], 31 => ['\Tests\MultiTest::test_multi']]);
    $check('a read covered only around its own line still selects its tests', str_contains($got, 'ReaderTest') && str_contains($got, 'MultiTest') && ! str_contains($got, 'OtherTest'), $got);

    $got = $childFilter($constantMutant, [11 => ['\Tests\OtherTest::test_other']]);
    $check('with no reading line covered, the tests covering the class run as before', str_contains($got, 'OtherTest'), $got);

    $check('an ordinary mutant has no reading lines', $ordinaryMutant->coverageLines === null, json_encode($ordinaryMutant->coverageLines));
    $got = $childFilter($ordinaryMutant, [7 => ['\Tests\ReaderTest::test_skips'], 35 => ['\Tests\ListTest::test_list']]);
    $check('an ordinary mutant selects the tests covering its own line only', str_contains($got, 'ListTest') && ! str_contains($got, 'ReaderTest'), $got);
}
unlink($readerPath);

// A `case` that is compared and does not match leaves its own lines uncovered, so a read there counts every line of the
// `switch`, and the test that matched nothing is selected beside the one that matched.
$switching = "<?php\nclass Switching {\n    public const SKIP = ['a', 'b'];\n\n    public function pick(array \$type): int {\n        switch (\$type) {\n            case self::SKIP:\n                return 1;\n        }\n\n        return 0;\n    }\n\n    public function other(): int {\n        return 2;\n    }\n}\n";
$switchingPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-switch-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($switchingPath, $switching);
$made = array_values(array_filter((new MutationGenerator)->generate(new SplFileInfo($switchingPath, '', basename($switchingPath)), [RemoveArrayItem::class], []), static fn (Mutation $m): bool => $m->startLine === 3));
$mutant = $made[0] ?? null;
$check('a case reading the constant counts every line of its switch', $mutant instanceof Mutation && $mutant->coverageLines === [6, 7, 8, 9], json_encode($mutant?->coverageLines));
if ($mutant instanceof Mutation) {
    $got = $childFilter($mutant, [6 => ['\Tests\NoMatchTest::test_none', '\Tests\MatchTest::test_match'], 8 => ['\Tests\MatchTest::test_match'], 15 => ['\Tests\OtherTest::test_other']]);
    $check('a test that matched no case is selected with the one that did', str_contains($got, 'NoMatchTest') && str_contains($got, 'MatchTest') && ! str_contains($got, 'OtherTest'), $got);
}
unlink($switchingPath);

// A read that cannot be placed on a statement of a method body (another constant's initializer, a property default, a
// parameter default), that may come through an instance (`$this::SKIP`), or that names its constant with an expression
// (`self::{$name}`) leaves the constant without reading lines, so its
// mutant runs the tests covering the class. Each fixture also reads the constant on line 7, which is covered.
$fallbacks = [
    'another constant\'s initializer' => '    public const ALIAS = self::SKIP;',
    'a property default' => '    private array $copy = self::SKIP;',
    'a parameter default' => '    public function given(array $types = self::SKIP): array { return $types; }',
    '$this::' => '    public function through(): array { return $this::SKIP; }',
    'self::{$name}' => '    public function named(string $name): array { return self::{$name}; }',
];
foreach ($fallbacks as $kind => $member) {
    $source = "<?php\nclass Fallback {\n    public const SKIP = ['a', 'b'];\n$member\n\n    public function skips(string \$type): bool {\n        return \\in_array(\$type, self::SKIP, true);\n    }\n\n    public function other(): int {\n        return 1;\n    }\n}\n";
    $fallbackPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-fallback-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($fallbackPath, $source);
    $made = array_values(array_filter((new MutationGenerator)->generate(new SplFileInfo($fallbackPath, '', basename($fallbackPath)), [RemoveArrayItem::class], []), static fn (Mutation $m): bool => $m->startLine === 3));
    $mutant = $made[0] ?? null;
    $check("$kind: no reading lines, so the class is the selection", $mutant instanceof Mutation && $mutant->coverageLines === null, json_encode($mutant?->coverageLines));
    if ($mutant instanceof Mutation) {
        $got = $childFilter($mutant, [7 => ['\Tests\ReaderTest::test_skips'], 11 => ['\Tests\OtherTest::test_other']]);
        $check("$kind: the tests covering the class run", str_contains($got, 'ReaderTest') && str_contains($got, 'OtherTest'), $got);
    }
    unlink($fallbackPath);
}

// A constant nothing in its class reads has no reading lines, and its mutant runs the tests covering the class.
$unread = "<?php\nclass Unread {\n    public const SKIP = ['a', 'b'];\n\n    public function run(): int {\n        return 1;\n    }\n}\n";
$unreadPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'constants-unread-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($unreadPath, $unread);
$unreadMutant = (new MutationGenerator)->generate(new SplFileInfo($unreadPath, '', basename($unreadPath)), [RemoveArrayItem::class], [])[0] ?? null;
$check('unread constant: no reading lines', $unreadMutant instanceof Mutation && $unreadMutant->coverageLines === [], json_encode($unreadMutant?->coverageLines));
if ($unreadMutant instanceof Mutation) {
    $got = $childFilter($unreadMutant, [6 => ['\Tests\OtherTest::test_other']]);
    $check('unread constant: the tests covering the class run', str_contains($got, 'OtherTest'), $got);
}
unlink($unreadPath);

exit($failures === 0 ? 0 : 1);
