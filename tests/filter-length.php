<?php

declare(strict_types=1);

// Drives MutationTest::childFilter() of the patched tree: whether the filter a Windows mutant child
// is given fits the cmd.exe command line, counted the way Symfony Process builds it, and is
// widened to the covering test classes when it does not. Run by tests/check.sh with the patched
// tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise. See
// UAMS-Web/patches-pest-plugin-mutate#159.
//
// The budget is 8191 less 1024 of headroom, and each argument counts as its length plus 3. With no
// other arguments the filter argument `--filter=<filter>` is 9 + strlen + 3, so a filter of up to
// 7155 characters fits. Symfony Process's Windows escaping then adds to that: `"` becomes `""`,
// and `^`, `%` and `!` each become `"^x"`, so a filter that fits by its length can still not.

use Pest\Mutate\MutationTest;

$failures = 0;

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : ": $detail"));
};

$classes = 'Tests\ExampleTest::';
$filter = static fn (string $name): string => 'Tests\ExampleTest::(.*)'.$name;
$widened = static fn (string $got): bool => $got === $classes;

// A filter that is $length characters long, made of `$filler` repeated into one test name.
$padded = static fn (int $length, string $special = '', int $count = 0): string => $filter(
    str_repeat($special, $count).str_repeat('a', $length - strlen($filter('')) - $count)
);

$plain = $padded(7155);
$expect('a filter of 7155 characters fits', strlen($plain) === 7155 && MutationTest::childFilter([$plain], [], true) === $plain);

$over = $padded(7156);
$expect('a filter of 7156 characters is widened to classes', $widened(MutationTest::childFilter([$over], [], true)), strlen($over).' characters');

foreach (['%', '!', '^', '"'] as $special) {
    // 60 of them add 180 (or 60 for a quote) beyond the length, which fits by length alone.
    $name = $padded(7100, $special, 60);
    $expect(
        sprintf('a 7100 character filter with 60 `%s` is widened once escaped', $special),
        $widened(MutationTest::childFilter([$name], [], true)),
    );
    $expect(
        sprintf('the same filter is not widened off Windows (`%s`)', $special),
        MutationTest::childFilter([$name], [], false) === $name,
    );
}

$expect('a filter of 7100 plain characters is not widened', MutationTest::childFilter([$padded(7100)], [], true) === $padded(7100));

$quoted = $padded(7100, '"', 20);
$expect('20 quotes (20 more characters) still fit', MutationTest::childFilter([$quoted], [], true) === $quoted);

// A newline becomes `!LF!` (three more each): 60 of them add 180 to a 7100 character filter, which
// fits by its length alone.
$newlines = $padded(7100, "\n", 60);
$expect('a 7100 character filter with 60 newlines is widened once escaped', $widened(MutationTest::childFilter([$newlines], [], true)));
$expect('the same filter is not widened off Windows (newline)', MutationTest::childFilter([$newlines], [], false) === $newlines);

// A trailing run of backslashes is doubled: ten of them add ten to a 7150 character filter. An
// even run keeps the pattern compiling, so the widening is the length's and not the compile's.
$trailing = static fn (int $length, int $backslashes): string => $filter(str_repeat('a', $length - strlen($filter('')) - $backslashes).str_repeat('\\', $backslashes));

$doubled = $trailing(7150, 10);
$expect('a 7150 character filter ending in 10 backslashes is widened once escaped', $widened(MutationTest::childFilter([$doubled], [], true)));
$expect('the same filter is not widened off Windows (backslashes)', MutationTest::childFilter([$doubled], [], false) === $doubled);

$inside = $filter(str_repeat('a', 7150 - strlen($filter('')) - 10).str_repeat('\\', 10).'a');
$expect('the same backslashes inside the filter are not doubled', MutationTest::childFilter([$inside], [], true) === $inside);

// The arguments before --filter count against the same budget: with a 1000 character argument ahead of
// it (1003 counted) a filter fits up to 6152 characters, and a filter that fits alone does not.
$command = [str_repeat('x', 1000)];
$fitsBehind = $padded(6152);
$expect('with 1003 characters ahead, a filter of 6152 characters fits', MutationTest::childFilter([$fitsBehind], $command, true) === $fitsBehind);

$overBehind = $padded(6153);
$expect('with 1003 characters ahead, a filter of 6153 characters is widened', $widened(MutationTest::childFilter([$overBehind], $command, true)), strlen($overBehind).' characters');
$expect('the same filter fits with nothing ahead', MutationTest::childFilter([$overBehind], [], true) === $overBehind);

exit($failures === 0 ? 0 : 1);
