A consumer pins this package by release, so each kind of change maps to one kind of release.

| Change | Release |
| --- | --- |
| A patch's content changes, same upstream pin | patch |
| A patch is added or retired, or the pin moves within the upstream major | minor |
| The pin moves to a new upstream major | major |

A release that changes a patch file's content carries a `Relock required` line in its notes, naming each changed file. A consumer then runs `composer patches-relock` and commits `patches.lock.json`; see [Using the patches](Using-the-patches.md). The line comes from `scripts/release-relock-line.mjs`.

The upstream pin is `pestphp/pest-plugin-mutate` `5.0.2`, an exact version rather than a range, because every patch is cut against that release.

Reference: [Patches](Patches.md), [Adding or retiring a patch](Adding-or-retiring-a-patch.md).
