# Approval Flow Redesign — the Phase 4A gate gets a human surface

**Status: redesign spec for founder review (2026-07-28), founder-mandated.** Verbatim mandate, same day:
*"This is unusable and WAY too hard to implement. The wording is for Ai bots and no human will ever
understand this workflow. You need to redo it."* Supersedes UX backlog #8/#9 (they fold into this as
slices UX-1/UX-2). **Recording this spec approves nothing and changes nothing.**

## 1. The evidence (R1's honest finding, 2026-07-28)

The first real human exercise of the approval gate, by the founder, on a dogfood schedule:

- The gate **machinery** passed everywhere: version-bound fingerprints recorded correctly, states
  computed fail-closed, the On-toggle refused atomically with BOTH approvals required, dispatcher
  re-checks approval before every run, decisions append-only and audited.
- The gate **surface** failed the human: approving one "run my script every 15 min" intent required
  finding three subjects in a wall of 24 cards, opening a "Review & decide" disclosure per subject,
  and **typing the exact phrase `APPROVE CURRENT REVISION`** per decision — behind single-use review
  tokens that expire while the page sits open. The schedule approval never landed despite the button
  rendering; the operator found the refusal banner twice and could not locate the subject row it
  referred to.
- Verdict: R1's machinery proof is GREEN; R1's human proof is RED. The redo below is the fix; the
  semantics of the gate do not move.

## 2. What does NOT change (non-negotiable)

Version-bound fingerprints; append-only decisions; the atomic guarded enable (approve-check + enable
under one lock); dispatcher re-checks; fail-closed default; audit lines for every decision; type-to-
confirm retained for **REJECT** and for enabling **high-risk** scripts. The redesign is the operator
surface only — pages, copy, flow. Not schema, not the dispatcher, not the master switches.

## 3. The redesign

### 3.1 One intent = one screen

"Run a script on a schedule" becomes one checklist on **one** screen:

1. Pick script + device + interval (the existing schedule form, unchanged).
2. The same screen shows the required approvals as a plain checklist, each with its own inline
   **Approve** button — no page change, no hunting:
   - ☐ **The script itself** — *"Diagnostics — Pending reboot check", version 1*
   - ☐ **This schedule** — *"every 15 min on 8WV-FRANKIE"*
3. When every box is checked, the **Turn on** control unlocks *on that same screen*.

Two recorded decisions remain two recorded decisions server-side (append-only, fingerprint-bound);
only the clicks collapse.

### 3.2 Plain language, mandatory vocabulary

Operator-facing copy uses these and only these states:

| Internal state (unchanged) | Human label |
|---|---|
| unreviewed | **Waiting for your OK** |
| approved (current revision) | **Approved — this exact version** |
| stale | **Changed since you approved it — needs your OK again** |
| rejected | **Blocked by you** |
| storage unavailable | **Approval system unreachable — everything is treated as off** |
| effective: schedule approved, script not | **Blocked: the script still needs your OK** |

Banned from operator copy: "unreviewed", "stale", "production-approved at the current revision",
"approval status unavailable", "effective prerequisite". Governance rationale moves behind a
"why does this exist?" disclosure per page (the legal-grade text lives there, not in the way).

### 3.3 Confirmation proportional to consequence

**Founder decision, 2026-07-29: remove type-to-confirm from every Approve, at every risk level.**
Frankie's words: "we have to remove the 'Type exact phrase' guard. Its too much." Approving your
own platform's work should never be a typing test.

- **Approve** (any risk): one click. CSRF + fresh review token per render; a failed attempt
  re-renders with a fresh token instead of a dead end. **No typed phrase, no exceptions.**
  For high-risk scripts the proportionality moves to *what you see before the click*: the script
  body, target scope, and risk badge render directly above the button (they already do — the
  redesign makes the checklist force a scroll past them), plus a plain-language consequence line
  on the button itself ("Approving lets this run on 1 device").
- **Reject**: type-to-confirm stays — this is the one remaining speed bump. Reject is the
  destructive direction (it blocks running schedules mid-cycle), so it keeps the typed phrase
  `REJECT CURRENT REVISION`. Flagged revertible: if the founder objects in review, this falls
  back to one click too.
- Review tokens stop expiring into silent failure: while the page is open, the token refreshes via
  the normal page lifecycle; an expired token produces an inline retry, never a lost click.

### 3.4 Every refusal points at its fix (backlog #8, folded in)

The On-toggle refusal banner deep-links to the exact checklist row that is missing (script or
schedule), not just "the Automation Approvals page". Every unapproved row in the Automatic Fixes
lists carries an inline "Review & approve" shortcut. The readiness panel names the specific items
("Schedule 'Test' — waiting for your OK"), not only counts.

## 4. Slices (bounded, ships in order, each behind the usual guards)

- **UX-1 — the Approvals page becomes the checklist.** §3.1 layout on `automation_approvals.php`
  (subject sections unchanged underneath), §3.2 label map, §3.3 confirmation rules. The 4A repo
  guards pin exact strings on this page — each slice updates guards + docs together, per house
  precedent (guard renegotiation is part of the slice, not an afterthought).
- **UX-2 — the Automatic Fixes hub points at fixes.** §3.4 banner deep-links + row shortcuts +
  schedule create→approve→enable on one screen; readiness panel names items.
- **UX-3 — copy sweep everywhere else** the 4A surface touches (Safety review, readiness panels on
  other pages, Policies). Same label map, same disclosure pattern.

Each slice: plain-PHP + `app.css`/`app.js` only, `MP_ASSET_VER` bump, mobile-UX guard green, hermetic
suites for any new pure label-map helper (the label map itself is a pure function — testable).

## 5. Acceptance

The founder (or Mary) completes "script → schedule → approve → enable → run" **without documentation,
in under two minutes, with zero refusals-that-don't-say-why.** That is the bar the 2026-07-28 attempt
set, and the only bar that matters.
