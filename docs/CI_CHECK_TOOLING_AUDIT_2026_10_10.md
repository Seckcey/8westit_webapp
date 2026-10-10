# Check and release-tooling cleanup for the 1.26.19 preparation

This is a CI/tooling change, not a new Agent, Companion or production release.
The worker is `01a12776-4d5f-7910-9ec5-1d79e5efaa14`, assigned
`gpt-6.1-sol` / High under the owner's bounded cleanup approval.

## Audited source and ownership

The requested window is October 9, 2026, 20:13 UTC through October 10,
20:13 UTC (13:13 Pacific on each day). The verified first-parent boundary is
`b0a80417186c6d99d9bbb234d793181f95a0d663`, immediately before the window.
The source audited is main `440d4aa401bb7da13346d55980cf52cb56b25a2c`.
`git merge-base --is-ancestor` and the first-parent log establish 20 merged
changes in that interval, PRs #668 through #687. The complete tree difference
contains 90 paths: seven workflows, three deployment verifiers, 15 repository
test files, 17 native test files, four signing files, three PHP test files,
23 native source/package files, eight PHP runtime files and ten documents.
This inventory comes from Git objects, not the older, dirty primary checkout.

Implementation uses isolated branch `codex/12619-check-tooling-cleanup` from
that exact main. The Milepost coordinator owns normal integration. The suite
owner retains private signing/controller authority. PR #610's held cache,
JWKS, authentication and UID changes remain owned by its existing worker;
its three additional DB-free SSO test invocations are not moved or removed.

## Decisions and consumer evidence

| Audited change | Decision | Dependency or coverage reason |
| --- | --- | --- |
| `mobile.yml` (only its MySQL registry prefix changed in the window) | Consolidate its three invocations into the existing PHP and MySQL CI jobs, then remove the duplicate workflow | The pure Intune test and SQLite mobile test need PHP; the same mobile test takes `MILEPOST_TEST_DB_*` to exercise MySQL. Every `portal/` change already selects both jobs. This covers shared tenant, identity, config, provider and database dependencies, instead of relying on an incomplete mobile-only filename filter. |
| `ci.yml` and `ci_workflow.test.js` image prefix and three verifier-list additions | Keep image version/digest, migration coverage, ShellCheck and gate contracts | The mirror prefix addressed observed container-initialization rate limits. A prefix is not redundant application validation. ShellCheck remains exhaustive over the surviving tracked scripts. |
| `sign-private-acceptance.yml` and its signing checker/policy changes | Keep the private controller and every provenance/admission/signature check; select Windows work for this exact workflow path | It builds Windows artifacts. Static repository signing tests still execute on every CI run; Mac, Linux and real-time builds are unrelated to this controller. No signing permission, source pin, policy or activation field changes here. |
| `agent/signing/README.md` release records | Run static guards without native builds for prose-only changes | Repository guards still inspect the documentation. Executable signing scripts and the JSON policy remain Windows inputs. This exception does not cover arbitrary files under `agent/signing/`. |
| `deploy-launch-freshness-backend.yml`, `verify_launch_freshness_backend.sh`, `launch_freshness_backend_deploy.test.js` | Keep the fixed controller/verifier/regression suite; select portal and deployment work for the exact workflow/test paths | Both workflow jobs verify the fixed source and artifact. The inverse is `4f0cab0f` -> `f7522b44`, one PHP file, zero deletions, 450 baseline entries. Its source verifier uses fixed hashes and product PR/CI evidence, not the now-replaced private source policy. This is the first step in the retained recovery chain. |
| `deploy-manual-admin-backend.yml`, `verify_manual_admin_backend.sh`, `manual_admin_backend_deploy.test.js` | Keep the fixed controller/verifier/regression suite; select portal and deployment work for the exact workflow/test paths | Its inverse is `f7522b44` -> `d749cd03`, four changes, one deletion, 450 baseline entries, usable after the launch inverse. Current source proof is independently hash-bound. The deployment environment, receiver, confirmations and serialization remain intact. |
| New `deploy-westy-12614-backend.yml`, `verify_westy_12614_backend.sh` and the added 12614 route in `westy_12613_backend_deployment.test.js` | Remove the obsolete workflow/helper and only the 12614 route assertions, with explicit private-owner and CI-inventory handoff | Both workflow jobs require current policy candidate `d749cd03` and Safeharbor `c0bab890`. At the audited head the policy instead binds `6ff48db4` and `4b1ff4fd`. Both directions therefore refuse before delivery. The test freezes historical policy controller `5b66a331`; that demonstrates the old recipe, not current-main recovery. Historical evidence alone is not an operational consumer. The 12613 predecessor fixtures remain outside this retirement. |
| Other 12 changed repository tests | Keep | Nine files primarily update existing version assertions: `f6_update_stall`, `phase3_patching_safety`, `phase6_1a_av_posture`, `phase6_1b_b4_agent_fixes`, `phase6_1c_isolation`, `phase6_1f_bitdefender_deployment`, `phase6_r3_capabilities`, `snmp_foundation`, `windows_agent_hotfix`. `phase1_6_job_mint` guards the newly included synthetic unknown-job fixture. `private_acceptance_signing_workflow` validates the revised candidate/pins and real policy helpers; `ci_workflow` validates workflow security. These changes are not newly duplicated test suites. Broad classification remains for unreviewed/shared test changes. |
| Three changed PHP test files | Keep | `manual_admin_command_mysql_cases.php` is included by the guarded `repair_execution_mysql_test.php`; it adds authenticated manual-command/unknown-history regression coverage. `desktop_control_v2_mysql_test.php` adds launch and native authority cases. All remain executed through the existing MySQL suite. |
| Seventeen native test paths | Keep; no new manual round | `WestyDesktop.Tests` runs the browser-address, launch-resolution, freshness, Stop and connection contracts. The peer harness executes actual reader-clock and launch-resolution assertions under its Users-only token. `WestyDesktop.Windows.Tests` supports read/connection/text regression modes. The six `WestyDesktop.Ui.Tests` paths provide pointer/control fixtures with explicit entry points; they are not an extra unconditional Actions job. A new fixture file does not prove duplication or justify erasing regression coverage. |
| Twenty-three native source/package paths and eight PHP runtime paths | Keep | These implement the already accepted release work and versions, rather than redundant tooling. This cleanup does not edit behavior, diagnostics, desktop/browser engines, employee access, packaging or security features. |
| Ten release/contract/recovery documents | Keep truthful history | Installation failures, signing receipts, raw hashes and acceptance boundaries remain evidence. Any retirement notice is additive and does not erase old release outcomes. |

## Before and after job selection

Static repository guards and ShellCheck continue on every PR/main run.
Manual CI, unknown paths, malformed history and unavailable selection continue
to request every component. The planner still binds its output to the exact
Actions SHA and compares main to the latest successful ancestor, including
changes from intervening failed/cancelled pushes. The gate still rejects a
failed, cancelled, missing or incorrectly skipped required job.

| Change by itself | Previously | Cleanup selection |
| --- | --- | --- |
| Ordinary portal, shared identity/config or database change | Portal jobs plus separate mobile workflow | Portal jobs include unchanged Intune, SQLite and MySQL mobile checks using existing setup |
| Ordinary documentation or native-only change | Separate mobile workflow still starts MySQL | No mobile setup unless the cumulative verified diff selects portal/full work |
| Signing README only | Windows work plus separate mobile | Static guards only |
| Exact private signing workflow | All six component scopes plus mobile | Windows scope and static guards |
| Known fixed PHP controller or corresponding repository test | All six scopes plus mobile | Portal + deployment scopes and static guards |
| CI/planner/shared build input or unknown workflow/test | Full validation | Full validation |

No new path filters are added to the main CI workflow. The existing `ci-gate`
continues to report and validate the selected job results. GitHub documents
that workflow-level path filtering can leave required checks pending, while
downstream jobs need explicit handling of skipped dependencies:
[workflow syntax](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax).

## Existing Actions observations

Times below are `completed_at - started_at` from existing GitHub jobs;
they are elapsed seconds, not billed minutes, cost estimates or future promises.

| Existing run | Observation |
| --- | --- |
| [Closure PR CI 38077800744](https://github.com/Seckcey/8westit_webapp/actions/runs/38077800744) | Selector 9 s, guards 129 s, ShellCheck 41 s, gate 3 s; application/native jobs already skipped correctly. |
| [Same PR mobile 38077800743](https://github.com/Seckcey/8westit_webapp/actions/runs/38077800743) | A separate mobile job took 46 s despite no mobile/portal source change. |
| [Main CI 38078008386](https://github.com/Seckcey/8westit_webapp/actions/runs/38078008386) | Guards 595 s, tenancy 687 s, Authenticode 714 s, Linux 81 s, Mac 40 s, real-time 30 s. Its actual selector used ancestor `c13adb72`, because the intervening native push was cancelled. This is legitimate catch-up; not all work on a closure commit is redundant. Unreviewed/shared repository-test inputs still force full validation. |
| [Same main mobile 38078008457](https://github.com/Seckcey/8westit_webapp/actions/runs/38078008457) | 41 s total, including 34 s initializing a second MySQL service; test steps completed within the same recorded second. Consolidation removes that independent setup. |
| [Prose-only main CI 38037473771](https://github.com/Seckcey/8westit_webapp/actions/runs/38037473771) | The actual base was `c0137f49`; only signing README and Markdown records changed. Windows agent 136 s, ConPTY 116 s, Authenticode 594 s were selected by the signing README. The narrow prose exception avoids this source of native reruns. |
| [Native candidate PR CI 38076388693](https://github.com/Seckcey/8westit_webapp/actions/runs/38076388693) | Guards 638 s, tenancy 688 s, PHP 43 s, real-time 32 s; existing native PR deferral is retained. This cleanup does not invent a new general test dependency framework to narrow arbitrary candidate changes. |

The companion-launch and Windows CI workflows overlap on basic companion
build/contract checks. They also have different consumers: the launch workflow
proves service-peer/ordinary-user/installer behavior, and fixed private release
controllers consume its independently successful product-merge run. The CI
gate consumes the Windows agent/runtime/package jobs. Removing either proof
or making one workflow silently rely on the other is not justified by this
bounded cleanup. Their workflows and native test invocations are preserved.

## Integration and validation limits

At audit time, main branch protection returned `404 Branch not protected`,
repository rulesets and effective main rules returned empty arrays. This is
an observation, not permission to bypass the normal coordinator review/CI
procedure. The separate `mobile` context will disappear when its workflow
is removed; its coverage must pass in `PHP lint` and `Two-tenant DB isolation
suite`, both checked by the unchanged aggregate gate. Recheck rules at merge;
any newly required `mobile` context must be deliberately reconciled first.

Validation is limited to affected existing planner/workflow contracts and
the ordinary PR Actions run. No production/provider calls, signing,
desktop actions, additional backup or manual native test round is part of this
work. Existing account/device/tenant boundaries, unknown execution history,
held security claims, release locks and owner's physical acceptance remain.
The grouped PR stays open for Milepost's normal integration; no deployment
or customer release completion is claimed.

Local planner/workflow validation: 47 checks passed, including the actual
aggregate-gate failure/cancellation/skip mutations, exhaustive ShellCheck
inventory parity, exact-SHA planner fallback/catch-up fixtures, and preserved
pure/SQLite/MySQL mobile execution contracts. `git diff --check` passed.
The retirement removes the workflow, helper and its two inventory entries
plus only the nine-line 12614 route entry; no surviving release verifier,
private policy, source pin or native fixture is edited. PR Actions are the
authoritative execution proof for the moved Linux PHP/MySQL steps.

The first grouped-PR run
[38083738426](https://github.com/Seckcey/8westit_webapp/actions/runs/38083738426)
passed the actual mobile checks (152 Intune/capability, 42 SQLite and 42 MySQL)
but failed the existing `linux_agent_portal.test.js` ordering contract: the
Linux write-fence suite must remain the final database test. The initially
added mobile step followed that suite. The corrective commit moves only the
new mobile step before the existing executed isolation block; the existing
Linux test and every original invocation stay unchanged and Linux stays last.
This is the reason for one corrective push in the same PR. The first failed
run remains evidence; the corrected head needs its ordinary CI proof.
The affected workflow and Linux portal guard checks pass locally, 40/40,
after relocation. A byte comparison confirms that the entire new mobile
block moved unchanged and all original CI steps/order were preserved.

The first run's repository-guard log also contains 21 missing
`repair_observation.php` warnings from the isolated alert-state fixture at
`alerts.php:350`. The successful baseline main guard job `114289076616`
contains the same 21 warnings. Those source/fixture files are unchanged here;
the copied fixture omits that optional helper and the existing catch permits
ordinary monitoring tests to continue. This is a pre-existing fixture warning,
not a second failed check or a claim of warning-free validation. No runtime or
fixture repair is included in the cleanup.
