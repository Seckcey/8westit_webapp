# Six-customer portal activation — October 3, 2026

Six existing 8 West businesses now have delivered portal-only identity events,
8 West ID business tenants and active Safeharbor portal bindings. Runtime
verification finished at **05:49:59 Pacific (12:49:59 UTC)**; the IT 365
coordinator independently accepted it at **05:54:03 Pacific (12:54:03 UTC)**.
This receipt advances the pending activation phase in the earlier
[producer release record](PORTAL_ONLY_MILEPOST_RELEASE_2026_10_03.md).

No users, invitations, report contacts or financial records were created.
An active business binding does not establish that a person can sign in.
Genuine authorized customer sign-in and portal/chat acceptance remain pending.

## Exact customer scope

Every row uses provider `8west`, Milepost tenant `1` and source version `1`.
The stable customer UUID, rather than a business name or email address, joins
the applications. The existing Lifestyle, Ventures and Mike bindings remain
active; Safeharbor now has nine active bindings in total.

| Business | MP client | Customer UUID | ID tenant | SH client / binding |
| --- | --- | --- | --- | --- |
| RPM | 1 | `fe3802dc-bd12-4737-92c0-f13cb8054099` | 11 | 15 / 4 |
| Thornton Mortgage Inc | 3 | `68d732d4-8e39-410e-b2fb-571cade44e4b` | 12 | 17 / 5 |
| Nexgen Building Group, Inc | 4 | `4f88e35f-dde8-4820-b946-4405d8af142e` | 13 | 18 / 6 |
| Soft Tissue | 6 | `d4efcac1-a486-4046-b9b4-115dbc060f07` | 14 | 20 / 7 |
| Tim O'Grady | 7 | `8b8b5604-39ab-4293-a496-6f16bc78e24c` | 15 | 21 / 8 |
| Central Test - Frank | 11 | `a4c63d0a-aa90-4031-8747-d70bc00b1929` | 16 | 22 / 9 |

Central Test received new ID tenant `16`; no existing tenant was adopted by
name or email. Retired Trueskil, the master/internal business and the stale
8WV row were excluded.

## Milepost changes and delivery

- Host: `milepost-ec2`, hostname `ip-172-31-31-195`; application
  `/srv/8west/apps/milepost/current`, database `qygiabte_8westit_webapp`.
- Runtime source remained `df5bde839b1bac87ede7e53c7586407bf49f3596`.
  No source deployment, schema change, service restart or HTTP maintenance
  window was needed for activation. Merging this receipt needs no redeployment.
- Six reviewed canonical applies created immutable identity bindings and
  schema-3 outbox rows `6`–`11` at 05:38:13 Pacific (12:38:13 UTC).
  Report and invitation contacts are explicitly null.
- The only Milepost configuration changes were exact customer-list additions:
  `managed_customer_identity_dispatch.customer_ids` gained all six UUIDs;
  `managed_customer_dispatch.customer_ids` gained five because Central Test
  was already present. Existing Ventures entries were preserved.
- Configuration SHA-256 changed from
  `dc776cbce93ee60b73e7baf1a4ffadd57a0b8d90ffff4fefbee69750417d259d`
  to `60b3f9db0eab8ff49bbb6f6d318a150b7a65fe8e02db805c561a15ddcca6f299`.
  Loaded PHP arrays were compared to verify those exact changes.
- Normal cron delivered all six events at 05:39:01–02 Pacific
  (12:39:01–02 UTC), with HTTP 200 and no retries. Each ID receipt uses
  receipt version `2`; exact request-byte hashes matched the immutable
  Milepost payloads. See the [wire and operator contract](PORTAL_ONLY_CUSTOMER_IDENTITY.md).

ID projected six nonfinancial business tenants with exactly
`coastline_control_panel` and `safeharbor` product access, admitted their
portal-only lifecycle processing and installed a separate six-customer cron.
Safeharbor prepared, inspected and enabled only the six exact bindings above.
ID owns people and sign-in; Safeharbor owns portal/support; Milepost continues
to own customer directory and endpoint context.

## Preservation and verification

The final proof and independent review matched all 28 selected preservation
fingerprints across the three applications. These cover preexisting identity
records, Milepost's original directory outbox and signup row, ID users and
invitations, original Safeharbor bindings/events, and report/billing evidence.
This is a bounded evidence set, not a claim that every application table was
unchanged. Trueskil's original active-v1 and inactive-v2 identity events remain
undelivered with zero attempts and unchanged bytes.

`customer_mobile.enabled` and `customer_portal.diagnostics_enabled` remain
enabled. Safeharbor mobile, diagnostics and Westy settings and its active
report scheduler were preserved. All 70 preexisting cron files retained their
bytes, ownership, modes and inodes. The only added schedule was ID's scoped
portal lifecycle cron; normal `www-data` ticks succeeded for all six customers.

Public and TLS-verified origin requests returned HTTP 200 for Milepost and ID
login pages and the Safeharbor portal. Apache, MySQL, cron and the existing
signup/onboarding timers were active. All task release locks were released.
These checks establish service health; they do not replace customer-role
sign-in or a genuine customer chat reply.

## Immutable evidence and recovery boundary

Protected host directory:
`/srv/8west/apps/milepost/release-controls/20261003-six-customer-execution-01a0fea0`.

| Evidence | SHA-256 |
| --- | --- |
| `final-runtime-proof.json` | `77d8ba75e5f245b7e5e6ca4e325a72a96adc1cccdbfe9e661c1f3ec60de0b26d` |
| `execution-manifest.json` | `5f347ffdfd6925332bd1c47eaddae7bd8bae8109f0dda6ba36962e9be974ce67` |
| Approved post-mobile activation packet | `380aefa786db3f6fc6a27142ae7109bbcd0ceeca90561d0b751840a1e2ac41d9` |

The coordinator independently rehashed all 290 manifest-listed artifacts.
Protected evidence files are root-owned mode `0600`, with directory mode
`0700`. Raw configurations, signed confirmations and full receipts remain
on the host. The approved packet is retained separately under
`/srv/8west/apps/milepost/release-controls/20261003-six-customer-postmobile-01a0fea0`.

This is a dated receipt, not permission to repeat the activation. On a mismatch,
stop and inspect exact persisted state before another write. Preserve accepted
events, receipts, projections and lifecycle history; repair forward rather
than deleting events or restoring an old database over accepted history.
Pausing the exact dispatch allowlist cannot undo an accepted ID receipt.
Any access containment must target the exact new Safeharbor binding and retain
the original three bindings, report settings and persistent lock inodes.
