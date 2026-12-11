/**
 * Needs the tags v1.6.0 to v1.6.3: a shallow checkout without tags fails here rather than passing.
 *
 * Run:  node --test scripts/release-relock-line.test.mjs
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { changedPatches, relockLine } from './release-relock-line.mjs';

const script = fileURLToPath(new URL('./release-relock-line.mjs', import.meta.url));
const run = (...args) => spawnSync(process.execPath, [script, ...args], { encoding: 'utf8' });

test('a pair of tags with a changed patch lists it', () => {
    assert.ok(changedPatches('v1.6.2', 'v1.6.3').includes('pest-plugin-mutate-annotation-parsing.patch'));
});

test('a pair of tags with no patch change lists nothing and needs no line', () => {
    assert.deepEqual(changedPatches('v1.6.0', 'v1.6.1'), []);
    const result = run('v1.6.0', 'v1.6.1');
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout, '');
});

test('notes without the line are refused, and notes with it are accepted', () => {
    const dir = mkdtempSync(join(tmpdir(), 'relock-'));
    try {
        const notes = join(dir, 'notes.md');
        const line = relockLine(changedPatches('v1.6.2', 'v1.6.3'));

        writeFileSync(notes, 'A release.\n');
        assert.equal(run('v1.6.2', 'v1.6.3', '--notes', notes).status, 1);

        // A line naming only some of the files is not the line.
        writeFileSync(notes, `A release.\n\n${relockLine(['pest-plugin-mutate-annotation-parsing.patch'])}\n`);
        assert.equal(run('v1.6.2', 'v1.6.3', '--notes', notes).status, 1);

        writeFileSync(notes, `A release.\r\n\r\n${line}\r\n`);
        assert.equal(run('v1.6.2', 'v1.6.3', '--notes', notes).status, 0);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('an unknown ref is not read as no change', () => {
    assert.equal(run('v0.0.0-missing', 'v1.6.3').status, 2);
});
