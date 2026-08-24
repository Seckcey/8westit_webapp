# Self-Healing v2 and tenant script sharing — production activation

**Status: LIVE on 2026-08-22; narrowed on 2026-08-24 after production feedback.** Frankie authorized direct production activation for this pre-launch
product. The already-deployed Self-Healing v2 and Community application source was not changed. This
activation changed the server-side release switches and tenant-owned production records through the
application's existing import, version-bound approval, policy, and enablement paths.

## Initial live result (2026-08-22)

- `automation.enabled` remains true.
- `script_community.publish_enabled`, `import_enabled`, and `upgrade_enabled` are now literal `true`.
- Both active tenants have all 47 current Built-in catalog scripts as tenant-owned copies.
- Both tenants have one enabled global production-signal policy for `Spooler`, `BITS`, `wuauserv`, and
  Defender posture sampling.
- Both tenants have six exact, approved, enabled outcome-verified rules covering five repair scripts:
  C: disk percentage, C: disk free space, Print Spooler, BITS, Windows Update, and Defender signatures.
- The event runner and passive verifier remain installed at one-minute cadence. Cron is active.

| Tenant | Catalog | Policy / assignment | Enabled approved rules |
| --- | ---: | --- | --- |
| `8west` (1) | 47 | policy 12 / assignment 16 | automations 3–8 (6/6) |
| `8-west-lifestyle` (2) | 47 | policy 13 / assignment 17 | automations 9–14 (6/6) |

Tenant 2 currently has no enrolled endpoints, so its enabled global rules are inert until eligible Windows
devices join that tenant. Tenant 1 has ten Windows endpoints advertising the PowerShell job capability.
Every rule still retains its code-defined cooldown, daily limit, verification window, circuit breaker,
tenant hourly cap, eligibility window, exact script revision, and master kill switch.

## Manual-service false-signal containment (2026-08-24)

`FRANKIE_DESKTOP` showed that BITS and Windows Update were behaving like ordinary Windows demand services,
not failed continuously-running services. Both had `Manual` start mode; Windows Update was also Trigger Start.
In the preceding 48 hours, `wuauserv` produced 65 resolved alerts plus one open alert, while BITS had remained
mostly idle and left alert 322 open since activation. Starting either service did not make "running forever"
a valid recovery condition.

The correction preserved historical evidence and narrowed only the unsafe signal and automation scope:

- policies 12 and 13 now monitor `Spooler` only and continue Defender posture sampling;
- automations 6, 7, 12, and 13 (BITS and Windows Update) are Off;
- automations 3–5 and 8 for tenant 1, and 9–11 and 14 for tenant 2, remain enabled — four rules per tenant
  covering temp cleanup, Spooler, and Defender signatures;
- false alerts 322 and 425 were explicitly resolved through the application path; both email resolution
  deliveries and both Safeharbor `resolved` events were delivered by `2026-08-24 04:22:02 UTC`;
- after two already in-flight samples, the last BITS/Windows Update metric arrived at `04:22:42 UTC`; the next
  agent check-in at `04:23:40 UTC` emitted Spooler only; and
- the two stale breach timers were reset only after confirming the narrowed policy, no active matching alerts,
  and no newer BITS/Windows Update samples. No samples, alerts, automation runs, approvals, or scripts were
  deleted.

The containment used an exact precondition-checked application transaction and retained this root-only
rollback snapshot:

- `/srv/8west/apps/milepost/deploy-state/backups/alert-storm-containment-20260824T042117Z.json`
- SHA-256 `35e61f282cc4c2aa6ddc29c462696f54fdf52f5f809325dfd8874248a943eabd`

No schema, config, or application-source deployment was part of the live containment. The paired source
correction removes the two catalog `self_heal` profiles so a future import cannot recommend the same invalid
automations; that source change requires its own normal release.

## Catalog conflict preserved

Tenant 1 originally had a different local script using the Built-in Pending reboot check name. It was not
overwritten. The local row (script 13) was renamed with a `local copy` suffix, its existing enabled schedule
was briefly contained, both exact current revisions were re-approved, and the schedule was restored. The
canonical Built-in copy was then imported as the 47th linked catalog item.

## Community state

Publishing, importing, withdrawal, and confirmed upgrades are available to tenant administrators now.
The Community shelf intentionally starts with zero publications and zero Community private copies: no fake
publication was manufactured for deployment evidence. A tenant can publish a real approved human-authored
script when it has one worth sharing; another tenant can then review and import its frozen private copy.
The common Built-in catalog is already shared from one code-defined source and copied into both active tenants.

## Runtime observation

A real engine pass after activation returned `done. skipped=4`; no manufactured alert was introduced. The
passive verifier then reported `tenants=2, attempted=0, updated=0, unchanged=0, failed=0`. This means the live
engine evaluated existing production state and had no pending v2 outcome to reconcile at that instant. Future
real alerts are allowed to exercise the feature naturally.

## Configuration evidence and rollback

- Pre-change backup:
  `/srv/8west/apps/milepost/current/config/config.php.bak-20260822T-script-community-live`
- Pre-change backup SHA-256:
  `f042c5f13b5e7453c9d98f8558e34d435a67f3b2c4628509bec2ba379ad3bc66`
- Activated config SHA-256:
  `e6cbac7441c61ee6b9437d80dcac0869cfa6d1bb440ffd74ddc47962b00c7f81`
- Mode and ownership remained `0640`, `mpdeploy:www-data`.
- Cron-file SHA-256 remained
  `25a39c33556ab279f73c682580fe0da1649de8eb89c1ba41716d59089ae596a5`.

Containment does not delete history. To contain all remaining automatic repair dispatch, turn off automations
3–5 and 8 plus 9–11 and 14 through the normal toggle path and disable assignments 16 and 17; the BITS and
Windows Update automations are already Off. To close Community publishing/import/upgrade, restore the recorded config
backup after checking its checksum, ownership, and PHP syntax. Keep the passive verifier installed so retained
outcomes can continue to converge.
