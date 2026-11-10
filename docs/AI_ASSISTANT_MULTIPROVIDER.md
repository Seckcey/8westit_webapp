# AI Automation Assistant — Multi-Provider (Claude / ChatGPT / Grok)

Adds provider choice to the existing AI-Assisted Scripting assistant: for each request an operator picks
**Provider → Model → Effort**, across **Claude (Anthropic)**, **ChatGPT (OpenAI)**, and **Grok (xAI)**.
Extends the existing `ai_provider_complete()` seam — no engine rewrite — and preserves every Phase-4 safety
rail. The generated script is **editable before it is saved** (the "edit scripts" integration point).

## What's new

- **Per-request selection.** The assistant page shows a Provider → Model → Effort cascade offering only the
  providers that actually have an API key configured. The selection is sent with each generate/analyze
  request and **re-validated server-side** (`ai_resolve_selection()`): a request can never choose an unknown
  provider, a model not in that provider's list, or an effort a model doesn't accept — anything invalid falls
  back deterministically to the configured default.
- **Three providers behind one dispatch.** `ai_provider_complete()` routes by the validated selection to
  `ai_anthropic_complete()` (Anthropic Messages API) or `ai_openai_style_complete()` (OpenAI + xAI, both
  OpenAI-compatible chat completions). Each provider is split into a **pure request-body builder** and a
  **pure response parser** so the request shape and error handling are unit-tested without a network call.
- **Editable generated script.** Admins get the generated script in an editable box; the edited text is
  exactly what "Save to script library" stores. (Saved scripts remain editable afterwards via the existing
  admin editor on the Scripts and fixes page.)
- **Config, not code, owns model IDs.** The built-in catalog seeds sensible models per provider, but
  `config.php` can override a provider's `default_model` and replace its `models[]` list — so drifting
  OpenAI/xAI model IDs are corrected without a code change.

## Provider / model / effort mapping

| Provider | API | Effort knob | Notes |
|---|---|---|---|
| Claude (Anthropic) | `api.anthropic.com/v1/messages` | `output_config.effort` (low/medium/high/xhigh/max) | Adaptive thinking; Haiku 4.5 takes no effort. No temperature/top_p/top_k (they 400 on Opus). |
| ChatGPT (OpenAI) | `api.openai.com/v1/chat/completions` | `reasoning_effort` (minimal/low/medium/high) | Reasoning models require `max_completion_tokens`. Strict `json_schema` response format. |
| Grok (xAI) | `api.x.ai/v1/chat/completions` | `reasoning_effort` (grok-3-mini only) | OpenAI-compatible; uses `max_tokens`. grok-4/grok-3 reason without an effort knob. |

An effort a model doesn't expose is simply omitted from the request (not forced).

## Safety rails — unchanged

- **DEFAULT-OFF kill-switch.** The assistant is dark until `ai.enabled` is true **and** at least one provider
  has a key. Flipping it on is a release (server-side `config.php` edit), founder-approved.
- **Keys are server-side only.** API keys live in `config.php`, are read only on the server, and are never
  sent to the browser — the page ships only the non-secret catalog (labels/models/efforts).
- **Nothing auto-runs.** Generate/analyze only ever return text/structured data. Saving an AI script creates
  a library row with `generated_by_ai=1`, `ai_review_status='pending'`, `review_required=1` — never approved,
  never enabled, never dispatched. Manual run / schedule / automation stay behind their existing gates.
- **No fabrication.** A refusal, truncation, API error, or non-JSON output returns a clear error, never
  invented output. Per-user rate limiting (generate+analyze) is unchanged.
- **Access unchanged.** Generate/analyze: internal staff (admin+tech); save: admin only; future
  client/customer roles denied.

## Tests

- `portal/tests/ai_multiprovider_test.php` — hermetic (DB-free): catalog, selection validation/fallback,
  per-provider key/readiness/enablement (incl. Anthropic top-level-key back-compat and config model
  override), the pure request-body builders (effort omitted when unsupported; OpenAI `max_completion_tokens`
  vs xAI `max_tokens`; strict json_schema; no temperature/top_p on Anthropic), the pure response parsers
  (refusal / truncation / API error / non-JSON), and a no-key-leak assertion over every built body.
- `tests/repo/ai_multiprovider.test.js` — runs the PHP test in CI and pins the invariants: three-provider
  dispatch, server-side selection validation, keys never rendered into the page, and this doc's honesty.
