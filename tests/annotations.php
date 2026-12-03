<?php

declare(strict_types=1);

// Drives the real MutationGenerator of the patched tree over sources that carry
// `@pest-mutate-ignore` markers, and lists the lines that still get a mutant for each of three
// mutators. Run by tests/check.sh with the patched tree's autoloader already loaded. Exits 0 when
// every case holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#160.
//
// A marker is read twice, by two parsers: the line map in MutationGenerator, which sees a marker
// on the line a mutant starts on, and NodeVisitor, which sees a comment attached to the node that
// follows it. Each case runs with LF and with CRLF line endings, because the line map used to
// split on PHP_EOL and so held only one of the two on any platform.

use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Mutators\Number\DecrementInteger;
use Pest\Mutate\Mutators\Number\IncrementInteger;
use Pest\Mutate\Mutators\Return\AlwaysReturnNull;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

// What --no-cache binds, so a generated population is never read back from an earlier run.
Container::getInstance()->add(Psr\SimpleCache\CacheInterface::class, new NullStore);

$expect = static function (string $what, array $want, array $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected [%s], got [%s]\n", $ok ? 'ok  ' : 'FAIL', $what, implode(',', $want), implode(',', $got)));
};

/**
 * The start lines of the mutants one mutator generates for $source.
 *
 * @param  class-string  $mutator
 * @return array<int, int>
 */
$lines = static function (string $source, string $mutator): array {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'annotations-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($path, $source);

    try {
        return array_map(
            static fn ($mutation): int => $mutation->startLine,
            (new MutationGenerator)->generate(new SplFileInfo($path, '', basename($path)), [$mutator], []),
        );
    } finally {
        unlink($path);
    }
};

// Line 3 has no marker. In the first group the marker follows the last method (line 4), where no
// node follows to carry it, so only the line map can see it. Each method holds one integer.
$trailing = static fn (string $marker): array => ['<?php', 'class A {', '    public function a(): int { return 1; }', '    public function b(): int { return 2; } '.$marker, '}'];

// In the second group the marker is the line before the statement it applies to, so NodeVisitor
// sees it. The statement is a `return`, which AlwaysReturnNull mutates as a node of its own: a
// marker on it must keep that mutant out too, not only the mutants of the integer inside it.
$leading = static fn (string $marker): array => ['<?php', 'class A {', '    public function a() {', '        '.$marker, '        return 6;', '    }', '}'];

$cases = [
    // [what, lines, IncrementInteger lines, DecrementInteger lines, AlwaysReturnNull lines or null for none checked]
    ['no marker', $trailing('// not a marker'), [3, 4], [3, 4], null],
    ['trailing, one named', $trailing('// @pest-mutate-ignore: IncrementInteger'), [3], [3, 4], null],
    ['trailing, bare', $trailing('// @pest-mutate-ignore'), [3], [3], null],
    ['trailing, closed block comment', $trailing('/* @pest-mutate-ignore: IncrementInteger */'), [3], [3, 4], null],
    ['trailing, bare block comment', $trailing('/* @pest-mutate-ignore */'), [3], [3], null],
    ['trailing, nothing after the colon', $trailing('// @pest-mutate-ignore:'), [3], [3], null],
    ['trailing, two named', $trailing('// @pest-mutate-ignore: IncrementInteger, DecrementInteger'), [3], [3], null],
    ['trailing, names with spaces and a closing', $trailing('/* @pest-mutate-ignore:  DecrementInteger , IncrementInteger  */'), [3], [3], null],
    ['leading, named for the other mutators', $leading('// @pest-mutate-ignore: DecrementInteger'), [5], [], [5]],
    ['leading, named for this mutator', $leading('// @pest-mutate-ignore: IncrementInteger'), [], [5], [5]],
    ['leading, named for the statement itself', $leading('// @pest-mutate-ignore: AlwaysReturnNull'), [5], [5], []],
    ['leading, bare', $leading('// @pest-mutate-ignore'), [], [], []],
    ['leading, bare block comment', $leading('/* @pest-mutate-ignore */'), [], [], []],
    ['leading, nothing after the colon', $leading('// @pest-mutate-ignore:'), [], [], []],
    // Bytes the parser does not count as a line break but PCRE's \R does without the `u` modifier: 0x85 inside a UTF-8
    // character (U+0445 is D1 85), a form feed and a vertical tab. Invalid UTF-8 must still have its annotations read.
    ['after a character holding the byte 0x85', ['<?php', "// \xd1\x85", 'class A {', '    public function a(): int { return 1; }', '    public function b(): int { return 2; } // @pest-mutate-ignore', '}'], [4], [4], null],
    ['after a form feed', ['<?php', "// a\x0cb", 'class A {', '    public function a(): int { return 1; }', '    public function b(): int { return 2; } // @pest-mutate-ignore', '}'], [4], [4], null],
    ['after a vertical tab', ['<?php', "// a\x0bb", 'class A {', '    public function a(): int { return 1; }', '    public function b(): int { return 2; } // @pest-mutate-ignore', '}'], [4], [4], null],
    ['after invalid UTF-8', ['<?php', "// \xff\xfe", 'class A {', '    public function a(): int { return 1; }', '    public function b(): int { return 2; } // @pest-mutate-ignore', '}'], [4], [4], null],
    // A named marker on line 3 (attached to the method that follows) and a bare one on the last method: the bare one
    // must mean every mutator, not the names the earlier marker carried.
    ['a bare marker after a named one', ['<?php', 'class A {', '    public function a(): int { return 1; } // @pest-mutate-ignore: IncrementInteger', '    public function b(): int { return 2; }', '    public function c(): int { return 3; } // @pest-mutate-ignore', '}'], [], [3, 4], null],
];

foreach (["\n" => 'LF', "\r\n" => 'CRLF'] as $eol => $name) {
    foreach ($cases as [$what, $source, $increment, $decrement, $returnNull]) {
        $contents = implode($eol, $source).$eol;
        $expect($name.', '.$what.', IncrementInteger', $increment, $lines($contents, IncrementInteger::class));
        $expect($name.', '.$what.', DecrementInteger', $decrement, $lines($contents, DecrementInteger::class));

        if ($returnNull !== null) {
            $expect($name.', '.$what.', AlwaysReturnNull', $returnNull, $lines($contents, AlwaysReturnNull::class));
        }
    }
}

exit($failures === 0 ? 0 : 1);
