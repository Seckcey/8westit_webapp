# Shared Anthropic authentication

Milepost uses the [Westy credential service](https://github.com/Seckcey/8_west_westy/tree/main/federation).
Set these fields in the existing protected `ai` array on `milepost-ec2`:

```php
'provider' => 'anthropic',
'auth_mode' => 'federation',
'credential_file' => '/run/8west-westy/milepost/credential.json',
'credential_app' => 'milepost',
'credential_environment' => 'production',
```

Remove active top-level and per-Anthropic static keys and preserve the verified
Claude model. Federation mode disables readiness for request-selected OpenAI or
xAI alternatives. Native PHP reads the private file as www-data on every call;
missing/expired/unsafe credentials fail closed without exposing provider bodies.
The host service must be installed and canaried first.

Keep human SSO, tenant grants, diagnostics and repair approvals unchanged. Do
not execute a repair to prove authentication. Verify a bounded real answer,
user/tenant denials and refresh beyond initial token expiry. Record release and
protected configuration identity; restore both together on rollback. Do not
revoke legacy shared keys without checking all consumers.

The AWS role and native PHP user are shared. Separate provider accounts provide
attribution and revocation, not protection against compromised sibling apps.
A code merge is not evidence of production federation activation.

Production release: [22 September 2026](anthropic-federation-release-2026-09-22.md).
