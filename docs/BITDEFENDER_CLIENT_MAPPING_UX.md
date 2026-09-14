# Easier client mapping — September 14, 2026 UTC

Status: implemented; production release validation pending.

Tenants with the existing Bitdefender connection enabled can open **Map clients to Bitdefender**,
see their client/company connections, search by client or company, and filter clients needing
setup or review. Each client has a direct connection action. Verified connections lead to that
client's packages and computers. The missing-company guidance explains preparing the company
under the correct GravityZone partner, then refreshing the list. Company creation remains an
operator task in GravityZone; the portal adds no provider mutation or automatic name matching.

The directory uses the existing tenant-scoped client projection and one bounded company catalogue
read, not one provider request per client. It shows at most 1,000 clients and labels truncation.
Unavailable/stale evidence is distinct from an unmapped client. Mapping is still administrator-only,
CSRF protected and explicitly confirmed; existing assignments cannot be silently rebound. No tenant
allowlist, credentials, agent code, package defaults, schema, billing or bulk installation changed.

Validation: 75 customer checks and 42 workspace checks passed; the focused repository connection
suite passed all three tests, and changed PHP files passed syntax checks. The broad Windows test
run was not clean (1,200 passed, 162 failed, 153 skipped), including Linux shell harness and existing
artifact/checksum failures. Canonical clean Linux CI is required before merge and deployment.

Browser QA used actual PHP views/assets with synthetic records. Desktop and 390×844 emulation
verified connected, unmapped, missing identity, suspended, read-only and unavailable states; search,
status filtering, empty results, direct connection links and missing-company help worked. Mobile
rows become cards so actions remain visible. No page overflow or console warnings/errors were
observed. This is browser emulation, not a physical-device test. No synthetic mapping was submitted.

The separate approved RPM installation is recorded in
[the endpoint acceptance](deployment/RPM_STEPH_BITDEFENDER_2026_09_14.md). Mapping a company alone
does not prove license assignment, active protection or MDR operation.
