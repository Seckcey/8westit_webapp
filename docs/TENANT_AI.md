# MSP-owned Westy AI

MSP owners and administrators choose their provider, model and effort, then test and activate their own API key in [8 West ID AI settings](https://id.8westit.com/ai-settings.php). The same setup is offered during MSP onboarding with a Skip option. Managed customer onboarding never requests an AI key. The provider bills the MSP's account; ordinary Milepost workflows remain available without AI.

This component is a coordinated release candidate. Its source merge does not establish production activation.

## Authority and approvals

Milepost resolves the current tenant through the fixed, signed ID service before and after inference. Disabled, skipped, unavailable, unsigned and mismatched tenant responses refuse AI. There is no external-MSP fallback to the internal house credential. The internal route requires a signed `internal_legacy` response and operator-reviewed matching canonical and local tenant IDs.

Explicit activation supplies the basic assistant approval for a new MSP with readable, empty approval history. A later provider/model/effort activation can carry forward the latest positive assistant decision only when its fingerprint can be reproduced from the current non-provider behavior and a reviewed prior catalog selection. The exact known legacy fingerprint is supported. Rejections, malformed or ambiguous records, unreadable storage, unknown custom models, and changed system/diagnostic prompts, workflow scripts or script types remain blocked. Activation creates no approval-decision rows. Key rotation preserves an otherwise unchanged approval.

Actor, sponsor, per-script, dangerous-action and current device-policy checks remain required at execution. This component does not grant desktop consent or install an endpoint agent.

## Release prerequisites

1. Integrate the reviewed ID schema, encrypted credential store and signed resolver. Prepare the exact canonical/local mappings and independent per-application HMAC secrets through the authorized release process.
2. Record and enable the verified internal binding before enabling tenant resolution, so existing internal AI retains its explicitly authorized route.
3. Install the integrated Milepost device/desktop/AI candidate after its combined checks pass. Set the protected `tenant_ai` configuration from `portal/config/config.sample.php`; defaults are disabled and contain no secrets.
4. Verify each new workspace's signed onboarding receipt includes `tenant_ai.contract=1` and its committed local tenant key. ID verifies the canonical manifest hash and current MSP owner before accepting that binding. An existing workspace needs operator review; a display name or email match is insufficient.
5. Verify the real user path on the actual release before declaring activation. Roll back source, adapter configuration and routing together under the existing release lock; turning resolution off alone disables AI.

The exact shared source and per-file hashes are in [tenant-ai-vendor-manifest.json](tenant-ai-vendor-manifest.json). The shared contract covers the five-model allowlist, standard-tier estimates, output and input limits, media counting, receipt handling and provider transports. This release accepts API keys. Any future subscription connection requires an approved provider integration; consumer OAuth-token copying or reuse of a Codex login is unsupported. [OpenAI's ChatGPT plan-usage documentation](https://developers.openai.com/siwc/token-sharing-open-source) describes open-source/local applications and a separate interest path for paid or remotely hosted applications.

## Validation

The fixed-host TLS fixture at `portal/tests/fixtures/tenant_ai_id_server.py` uses only synthetic credentials in an isolated network. On the device-policy component `de3a0dcb133e6925239d49314498dbf13b43973f` with this AI component overlaid, `portal/tests/westy_fresh_msp_mysql_test.php` passed 56 real MySQL activation/intake/delivery assertions. It covers positive provider/model/effort changes and exact legacy transitions, negative provenance and non-provider changes, explicit rejection, disabled routing, key rotation, unavailable approval storage, and zero fabricated decision rows. No paid provider call is made. The coordinator must still validate the final combined device/desktop/AI candidate.
