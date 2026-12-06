Written against v1.6.4.

This page takes a consumer repository from nothing to a Composer install that applies the patches in this package. At the end, `vendor/pestphp/pest-plugin-mutate` carries every patch listed on [Patches](Patches.md).

The package is read from GitHub with a `vcs` repository, not from Packagist, and the install commands are in the [README](https://github.com/UAMS-Web/patches-pest-plugin-mutate#install) rather than copied here. The steps below say where each one goes.

1. **List the repository in the root `composer.json`.** Composer reads `repositories` only from the root project, so a package that another repository installs still needs its entry in the root of the project being installed.
2. **Require the package.** An application requires it in `require`, because `cweagans/composer-patches` 2.x applies a dependency's patches only from `packages` in `composer.lock`. A package that another repository installs requires it with `--dev` and lists the patch files in its own root `patches.json`.
3. **Install.** The package pins `pestphp/pest-plugin-mutate` to exactly `5.0.2`, so the install resolves to that release.
4. **Check that the patches applied.** Each patch is a file under `vendor/uams-web/patches-pest-plugin-mutate/patches/`, and [Patches](Patches.md) names the upstream files each one changes. Reading those files under `vendor/pestphp/pest-plugin-mutate/src/` confirms the result.

**A non-default vendor directory.** The paths in this package's `composer.json` start `vendor/uams-web/patches-pest-plugin-mutate/patches/`. A consumer whose `config.vendor-dir` is not `vendor` lists the patches in its own root `patches.json`, every path starting with its own vendor directory (`vendor-dev/uams-web/patches-pest-plugin-mutate/patches/...`), in the order [Patches](Patches.md) gives. An application that requires the package in `require` with such a layout also sets `extra.composer-patches.ignore-dependency-patches` to `["uams-web/patches-pest-plugin-mutate"]`, so the `vendor/` paths are not read as well.

The full procedure for moving an existing consumer onto the package, including `composer patches-relock` and `composer patches-repatch`, is the `upstream-patch-lifecycle` skill's *Moving a consumer to the package*, delivered to each consumer repository. A release that changes a patch file, even a comment in one, changes its checksum, so a consumer's `composer install` fails with "Hash mismatch" until `composer patches-relock` has rewritten `patches.lock.json` and the change is committed; the notes of such a release say so.

A consumer needs no test of its own that asserts a patch is present in `vendor/`: this repository's check fails when a patch stops applying to the pin, and for the patches it drives, when one stops changing behavior. See [Verifying the set](Verifying-the-set.md).

Reference: [Patches](Patches.md), [Versioning](Versioning.md). If an install fails, see [Troubleshooting](Troubleshooting.md).
