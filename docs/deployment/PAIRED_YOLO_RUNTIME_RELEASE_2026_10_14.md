# Paired personal YOLO runtime release — October 14, 2026

The capability-gated Safeharbor UI and Milepost preference/approval behavior are
released. Safeharbor was applied first; Milepost followed only after its actual
backup, runtime, configuration, report schedule, signed-in check and lock-release
handoff. Personal YOLO defaults to true for an eligible user. Explicit false stays
false. Independent review, refusal, availability, account/device ownership, Stop,
Windows elevation, diagnostic preferences, staff/alert boundaries and an explicit
execution-guard Deny remain enforced. This is a portal release, not physical or
native-package acceptance.

## Exact source and runtime

- [PR #717](https://github.com/Seckcey/8westit_webapp/pull/717) merged reviewed head
  `7a7830634919be18e2ca2b47b725fb261b2364f5` as
  `a0c709ba9021e7b6c0fa2d3b10a0446a5b2129fc`.
- Exact main [CI 38568790222](https://github.com/Seckcey/8westit_webapp/actions/runs/38568790222)
  passed, including the database suite and CI gate.
- Safeharbor installed `2c552151580cd9df7a00cb28b24e2dc9304ce1a6` first. Its current
  and immutable release matched runtime SHA256
  `e3d7448714fdec668aabb736dcd6a22199d8071153bb9418f8efb842acddf325`;
  clean source SHA256 was
  `6f5e22d2170c32892b4eaecf7a982f64f7f06ac9307bdaa72948a51210832c7c`.
  Its configuration, schema and report delivery history stayed unchanged. The
  existing report schedule was restored ACTIVE with its original delivery clocks.
  Its signed-in portal hid YOLO against Milepost's older API. Safeharbor released
  its suite and app locks at 06:59:00 Pacific.
- Milepost's protected [preaudit 38576750188](https://github.com/Seckcey/8westit_webapp/actions/runs/38576750188),
  [deployment 38576960497](https://github.com/Seckcey/8westit_webapp/actions/runs/38576960497)
  and [postaudit 38577148978](https://github.com/Seckcey/8westit_webapp/actions/runs/38577148978)
  all passed. Deployment completed at **07:03:00 Pacific** / `14:03:00Z`.
  The protected workflow used `migration=none` and `migration_recovery=none`.

The actual target was `ssh milepost-ec2`, application root
`/srv/8west/apps/milepost/current`, with its `public/` Apache DocumentRoot. The
production marker and all **466** regular deployable files independently matched
the exact candidate, with zero missing, extra or changed files. The complete
predecessor-to-candidate source gap had seven paths: three documentation files,
two test files and only two deployable files (`endpoint_terminal.php` and
`endpoint_terminal_service.php`). No schema, configuration, cron, installer,
native binary, real-time backend or generic delivery code changed.

The protected workflow gracefully reloaded Apache. Login returned HTTP 200.
Configuration SHA256 remained
`955c8bf2b33167d63d50b7a849310387378be94f57bce1c5e1e2847245562ce2`,
mode `0640`, owner `mpdeploy:www-data`. Before and after application, the one
preference row remained valid with no stored YOLO key. Job counts stayed
4,645 done / 29 error / 12 expired / 32 queued / one running. The original
unresolved job `4446` on agent `16`, running since September 15, was neither
replayed nor cancelled; these counts do not establish its physical outcome.

## Actual compatible rollback

The retained production backup is:

```text
/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261014T140259Z-a0c709ba9021e7b6c0fa2d3b10a0446a5b2129fc.bgUy45
```

Its actual receipt records target `a0c709ba…`, predecessor
`dc726af40ef33d0ca1828619ccbe812b591f6b43`, two replacements, zero deletions and
unchanged configuration. `state.prev` is that exact predecessor and `created.list`
is empty. Both saved files independently match the predecessor's Git content:

| Saved file | SHA256 |
| --- | --- |
| `lib/endpoint_terminal.php` | `e180347c88fec6345a2db432f44be4e94bc2ea8df355b9eea61c101412ef625d` |
| `lib/endpoint_terminal_service.php` | `7e3471cc6234533f7552c81ad3f802cb01a72eddbb4d16853e40cef050f836fd` |

The compatible decoder is unchanged. This actual backup is the inverse floor
after YOLO preference writes; the older `TRBbvX` backup restores an incompatible
pre-compatibility writer and **must not be used for this rollback**. Synthetic
archives are validation evidence, not production backups. Any paired rollback
must retain the compatible reader/writer and preserve explicit true/false/null,
revision/CAS, restrictions and guard choices. Cached new fields receive the
older API's honest rejection. Do not restore old preference data or erase choices.

The genuine suite kernel lock and the receiver's normal app directory/token lock
serialized audit/apply/audit. The suite holder exited normally; its kernel holder
and app mutex were absent by 07:05:25 Pacific. No file-flock was applied to the
receiver's directory-lock path.

## Acceptance and cleanup

The normal signed-in Safeharbor customer-owner portal exposed YOLO initially
true after Milepost's release. Under the bounded authorized acceptance check,
the owner saved OFF, reloaded and observed false, then saved the exact initial
true choice and reloaded. All eight checkbox values and the Allow guard matched
the initial state. Other restrictions and automatic-check preferences stayed
unchanged; no chat, provider or device command ran. These two normal UI saves
deliberately materialized explicit true and advanced the preference revision.
Recorded choice evidence SHA256:
`c21653636d2e0e98bfe61568fd00cb3d2222a47c9f201d4ed4c616008186fec0`.

The existing `portal/tests/endpoint_terminal_mysql_test.php` ran at exact `a0c709ba…`
on isolated Coastline MySQL 8.0.46 with synthetic data and reviewers. It exited
zero with **303 terminal database assertions**, including default true, explicit
false persistence, older-client omission, stored null and independent command/
stdin review. It used an internal task-specific network, no published ports,
separate temporary database, capped containers and existing pinned images.
Test log SHA256:
`c4b6b0944fe2642c5ec32363c0d21848422beb383570eaa953d551495d324781`.
All task containers, network and remote test copy were removed and absence checked.
The desktop's Docker configuration was untouched.

These checks establish the deployed preference and UI behavior. They do not
claim Windows installation, physical input/control/glow acceptance, provider
effects, commercial protection allocation or original inactive-event recovery.
Those retain their separate owners and evidence gates. This closeout is
documentation-only; merging it with green main CI needs no application deployment.
