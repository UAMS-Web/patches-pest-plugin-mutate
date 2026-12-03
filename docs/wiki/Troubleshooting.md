Written against v1.6.3.

- [A patch does not apply](#a-patch-does-not-apply)
- [The patches are not picked up from the package](#the-patches-are-not-picked-up-from-the-package)
- [A non-default vendor directory](#a-non-default-vendor-directory)
- [The check fails after a patch changes](#the-check-fails-after-a-patch-changes)
- [Files with a `.tmp` name in `.temp/mutations`](#files-with-a-tmp-name-in-tempmutations)
- [A run given a literal `--` fails to start](#a-run-given-a-literal----fails-to-start)

## A patch does not apply

**Symptom:** the install reports that a patch could not be applied to `pestphp/pest-plugin-mutate`.

**Cause:** every patch is cut against exactly `pestphp/pest-plugin-mutate` `5.0.2`. A different release of that package changes the lines the patch expects.

**Fix:** let this package's `require` resolve the pin, and do not override it in the consumer. To test a patch by hand, apply the patches in order to the `v5.0.2` tag of `pestphp/pest-plugin-mutate` with `git apply -p1`, or run `tests/check.sh` in this repository.

## The patches are not picked up from the package

**Symptom:** the install succeeds and `vendor/pestphp/pest-plugin-mutate` carries no patch from this package.

**Cause:** `cweagans/composer-patches` 2.x applies a dependency's patches only from `packages` in `composer.lock`. A package that the lock file records only under `packages-dev` is not read for its patches.

**Fix:** an application requires the package in `require`; a package that another repository installs lists the patch files in its own root `patches.json`. See [Using the patches](Using-the-patches.md), then re-lock.

## A non-default vendor directory

**Symptom:** a patch path is reported missing.

**Cause:** patch paths start `vendor/uams-web/patches-pest-plugin-mutate/patches/`, which assumes the default `vendor-dir`.

**Fix:** list the patches in the consumer's root `patches.json`, every path starting with the consumer's own vendor directory, in the order [Patches](Patches.md) gives; an application that requires the package in `require` also sets `extra.composer-patches.ignore-dependency-patches` to `["uams-web/patches-pest-plugin-mutate"]`. See [Using the patches](Using-the-patches.md), then re-lock and re-patch.

## The check fails after a patch changes

**Symptom:** `tests/check.sh` prints `FAIL  <patch> does not apply to upstream 5.0.2`, or one of the behavior checks exits non-zero.

**Cause:** a patch no longer applies on top of the patches listed before it, or the patched behavior no longer matches what a check under `tests/` asserts.

**Fix:** re-cut the failing patch, and every patch listed after it, against the output of the earlier ones. For a behavior check, read which assertion failed; [Verifying the set](Verifying-the-set.md) says what each one expects.

## Files with a `.tmp` name in `.temp/mutations`

**Symptom:** `vendor/pestphp/pest-plugin-mutate/.temp/mutations` holds files named `<hash>.<12 characters>.tmp` beside the hash-named mutated sources.

**Cause:** a mutation run was killed (a timeout, Ctrl-C) between writing a mutated source and renaming it into place. Every killed run leaves its own file, and nothing reads or removes them.

**Fix:** none needed; the files are inert and safe to delete.

## A run given a literal `--` fails to start

**Symptom:** `pest -- tests/CalcTest.php`, with or without `--mutate`, exits 2 with `Test file "--<option>" not found`. The option named is the first one appended, which depends on the project's configuration: `--cache-result` when `phpunit.xml` sets `cacheDirectory`, `--cache-directory` when it does not, and `--coverage-php=...` under `--mutate`.

**Cause:** Pest and the mutation plugin append their own options after the run's arguments, so after a `--`, where PHPUnit reads them as test paths. Pest itself does this without `--mutate` (measured on Windows with Pest 5 and this patch set), so the patches do not change it.

**Fix:** leave the `--` out and give the paths as ordinary arguments, for example `pest --mutate tests/CalcTest.php`.
