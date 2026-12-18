---
name: patches-repository-lifecycle
description: >-
  The lifecycle of a `uams-web/patches-*` repository itself, from the first commit to its first
  release: starting one from the `UAMS-Web/patches-template` repository (the human steps and the
  session steps, and the order they run in), applying the repository settings, adding it to the
  sync manifest, what the sync delivers to it, cutting its first release and moving the first
  consumer onto it, and measuring whether a new repository is caught up to the template. Activate
  when creating a patches repository, preparing its first release, checking whether a patches
  repository is caught up, or when a change in one patches repository looks like it belongs in the
  template. What lives inside the repository once it exists (the package layout, the exact upstream
  pin, versioning, retirement, upstream filing and the watcher) is `patch-package`, and how a
  consumer registers and removes a patch is `upstream-patch-lifecycle`.
---
<!--
  Synced from UAMS-Web/uams-claude-skills: shared/.claude/skills/patches-repository-lifecycle/SKILL.md
  Edit it there, not here; the next sync overwrites this copy.
  Delivered to this repository through the profile(s): patches.
-->
# Patches repository lifecycle

The order of work for a `uams-web/patches-*` repository from creation to its first release, and the
points where a person has to act. A patches repository is a Composer package of patches that
UAMS-Web repositories apply to one upstream package with `cweagans/composer-patches` 2.x. Three
skills split this ground, and each owns a different question:

| Skill | Owns |
| --- | --- |
| `patches-repository-lifecycle` (this one) | The repository: starting it, the settings, the sync, the first release, whether it is caught up |
| `patch-package` | A patch inside it: layout, the exact pin, versioning, retirement, upstream filing, the watcher |
| `upstream-patch-lifecycle` | The consumer: registering the package, updating its lock files, removing a patch in order |

The Statamic add-on equivalent is `statamic-addon-lifecycle`, whose shape this skill follows. That
skill is delivered to add-ons and this one to patches repositories, so the two never share a
checkout.

Each step below is marked **Session** (a session can do it and ask no one) or **Human** (a person
has to do it, because it needs an account permission, a setting a session cannot reach, or a
decision). A session that reaches a Human step says so in the ticket or pull request and stops at
that step; it does not work around it.

## What this skill was read from

Read on 2026-12-02. Where the sources differ, the difference is recorded in *Where the repositories
differ* below and not settled here.

- **The template** (`UAMS-Web/patches-template`, `main` at `feb4f58`): `README.md` (its "Setting up
  a new patches repository" section and the README a new repository keeps), `AGENTS.md`,
  `CONTRIBUTING.md`, `composer.json`, the file tree, and the wiki pages `Versioning`,
  `Verifying-the-patch-set` and `Project`.
- **The five existing repositories**: `patches-pest-plugin-mutate`, `patches-pest-plugin-browser`,
  `patches-statamic-cms`, `patches-antecedent-patchwork` and `patches-orchestra-testbench-core`. For each, the
  file tree, `composer.json`, visibility, default branch, newest release and first commit were read.
  `patches-antecedent-patchwork` was named `patches-patchwork` when the readings below were taken on 2026-12-02; the repository was renamed afterward (UAMS-Web/uams-claude-skills#1266) and each reading is recorded under the current name.
- **`patches-pestphp-pest`**: the one repository created from the template (`v1.0.0`, `feb4f58`), read for its setup commit and its release count. It is public, on `main`, and has no release.
- **This repository**: the `patches` entries in `shared/manifest.json`, the `patches` profile in
  `shared/README.md`, `patch-package`, `statamic-addon-lifecycle`, `repository-settings`, and the
  settings scripts run in plan and check mode against the template and `patches-antecedent-patchwork`.

## 1. Starting a patches repository

Two lists cover this ground: the "Setting up a new patches repository" section of the template's
`README.md`, and the steps below. Each step has one owner of its wording, named in the table. The
README owns the list of files to change; this section owns the order, who acts (Session or Human),
the first-commit line and the manifest entry. Where a step below and the README differ, the
README's text is the one to follow for what to change, and this section is corrected.

| Step | Owner of the wording |
| --- | --- |
| 1. Create the repository | README, step 1 |
| 2. Setup commit names the template revision | This skill |
| 3. Replace the placeholders | README, steps 2 to 4 |
| 4. Apply the repository settings | This skill, and `repository-settings` |
| 5. Add the repository to the sync manifest | This skill, and `shared/README.md` in this repository |
| 6. Run the sync | This skill |
| 7. Check what the sync delivered | This skill |
| 8. Open the filing chain for each patch | README, step 6, and `patch-package` |
| 9. Add the watch rows | README, step 7, and `patch-package` |

1. **Human.** Create `UAMS-Web/patches-<package>` from the template ("Use this template"), public,
   with `main` as the default branch, and set its description to `Patches UAMS-Web repositories
   apply to <vendor>/<package>` as the README's step 1 says. The template copies its default branch
   with no history and no link back, so nothing but the next step records which template revision
   the repository started from.
2. **Session.** Make the setup commit (the first one after GitHub's `Initial commit`) say where
   it started, with a body line naming the template release and its `main` tip:
   `start from UAMS-Web/patches-template <release> (<short SHA>)`, as `patches-pestphp-pest`'s
   setup commit does (`v1.0.0`, `feb4f58`):

   ```bash
   gh api repos/UAMS-Web/patches-template/commits/main --jq '.sha[0:7]'
   ```

   Section 3 and need 7 in section 5 depend on this line. The five existing repositories predate
   the template and carry no such line (section 4, *Where the repositories differ*).
3. **Session.** Replace the placeholders as the README's steps 2 to 4 list them: `composer.json`
   (the upstream package, the exact pin in `require`, `name`, `description`, `support`), the
   README, `docs/wiki/` and the "About this repository" section of `AGENTS.md`. Remove
   `patches/.gitkeep` in the commit that adds the first patch. Needs 1 and 2 in section 5 measure the result.
4. **Session** plans, **Human** applies. Apply the repository settings and the default-branch rules. A patches repository is
   held to the baseline minus the required checks (decided 2026-12-02 on
   `UAMS-Web/uams-claude-skills#958`): it runs none of the `CI`, `Attribution footer` and
   `Closing keywords` jobs, so requiring them would block every pull request. The settings
   scripts carry it as the `patches` profile (`UAMS-Web/uams-claude-skills#960`): it writes the
   baseline settings, Dependabot security updates and the `ruleset_family` value `base`, and no
   `required_checks` value. A session may run the plan and report it, and applying is a person's
   step in any case, because `--apply` asks for the owner's yes before the first write:

   ```bash
   node .claude/skills/repository-settings/scripts/apply-repository-settings.mjs --profile patches UAMS-Web/<repo>
   node .claude/skills/repository-settings/scripts/check-repository-settings.mjs --profile patches UAMS-Web/<repo>
   ```

   Measured against `patches-template` on 2026-12-02 (macOS; Windows not measured with this
   profile): the plan reported nothing to change, and the checker reported no departure. Never
   run `--apply` with `addon` or `plugin` on a patches repository: both set the
   `required_checks` property. The command needs `main` to exist, so it follows the first push.
   Until the settings are applied, nothing prevents a direct push to `main`. The command also turns
   GitHub Actions on when it reads disabled (`UAMS-Web/uams-claude-skills#1179`): newly created
   repositories have arrived with it off, and with it off no workflow in the repository runs.
   Confirm a workflow actually ran from the first pull request, not from the settings page:
   `gh api repos/UAMS-Web/<repo>/actions/runs'?event=pull_request&per_page=5' --jq '.total_count'`
   is not 0 (the `repository-settings` skill, *Applying the standard to a new add-on or plugin*,
   item 5).
5. **Session.** Add the repository to `shared/manifest.json` in `UAMS-Web/uams-claude-skills` by
   copying a `patches-*` entry: profiles `core` and `patches`, empty `include` and `exclude`,
   `public: true`, `branches` of `{"default": "main", "flow": []}`, and the four `labels`. Read the
   labels from the repository, as `shared/README.md` says. Leave `publicReviewed` unset until the
   files the target would receive have been read for anything internal, then record the review
   with `node scripts/sync.mjs --review --repo <name>`. `shared/README.md` covers adding a target
   and the public review. The `patches` profile is carried with `core` and no other profile
   (`shared/README.md`, Profiles).
6. **Human.** Run the sync for the new target. It pushes a branch and opens a pull request in the
   target, so it needs the operator's authorization; a session that has not been given it prepares
   the manifest change and stops. The command is in `shared/README.md`:

   ```bash
   gh workflow run sync.yml -R UAMS-Web/uams-claude-skills -f repo=<name>
   ```

7. **Session.** After the sync's pull request merges, check what it delivered: the rules, the
   `patch-package` skill, the generated section of `AGENTS.md`, `CONTRIBUTING.md` and
   `.claude/sync-manifest.jsonc`, which records the hash of each managed file. The template ships
   its own workflows (`watch-upstream.yml`, `publish-wiki.yml`), which the sync does not write, so
   none is restored by hand. Needs 3 and 4 in section 5 measure it.
8. **Session.** For each patch, open the four-ticket chain with the `patch-package` skill. Tickets
   2 and 3 each end at a post to a third-party tracker that a person approves; that approval is
   `patch-package`'s.
9. **Session.** Add one row file per upstream signal to `.github/upstream-watches/` when a patch
   reaches its upstream report or pull request. The format and the repository variable that
   notifies a person are `patch-package`'s.

## 2. The first release

The template's README says it sets no tag, release or Packagist entry (the template itself has a
full release, `v1.0.0`), and a new repository's first release is cut after the first
patch merges (README, "Not set by this template"). A consumer reads the package from Packagist, with
no `repositories` entry in its own `composer.json` (`UAMS-Web/uams-claude-skills#1259`).

- **Session.** Prepare the release: the version, the notes and the tag command, following
  `writing-release-notes`. When a release is due is the `cutting-releases` rule. What each kind of
  change numbers as is the *Versioning* table in `patch-package` and the repository's `Versioning`
  wiki page.
- **Session.** Before the tag, set the `Written against` line in `docs/wiki/_Footer.md` to the
  release, in a change merged first (`cutting-releases`, the wiki step). The footer carries the
  wiki's one such line and no page repeats it. The wiki publishes on a release and replaces the
  whole wiki with the folder, so a footer still naming the previous release goes live with it.
- **Human.** Cut the release. Tagging and publishing need the operator's authorization (see *Who
  may cut it* in `writing-release-notes`), and a cloud session cannot tag at all. The newest
  release of each of the five existing repositories is a full release, not a pre-release (read
  2026-12-02), which is the default `cutting-releases` sets.
- **Session.** Say where the first consumer moves. It is a change in the consumer's repository, in
  its own pull request, and it follows the tag: *Moving a consumer to the package* in
  `upstream-patch-lifecycle` owns the steps.

## 3. Keeping the template current

The template is a snapshot taken at one moment and has no link to the repositories made from it, so
a change travels in one direction at a time and has to be carried on purpose.

- **A change from a patches repository to the template.** When a change made in one repository
  would be needed by every patches repository (a workflow, a script, a wiki page's shape, the
  README), open a separate pull request in the template for it, in its own change and not bundled
  with a patch. **Session.**
- **A change from the template to the repositories.** Read each repository's setup commit for its
  `start from UAMS-Web/patches-template <release> (<short SHA>)` line, then list what the template changed
  since, leaving out the three dot-directories the sync writes (`AGENTS.md`, `CONTRIBUTING.md` and
  the issue template configuration still appear, and the generated parts are not the change):

  ```bash
  gh api repos/UAMS-Web/patches-template/compare/<short SHA>...main --jq '[.files[].filename | select(test("^[.](claude|agents|cursor)/") | not)]'
  ```

  A repository whose starting revision predates a change needs it carried forward; one that started
  after does not. File a ticket in each that needs it, naming the template pull request.
  **Session.**
- **A file that moves into the sync leaves the template.** Once a file is delivered by the sync, a
  copy in the template is a second source that drifts. Remove it from the template in the same
  change.
- **Human.** Creating a repository, changing the template repository's settings, and publishing a
  repository are not session steps.

## 4. Where the repositories differ

Read on 2026-12-02. These are differences, not defects: no repository is wrong for differing from
the template, and none is made to match here.

- **Origin.** The five repositories predate the template, which has two commits (`Initial commit`
  and `feat: add the patches repository skeleton (#1)`). The first commit of
  `patches-pest-plugin-mutate` reads `feat: add the seven pest-plugin-mutate patches`, of
  `patches-pest-plugin-browser`, `patches-statamic-cms` and `patches-antecedent-patchwork` reads `Add the
  patches, the upstream pin and the README`, and of `patches-orchestra-testbench-core` reads `Add
  the parallel service manifest patch for orchestra/testbench-core 11.6.0`. None names a
  template revision.
- **The pin.** The template's `require` holds one exact upstream version. Four repositories do
  (`5.0.2`, `5.2.0`, `6.43.1`, `2.2.4`). `patches-orchestra-testbench-core` pins
  `orchestra/testbench-core` exactly (`11.6.0`) and also requires `laravel/framework` as
  `^13.42.0`, and its `extra.patches` has an entry for each of the two packages.
- **The license.** The template and four repositories are MIT with a `LICENSE` file.
  `patches-statamic-cms` has `"license": "proprietary"` in `composer.json` and no `LICENSE` file,
  while the template README's license section says `MIT, see LICENSE`.
- **Workflows and records.** Only `patches-pest-plugin-mutate` carries `.github/workflows/patches.yml`
  (patches apply and the timeout patch fires) and `docs/DECISIONS.md`. The template carries neither.
- **The wiki.** `patches-pest-plugin-mutate` has neither `Project` nor `Verifying-the-patch-set`
  and adds `Adding-or-retiring-a-patch`, `Using-the-patches` and `Verifying-the-set`. The template's pages are `Home`, `Patches`, `Project`, `Troubleshooting`,
  `Verifying-the-patch-set` and `Versioning`, with a footer and a sidebar. `patches-antecedent-patchwork`
  replaces `Project` and `Verifying-the-patch-set` with `Adding-or-retiring-a-patch` and
  `Using-the-patches`. `patches-statamic-cms` has `Adopting-a-new-release` and no
  `Verifying-the-patch-set`. `patches-pest-plugin-browser` adds `Changing-a-patch`,
  `Retiring-a-patch`, `Updating-a-consumer` and `Upstream-watches`.
- **The settings.** `patches-antecedent-patchwork` departs from the baseline in 11 rows (merge methods, the
  squash defaults, update-branch, Projects, automated security fixes, and the four default-branch
  rules; the checker's `rule_required_status_checks` row among them), and `patches-template` in
  one (that same row). `UAMS-Web/uams-claude-skills#958` records that each of the five departs
  on 9 to 11 rows and that the template matches the baseline minus the required checks. Of the
  five, only `patches-antecedent-patchwork` was read here. Changing a setting is the project owner's
  decision (`repository-settings`).

## 5. What a new repository needs after creation

A repository is caught up when each need below is met (need 5 is met when the checker lists no
departure other than `rule_required_status_checks`, until a `patches` profile exists). Each has a command that reads GitHub over
REST and a result that means it is not met, so the state is measured, not remembered. Set `R` to
the repository's name. A command that prints a count prints it even when the count is zero, so read
the printed number and not the exit status (`grep -c` exits `1` on zero). **Session** means a
session can meet and measure the need; **Human** means a person has to act, and the session reports
the reading and stops. Each command was run on 2026-12-02. Needs 1, 2 and 7 were seen returning both answers
(`patches-template` against `patches-antecedent-patchwork`), and need 6 both answers (`patches-pestphp-pest`,
which has no release, against the others). Needs 3 and 4 were seen returning only the met answer,
and need 5 only the departure answer, so a silent result on those rests on the expression alone.

1. **The placeholders are replaced in `composer.json`. Session.**

   ```bash
   gh api repos/UAMS-Web/$R/contents/composer.json --jq .content | base64 -d | grep -cE 'vendor/package|patches-template'
   ```

   Not met: anything but `0`. The template returned `6` and `patches-antecedent-patchwork` returned `0`.

2. **The wiki pages are written. Session.** Every page under `docs/wiki/` is read for the
   template's placeholder text:

   ```bash
   for f in $(gh api repos/UAMS-Web/$R/contents/docs/wiki --jq '.[] | select(.name | test("[.]md$")) | .name'); do
     printf '%s %s\n' "$f" "$(gh api repos/UAMS-Web/$R/contents/docs/wiki/$f --jq .content | base64 -d | grep -ciE '<release>|<vendor>|<repository>')"
   done
   ```

   Not met: any page with a count above `0`, or a listing that fails with `404` or prints no page.
   The pattern finds the template's placeholders and no other kind of unwritten text, so a page
   with a count of `0` is not thereby written.

3. **The synced files are current. Session** (dispatching the sync is a **Human** step, section 1
   step 6).

   ```bash
   gh api repos/UAMS-Web/$R/contents/.claude/sync-manifest.jsonc --jq .name
   gh api repos/UAMS-Web/$R/pulls'?state=open&per_page=100' --jq '[.[] | select(.head.ref | test("^sync/uams-claude-skills"))] | length'
   ```

   Not met: the first command fails with `404` (the repository was never synced), or the second
   prints more than `0` (a sync pull request is open and not yet merged). Both repositories read
   `sync-manifest.jsonc` and `0`.

4. **The upstream watcher is present. Session.**

   ```bash
   gh api repos/UAMS-Web/$R/contents/.github/workflows/watch-upstream.yml --jq .name
   ```

   Not met: `404`. Both repositories read `watch-upstream.yml`. Whether rows exist for each patch
   is `patch-package`'s.

5. **The repository settings are applied. Human** (step 4 applies them; a session runs the check).

   ```bash
   node .claude/skills/repository-settings/scripts/check-repository-settings.mjs --profile patches UAMS-Web/$R
   ```

   Not met: exit `1`, with each departure printed on its own line. Exit `2` means the check did
   not run, which is not a pass. `--profile patches` holds the repository to the baseline without
   the required checks, as `UAMS-Web/uams-claude-skills#958` decided; without it the checker
   reports `rule_required_status_checks`, which is not a need to meet. Read on 2026-12-02 with
   the profile, the template reports no departure. `patches-antecedent-patchwork` read eleven departures
   without it (section 4).

6. **A release exists. Human** (cutting it needs the operator's authorization, section 2).

   ```bash
   gh api repos/UAMS-Web/$R/releases'?per_page=1' --jq 'length'
   ```

   Not met: `0`. The command lists releases rather than reading `releases/latest`, which answers
   `404` for a repository that only has pre-releases. `patches-pestphp-pest` read `0` and
   `patches-antecedent-patchwork` read `1`.

7. **The repository started from a template revision. Session.** The setup commit carries the
   line from section 1 step 2. A repository created before the template has none, and that is
   not a need to meet.

   ```bash
   gh api repos/UAMS-Web/patches-template/compare/<short SHA>...main --jq '.ahead_by'
   ```

   The number is how many template commits postdate the revision, `1` from the template's initial
   commit `5505c8a` and `0` from its tip `feb4f58` on the day it was read. Which of those commits
   matter to a repository is section 3's.

A reading of any of these is dated: it describes the repository at the moment it was taken.

## The DRY line

This skill owns the **repository-level** work of a patches repository, and nothing else.

- **Inside the repository**: the package layout, the exact upstream pin, versioning, retirement,
  filing upstream, the watcher and writing a patch stay in `patch-package`.
- **The consumer side**: registering the package, the first consumer move, the lock files and the
  removal order stay in `upstream-patch-lifecycle`.
- **The settings**: the baseline, the checker and the apply command stay in `repository-settings`.
- **Releases**: when one is due is the `cutting-releases` rule, and the notes, the tag and who may
  cut it are `writing-release-notes`.
- **The wiki**: how pages are planned, written and published is `github-wiki`.
- **Adding a target to the sync**: the manifest fields, the public review and the dispatch are
  `shared/README.md` in `UAMS-Web/uams-claude-skills`.
