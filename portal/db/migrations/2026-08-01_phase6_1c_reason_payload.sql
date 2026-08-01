-- Phase 6.1c i4 (drill take-five repair, 2026-08-01): the operator's reason must RIDE THE JOB.
--
-- The original 6.1c seed left payload_tmpl EMPTY ("the reason lives in tool_invocations.params_json
-- only"). Take-five exposed the cost: the agent's local audit line — the first thing you read on the
-- host itself — said "Reason: (none given)" even though the operator typed one, because ParseReason
-- reads {"reason": ...} from the JOB PAYLOAD and the job carried nothing. The governance ledger keeps
-- its copy in params_json regardless; this puts the same ≤200-char, strictly-validated string on the
-- wire as inert audit text. The payload still carries NO firewall instructions — the agent's §9 pin
-- (payloads are reason-text only) is unchanged, and tool_escape now JSON-encodes for these two job
-- types so a reason can never break the document.
--
-- Idempotent: a plain UPDATE of the two seeded rows.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

UPDATE tool_actions
   SET payload_tmpl = '{"reason":{{reason}}}'
 WHERE id IN ('host_isolate', 'host_isolate_lift');
