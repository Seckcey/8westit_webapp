# Easier client mapping — September 14, 2026 UTC

Current client setup, supported operations and release status: [Bitdefender operations](BITDEFENDER_OPERATIONS.md). Dated acceptance below remains historical evidence; it does not authorize automatic deployment to client computers.

Status: deployed and accepted, including the report-label correction.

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
artifact/checksum failures. The clean Linux [PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34806658856)
passed all affected lanes: repository tests reported 1,219 passed, zero failed and 296 scoped/platform
skips. PHP lint, ShellCheck and the two-tenant database suite passed. [PR #500](https://github.com/Seckcey/8westit_webapp/pull/500)
merged as `b6d16890b2eee52aa429cfa59be7337a524fbc32`; its
[exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34806798032) passed, including
Westy browser contracts. No agent build was needed for this presentation change.

Browser QA used actual PHP views/assets with synthetic records. Desktop and 390×844 emulation
verified connected, unmapped, missing identity, suspended, read-only and unavailable states; search,
status filtering, empty results, direct connection links and missing-company help worked. Mobile
rows become cards so actions remain visible. No page overflow or console warnings/errors were
observed. This is browser emulation, not a physical-device test. No synthetic mapping was submitted.

The separate approved RPM installation is recorded in
[the endpoint acceptance](deployment/RPM_STEPH_BITDEFENDER_2026_09_14.md). Mapping a company alone
does not prove license assignment, active protection or MDR operation.

The first portal release at `b6d16890b2eee52aa429cfa59be7337a524fbc32` passed
[pre-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34806962760),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/34807042691) and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34807096418).
It changed five files with no deletions, migration or config changes. Signed-in acceptance sees
nine tenant clients, two verified connections and seven needing setup; searching RPM returns its
one correct company assignment.

That acceptance exposed an older all-clients limitation: its account-only computer inventory
could label RPM-STEPH "Not linked" despite a completed customer installation. The correction
shows **Client report not loaded** and **Open client report** when customer evidence has not been
loaded, keeping the exact client/computer destination. It neither fetches every client's inventory
nor infers health from a successful receipt. Two regression assertions bring workspace checks to 44.
The correction shipped in [PR #501](https://github.com/Seckcey/8westit_webapp/pull/501), merge
`144acd2a25daf33f0862921ec4d5fe6f9d0cbf3e`. Its
[PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34807218983) and
[exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34807341950) passed.
The protected [pre-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34807495753),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/34807562435) and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34807618432) passed.

Final signed-in acceptance as Frankie verified the entry point, nine-client directory, search,
seven-client setup filter, exact RPM connection, missing-company guidance for an unmapped client,
and desktop/390px mobile cards. No extra mapping or installation was submitted. After the
correction, RPM-STEPH's all-clients row says **Client report not loaded**; **Open client report**
reaches its exact successful installation with active license and **Security software current**.
No horizontal page overflow or browser warnings/errors were observed. Temporary viewport overrides
were reset and the synthetic preview/server were closed.

Live host `milepost-ec2` / `ip-172-31-31-195` reports portal SHA `144acd2a25daf33f0862921ec4d5fe6f9d0cbf3e`.
Portal config and Gateway environment hashes match their pre-release values. Gateway still runs
`a34bdb49cb4b72a51d6606027b941dbc5fd893ba`, image ID
`sha256:bf676808eeab0a2a98d1cab5e70a8eea0ecf2a5ef50df5fc25d6dce59ba9a7bd`.
Receipt 6 remains succeeded and job 4353 done. Gateway's operational documentation closed in
[PR #20](https://github.com/Seckcey/8_west_it_security/pull/20), with
[green main CI](https://github.com/Seckcey/8_west_it_security/actions/runs/34806762805); no Gateway runtime change was needed.

Protected portal rollback receipt for the final correction:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260914T045213Z-144acd2a25daf33f0862921ec4d5fe6f9d0cbf3e.imxE9F/deploy-receipt.json`.
Retain additive installation/mapping history during any portal rollback. The locally deleted
Westy test was preserved outside all commits; endpoint protection was not disabled.
