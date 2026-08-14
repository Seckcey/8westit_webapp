# Milepost authenticated client-dashboard route v1

**Status:** Sprint 2.2 implementation contract
**Audience:** Milepost operators and Mission Control source-navigation maintainers

## Stable route

The stable operator deep link, relative to the configured Milepost portal public URL, is:

`client.php?id=<positive-client-id>`

The route uses the existing Milepost operator session. It accepts exactly one canonical positive integer
client ID. Missing, malformed, zero, negative, unknown, or deleted IDs receive the same neutral HTTP 404
response without echoing the requested identifier.

## Read-only client boundary

The selected ID is bound in parameterized client and agent queries. The rendered view contains only:

- the selected client's escaped name;
- its non-archived computers;
- groups formed from those computers' existing site values;
- the shared polling-plus-real-time online state;
- the shared patch state, where available; and
- the existing bounded computer-detail or Remote In destination.

Agent identifiers used for real-time and patch lookups are derived only after the client and archive filters
have been applied. The view does not select or render credentials, enrollment keys, bearer-token hashes,
command payloads, raw exceptions, or unrestricted diagnostics.

## Login return boundary

An unauthenticated request may retain only one of these exact relative routes through login:

- `client.php?id=<positive-client-id>`
- `network_integrations.php?id=<positive-client-id>`

Absolute URLs, protocol-relative URLs, traversal, fragments, encoded route syntax, duplicate or extra
query fields, and arbitrary redirect targets fail closed to the normal login destination. The network
integrations destination performs its own admin authorization and tenant/client lookup after login.

The page includes a visible, keyboard-operable return to the full Milepost dashboard and uses the existing
responsive table and mobile-navigation styles.

## Explicit non-capabilities

This route is not an API and grants no SSO identity, API token, client login, Milepost write permission,
command path, remediation path, or deployment capability. Mission Control remains read-only toward
Milepost and may construct this destination only from its separately validated trusted client mapping.
