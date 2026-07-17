# Marketing-root compatibility artifacts — NOT part of the Milepost portal release

**Everything in this directory is installed on the 8 West IT MARKETING site
(`public_html/8westit`), not in the Milepost portal.** It is tracked here so a live production file has a
reviewed source and tests, instead of existing only on a server. <!-- allow-stale-path -->

**Nothing here is deployed by the protected Phase 1E workflow.** That workflow ships only
`portal/{lib,public,resources,cron}`. This directory is deliberately outside that set, and
`tests/repo/marketing_root_compat.test.js` fails if any of it ever moves inside it. Installing anything here
is a **separate, explicit, bounded operational step** — never a side effect of a deploy.

---

## `metrics_history.php` — the retired-endpoint compatibility redirect

### Why it exists

A Milepost telemetry endpoint was mistakenly extracted to the **marketing root** on 2026-06-30. It never
worked there: its line 23 did `require_once __DIR__ . '/../lib/render.php'`, which from the marketing root
resolves to `public_html/lib/render.php` — a directory that has never existed — so **every request fataled** <!-- allow-stale-path -->
**with HTTP 500 and an empty body**. It was therefore never an active database-backed endpoint, and it never
depended on the marketing root's `lib/` or `config/` trees.

The canonical endpoint is `https://support.8westit.com/metrics_history.php` (session-authed; 401 to
anonymous callers). This artifact preserves the old URL rather than leaving a 500 behind, in case anything
ever bookmarked it.

### What it is allowed to do — and nothing more

It is deliberately inert: **no bootstrap, no `config.php`, no `lib`, no database, no session, no filesystem
access, no outbound request.** It is pure input validation plus one `Location` header, so it cannot leak data
even though it sits on a public marketing domain.

| property | behaviour |
|---|---|
| destination | fixed constant `https://support.8westit.com/metrics_history.php` — **never** built from input |
| `id` | canonical **positive integers only**; `0`, negatives, floats, `1abc`, arrays, empty → dropped |
| `range` | **exactly** `6h`, `24h`, `7d` (case-sensitive); anything else → dropped |
| every other parameter | **discarded by construction** — the query is rebuilt from a two-key allow-list |
| ordering | deterministic: `id` then `range` |
| reflection | none — no input is ever echoed; nothing is written to a body |
| open redirect | impossible — the host is a compile-time constant |
| header injection | impossible — only a validated int and a whitelist member reach the header |
| caching | `Cache-Control: no-store` |
| exit | immediate `exit` after the header |

A secret smuggled in a query string (e.g. `?token=…`) is **not forwarded** — it is dropped with every other
unknown parameter. That is asserted by the tests, not just intended.

### Tests

`metrics_history_test.php` — **46 hermetic checks**, no HTTP/DB/config/network:

```
php ops/marketing-root-compat/metrics_history_test.php      # exit 0 = pass
```

They cover the fixed HTTPS destination, `id` validation, the `range` whitelist, unknown-parameter discard,
four open-redirect attempts, CRLF header-injection attempts, and — via `token_get_all` on the artifact's own
**executable** tokens — that it performs zero includes, echoes nothing, and never names bootstrap/config/PDO/
session/db. (The rationale comments legitimately mention those names, which is why the check is scoped to
executable tokens rather than raw text.)

`tests/repo/marketing_root_compat.test.js` runs those tests in CI and additionally pins the artifact's
SHA-256 to the value accepted in production.

---

## Bounded operational installation procedure (NOT automated, NOT a deploy)

This is the **only** approved way to install this file. It is a founder-authorized operational step.

**Preconditions**

1. The target is the marketing root — confirm it is **not** the portal:
   `public_html/8westit/metrics_history.php`, and **not** anything under `webapp/portal/`. <!-- allow-stale-path -->
2. The canonical endpoint answers `401` unauthenticated.
3. `php -l` passes on the artifact, and `metrics_history_test.php` exits 0.
4. The tracked artifact's SHA-256 equals `ACCEPTED_SHA256` in `tests/repo/marketing_root_compat.test.js`.

**Install**

1. Back up the current live file to a **mode-700 directory outside `public_html`**, mode 600, recording
   path/size/mode/mtime/SHA-256 only.
2. Copy the artifact to a staging path **beside** the target (same filesystem), `php -l` it in place.
3. `chmod` the staging file to the **original file's mode** (644), then **atomically `rename()`** it over the
   target. Never edit the live file in place.
4. Verify: source SHA-256 == live SHA-256; mode and owner unchanged; **zero** stray staging files.

**Verify (all must hold)**

- `GET /metrics_history.php` → `301` → the canonical endpoint;
- `?id=5&range=7d` preserved exactly; `?id=0|-3|abc`, `?range=30d` dropped;
- `?token=…` **not** forwarded;
- `?url=https://evil.example` still redirects to the canonical host;
- following the redirect yields the canonical endpoint's normal `401` for an anonymous caller;
- marketing home and blog bodies unchanged.

**Rollback** — restore the backup atomically and re-verify its SHA-256.

**Never** install this into `portal/public/`. The canonical portal has its own, entirely different,
`portal/public/metrics_history.php` — the real, authenticated, database-backed endpoint. Confusing the two
would replace a working authenticated endpoint with a redirect loop.
