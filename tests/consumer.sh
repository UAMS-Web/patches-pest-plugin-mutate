#!/usr/bin/env bash
# Installs this package into a scratch consumer the way a consumer does, with cweagans/composer-patches
# enabled, and checks that every patch composer.json lists is applied, in order, under the consumer's
# vendor-dir.
#
#   tests/consumer.sh                     a consumer with the default vendor-dir (vendor), requiring the package with --dev
#   tests/consumer.sh vendor-dev          the same consumer with config.vendor-dir set to vendor-dev
#   tests/consumer.sh vendor-dev require  an application that requires the package in require
#
#   PATCH_PREFIX=vendor tests/consumer.sh vendor-dev           paths start vendor/ under vendor-dev (the negative control)
#   IGNORE_DEPENDENCY_PATCHES=0 tests/consumer.sh vendor-dev require   leave the setting out (the negative control)
#
# The consumer lists the patches in its root patches.json, each path starting with its own vendor-dir,
# which is the procedure README.md gives. An application that requires the package also sets
# extra.composer-patches.ignore-dependency-patches, so the paths in this package's own composer.json
# (which start vendor/) are not resolved as well.
#
# Red (non-zero) when Composer fails, when the applied list differs from composer.json's list, or when
# the installed plugin lacks a line the first patch adds.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
vendor_dir="${1:-vendor}"
mode="${2:-require-dev}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

case "$mode" in require | require-dev) ;; *) echo "mode must be require or require-dev, not $mode" >&2; exit 2 ;; esac

# The consumer's composer.json and patches.json, built from this package's composer.json so the list
# and its order come from the one place they are kept.
php -r '
[, $root, $vendorDir, $mode, $work, $pathPrefix, $ignore] = $argv;
$c = json_decode(file_get_contents("$root/composer.json"), true);
$list = $c["extra"]["patches"]["pestphp/pest-plugin-mutate"];
if (!array_is_list($list)) { fwrite(STDERR, "extra.patches is an object, not a list\n"); exit(1); }
$entries = [];
foreach ($list as $p) {
    $prefix = "vendor/uams-web/patches-pest-plugin-mutate/patches/";
    if (!str_starts_with($p["url"], $prefix)) { fwrite(STDERR, "unexpected patch path {$p["url"]}\n"); exit(1); }
    $entries[] = ["description" => $p["description"], "url" => "$pathPrefix/uams-web/patches-pest-plugin-mutate/patches/" . substr($p["url"], strlen($prefix))];
}
file_put_contents("$work/patches.json", json_encode(["patches" => ["pestphp/pest-plugin-mutate" => $entries]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$consumer = [
    "name" => "uams-web/consumer-fixture",
    "repositories" => [["type" => "path", "url" => $root, "options" => ["symlink" => false, "versions" => ["uams-web/patches-pest-plugin-mutate" => "1.99.0"]]]],
    $mode => ["uams-web/patches-pest-plugin-mutate" => "1.99.0"],
    "require-dev" => ($mode === "require-dev" ? ["uams-web/patches-pest-plugin-mutate" => "1.99.0"] : []) + ["cweagans/composer-patches" => "2.0.0"],
    "config" => ["vendor-dir" => $vendorDir, "allow-plugins" => ["cweagans/composer-patches" => true, "pestphp/pest-plugin" => true]],
];
if ($mode === "require" && $ignore === "1") {
    $consumer["extra"] = ["composer-patches" => ["ignore-dependency-patches" => ["uams-web/patches-pest-plugin-mutate"]]];
}
file_put_contents("$work/composer.json", json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$root" "$vendor_dir" "$mode" "$work" "${PATCH_PREFIX:-$vendor_dir}" "${IGNORE_DEPENDENCY_PATCHES:-1}"

echo "consumer vendor-dir=$vendor_dir mode=$mode"

# The procedure README.md gives: install without plugins (the patch files are not on disk until this
# package is installed), then lock the patches and apply them.
(cd "$work" && composer update --no-ansi --no-interaction --no-plugins --no-scripts --quiet)
(cd "$work" && composer patches-relock --no-ansi --no-interaction) > "$work/relock.log" 2>&1 || { cat "$work/relock.log" >&2; exit 1; }
(cd "$work" && composer patches-repatch --no-ansi --no-interaction -v) > "$work/repatch.log" 2>&1 || { cat "$work/repatch.log" >&2; exit 1; }

expected="$(php -r '
foreach (json_decode(file_get_contents($argv[1]), true)["extra"]["patches"]["pestphp/pest-plugin-mutate"] as $p) {
    echo basename($p["url"]), "\n";
}' "$root/composer.json")"
# Under -v, composer-patches 2.0.0 prints "Downloading and applying patch <url> (<description>)" before
# each patch, and stops with a non-zero status (caught above) when one does not apply.
applied="$(sed -n 's/.*Downloading and applying patch \([^ ]*\) (.*/\1/p' "$work/repatch.log")"
applied_names="$(printf '%s\n' "$applied" | sed 's#.*/##')"

if [ "$applied_names" != "$expected" ]; then
    echo "FAIL  applied list differs from composer.json's list" >&2
    diff <(printf '%s\n' "$expected") <(printf '%s\n' "$applied_names") >&2 || true
    cat "$work/repatch.log" >&2
    exit 1
fi
bad_prefix="$(printf '%s\n' "$applied" | grep -v "^$vendor_dir/uams-web/patches-pest-plugin-mutate/patches/" || true)"
if [ -n "$bad_prefix" ]; then
    echo "FAIL  a patch was read from outside $vendor_dir/: $bad_prefix" >&2
    exit 1
fi
echo "$(printf '%s\n' "$applied" | grep -c .) patches applied from $vendor_dir/uams-web/patches-pest-plugin-mutate/patches/, in composer.json's order"

if ! grep -q 'private function canLaunchMutantProcess' "$work/$vendor_dir/pestphp/pest-plugin-mutate/src/Tester/MutationTestRunner.php"; then
    echo "FAIL  the installed plugin lacks canLaunchMutantProcess" >&2
    exit 1
fi
echo "canLaunchMutantProcess present in $vendor_dir/pestphp/pest-plugin-mutate"
