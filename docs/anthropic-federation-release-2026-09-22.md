# Milepost federation release — 22 September 2026 UTC

Frankie's suite federation/deployment authorization covers PR #514.
Application a0fe25cf74b0f44cb2ef85c93b69ec35473127c5 is live; the receiver's
current.sha agrees. Exact-main CI 35674713077, pre-audit 35676177161 and protected
deployment 35676767037 passed. Prior runtime was
02596e63919ce4871baeb46c38d704642c0fca49. No migration or endpoint action ran.

Protected AI configuration changed from OpenAI to Anthropic claude-opus-4-8,
with federation and no active Anthropic/top-level static key. Non-AI values
were preserved; ownership remains mpdeploy:www-data 0640. Other providers
fail readiness in federation mode. The real structured adapter returned READY;
anonymous chat POST returned 401. Refresh beyond the initial token passed.

Signed-in browser acceptance awaits the owner's fresh MFA session. Provider
success and health are not presented as signed-in acceptance. Existing exact
one-computer repair authority, human approval and recovery gates remain intact.

Configuration recovery: /srv/8west/backups/milepost/suite-wif-20260921/config-before.php.
Code recovery remains the protected deployment receiver's retained backup.
Restore provider configuration and compatible source together.

[Shared service, approved scope and rotation evidence](https://github.com/Seckcey/8_west_westy/blob/main/federation/production-2026-09-22.md).
Documentation-only merges do not change this application identity.


Milepost post-deployment protected audit 35678440336 passed with no tree drift.
