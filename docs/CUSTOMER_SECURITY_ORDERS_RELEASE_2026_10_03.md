# Customer Secure Plus orders: October 3, 2026 production release

All four services were deployed and their customer-order gates enabled on
`milepost-ec2` (`ip-172-31-31-195`, instance `i-0aca036629e5f6ea5`). The final
Safeharbor window completed at **10:53:07 AM Pacific (17:53:07 UTC)** in seven
seconds. Independent runtime and preservation verification completed at the
**11:09 AM Pacific (18:09 UTC)** checkpoint. Later changes require fresh evidence.
Shipped sample defaults remain off; this record describes the actual enabled
deployment. This documentation-only closeout requires no application redeployment.

A real customer-owner session showed a connected Windows computer, its Secure
Plus link and the **$15 USD/month** offer for AV/EPP, EDR and MDR Foundations.
That verifies navigation and presentation. No quote, order, provider object,
private installer link, installation job, payment or device installation was
created for release verification. Genuine order and protection acceptance remain
separate work.

## Exact source and CI

| Application | Deployed source | Exact-source successful CI |
|---|---|---|
| Milepost | `11451f5f2a2e32837dfdd7f28a946dc981db8966` | [37133083362](https://github.com/Seckcey/8westit_webapp/actions/runs/37133083362), [mobile 37133083406](https://github.com/Seckcey/8westit_webapp/actions/runs/37133083406) |
| Safeharbor | `40a5b3311b1a7e888abe4a7f8333e40b3a501363` | [37133091493](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37133091493), [mobile 37133091495](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37133091495) |
| Coastmark | `fb2c66646df046c30fe364ecdb8a21a08fdc45b9` | [37133450248](https://github.com/Seckcey/coastmark/actions/runs/37133450248) |
| Security Gateway | `bf07cdc4d27dd066a8315509258a7add193401e5` | [37129870178](https://github.com/Seckcey/8_west_it_security/actions/runs/37129870178) |

Reviewed release PRs include Milepost [576](https://github.com/Seckcey/8westit_webapp/pull/576),
Safeharbor [157](https://github.com/Seckcey/8_west_helpdesk/pull/157),
Coastmark [118](https://github.com/Seckcey/coastmark/pull/118), and Gateway
[25](https://github.com/Seckcey/8_west_it_security/pull/25). The deployed Milepost
and Safeharbor commits also contain the previously reviewed independent-MSP
release documentation. No default-branch or required-check bypass was used.

| Runtime artifact | Verified value |
|---|---|
| Coastmark web and queue image | `sha256:65b3060cab6b51d887607fd8de0a17433c3924dd2a759b12a7ec17566f70aea7` |
| Gateway image | `sha256:a3845e36aa1000a31c94094b99774d2938b52a8077631d50b8f8cc869e3742c8` |
| Safeharbor source artifact | `515d16a16c305479ca8a44d1afc7d83b3391a0d858154d4646b8dab7b9349a13` |
| Safeharbor deployed artifact | `d9de4617b81376117c8ecd1bc5badb9d725326da915f25d7622d042ee6a6fd68` |

Safeharbor's full artifact hash matches its current and immutable release
markers. Coastmark's production Git checkout is clean at the pinned source;
both running PHP services use the pinned image and the restricted
`coastmark_app_orders_20261003` login, without superuser, bypass-RLS, role/database
creation or replication privileges. Its new tables enforce row-level security;
quote and order ledgers retain append-only runtime privileges. Gateway retains
its original runtime settings and six existing HMAC identities, with one new
dedicated customer-order identity. Automatic migration remains off.

## Migrations, activation and recovered attempts

Milepost pre-audit [37136427282](https://github.com/Seckcey/8westit_webapp/actions/runs/37136427282)
passed. Migration [37136560433](https://github.com/Seckcey/8westit_webapp/actions/runs/37136560433)
**failed** after its fresh backup and creation of three empty tables: MySQL
8.0.46 with binary logging and `log_bin_trust_function_creators=0` refused trigger
creation by the application account. The failure was reproduced on an isolated
same-version Coastline database. It remains a failed workflow, not a successful
migration receipt.

A separately reviewed, incident-bound owner/socket helper created only the seven
exact missing triggers at 16:46:21 UTC, with the existing limited application
definer. It preserved source/SQL/catalog pins, old data, grants and server
settings and wrote a truthful recovery receipt. No table was dropped or replayed;
no global or application privilege was widened. The unchanged verifier then
reported exact **S2**, no drift and zero order rows. Normal source deployment
[37138158273](https://github.com/Seckcey/8westit_webapp/actions/runs/37138158273)
and post-audit [37138210690](https://github.com/Seckcey/8westit_webapp/actions/runs/37138210690)
passed.

Coastmark applied its additive order migration through the owner-only migration
path and released only web and queue. Its first guarded launch refusal,
stdin-consumption stop and existing Git SSH fetch failure remain recorded. The
successful continuation substituted a reviewed local Git bundle for only the
fetch transport; source, backup, image, migration and health guards stayed intact.
The deployed image includes the dependency versions documented in its order guide.

Gateway migration 008 used a reviewed owner/socket helper with the existing
limited migrator as trigger definer. Its initial snapshot comparison refused
before any write because JSON object key order differed; the correction preserved
all keys, values, types and list order. The final helper created the three tables
and two exact triggers and recorded the unchanged source checksum. Only the
necessary table-level `TRIGGER` privilege was added to the existing migrator and
must remain for trigger execution, including rollback. Application grants remain
DML only. The new binary's migration command then verified all eight entries
without applying further changes.

The three backend gates were enabled only after actual schema, restricted-role,
provider-readiness and runtime evidence passed. Safeharbor's first window refused
an archive missing the required `app/` prefix before source overlay and restored
the old service. Repackaging preserved all 291 source files. The second window
restored the old tree, configuration, account, vhost and reports after the report
control check caught inherited setgid directory permissions. Explicit root-owned
`0700` preparation corrected only the new task directories; the shared parent and
old bundles were preserved. The final window ran from **17:53:00 to 17:53:07 UTC**.
Both failed attempts, their recovery records and the successful attempt remain
separate evidence. Installer and report checks were not weakened.

## Live verification and preservation

The final proof confirmed all four gates enabled, exact source/image/configuration
pins, complete migration state, empty new order ledgers and no active uncertain
provider provisioning operation. Seven checks returned HTTP 200: Safeharbor
public and TLS-origin login, Coastmark public health/login and loopback
health/proxy-context login, and Gateway loopback health.

All nine customer portal bindings, six lifecycle lock inodes and the ID protected
configuration were unchanged. Safeharbor's database account was unlocked, grants
preserved and original HTTPS vhost restored. The report scheduler verifies
active, retaining lock inode `262917`. Its original schedule, customer/recipient
scope and historical delivery evidence were preserved. Complete report delivery
and attempt rows matched across the frozen window. This does not claim a new
report was sent or received.

Private root-only evidence and verified recovery backups remain under
`/srv/8west/backups/customer-orders-20261003T154000Z-01a0ff5c`:

| Evidence | SHA-256 |
|---|---|
| `customer-orders-final-proof.json` | `e3d9c9df08a63cdb06c82e239bdc89255fb13b9c81ec5bc1ea2792b2a6b5b8e7` |
| `safeharbor-phase5-proof.json` | `da2f07d711ef243a32172532bb8575a515bab24a048e46e345f0414273fc0705` |
| `mp-trigger-recovery-37136560433-complete.json` | `d5dd04066d09484e9504a750fb13a8192eef5c0f212e65c3af52564cc0e22f34` |
| `coastmark-phase2-proof.json` | `3f18b67d9f4082c9ba38f305872970b0cc5857e3ed45c00e569820578fbd8b7d` |
| `gateway-008-owner-complete.json` | `daf74f07aa0a66ea47597cea771b538f0f89568f95be210c1d085b575e4a8671` |

The phase proofs describe the states at their own checkpoints; the final proof
supersedes their earlier disabled-gate observations. The coordinator independently
checked the runtime/preservation evidence and the actual signed-in customer view.

Owned test containers are stopped/removed and the Coastline task network has zero
attached containers. The temporary Safeharbor deployment hasher was removed.
The shared release flock is free and its inode `23` preserved. Rollback images,
stopped Gateway containers, source trees, protected backups and all incident logs
are deliberately retained. No desktop containers were used.

## Remaining customer readiness and rollback

The selected computer's historical uncertain work still requires support review
before another diagnostic or repair. No job was cancelled or relabelled to clear
that hold. Release preflight found one active canonical Coastmark billing mapping;
that customer had no agents or Gateway binding. Eight other canonical customers
lacked active billing mappings. The release did not create financial identities,
waive readiness checks or claim every customer can complete a purchase.

A genuine authorized quote/order, provider fulfillment, separate installation
consent, agent completion and fresh protection/MDR evidence remain unproven for
this customer-order flow. Existing mobile enrollment and independent-MSP
acceptance limits remain separate. Software deployment and the visible offer do
not establish purchase, invoice/payment, installation or protection acceptance.

Rollback must first contain new orders and check in-flight work. Retain additive
schemas, immutable commercial/consent history, subject/device locks, uncertain
receipts and the Gateway definer's table-level `TRIGGER` privilege. Coastmark's
old-image rollback keeps the new deployment controls and restricted credentials
and explicitly selects `git5d6594e1b146`; it does not restore owner credentials
to web/queue or run migrations backward. Retained backups are recovery material,
not permission to overwrite newer customer activity. Follow the protected
application/configuration and report-rebinding procedures rather than replaying
an earlier release command.
