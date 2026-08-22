# Self-Healing v2 and tenant script sharing — production activation

**Status: LIVE on 2026-08-22.** Frankie authorized direct production activation for this pre-launch
product. The already-deployed Self-Healing v2 and Community application source was not changed. This
activation changed the server-side release switches and tenant-owned production records through the
application's existing import, version-bound approval, policy, and enablement paths.

## Live result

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

Containment does not delete history: turn off automations 3–8 and 9–14 through the normal toggle path and
disable assignments 16 and 17. To close Community publishing/import/upgrade, restore the recorded config
backup after checking its checksum, ownership, and PHP syntax. Keep the passive verifier installed so retained
outcomes can continue to converge.
