#!/usr/bin/env node
/**
 * The line a release's notes must carry when the release changes the content of a patch file.
 *
 * A consumer's `patches.lock.json` records each patch's sha256, so a changed file fails its
 * `composer install` with `Hash mismatch` until the lock is rewritten
 * (UAMS-Web/patches-pest-plugin-mutate#217).
 *
 * The files compared are the ones `extra.patches` in `composer.json` lists at <to>. An entry
 * names the path in a consumer's `vendor/`; the file here is `patches/<name>`. A file is
 * changed when it exists at <from> with different bytes. A patch that <from> does not have is
 * not a changed file.
 *
 * Usage:  node scripts/release-relock-line.mjs <from-ref> <to-ref> [--notes <file>]
 * Output: the relock line, or nothing when no listed patch file changed.
 * Exit:   0 nothing to add, or --notes carries the line; 1 --notes lacks the line;
 *         2 the comparison could not be made (bad usage, unknown ref, no patches listed).
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { basename } from 'node:path';
import { pathToFileURL } from 'node:url';

const git = (...args) => execFileSync('git', args, { stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 16 * 1024 * 1024 });

/** The patch paths a `composer.json` lists, from either the string or the `{url}` entry shape. */
export function patchPaths(composerText) {
    const listed = JSON.parse(composerText).extra?.patches ?? {};

    return Object.values(listed)
        .flatMap((entries) => Object.values(entries))
        .map((entry) => (typeof entry === 'string' ? entry : entry.url));
}

/** The names of the listed patch files whose bytes differ between the two refs. */
export function changedPatches(from, to) {
    git('rev-parse', '--verify', `${from}^{commit}`);
    const paths = patchPaths(git('show', `${to}:composer.json`).toString('utf8'));
    if (paths.length === 0) {
        throw new Error(`composer.json at ${to} lists no patches`);
    }

    const before = new Set(git('ls-tree', '-r', '--name-only', from).toString('utf8').split('\n'));

    // `git show` throws for a listed file that <to> does not carry, so a wrong path cannot read as unchanged.
    return paths
        .map((path) => `patches/${basename(path)}`)
        .map((path) => [path, git('show', `${to}:${path}`)])
        .filter(([path, bytes]) => before.has(path) && !git('show', `${from}:${path}`).equals(bytes))
        .map(([path]) => basename(path));
}

export function relockLine(names) {
    if (names.length === 0) {
        return '';
    }

    const files = names.map((name) => `\`${name}\``).join(', ');

    return `**Relock required**: this release changes ${files}. Run \`composer patches-relock\` and commit \`patches.lock.json\` (and run \`composer patches-repatch\` where your procedure uses it), or \`composer install\` fails with \`Hash mismatch\`.`;
}

export const notesCarry = (notes, line) => line === '' || notes.split(/\r?\n/).includes(line);

function main(argv) {
    const [from, to, flag, notesFile] = argv;
    if (!from || !to || (flag !== undefined && (flag !== '--notes' || !notesFile)) || argv.length > 4) {
        console.error('usage: node scripts/release-relock-line.mjs <from-ref> <to-ref> [--notes <file>]');

        return 2;
    }

    let line;
    let notes;
    try {
        line = relockLine(changedPatches(from, to));
        notes = notesFile ? readFileSync(notesFile, 'utf8') : null;
    } catch (error) {
        console.error(`could not compare ${from} with ${to}: ${error.message}`);

        return 2;
    }

    if (line !== '') {
        console.log(line);
    }

    if (notes !== null && !notesCarry(notes, line)) {
        console.error(`${notesFile} does not carry the line above, on a line of its own.`);

        return 1;
    }

    return 0;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    process.exit(main(process.argv.slice(2)));
}
