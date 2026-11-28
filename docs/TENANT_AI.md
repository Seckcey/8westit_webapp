# MSP-owned Westy AI

MSP owners and administrators choose their provider, model and effort, then test and activate their own API key or their own subscription in [8 West ID AI settings](https://id.8westit.com/ai-settings.php). The provider can be OpenAI, Anthropic (Claude), xAI (Grok) or Google (Gemini). The same setup is offered during MSP onboarding with a Skip option. Managed customer onboarding never requests an AI key. The provider bills the MSP's account; ordinary Milepost workflows remain available without AI.

This component is a coordinated release candidate. Its source merge does not establish production activation.

## Authority and approvals

Milepost resolves the current tenant through the fixed, signed ID service before and after inference. Disabled, skipped, unavailable, unsigned and mismatched tenant responses refuse AI. There is no external-MSP fallback to the internal house credential. The internal route requires a signed `internal_legacy` response and operator-reviewed matching canonical and local tenant IDs.

Explicit activation supplies the basic assistant approval for a new MSP with readable, empty approval history. A later provider/model/effort activation can carry forward the latest positive assistant decision only when its fingerprint can be reproduced from the current non-provider behavior and a reviewed prior catalog selection. The exact known legacy fingerprint is supported. Rejections, malformed or ambiguous records, unreadable storage, unknown custom models, and changed system/diagnostic prompts, workflow scripts or script types remain blocked. Both rules apply only while the current model is in the reviewed catalog: when a version 2 answer names any other model, activation does not approve the assistant and no earlier decision carries forward, so a Milepost administrator approves it on that model in Automation → Approvals (see "Assistant approval" below). Activation creates no approval-decision rows. An MSP using only the base model keeps its approval through an otherwise identical key rotation.

## Models by role

The L1 technician, Assistant chat, diagnostics and Automation Assistant use the MSP's base model. An MSP can choose a separate pre-execution reviewer in ID. Milepost sends the signed `reviewer` role when selecting that model, resolving its key and checking the result. An override must use a different provider family from the base. A conflicting or changed selection makes the review unavailable. A refusal still stops the action. The driver audit names the reviewer provider, model and family relationship.

With no reviewer override, ID returns the base selection for this role. The signed internal legacy tenant continues using its existing reviewer and sends no role to ID. A separate Supervisor override enables the advisory sample described in [AI staff Supervisor](AI_SUPERVISOR.md). The Billing Clerk has no model.

While an override is active, the current Assistant approval also binds ID's routing revision. A role edit invalidates the previous configuration's fingerprint. Removing the last override restores the original base material. Each saved alert approval binds the revision separately, including when that last override is removed.

Actor, sponsor, per-script, dangerous-action and current device-policy checks remain required at execution. This component does not grant desktop consent or install an endpoint agent.

## Release prerequisites

1. Integrate the reviewed ID schema, encrypted credential store and signed resolver. Prepare the exact canonical/local mappings and independent per-application HMAC secrets through the authorized release process.
2. Record and enable the verified internal binding before enabling tenant resolution, so existing internal AI retains its explicitly authorized route.
3. Install the integrated Milepost device/desktop/AI candidate after its combined checks pass. Set the protected `tenant_ai` configuration from `portal/config/config.sample.php`; defaults are disabled and contain no secrets.
4. Verify each new workspace's signed onboarding receipt includes `tenant_ai.contract=1` and its committed local tenant key. ID verifies the canonical manifest hash and current MSP owner before accepting that binding. An existing workspace needs operator review; a display name or email match is insufficient.
5. Verify the real user path on the actual release before declaring activation. Roll back source, adapter configuration and routing together under the existing release lock; turning resolution off alone disables AI.

Milepost vendors the reviewed Westy contract, signed client, provider adapter and subscription-runner transport (`tenant_ai_runner.php`, which the provider adapter requires). The shared contract covers the reviewed model catalog, standard-tier estimates, output and input limits, media counting, receipt handling and provider transports. The upstream contract includes the Sol model and corrected Sonnet cache rate previously maintained as a local patch. The local and upstream file hashes now agree. Release integration replaces the temporary Westy commit marker with the upstream merge SHA. [Vendor manifest](tenant-ai-vendor-manifest.json)

## Four labs, API key or subscription (answer version 2)

The vendored client is Westy `59ceac181a7f2bdfdc12c9587e6b6d9df6c0a107`. The signed request Milepost sends is unchanged. 8 West ID still answers in version 1 for an OpenAI or Anthropic API key on one of the six frozen catalog models, and Milepost handles that answer exactly as before. Any other selection arrives as a version 2 answer, which Milepost now accepts:

| Provider id | Lab | With an API key | With a subscription |
| --- | --- | --- | --- |
| `openai` | OpenAI | Responses API | ChatGPT plan, through the runner |
| `anthropic` | Anthropic (Claude) | Messages API | Claude plan, through the runner |
| `xai` | xAI (Grok) | Responses API at `api.x.ai` | SuperGrok or X Premium plan, through the runner |
| `google` | Google (Gemini) | Gemini Developer API `generateContent` | Google AI plan, through the runner |

A version 2 answer names its auth mode (`api_key` or `subscription`) and carries the model's own description (`model_info`: label, efforts, limits, capabilities and rates), so the model can be any one the lab lists. Milepost no longer needs the model to be in its built-in catalog for a version 2 answer. A version 1 answer is still checked against the frozen catalog.

**Subscriptions and the runner.** A subscription turn is not sent to a lab. It goes to the internal subscription runner, which drives the lab's own command-line client for that MSP's signed-in plan. 8 West ID gives Milepost only an opaque connection reference, which is a credential: it is resolved just before dispatch, sent only to the runner, and never logged, shown or stored. The runner's address and Milepost's runner secret come only from Milepost's own protected configuration:

```php
'tenant_ai' => [
    // ...
    'runner' => ['url'=>'unix:/run/8west-subscription-runner/runner.sock', 'app'=>'milepost', 'secret'=>'<64 hex>'],
],
```

`tenant_ai.runner` is absent by default. Without it (or with a malformed one) a subscription selection **needs setup**: `ai_enabled()` and `ai_tenant_readiness()` report not ready, `ai_provider_complete()` returns `reason: needs_setup` with nothing sent, and unattended AI work does not start. Milepost never falls back to another provider, to an API key or to the house credential. Tenants on an API key are not affected by whether a runner is configured.

**What the host changed.** `ai_resolve_selection()` adds `_tenant_ai_auth` and `_tenant_ai_model_info` to a version 2 selection (neither is a credential); a version 1 selection has exactly the fields it had. `ai_provider_complete()` refuses a selection whose auth mode differs from the signed answer, passes the runner configuration to the shared client, cuts the output allowance to the model's own limit, and adds `auth` to a version 2 receipt. The model picker and the approvals page name all four labs.

**Cost and AI staff spend.** With an API key, cost is computed from the rates in the signed answer. An API key is priceable only when that answer signs an input rate and an output rate above zero. When 8 West ID sends no rates, or a zero input or output rate, the cost of a call is unknown (`null`, never 0), and AI staff work on that model is refused with `ai_spend_unavailable` before any hold or call: the shared SDK would hold the highest reviewed rate of any provider, which a dearer model exceeds while its real cost never reaches the ledger, so a spending limit would not bind. A person's own Assistant request on such a model still runs; it has no spend ledger. A hold that is allowed is still marked an estimate, not a bound, in two cases: `estimated_rates` (8 West ID signed an estimated price) and `xai_reasoning` (every xAI model that may reason, because xAI can bill reasoning beyond its output limit). The hold prices input at the dearest signed input rate, cached reads included, and output at the model's own output limit when that is smaller than the configured allowance. `ai_staff_reserve_amount()` returns `estimate` and `estimate_reasons` for a version 2 selection, and `ai_staff_complete()` returns them with the receipt as `spend_hold` (`micro_usd`, `estimate`, `estimate_reasons`). The ledger has no column for them and still records only the amount. Only a subscription has no per-token charge: its hold is 0, a turn with reported usage settles at cost 0 with its tokens recorded, and a turn with no reported usage stays unknown. Spending limits therefore do not stop subscription turns; the plan's own limit does, and it is reported as an unavailable provider. A zero hold is refused for anything but a signed version 2 subscription, and a subscription holds nothing else.

**Assistant approval.** The approval fingerprint binds provider, model and effort. For a version 2 answer it also binds the auth mode, because a subscription runs the model inside the lab's own client; a version 1 fingerprint has no such field and is byte-identical to the one it always was. An approval is in force without a new review in exactly these cases:

- A decision recorded for the exact current fingerprint.
- No approval history at all, an active connection, and a current model in the reviewed catalog: activation supplies the basic approval.
- The latest decision is an approval, the current model is in the reviewed catalog, and that decision's fingerprint can be reproduced from the current prompts, workflows and script types with a reviewed-catalog model (or the exact known legacy fingerprint) on the same auth mode. A version 1 or legacy approval counts as an API key.

A review in Automation → Approvals is required in every other case, in particular: the connection now names a model outside the reviewed catalog (with or without history; the approvals page says so); the latest approval was itself made on a model outside the catalog and the model changed; the same or another model moved between an API key and a subscription; or the latest decision is a rejection. An administrator can approve the assistant on any model; that approval covers that exact configuration only.

**Limits to know.** A subscription turn takes no PDF and is not streamed. The runner refuses a JSON schema that uses `pattern` and some other keywords. Gemini models before 3 refuse a schema together with functions. xAI and Gemini adapters follow the labs' published shapes and have not been run against a real key from Milepost.

## Reviewed catalog update — October 8, 2026

The additional provider API choice is `openai` / `gpt-6.1-sol`, with the documented `low`, `medium`, `high`, `xhigh`, `max` reasoning values. [OpenAI's API model page](https://developers.openai.com/api/docs/models/gpt-6.1-sol) confirms Responses function calling, streaming, structured output and image input. Westy retains its typed-function adapter, standard tier, 200,000 input / 16,000 output bounds and existing provider policies. Codex model/effort labels are not used to infer API support.

Standard estimates per million tokens are $2 input, $0.10 cached input, $2.50 cache writes and $10 output, verified from that official page. Sol 6.1 costs more per token than [Luna](https://developers.openai.com/api/docs/models/gpt-6-luna) and less than [Astra](https://developers.openai.com/api/docs/models/gpt-6-astra). Provider billing, account access and successful inference are separate evidence; this source work made no provider requests.

[Anthropic's pricing](https://platform.claude.com/docs/en/about-claude/pricing) also corrects Sonnet 5.5 cache reads from the old $0.20 estimate to $0.10 per million tokens (5% of its input rate). Other existing model rates/defaults/efforts are unchanged; this estimate correction does not alter approval material.

Company-wide provider credentials, model/effort and costs stay in the eligible MSP's admin-only ID settings. Milepost's existing admin-only Westy settings link remains; ordinary-user settings gain no company-wide selector. ID's companion patch provides explicit cached account discovery through the providers' model-list APIs. Discovery intersects exact IDs with reviewed capabilities/prices, labels unavailable or retired choices, and never selects or activates a replacement. Unknown releases/aliases need source review. Failure preserves reviewed choices and recent known-good discovery; explicit connection testing and activation remain required. No automatic background refresh is added.

The credential compatibility catalog remains `2026-10-04.1`. The reviewed contract edition is `2026-11-20.1`. An MSP with no role overrides retains its existing base selection and Assistant approval fingerprint, including a GPT-6 Luna connection at low effort and revision 4.

Release the matching catalog to every enabled consumer, including Safeharbor, before exposing the new selection in ID. Other consumers, including the Go adapter, need an explicit compatibility check and their own owner handoff. Older consumers reject this new model. These PRs are next-release source work; they do not establish a production deployment, account entitlement or user acceptance.

## Validation

`php portal/tests/tenant_ai_catalog_test.php` tests selection, rates, request bodies, signed tenant isolation and approval fingerprints with synthetic data. `node --test tests/repo/tenant_ai_catalog.test.js` also hashes each vendored file after normalizing CRLF to LF, checks both manifest hash lists agree and rejects a local patch. It changes one byte in a temporary copy of each file to prove the check detects drift. `php portal/tests/ai_role_models_test.php` exercises role-bound requests and spend using signed synthetic replies and SQLite. `php portal/tests/tenant_ai_v2_test.php` covers version 2 in the host with the same kind of fixtures: an xAI and a Gemini API-key answer accepted and sent to the right route, a subscription answer with no runner (or a malformed one) reporting `needs_setup` with nothing sent, a subscription turn sent to the runner with Milepost's own settings, zero-cost and unknown-usage receipts, estimate holds, and a version 1 selection, call, receipt and hold unchanged. It also covers AI staff holds (refused for unknown and zero rates, allowed and marked for estimated rates and xAI reasoning, a cached-input rate above the input rate, a smaller output limit, no charge only for a subscription), reviewer and Supervisor overrides on xAI, Gemini and a subscription with the same-lab refusal, and Assistant approval on version 2 answers: activation and carry-forward on a reviewed model, a review required for a model outside the catalog and after a switch between an API key and a subscription, and version 1 fingerprints pinned to the values `origin/main` computes.

The fixed-host TLS fixture at `portal/tests/fixtures/tenant_ai_id_server.py` uses only synthetic credentials in an isolated network. On the device-policy component `de3a0dcb133e6925239d49314498dbf13b43973f` with this AI component overlaid, `portal/tests/westy_fresh_msp_mysql_test.php` passed 56 real MySQL activation/intake/delivery assertions. It covers positive provider/model/effort changes and exact legacy transitions, negative provenance and non-provider changes, explicit rejection, disabled routing, key rotation, unavailable approval storage, and zero fabricated decision rows. No paid provider call is made. The coordinator must still validate the final combined device/desktop/AI candidate.
