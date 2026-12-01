<?php

declare(strict_types=1);

// Checks that a test run in a separate process (an isolated PHPUnit child) works inside a mutant
// child, which is a plain pest process, and sees the mutation once the consumer's autoloader
// starts the stream wrapper. Run by tests/check.sh with the patched tree's autoloader already
// loaded, in a process of its own. Exits 0 when every case holds, 1 otherwise. See
// UAMS-Web/patches-pest-plugin-mutate#125.
//
// Each case runs a real `pest` in a fixture project with the variables a mutant child gets
// (PEST_MUTATION_TESTING and PEST_MUTATION_FILE), where the source returns `$x * 3` and the
// mutation returns `$x * 4`:
//
//   a) the isolated test runs and passes: the child could start (without the patch it died with
//      `Class "PHPUnit\TextUI\Configuration\Registry" not found`, which a mutation run scores
//      as a kill), and nothing started the wrapper in it, so it reads the original source;
//   b) the same run where the autoloader starts the wrapper in the child (the consumer's
//      autoload.files entry, which the fixture bootstrap stands in for) fails with the mutated
//      value, which is what a kill is.

use Pest\Mutate\Plugins\Mutate;

$failures = 0;

$expect = static function (string $what, bool $ok, string $detail = '') use (&$failures): void {
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s%s\n", $ok ? 'ok  ' : 'FAIL', $what, $ok || $detail === '' ? '' : "\n      ".str_replace("\n", "\n      ", trim($detail))));
};

// $argv[1] is the patched tree's vendor/autoload.php, as tests/check.sh passes it.
$vendor = dirname((string) $GLOBALS['argv'][1]);
$pest = $vendor.'/bin/pest';
$autoload = $vendor.'/pestphp/pest-plugin-mutate/src/Autoload.php';
if (! is_file($pest) || ! is_file($autoload)) {
    fwrite(STDOUT, "FAIL  the patched tree has no bin/pest or src/Autoload.php\n");

    exit(1);
}

// Pest takes the project root from the directory that holds vendor/, so the fixture goes there:
// tests/check.sh runs this in the temporary tree it installs into and deletes afterwards.
$project = dirname($vendor);
if (file_exists($project.'/tests') || file_exists($project.'/src') || file_exists($project.'/phpunit.xml')) {
    fwrite(STDOUT, "FAIL  $project already has tests/, src/ or phpunit.xml; run this check in a tree that is not a project
");

    exit(1);
}
// Pest finds its plugins in vendor/pest-plugins.json, which pestphp/pest-plugin writes when
// Composer runs with plugins. tests/check.sh installs without them, so write the file the way
// that plugin's dump command does: every installed package's extra.pest.plugins.
$pluginList = $vendor.'/pest-plugins.json';
$wrotePluginList = false;
if (! is_file($pluginList)) {
    $installed = json_decode((string) file_get_contents($vendor.'/composer/installed.json'), true);
    $plugins = [];
    foreach ($installed['packages'] ?? [] as $package) {
        $plugins = array_merge($plugins, $package['extra']['pest']['plugins'] ?? []);
    }
    $wrotePluginList = file_put_contents($pluginList, json_encode($plugins)) !== false;
}
mkdir($project.'/src', 0777, true);
mkdir($project.'/tests', 0777, true);

$subject = $project.'/src/Subject.php';
$mutated = $project.'/Subject.mutated.php';
$source = <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

final class Subject
{
    public static function isolatedLine(int $x): int
    {
        return $x * 3;
    }
}
PHP;
file_put_contents($subject, $source);
file_put_contents($mutated, str_replace('$x * 3', '$x * 4', $source));

file_put_contents($project.'/phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="tests/bootstrap.php" colors="false" cacheDirectory=".phpunit.cache">
  <testsuites><testsuite name="t"><directory>tests</directory></testsuite></testsuites>
</phpunit>
XML);

// The bootstrap runs in the run and again in each isolated child. It stands in for what the
// consumer's autoload.files entry does in both: start the wrapper, then load the source.
file_put_contents($project.'/tests/bootstrap.php', <<<PHP
<?php

declare(strict_types=1);

require '{$vendor}/autoload.php';

if (getenv('FIXTURE_WIRE_AUTOLOAD') !== false) {
    require_once '{$autoload}';
}

require_once __DIR__.'/../src/Subject.php';
PHP);

file_put_contents($project.'/tests/IsoTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Tests;

use App\Subject;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class IsoTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_isolated(): void
    {
        $this->assertSame(6, Subject::isolatedLine(2));
    }
}
PHP);

/**
 * Runs pest in the fixture with the mutation variables of a mutant child.
 *
 * @param  array<string, string>  $extra
 * @return array{0: int, 1: string}
 */
$run = static function (array $extra) use ($pest, $project, $subject, $mutated): array {
    $env = array_merge(getenv(), [
        Mutate::ENV_MUTATION_TESTING => $subject,
        Mutate::ENV_MUTATION_FILE => $mutated,
    ], $extra);
    $process = proc_open([PHP_BINARY, $pest], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = (string) preg_replace("/\x1b\[[0-9;]*m/", "", stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
};

[$status, $output] = $run([]);
$expect('isolated test runs in a mutant child and passes against the original source', $status === 0 && str_contains($output, '1 passed'), "exit $status\n$output");
$expect('isolated test does not die for a missing PHPUnit class', ! str_contains($output, 'Registry'), $output);

[$status, $output] = $run(['FIXTURE_WIRE_AUTOLOAD' => '1']);
$expect('isolated test fails with the mutated value once the autoloader starts the wrapper', $status !== 0 && str_contains($output, '8 is identical to 6'), "exit $status\n$output");

// Control: the same wired run with a replacement that equals the source passes, so the failure
// above is the mutation and not the wiring.
$same = $project.'/Subject.same.php';
file_put_contents($same, $source);
[$status, $output] = $run([Mutate::ENV_MUTATION_FILE => $same, 'FIXTURE_WIRE_AUTOLOAD' => '1']);
$expect('control: a replacement equal to the source passes the wired isolated test', $status === 0 && str_contains($output, '1 passed'), "exit $status\n$output");
foreach ([$subject, $mutated, $same, $project.'/phpunit.xml', $project.'/tests/bootstrap.php', $project.'/tests/IsoTest.php'] as $file) {
    @unlink($file);
}
@rmdir($project.'/src');
@rmdir($project.'/tests');
foreach (glob($project.'/.phpunit.cache/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($project.'/.phpunit.cache');
@rmdir($project);
if ($wrotePluginList) {
    @unlink($pluginList);
}

exit($failures === 0 ? 0 : 1);
