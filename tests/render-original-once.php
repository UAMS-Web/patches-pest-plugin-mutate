<?php

declare(strict_types=1);

// Checks pest-plugin-mutate-render-original-once.patch: Mutation::create() renders the unchanged original
// once per file contents instead of once per mutant. Run by tests/check.sh with the patched tree's autoloader
// already loaded. Exits 0 when every check holds, 1 otherwise. See UAMS-Web/patches-pest-plugin-mutate#240.
//
// Two behaviors are checked:
//
//   a) the rendering kept between mutants belongs to the contents it was made from: a file whose contents
//      changed gets a rendering of its own, and going back to earlier contents gets that rendering again, not
//      the one of the file in between;
//   b) the original is not parsed and printed again for every mutant of one file. The same mutant is created
//      repeatedly from a large file, once with unchanged contents and once with contents that differ every
//      time, and the unchanged run has to cost well under the other. The mutant changes nothing, so its diff
//      is cheap and what separates the two runs is the cost of rendering the original.
//
// Without the patch Mutation has no renderedOriginal(), so the whole check fails; with the cache left out of
// it (a rendering made afresh for every mutant) part b fails, since both runs then cost the same.

use Pest\Mutate\Mutation;
use Pest\Mutate\Support\PhpParserFactory;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Symfony\Component\Finder\SplFileInfo;

$failures = 0;

if (! method_exists(Mutation::class, 'renderedOriginal')) {
    fwrite(STDOUT, "FAIL  Mutation has no renderedOriginal(): the patch is not applied\n");

    exit(1);
}

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : "\n      ".trim($detail)));
};

/** A file whose getContents() returns what the test sets, as a file read at mutation time would. */
final class RenderOnceFile extends SplFileInfo
{
    public string $contents = '';

    public function getContents(): string
    {
        return $this->contents;
    }
}

$source = static function (int $functions, string $tag): string {
    $out = "<?php\n\nclass Big\n{\n";

    for ($i = 0; $i < $functions; $i++) {
        $out .= sprintf("    public function %s_%d(int \$a, int \$b): bool\n    {\n        \$sum_%s = \$a + \$b * %d;\n\n        return \$sum_%s >= %d && \$a !== \$b;\n    }\n\n", $tag, $i, $tag, $i, $tag, $i);
    }

    return $out."}\n";
};

$parser = PhpParserFactory::make();
$file = new RenderOnceFile(__FILE__, '', '');

// A mutant of a source: its first `>=` becomes `>`, as the generator would hand it over, or no change at all
// where $changed is false. The first binary expression stands in for the mutated node, which has no parent
// attribute and so takes the plain path. Both are made once per source, outside anything timed, so create()
// is all a timed call does.
$mutant = static fn (string $contents, bool $changed = true): array => [
    (new NodeFinder)->findFirst($parser->parse($contents), static fn (Node $node): bool => $node instanceof Node\Expr\BinaryOp),
    $parser->parse($changed ? preg_replace('/>=/', '>', $contents, 1) : $contents),
];

$create = static function (string $contents, array $mutant) use ($file): Mutation {
    $file->contents = $contents;

    return Mutation::create($file, 'RenderOnceCheck', $mutant[0], null, $mutant[1]);
};

// --- a) a rendering belongs to its contents ---------------------------------------------------------
$one = $source(3, 'alpha');
$two = $source(3, 'bravo');
$atOne = $mutant($one);
$atTwo = $mutant($two);

// What the patch keeps between mutants, read from its own static variables.
$kept = static fn (): array => (new ReflectionMethod(Mutation::class, 'renderedOriginal'))->getStaticVariables();

$first = $create($one, $atOne)->diff;
$afterOne = $kept();
$changed = $create($two, $atTwo)->diff;
$afterTwo = $kept();
$back = $create($one, $atOne)->diff;
$afterBack = $kept();
$again = $create($one, $atOne)->diff;

$expect('control: the rendering kept is that of the contents just mutated', $afterOne['lastContents'] === $one && str_contains($afterOne['lastRendered'], 'sum_alpha') && ! str_contains($afterOne['lastRendered'], 'sum_bravo'));
$expect('changed contents are rendered again', $afterTwo['lastContents'] === $two && str_contains($afterTwo['lastRendered'], 'sum_bravo') && ! str_contains($afterTwo['lastRendered'], 'sum_alpha'));
$expect('returning to earlier contents renders those contents, not the file in between', $afterBack['lastContents'] === $one && $afterBack['lastRendered'] === $afterOne['lastRendered']);
$expect('the same contents give the same diff each time', $back === $first && $again === $first);

// The diff is empty wherever PHP_EOL is not a line feed (Mutation::diff() looks for a separator written with it),
// so the names in it can be read only where it is.
if ($first !== '') {
    $expect('the diff of changed contents names those contents', str_contains($first, 'sum_alpha') && str_contains($changed, 'sum_bravo') && ! str_contains($changed, 'sum_alpha'), $changed);
}

// --- b) the original is rendered once per contents, not once per mutant -----------------------------
$big = $source(400, 'gamma');
$atBig = $mutant($big, false);
$runs = 10;

$create($big, $atBig);

// The fastest of several rounds of each, so a pause on a busy machine does not decide the comparison.
$best = static function (callable $round): float {
    $fastest = PHP_FLOAT_MAX;

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $start = hrtime(true);
        $round();
        $fastest = min($fastest, (hrtime(true) - $start) / 1e9);
    }

    return $fastest;
};

$unchanged = $best(static function () use ($create, $big, $atBig, $runs): void {
    for ($i = 0; $i < $runs; $i++) {
        $create($big, $atBig);
    }
});

$different = $best(static function () use ($create, $big, $atBig, $runs): void {
    for ($i = 0; $i < $runs; $i++) {
        $create($big."// run {$i}\n", $atBig);
    }
});

// The mutant changes nothing, so its diff is cheap and what each call costs is mostly rendering the original:
// unchanged contents reuse the rendering, and contents that change every time render it again for every mutant.
$expect(
    'unchanged contents cost well under contents that change every time',
    $unchanged < $different * 0.5,
    sprintf('%d mutants of a %d-line file: %.3f s unchanged, %.3f s with contents changing each time', $runs, substr_count($big, "\n"), $unchanged, $different),
);

exit($failures === 0 ? 0 : 1);
