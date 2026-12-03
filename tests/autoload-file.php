<?php

declare(strict_types=1);

// Checks which autoload.php a mutant child hands PHPUnit as PHPUNIT_COMPOSER_INSTALL: the one of
// the Composer loader registered for the project, not the one four directories above the plugin
// file, which is not the vendor directory when the package is installed through a symlink (PHP
// resolves the link, so the plugin's own location is the link's target). Run by tests/check.sh with
// the patched tree's autoloader already loaded. Exits 0 when every case holds, 1 otherwise.
// See UAMS-Web/patches-pest-plugin-mutate#175.

use Composer\Autoload\ClassLoader;
use Pest\Mutate\Plugins\Mutate;

$failures = 0;

$expect = static function (string $what, ?string $want, ?string $got) use (&$failures): void {
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    fwrite(STDOUT, sprintf("%s  %s: expected %s, got %s\n", $ok ? 'ok  ' : 'FAIL', $what, $want ?? 'null', $got ?? 'null'));
};

$property = new ReflectionProperty(ClassLoader::class, 'registeredLoaders');
$registered = $property->getValue();

/** A vendor directory of its own, as a project outside the plugin's location would have. */
$vendor = static function (bool $withAutoload): string {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mutate-vendor-'.bin2hex(random_bytes(4));
    mkdir($directory);

    if ($withAutoload) {
        file_put_contents($directory.DIRECTORY_SEPARATOR.'autoload.php', '<?php');
    }

    return $directory;
};

$project = $vendor(true);
$empty = $vendor(false);
$other = $vendor(true);

// What the plugin's own location gives, for the fallback.
$location = realpath(dirname((string) (new ReflectionClass(Mutate::class))->getFileName(), 5).'/autoload.php');

$property->setValue(null, [$project => new ClassLoader($project)]);
$expect('the registered loader decides, not the plugin location', $project.'/autoload.php', Mutate::autoloadFile());

$property->setValue(null, [$empty => new ClassLoader($empty), $project => new ClassLoader($project)]);
$expect('a vendor directory without an autoload.php is skipped', $project.'/autoload.php', Mutate::autoloadFile());

// Two loaders that both have one: the first registered decides, in either order, so the choice is the registration order and
// not a property of the directories.
$property->setValue(null, [$project => new ClassLoader($project), $other => new ClassLoader($other)]);
$expect('with two usable loaders the first registered wins', $project.'/autoload.php', Mutate::autoloadFile());
$property->setValue(null, [$other => new ClassLoader($other), $project => new ClassLoader($project)]);
$expect('with the same two registered the other way round the first still wins', $other.'/autoload.php', Mutate::autoloadFile());

$property->setValue(null, []);
$got = Mutate::autoloadFile();
$expect('with no registered loader the plugin location is the fallback', $location === false ? null : $location, $got === null ? null : realpath($got));

$property->setValue(null, $registered);

unlink($project.'/autoload.php');
unlink($other.'/autoload.php');
rmdir($project);
rmdir($other);
rmdir($empty);

exit($failures === 0 ? 0 : 1);
