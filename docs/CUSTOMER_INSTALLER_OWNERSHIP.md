# Customer installer ownership verification

Customer setup must verify the business connection separately from Windows Installer completion.
Uninstalling the agent intentionally preserves its identity, backup, command history and pending
results in ProgramData. A reinstall can therefore reuse its token and skip enrollment. Passing a
different customer's enrollment key to MSI must never silently move that identity.

The customer-only manifest marker enables these checks in newly downloaded setup files:

1. Read the protected primary state, falling back to its backup when the primary is absent or corrupt.
   Missing identity is a fresh install; invalid credentials, unreadable/corrupt state or unsafe storage
   stop setup with support guidance. No local state is reset or rewritten by these checks.
2. POST to the fixed HTTPS `installer_enrollment.php` route using the existing header-only install
   ticket. A retained UID and credential must match the ticket's current customer and provider.
   A mismatch stops before download/MSI. No other customer's identity or details are returned.
3. Recheck the local identity and current customer authority immediately before starting MSI.
4. After MSI returns zero, wait up to about two minutes (plus one bounded request) for verification.
   A fresh install requires consumption of this exact grant, its canonical enrollment receipt and a
   later fresh heartbeat from the same authenticated device. An existing same-customer identity needs
   a heartbeat newer than the preflight baseline; it does not fabricate a new enrollment receipt or
   consume an unused grant. Check-in does not establish inventory, remote access or endpoint protection.
5. Missing check-in remains **pending**, with instructions to check Your devices or contact support.
   MSI exit 3010 remains **restart required** and customer verification stays pending. Neither case
   claims successful business enrollment. A refused/unavailable verification reports safe guidance.

Each request rechecks grant expiry/revocation, current issuer session authorization, customer binding,
provider allowlist, signed delivery policy and current device credential. The short-lived signed proof
is bound to the ticket's enrollment key and initial identity; it grants no write or move authority.
Only the expected customer's agent row is queried. Credentials stay in the HTTPS body/process memory;
errors and the protected result log contain no keys, tokens, customer details or URLs with credentials.

Existing technician links keep their established flow. No agent binary, MSI, schema, activation flag,
automatic policy, repair permission or stored device identity changes in this source release.
Previously downloaded CMD files embed the old bootstrap and must be downloaded again after deployment.
An already misassigned device needs a separately authorized administrator correction; this endpoint
cannot perform it. Preserved historical repair evidence does not authorize a command for a new customer.

Validation uses real MySQL and actual HTTP ticket/body parsing in
`portal/tests/installer_enrollment_mysql_test.php`, plus the Windows Pester suite for primary/backup
state, unchanged history, unsafe identity refusal, both scope checks, pending results and exit 3010.
Synthetic tests do not replace acceptance on a real customer computer. Production release identity
and live acceptance are recorded separately when completed.
