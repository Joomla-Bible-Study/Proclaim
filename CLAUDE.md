# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Proclaim (CWM Proclaim) is a Joomla 5+ component (minimum 5.4.0, Joomla 6 supported) for managing and displaying Bible studies/sermons. It supports teachers, series, topics, locations, media files, podcasting, and social sharing with customizable templates.

**PHP Requirement:** 8.4.0+ for the shipped code. Development runs on PHP 8.5 (CI covers 8.4 and 8.5), so don't use 8.5-only syntax or functions such as the pipe operator (`|>`), `clone()` with properties, or `array_first()` / `array_last()`.
**Namespace:** `CWM\Component\Proclaim`

> **Claude Code:** load the `joomla` skill (Skill tool) at the start of any session touching this project's PHP, forms, manifests, or extension structure — it carries the J5/J6 API rules, canonical upstream references, and the gotchas this codebase is built against.

## Code Style

This project follows **PSR-12** coding standards. All code must pass PHP CS Fixer before committing.

### Tools

- PHP CS Fixer config: `.php-cs-fixer.dist.php`
- Run `composer lint:fix` before committing

### Before opening a PR: run the IDE inspector on changed files

`php -l` and a green test suite do **not** catch an unresolved class or method.
The file parses; the symbol is only resolved when the line runs. If that line is
on a path the suites do not exercise — an installer, a restore, a scheduled
task — it ships and fails in production.

Run PhpStorm's inspection on each changed PHP file (`get_file_problems`, or
Code → Inspect Code) and read the result before pushing.

⚠️ **Include warnings.** "Undefined class" and "Method not found" are severity
**WARNING**, not ERROR. Checking errors only returns an empty list and looks
like a clean file.

Two examples, both of which passed `php -l` and the full suite:

| Symptom | Where |
|---|---|
| `Undefined class 'Factory'` | `HealthRegistry` used `Factory` and `DatabaseInterface` with neither imported |
| `Method 'getDatabase' not found` | `CwmbackupController` has no such method; it extends `BaseController` without the database-aware trait |

⚠️ Do **not** act on its "Qualifier is unnecessary" warnings for `\count`,
`\sprintf` and similar. Those leading slashes are PHP CS Fixer's
`native_function_invocation` rule — following the IDE there fights
`composer lint` on every commit.

### Docblocks: test code too

Tests follow the same docblock layout as shipped code; the `joomla` skill's
coding-standards reference has it in full. Every class, property, constant and
method gets one, including `setUp()`, `tearDown()`, data providers, test
methods and the members of anonymous test doubles:

- a description first
- `@param` entries aligned, one per parameter, each with a description
- a blank line, then `@return`, every time; a bare `@return  void` is enough,
  and any other type takes a description
- a blank line, then `@since`, then any `@throws`
- no `@tag` words in a description: PhpStorm reads them as tags, even mid-line,
  so write "since tag" or "parameter tags" in prose

New code, tests and build scripts included, takes `@since __DEPLOY_VERSION__`.
A release replaces it everywhere `versionTracking.substituteTokens` in
`cwm-build.config.json` reaches, and `SincePlaceholderStampingTest` fails when a
placeholder sits anywhere it doesn't. ⚠️ Never write the literal token as a
string in a stamped file. The release rewrites every occurrence, so assemble it
from two halves.

`TestDocblocksTest` holds the suite to this layout:
- **It fails on any gap that `tests/unit/Repo/docblock-debt/` doesn't list,** so
  new and changed tests are written in full.
- **It also fails on a listed entry whose docblock is now complete.** The list
  only shrinks: when you finish a docblock, delete its entry, or run
  `PROCLAIM_SHRINK_DOCBLOCK_DEBT=1 libraries/vendor/bin/phpunit --filter TestDocblocksTest`,
  which removes entries and never adds one.
- **A branch with test files the others lack keeps their gaps in a list of its
  own in that folder,** so no two branches edit the same list. ⚠️ Shrink mode
  rewrites every list there, so on such a branch, edit its own list by hand.

On `development` the list is empty, so any gap there fails the test. The test
skips `tests/fixtures/`, which holds data, not test code.

### Naming Conventions

- Class naming: `Cwm` prefix (e.g., `CwmparamsModel`, `CwmteacherTable`)
- Template files in `tmpl/` and `layouts/` are excluded from linting

## Versioning

Bump version (for releases) — flags aren't discoverable from `composer.json` alone (it just points to `cwm-bump`):
```bash
composer version -- -v 10.2.0
composer version -- -v 10.2.0-beta1
composer version -- -v 10.2.0-dev -c "New Codename"
```

### Releasing betas from 11.0.0-dev

`main` stays the 10.x line until 11.0.0 stable. On this branch,
`cwm-build.config.json` sets `github.releaseBranch` and
`github.developmentBranch` to `11.0.0-dev`, so a beta such as
`composer release -- 11.0.0-beta1` merges its release PR here, tags here as a
GitHub pre-release, publishes to ARS with beta maturity (only sites whose
Installer "Minimum Stability" allows beta are offered it) and leaves `main` and
`versions.json` alone. At 11.0.0 stable, set both back to `main` and
`development`; 10.x maintenance then moves to its own branch.

## Development Setup

See the `dev-setup` skill for bootstrapping a fresh clone (dependency install, asset build, configuration, symlinking).

## Documentation

All project documentation is maintained in the **Proclaim.wiki** repository, not in this main repository.

- **Wiki location**: `../Proclaim.wiki/` (sibling directory)
- **GitHub**: https://github.com/Joomla-Bible-Study/Proclaim/wiki

When updating documentation:
- Release notes go in the wiki as `What's-New-vX.Y.md`, one page per minor version, such as `What's-New-v10.7.md`
- Update `Tasks.md` when features are completed
- Keep this repo's `README.md` minimal - link to wiki for details
