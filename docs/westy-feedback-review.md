# Westy reply feedback review

MP-PRE-012's original backend publication is recorded in the
historical 1.26.20 release: Milepost source
`2b71fb06702f3898311527c0dfec7f4c98eea428` and compatible Safeharbor source
`497a765dbf9233f44dc9290a7a31674d3c1f134e`. Owner receipts record deployment and restored
Safeharbor report controls. The current normal 1.26.21 release was published at 17:14:07 Pacific
with native `ede94f2`, signing `38183099769`, catalog `0ef6610…` and configuration `e4060b9…`.
Actual Milepost portal runtime remains `40473617`; MAIN reports
paired Safeharbor PR #216 source `5d…` with report controls restored under its documentation owner.
Signed-in review/export and provider behavior remain **Needs testing**; neither backend receipts nor
native publication establish that acceptance. Browser/Notepad failures predate publication, a 1.26.21
installation was not observed, and no further Cua diagnosis or retest is assigned this round.

Open **Westy → Reply feedback** in Milepost's existing operator hub. Apply the
model, unknown model-build, task, outcome, reaction and inclusive UTC date
filters. Choose an order and use the previous/next links to review up to 50
responses per page. The Reply feedback table loads when its link or filters are used.
Open **Westy → Not helpful replies** to see thumbs-down answers directly, or choose **All reactions**, **Not helpful** or **Helpful** above the table to return to page one with the other filters and sort order preserved.

Each row shows the latest saved reaction to one response, including a cleared
reaction and its revision. The original append-only reaction history remains in
Safeharbor. Dates describe reactions, not the time a provider generated output.
“Reply completed” and “Reply interrupted” describe the stored reply state;
they do not establish that a device task succeeded or a problem was repaired.

Recorded context includes a useful task/outcome summary, the saved conversation,
operation and response references, provider/model, catalog and AI-setting revision,
and expiry. These are recorded receipts, not the current model settings.
The existing receipts do not record precise provider model builds: model version
stays null/Unknown and the Unknown filter selects those records.

The current Safeharbor source has no proven authorized, appropriately redacted
staff projection of private prompt/reply text. The response therefore includes
a safe recorded summary and an explicit reason that private text is unavailable
for this review. It never infers conversation access from an operator role or a
matching subject alone. No raw prompt, reply, tool/command output, screenshot,
credential, recovery code or original context payload enters this wire or CSV.
This feature does not start training, call a model provider, or change reactions.

## Export

**Export up to 1,000 matches** exports the filtered set from its first match,
using the same order and authorized projection as the review. It uses one
bounded source read, avoiding row shifts between network requests when a user
edits a reaction. Limits are disclosed before download: 1,000 rows and 4 MiB of
CSV, whichever comes first. Narrow the filters when the export is truncated.
The download is named `westy-feedback-first-1000.csv` for all reactions, with `not-helpful`, `helpful` or `cleared` inserted before `first-1000` when a reaction filter is active.

The CSV includes the actual exported count, row cap, truncation flag, applied
filters and order with each row. The response also provides
`X-Feedback-Exported-Count`, `X-Feedback-Row-Cap` and `X-Feedback-Truncated`.
All free text is escaped for CSV and guarded against spreadsheet formulas,
including formulas after leading whitespace. Large identifiers remain strings.
CSV is assembled in memory before download; a failed read cannot produce a
partial success file. No export copy is saved on the application server.

## Access, retention and service contract

Milepost requires its existing admin/tech support session and the original,
current 8 West ID suite token matching the pinned subject, tenant and role.
Local password sessions cannot borrow another identity's suite token.
Safeharbor independently verifies that same token using its existing issuer,
product, staff-role, MFA and signed authorization-feed policy. Existing shared
suite-token audience rules are reused unchanged; no OIDC token substitution,
service-role grant, new secret or authentication-file change is introduced.

The read-only POST callback at
`https://support.8westit.com/westy_feedback_scope.php` accepts only
`{"contract":"westy-feedback-scope-v1"}` and the original bearer token.
It resolves the existing subject row, explicitly checks its active state and
unchanged role, resolves the signed active tenant, and applies the existing
admin/tech client visibility: current `clients.suite_customer_id` values within
that tenant. It returns only `ok`, `contract`, `subject`, `tenant_slug` and
`customer_ids`. More than 10,000 UUIDs makes the scope unavailable, rather than
silently incomplete. No session, account or profile is created or updated.

Safeharbor's canonical POST
`https://safeharbor.8westit.com/api/westy_feedback_review.php` uses contract
`westy-feedback-review-v2`, closed filters, a fixed sort allowlist, and an
explicit `list` or `export` action. Review pages are bounded to 50 rows; export
is page one with at most 1,000 rows. Safeharbor checks the current Milepost UUID
scope before its query and again before output, intersecting its own active
customer bindings and lifecycle. Milepost rechecks its actor and client UUIDs
before presenting or downloading results. Both transports use fixed canonical
HTTPS destinations, verified TLS and no redirects; tokens are never put in
URLs, logs, HTML or exports. Read failures remain visibly unavailable.

Expired or erased parent conversations and feedback are excluded. Existing
Safeharbor expiry, exact-scope erasure, immutable snapshots and reaction history
remain authoritative. A downloaded
CSV is a separate copy and follows the operator's retention/deletion process.

## Help health

Administrators can open **Westy → Help health** to see the last 7, 30 or 90 days.
The ordinary hub shows Milepost rows immediately. The **Help health** jump,
**Load customer portal data** link and period selector include customer results.
Disliked answers list their cited guide titles or article IDs. The v2 list and
export items carry up to five source IDs and a `help_gap` flag. The v2
`help_health` action supplies unhelpful votes by article and the top 50 unanswered
questions for the current client scope. Safeharbor combines its portal and
Companion questions. Milepost shows its top 50 technician questions separately
and adds its guide votes to the total for shared articles. Votes on staff-only
guides come from Milepost. When Safeharbor is unavailable, the hub shows the
Milepost results and labels the interruption.

After a successful staff chat reply, a how-to question with no attached guide
or runbook is scrubbed with the case-log rules and limited to 200 UTF-8 bytes.
The hourly Westy lessons job prunes expired questions after 90 days. The other
rows show runbooks recalled in a case that received a zero-charge or void
Supervisor verdict during the period, and published guides last checked more
than 90 UTC calendar days ago.

Choose **Mark for fixing** to include a row in the administrator CSV. **Dismiss**
hides the row while its count stays within 50% of the count at dismissal.
Both actions remain available for technician questions, staff-only guide votes,
failed-case runbooks and stale guides during a portal outage. After a local
action, the hub returns to the same window with Milepost rows visible. For a customer
question, disliked answer or shared guide, retry after the portal is available
so the saved count includes every source.
The CSV includes the number at marking, the administrator and the time in UTC.
Marks store opaque question keys. A download resolves question titles from the
unexpired, permitted sources and displays “Question text unavailable” when the
source can no longer supply the question.

## Validation and release handoff

`php portal/tests/westy_chat_test.php` runs the existing chat checks and focused
consumer/filter/render/CSV regressions. Its included scope fixture exercises
the actual issuer verifier, tenancy seam, role/MFA and revocation helpers with
synthetic signed tokens and an isolated SQLite database. It covers two tenants,
inactive users, changed role during a read, incompatible/expired/forged tokens,
revocation, unknown authority and bounded scope. Temporary fixture files are
removed on shutdown; no production data, network service or container is used.
The existing tenancy resolver guard registers only this audited bearer callback
and checks its verified-subject lookup and current authority flow.

MAIN's combined release deployed the Milepost callback and compatible Safeharbor consumer under
their existing owners. The callback-before-consumer dependency remains part of recovery planning.
The historical and current receipts above keep backend and signed-native identities separate; this closeout
does not redeploy either application or change installer/native/remote/telemetry files.

The retained future acceptance checklist is not a new assignment this round. Frankie can edit
and clear a reaction in the existing customer
workspace, reload it, then review the permitted record in the Milepost hub.
Check model/Unknown build, reaction/date filters, paging and CSV count/truncation
against the visible safe summary. These signed-in checks remain pending; source
tests, deployed source and a published package do not establish signed-in customer acceptance.
