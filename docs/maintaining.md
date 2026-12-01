# Maintaining this fork

`card-love/mcp-oauth-bundle` is maintained by Cardlove for its own backend (`card-love/cl-shop-backend`).
It is public, consumed as a Composer `vcs` repository, and not on Packagist.

## What stays fixed

- **The PHP namespace `Omouren\McpOauthBundle`.** Renaming it would touch every consumer for nothing.
- **Our tag line is 2.x.** Upstream's tags are `1.0`–`1.2`; a revived upstream `1.3` cannot clash.
- **No backward-compatibility ranges we do not run.** We require what the consumer actually uses
  (today mcp-bundle `^0.15`, league `^2.0`); widening is a deliberate step, not a default.

## Releasing

```bash
composer update
rm -rf var/cache          # see "Traps" — a stale test container hides wiring changes
vendor/bin/phpunit && vendor/bin/phpstan analyse
git push origin main      # CI runs the PHP × Symfony matrix
git tag 2.x.y && git push origin 2.x.y
```

Then, in the consumer: `composer update card-love/mcp-oauth-bundle`. Add the version to
[CHANGELOG.md](../CHANGELOG.md) in the same commit as the change.

## Upstream

`upstream` is a remote on omouren/mcp-oauth-bundle. `git fetch upstream` shows whether it moved; its
pull requests can be merged with `git fetch upstream pull/<n>/head:upstream-pr-<n>`. Record what was
taken, and what was not and why, in the changelog.

## Traps met so far

- **A stale test container.** The test kernel runs with `APP_DEBUG=0`, so it reuses `var/cache`
  without a freshness check. After a merge that changes service wiring, tests then see the old
  container — on 2026-11-12 that made the CIMD client look unprotected. Clear `var/cache` first.
- **Renaming the package unregisters the bundle in the consumer.** Symfony Flex removes the old
  package's bundle from `config/bundles.php`, and this package has no recipe to add it back. After
  switching a consumer from `omouren/…` to `card-love/…`, restore that line.

## Upstream as last checked

The rounds are run from the consumer (its vendor-update skill, reference `07-oauth-fork.md`). Each one
reads only what is newer than this, and rewrites it at the end. Renovate (DevOps' bot, `renovate.json5`)
keeps the CI's GitHub Actions; Composer is switched off there and stays with the round.

**2026-12-01**, fork tested on Symfony 8.2.0, League bundle 2.0.0, mcp-bundle 0.15.0, mcp/sdk 0.9.0
(143 tests, PHPStan clean); CI's matrix gained Symfony 8.2, which the consumer moved to the same day.
No tag: nothing a consumer gets changed since 2.3.0.

| Where | State | Verdict |
|---|---|---|
| upstream `main` | `5dcf252` (2026-09-02), no other branches | in our base since 2.0.0 |
| upstream PRs | #1–#8, all opened 2026-10-06 and not updated since | six taken in 2.1.0; #2 superseded, #5 left — see the changelog |
| upstream issues | none | — |
| fork `katchmk` | `5705ede` "Add support for mcp 0.9" (2026-10-23, never offered upstream): session binding (`OwnerBoundSessionStore`), `scope_policy`, the League access token in tools via `RequestContext`, plus #1–#8 | **left** (2026-12-01). Session binding is the MCP spec's session-hijacking advice, but here it buys almost nothing: the bearer is re-checked on every request and tools run with the caller's rights, nothing is sent through the session, and the stateless protocol era drops sessions altogether. Re-read if tools start sending notifications or elicitations, or MCP opens to people outside the company. `scope_policy` and the token in tools: the consumer gates in its own voter |
| fork `signitic` | widens `symfony/mcp-bundle` to `^0.13 \|\| ^0.15` (2026-11-14) | nothing new — 2.0.0 did this |
| forks `javiereguiluz`, `ihorkolomiiets-binerals` | nothing ahead of upstream | — |
