# Phase 1B — CI Baseline

**Produced:** 2026-07-13. Branch `phase-1b-ci-baseline`, cut from `main` @ `4ab7431`.
**Status of the workflow: TEST-ONLY.** The current workflow contains no deployment step, no protected
environment, and no approved production destination, and it references no repository or environment secret.

---

## 1. Purpose

Every guarantee this repository makes was, until now, enforced by a human remembering to run a command.
That is how the secret guard shipped **broken** and passed review: nothing ran it. Phase 1B makes the guards
and the safe test suites run **automatically on every pull request and every push to `main`.**

Phase 1B is **CI, test infrastructure, and documentation only.** It does not authorize runtime development,
deployment, production access, server access, database access, installer work, endpoint actions, or Mission
Control changes.

## 2. The workflow

`.github/workflows/ci.yml` — **Milepost CI**

### Triggers (and nothing else)

| Trigger | Why |
|---|---|
| `pull_request` | Runs untrusted PR code with a **read-only token and no exposed repository/environment secrets** — the only safe way to test a contribution. |
| `push` to `main` | Proves `main` itself is green after a merge. |
| `workflow_dispatch` | Manual re-run without pushing a commit. |

**Deliberately absent:** `pull_request_target`, `workflow_run`, `schedule`, `repository_dispatch`,
`release`, `deployment`, `deployment_status`.

**No workflow-level path filters.** Every revision still runs the static security guards and final gate.
The current component selection policy, fallback behavior and dependency caches are documented in
[CI release efficiency](CI_RELEASE_EFFICIENCY.md). Unrelated native builds and simulated migrations are
selected at job/scenario level; workflow and shared-test changes still select full validation.

### Why `pull_request_target` is prohibited

`pull_request_target` runs with the **base repository's** token and secrets, in a context whose *code* a fork
can influence. It is the single most common way CI gets compromised: a fork opens a PR, the workflow checks
out the fork's code, and that code executes with the base repo's credentials. `pull_request` gives us the
opposite: untrusted code, but a `contents: read` token that can do nothing and no exposed
repository/environment secrets.

### Concurrency

`group: ${{ github.workflow }}-${{ github.ref }}`, `cancel-in-progress: true` — a newer run for the same PR
or branch supersedes the older one.

## 3. Permission model

```yaml
permissions:
  contents: read
```

The history-selection job additionally requests `actions: read` to find a successful ancestor push CI.
Every write scope is withheld — no `checks`, `pull-requests`, `packages`, `deployments`, or `id-token` write. The `ci-gate` job holds
`permissions: {}` — literally nothing.

### Secrets and the automatic token

**No repository or environment secret is referenced anywhere** — no `${{ secrets.* }}`. That matters most
for a fork `pull_request`: exposing a secret to it would be trusting every PR author with it.

Be precise about what still exists: GitHub **always** injects an automatic `GITHUB_TOKEN` / `github.token`
into a workflow, even when no `secrets.*` is used. That token is limited to read access, and
`persist-credentials: false` on every checkout keeps it out of the workspace git config where a later step
could read it. The sole deliberate token binding is `GH_TOKEN` in the history-selection step, which makes
a bounded read-only Actions API query. The guard rejects every other token binding, `${{ toJSON(secrets) }}`
and `secrets.*`. Repository/environment secrets remain unavailable. Missing history expands testing to
the full suite; it never produces an assumed-success baseline.

### Why self-hosted runners are prohibited

A self-hosted runner executes **untrusted pull-request code on 8 West hardware**, on a machine with network
adjacency to things GitHub-hosted runners cannot reach. GitHub-hosted runners are ephemeral and isolated.
Only fixed GitHub-hosted image labels are used.

### Why checkout credentials are not persisted

`persist-credentials: false` on every checkout. By default `actions/checkout` leaves the token in
`.git/config` in the workspace, where **any later step** — including one a PR author added — can read and
use it. We check out code and then drop the credential.

### Why actions are SHA-pinned

A tag is **mutable**. Whoever controls an action's repository can repoint `v4` at new code, and that code
then runs in our pipeline. A commit SHA cannot be moved. Every `uses:` is pinned to a full 40-character
SHA, with the release tag in a trailing comment for maintainability.

| Action | Release tag | Pinned commit SHA |
|---|---|---|
| `actions/checkout` | `v7.0.0` | `9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0` |
| `actions/setup-node` | `v6.4.0` | `48b55a011bda9f5d6aeb4c2d9c7362e8dae4041e` |
| `actions/setup-go` | `v7.0.0` | `b7ad1dad31e06c5925ef5d2fc7ad053ef454303e` |
| `actions/setup-dotnet` | `v5.4.0` | `26b0ec14cb23fa6904739307f278c14f94c95bf1` |

Each SHA was resolved from the GitHub API and verified to be a real commit in that action's repository —
not typed from memory.

**No third-party action is used.** PHP 8.3 ships preinstalled on `ubuntu-24.04`, so no `setup-php` action is
needed. Mac M1 uses GitHub's SHA-pinned `setup-go` action with exact Go 1.26.5 and module-keyed download/build
caching. The Darwin-only no-follow I/O helpers compile for both supported architectures whenever selected.
The PHP job still verifies 8.3.x and fails loudly if the runner image changes.

### Dependency caches and artifacts

The original baseline omitted caches. CI now permits the setup actions' Go module/compiler caches and
the realtime npm download cache to avoid rebuilding unchanged dependencies. GitHub scopes PR caches to
their merge ref; main does not restore a PR-created cache. Source-dependent Go cache keys and uncached
test execution preserve validation, while `npm ci --ignore-scripts` still verifies the lockfile install.
Production signing/readiness artifacts are not reused from these caches. CI still uploads no artifacts.

## 4. Runners and toolchain

| Job | Runner label | Toolchain |
|---|---|---|
| `repo-guards` | `ubuntu-24.04` | Node **22**; Go **1.26.5**, vet/test + Darwin arm64/amd64 cross-build |
| `realtime-backend` | `ubuntu-24.04` | Node **22**, `npm ci --ignore-scripts` |
| `php-lint` | `ubuntu-24.04` | PHP **8.3** (preinstalled on the image; version asserted) |
| `agent-windows` | `windows-2022` | .NET SDK **8.0.x** |
| `ci-gate` | `ubuntu-24.04` | none (no checkout) |

Fixed image labels, not `-latest`: a floating label silently changes the OS underneath us.

**Node 22 — the decision.** `realtime/backend/package.json` declares `engines: { node: ">=20" }`, which is a
*range*, not a pinned version, so a version had to be chosen. Node 22 is a currently supported LTS line and
satisfies the range. It is also required by the guard command: `node --test` gained glob-pattern support
after Node 20, and the documented command is `node --test "tests/repo/*.test.js"`. The workstation's Node 26
was **not** used as the CI target merely because it happens to be installed.

**`--ignore-scripts` — verified, not assumed.** The only lifecycle script in the dependency tree belongs to
the *optional* native dep `better-sqlite3`. `realtime/backend/src/liveStore.js:33-40` loads it inside a
`try/catch` and **only when `SQLITE_PATH` is set**; the tests never set it, so the module is never required
and its native build is never needed. I ran `npm ci --ignore-scripts` in an isolated copy and confirmed the
native build is skipped and **all 53 tests still pass**. Lifecycle scripts are therefore *not* required, and
skipping them removes arbitrary-code-execution-on-install from the pipeline.

## 5. Current jobs and selection

The original July baseline has grown. The current workflow retains these checks:

| Job | When it runs | What it proves |
|---|---|---|
| `scope` | Every run | Exact event/commit selection; successful ancestor history on main; full fallback on uncertainty |
| `repo-guards` | Every run | Static security, documentation and repository contracts; selected macOS Go checks and deployment/migration scenarios |
| `shellcheck` | Every run | Pinned ShellCheck plus syntax checks for tracked deployment scripts and rendered installers |
| `php-lint` | Portal inputs | All tracked PHP syntax and the database-free/SQLite application contracts |
| `portal-db-tenancy` | Portal or migration inputs | Executed MySQL tenant isolation, migration and runtime contracts against a throwaway database |
| `realtime-backend` | Realtime inputs | Locked dependency install and backend protocol/authentication tests |
| `agent-macos-native` | Selected macOS inputs on main/manual | Native Darwin vet, race and build proofs |
| `agent-linux` | Selected Linux inputs on main/manual | Native vet, unit/race tests and both Debian package architectures |
| `agent-windows` | Selected Windows inputs on main/manual | Release build and the complete assertion harness |
| `authenticode-readiness` | Selected Windows/installer inputs on main/manual | Real MSI architecture, bootstrap/download/support tests, third-party artifact trust, upgrade/repair and ephemeral signature checks |
| `onboarding-browser` | Portal inputs on main/manual | Pinned Chromium onboarding and shared Westy layout contracts |
| `ci-gate` | Always, after all jobs | Every selected job succeeded; only explicitly unselected or PR-deferred jobs may be skipped |

Workflow/test-policy changes, shared build/configuration changes and unknown paths select all components.
Manual runs select everything. Native and browser jobs retain their PR deferral; the exact merged main
commit must pass its selected jobs before the existing production gate accepts it. For path dependencies
and failure behavior, see [CI release efficiency](CI_RELEASE_EFFICIENCY.md).

The gate holds `permissions: {}` and does not check out code. Its inline decision logic is exercised by
the policy tests with failures, cancellations, missing jobs, mismatched commits and invalid selection data.
Branch protection is unchanged; the deployment workflow continues to require successful push CI.

## 6. Isolation boundaries

CI may use disposable local MySQL/SQLite fixtures, local mock HTTP services and ephemeral self-signed test
certificates. It never reads the real `portal/config/config.php`, contacts a production portal or endpoint,
enrolls a device, performs a live migration or invokes production signing. Network downloads are limited
to development dependencies, toolchains and the explicitly pinned third-party artifact trust proof.
Production signing and release delivery remain separate protected workflows.

## 7. Local equivalents

Representative local entry points (the workflow contains the complete native, database and browser commands):

```bash
node --test "tests/repo/*.test.js"                    # repository guards
cd realtime/backend && npm ci --ignore-scripts && npm test
git ls-files 'portal/**/*.php' | xargs -n1 php -l     # PHP lint (syntax only, no DB)
dotnet build agent/EightWestAgent/EightWestAgent.csproj -c Release
dotnet build agent/EightWestAgent.Tests/EightWestAgent.Tests.csproj -c Release
./agent/EightWestAgent.Tests/bin/Release/net48/EightWestAgent.Tests.exe   # exit 0
```

## 8. Failure-handling policy

- **No `continue-on-error`. No `|| true`. No `set +e`.** A failing test fails the build. There is no
  mechanism in this workflow that can turn red into green, and the guard test enforces that (including the
  PowerShell equivalents — `$ErrorActionPreference` set to `SilentlyContinue`/`Continue`/`Ignore`, and
  `-ErrorAction SilentlyContinue`).
- **The security guards use an EVENT-AWARE base and fail CLOSED in CI.** The secret / prohibited-artifact
  scan needs the run's change set, diffed against the *correct* base for the event — read from GitHub's
  automatic event payload (`GITHUB_EVENT_PATH`), never guessed:
  - **`pull_request`** → `event.pull_request.base.sha`, compared **directly** with `HEAD` (the checkout is
    the merge ref, so base→HEAD is exactly the PR's changes).
  - **`push`** → `event.before`, the prior tip, compared directly with `HEAD`. This is the fix for M1: the
    old merge-base-with-`main` approach was **vacuous on push-to-main**, because after a push `origin/main`
    already equals `HEAD`, so `HEAD...HEAD` found nothing and a secret merged into `main` would have passed a
    green run. `event.before` captures every commit in a multi-commit push.
  - **`workflow_dispatch`** → no change range exists, so it keeps the branch-relative merge-base fallback; an
    empty committed set on a manual `main` run is fine (nothing new is being evaluated).
  Every base SHA is validated (40-hex, non-zero) and verified to resolve to a commit before use, and is
  passed as a git **argument**, never interpolated into a shell. An unreadable/malformed event, a
  missing/malformed/zero/unresolvable base, or any failed git command **errors** in CI rather than skipping —
  it never falls back from a malformed event base to `origin/main`. Locally (not CI) a genuinely missing git
  may still skip so developers aren't blocked.
- If CI fails because of **CI or test infrastructure**, fix the CI/test/doc files.
- If CI fails because **runtime code genuinely fails**, that is a finding. **Do not fix runtime code to make
  CI green** without an approved sprint — report it as a blocker.
- Do not re-run a failing workflow without changing or diagnosing something.

## 9. CI is not deployment

Stated plainly, because it is the assumption that gets people hurt:

- **CI passing does not authorize deployment.**
- **Merging is not deployment.** No production system, server, or endpoint receives anything by merging.
- **The current workflow contains no deployment step** — no SSH, no rsync, no FTP, no cPanel, no publish
  step, no protected environment, no approved production destination, and no repository/environment secret. Adding one would take a
  new PR, which CI runs; the guard blocks the *known* dangerous forms, but a static scanner is a backstop,
  not a substitute for human review — it cannot recognise every command a future PR might construct.
- **Authenticode signing remains mandatory before any wider agent rollout.** CI compiles the agent; it does
  not production-sign or ship it. Disposable packaging and test-signing proofs remain in readiness CI.

## 10. Adding a future CI job safely

1. Keep it **test-only.** If a job needs a secret, production access, or a deployment path, it does not
   belong in this workflow — it belongs in a separately approved architecture and security sprint.
2. Pin every new action to a **full commit SHA**, with the release tag in a comment. Verify the SHA against
   the action's repository; do not copy it from memory.
3. Use a **fixed** runner label, a `timeout-minutes`, and strict shell mode (`set -euo pipefail` /
   `$ErrorActionPreference = 'Stop'`).
4. **Never** interpolate PR titles, bodies, branch names, or commit messages into a `run:` block. If such a
   value is genuinely needed, pass it through `env:` and quote it.
5. Add the job to `ci-gate`'s `needs:` list, or it is not actually required.
6. Extend `tests/repo/ci_workflow.test.js` so the new surface is guarded too.
7. Do not add caches or artifacts without stating the reason and the risk.

`tests/repo/ci_workflow.test.js` enforces most of the above automatically, and it self-tests: it carries
synthetic **must-catch** fragments (a quoted / flow-style / reformatted `pull_request_target`, a top- or
job-level `write-all`, `toJSON(secrets)` / `${{ github.token }}`, an unpinned action, `|| true`, PowerShell
`SilentlyContinue`, a mutating `gh api`, an `rsync` hidden behind an inline `#`, a production hostname, a DB
service, a PR-title shell injection) and **must-ignore** fragments (this workflow's own comments, which
necessarily name every banned thing; read-only `gh api`; approved triggers in quoted/flow form). A guard
nobody has attacked is a guess.

**The guard is a backstop, not a replacement for human security review.** It blocks the *known* dangerous
mutations in the surface forms they take. A static scanner cannot recognise every command or hostname a
future PR could assemble dynamically (e.g. a host name concatenated from shell variables), so review still
matters — the guard's job is to make the common, easy-to-miss weakenings fail loudly.
