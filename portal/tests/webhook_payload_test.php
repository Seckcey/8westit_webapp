<?php
/**
 * Phase 2.2 — webhook payload builders: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/webhook_payload_test.php
 *
 * lib/webhook_payloads.php is pure, so this proves the Teams Adaptive Card envelope shape and
 * that alert text can never inject card structure (everything flows through json_encode).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/webhook_payloads.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Envelope shape. ─────────────────────────────────────────────────────────────────────── */
$json = mp_teams_webhook_payload('[Milepost CRITICAL] PC-01 — CPU 99%', "A Milepost alert was opened.\nDevice: PC-01");
$d = json_decode($json, true);
t('A: valid JSON', is_array($d));
t('A: message envelope', ($d['type'] ?? '') === 'message');
$att = $d['attachments'][0] ?? [];
t('A: adaptive-card attachment', ($att['contentType'] ?? '') === 'application/vnd.microsoft.card.adaptive');
$card = $att['content'] ?? [];
t('A: AdaptiveCard 1.4', ($card['type'] ?? '') === 'AdaptiveCard' && ($card['version'] ?? '') === '1.4');
$blocks = $card['body'] ?? [];
t('A: two wrapped TextBlocks (subject bold, then body)',
    count($blocks) === 2
    && $blocks[0]['type'] === 'TextBlock' && $blocks[0]['weight'] === 'Bolder' && $blocks[0]['wrap'] === true
    && $blocks[1]['type'] === 'TextBlock' && $blocks[1]['wrap'] === true);
t('A: subject and body arrive verbatim',
    $blocks[0]['text'] === '[Milepost CRITICAL] PC-01 — CPU 99%'
    && $blocks[1]['text'] === "A Milepost alert was opened.\nDevice: PC-01");

/* ── B. Injection safety: hostile alert text stays DATA, never structure. ───────────────────── */
$hostile = '"}]},{"type":"Action.OpenUrl","url":"https://evil.example/"}';
$d2 = json_decode(mp_teams_webhook_payload($hostile, $hostile), true);
t('B: hostile text round-trips as the literal text block', $d2['attachments'][0]['content']['body'][0]['text'] === $hostile);
t('B: no extra attachments or actions appear', count($d2['attachments']) === 1 && !isset($d2['attachments'][0]['content']['actions']));
t('B: still exactly two body blocks', count($d2['attachments'][0]['content']['body']) === 2);

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.2 WEBHOOK-PAYLOAD TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.2 WEBHOOK-PAYLOAD TESTS PASSED: all $PASS checks passed.\n";
exit(0);
