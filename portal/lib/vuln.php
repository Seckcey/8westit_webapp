<?php
declare(strict_types=1);
/**
 * PHASE 6.2a — VULNERABILITY / USB VISIBILITY — pure findings core (DB-free, no I/O).
 *
 * This file is intentionally PURE: no `require`, no `db()`, no `cfg()`, nothing that touches
 * bootstrap.php. Task 2 will add a render function elsewhere that pulls in bootstrap/db — this
 * file must stay safe to `require` in a hermetic test with zero side effects.
 *
 * House rule (honest blanks): when a match is not confident (unknown app, unparseable version,
 * no scan), return NO finding. Never fabricate a reassuring zero.
 */

/**
 * The fixed label every finding in this slice carries. Every finding array in this module MUST
 * carry `label === vuln_evidence_label()` — these are evidence for a human to review, not a
 * pass/fail scan verdict.
 */
function vuln_evidence_label(): string
{
    return 'Evidence for review — not a scan result';
}

/**
 * Classifications that count as security evidence. "Definition Updates" (AV signature churn) is
 * deliberately EXCLUDED — it changes daily and is not evidence of an unpatched vulnerability.
 */
function vuln_security_update_classifications(): array
{
    return ['Security Updates', 'Critical Updates'];
}

/**
 * True when $classificationField carries at least one token (split on ',', trimmed,
 * case/space-insensitive) matching an entry of $allowed.
 *
 * WHY THIS EXISTS: the producer (agent/EightWestAgent/PatchManager.cs) builds this field by
 * joining ALL of a Windows Update's WUA categories with commas — e.g.
 * "Security Updates,SQL Server Feature Pack" or ".NET 8.0,Security Updates" — so the field is
 * routinely multi-valued, not a single classification name. Strict equality against the whole
 * string therefore silently dropped most real security updates (a systematic undercount). This
 * helper is deliberately NOT a substring test over the whole field: a naive `strpos($field,
 * 'Security') !== false` would wrongly re-admit "Definition Updates,Windows Security platform",
 * where "Security" is only part of the *product* name "Windows Security platform" — Definition
 * Updates (AV signature churn) must stay excluded (see vuln_security_update_classifications()).
 * Tokenizing avoids that: each comma-separated piece is compared as a whole token, so a
 * classification word appearing only inside another token's product name never matches.
 *
 * Pure — no I/O.
 *
 * @param array<int,string> $allowed
 */
function vuln_classification_matches(string $classificationField, array $allowed): bool
{
    if ($classificationField === '') {
        return false;
    }
    $normalizedAllowed = [];
    foreach ($allowed as $a) {
        $normalizedAllowed[] = strtolower(preg_replace('/\s+/', ' ', trim((string) $a)) ?? '');
    }
    foreach (explode(',', $classificationField) as $token) {
        $normalizedToken = strtolower(preg_replace('/\s+/', ' ', trim($token)) ?? '');
        if ($normalizedToken === '') {
            continue;
        }
        if (in_array($normalizedToken, $normalizedAllowed, true)) {
            return true;
        }
    }
    return false;
}

/**
 * Build the (at most one) os_updates finding from a decoded agent_patch_status row.
 *
 * KNOWN LIMITATION (not fixed here — see portal/lib/patch.php:41): patch_upsert_status() stores
 * this field via `mb_substr($v, 0, 64)`. A long WUA category join can be truncated past 64 chars
 * and lose its classification token entirely (e.g. a Security Updates token pushed off the end
 * by a long product-name category). When that happens this function silently undercounts and has
 * no way to detect it — the token is simply gone from the stored string. Widening the column is a
 * schema migration and is out of scope for this fix.
 *
 * @param array{last_scan_at?:mixed,pending_json?:mixed}|null $patchStatus
 * @param DateTimeImmutable $now
 * @return array<int,array<string,mixed>>
 */
function vuln_security_update_findings(?array $patchStatus, DateTimeImmutable $now): array
{
    if ($patchStatus === null) {
        return [];
    }

    $lastScanAt = $patchStatus['last_scan_at'] ?? null;
    if (!is_string($lastScanAt) || $lastScanAt === '') {
        return [];
    }

    try {
        $scanAt = new DateTimeImmutable($lastScanAt);
    } catch (Exception $e) {
        return [];
    }

    $pending = $patchStatus['pending_json'] ?? null;
    if (!is_array($pending)) {
        return [];
    }

    $allowedClassifications = vuln_security_update_classifications();
    $items = [];
    $critical = 0;

    foreach ($pending as $item) {
        if (!is_array($item)) {
            continue;
        }
        $classification = $item['classification'] ?? null;
        if (!is_string($classification) || !vuln_classification_matches($classification, $allowedClassifications)) {
            continue;
        }
        $kb = $item['kb'] ?? null;
        $title = $item['title'] ?? null;
        $severity = $item['severity'] ?? null;
        $items[] = [
            'kb' => is_string($kb) ? $kb : null,
            'title' => is_string($title) ? $title : null,
            'severity' => is_string($severity) ? $severity : null,
        ];
        if (is_string($severity) && strcasecmp($severity, 'Critical') === 0) {
            $critical++;
        }
    }

    if (count($items) === 0) {
        return [];
    }

    $ageDays = (int) $scanAt->diff($now)->days;

    return [[
        'type' => 'os_updates',
        'security_pending' => count($items),
        'critical' => $critical,
        'oldest_scan_age_days' => $ageDays,
        'items' => $items,
        'label' => vuln_evidence_label(),
    ]];
}

/**
 * Code-defined curated catalog of commonly-exploited third-party software. Not exhaustive —
 * deliberately small and reviewed, since a false "up to date" is worse than an honest blank.
 *
 * IMPORTANT — the `fixed_version` values below are UNSOURCED PLACEHOLDERS. They were not pulled
 * from a vendor advisory or CVE feed; they exist only to shape the data structure for this slice.
 * Every entry therefore ships `verified => false`, and `vuln_curated_findings()` fails closed:
 * an entry with `verified` not exactly `true` can never produce a client-facing finding. An entry
 * may only be flipped to `verified => true` in a PR that cites the source (vendor advisory / CVE
 * feed URL) for its `fixed_version` and updates `as_of` to the date that source was checked.
 *
 * @return array<int,array{match_names:array<int,string>,display:string,fixed_version:string,as_of:string,note:string,verified:bool}>
 */
function vuln_curated_catalog(): array
{
    return [
        [
            'match_names' => ['Google Chrome'],
            'display' => 'Google Chrome',
            'fixed_version' => '126.0.6478.126',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published Chrome security fixes as of the as_of date.',
            'verified' => false,
        ],
        [
            'match_names' => ['Microsoft Edge'],
            'display' => 'Microsoft Edge',
            'fixed_version' => '126.0.2592.87',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published Edge (Chromium) security fixes as of the as_of date.',
            'verified' => false,
        ],
        [
            'match_names' => ['Mozilla Firefox', 'Firefox'],
            'display' => 'Mozilla Firefox',
            'fixed_version' => '128.0',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published Firefox security fixes as of the as_of date.',
            'verified' => false,
        ],
        [
            'match_names' => ['7-Zip'],
            'display' => '7-Zip',
            'fixed_version' => '24.7',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published 7-Zip security fixes as of the as_of date.',
            'verified' => false,
        ],
        [
            'match_names' => ['Java 8', 'Java(TM) 8', 'Java SE 8'],
            'display' => 'Java 8',
            'fixed_version' => '8.0.4110.0',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published Java 8 security fixes as of the as_of date.',
            'verified' => false,
        ],
        [
            'match_names' => ['Adobe Acrobat Reader', 'Adobe Reader'],
            'display' => 'Adobe Acrobat Reader',
            'fixed_version' => '24.002.20991',
            'as_of' => '2026-08-06',
            'note' => 'Versions below this are missing published Adobe Reader security fixes as of the as_of date.',
            'verified' => false,
        ],
    ];
}

/**
 * Normalize a raw version string to a dotted-numeric string usable with version_compare(), or
 * null if the string does not parse as a version (honest blank, never guessed).
 */
function vuln_normalize_version(string $raw): ?string
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    // Must be composed solely of digits and dots, at least one digit, no empty segments.
    if (!preg_match('/^\d+(\.\d+)*$/', $trimmed)) {
        return null;
    }
    return $trimmed;
}

/**
 * Build curated-software findings by matching an inventory software list against the curated
 * catalog. Exact-prefix name match AND a parseable version are both REQUIRED; anything short of
 * that is an honest blank (no finding), never a fabricated result.
 *
 * @param array<int,array{name?:mixed,version?:mixed,publisher?:mixed}> $software
 * @param array<int,array{match_names:array<int,string>,display:string,fixed_version:string,as_of:string,note:string}> $catalog
 * @return array<int,array<string,mixed>>
 */
function vuln_curated_findings(array $software, array $catalog): array
{
    $findings = [];

    foreach ($software as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $name = $entry['name'] ?? null;
        $version = $entry['version'] ?? null;
        if (!is_string($name) || $name === '' || !is_string($version) || $version === '') {
            continue;
        }

        $catalogEntry = null;
        foreach ($catalog as $candidate) {
            foreach ($candidate['match_names'] as $matchName) {
                if (strpos($name, $matchName) === 0) {
                    $catalogEntry = $candidate;
                    break 2;
                }
            }
        }
        if ($catalogEntry === null) {
            continue;
        }
        // Fails closed: an unverified fixed_version can never produce a client-facing finding.
        if (($catalogEntry['verified'] ?? false) !== true) {
            continue;
        }

        $installedNormalized = vuln_normalize_version($version);
        if ($installedNormalized === null) {
            continue;
        }
        $fixedNormalized = vuln_normalize_version($catalogEntry['fixed_version']);
        if ($fixedNormalized === null) {
            continue;
        }

        if (version_compare($installedNormalized, $fixedNormalized, '>=')) {
            continue;
        }

        $findings[] = [
            'type' => 'curated_software',
            'display' => $catalogEntry['display'],
            'installed_version' => $version,
            'fixed_version' => $catalogEntry['fixed_version'],
            'as_of' => $catalogEntry['as_of'],
            'note' => $catalogEntry['note'],
            'label' => vuln_evidence_label(),
        ];
    }

    return $findings;
}

/**
 * Plural-aware phrasing for the usb_storage_present COUNT metric (not a boolean). 0 => "None
 * detected"; 1 => "1 device"; N => "N devices". Pure — no I/O.
 */
function vuln_usb_presence_text(int $count): string
{
    if ($count <= 0) {
        return 'None detected';
    }
    return $count === 1 ? '1 device' : $count . ' devices';
}

/* ════════════════════════════════════════════════════════════════════════════════════════
 * IMPURE RENDER LAYER — everything ABOVE this line stays pure (no require, no db()/cfg()/e()).
 * The hermetic pure suite (portal/tests/vuln_test.php) `require`s only this file with zero
 * bootstrap, so nothing above this line may assume db()/cfg()/e() exist. Below this line,
 * vuln_render_device_section() is allowed to call them because it is only ever CALLED from a
 * bootstrapped page (agent.php / agent_workspace.php) or from a test that first defines its
 * own shims for cfg()/db()/e() before calling it — never at require-time, so the pure suite's
 * plain `require_once` of this file continues to work unmodified.
 * ════════════════════════════════════════════════════════════════════════════════════════ */

/**
 * Render the device-page "Security posture" section. DEFAULT-OFF behind config.php
 * `vuln.enabled` — while the switch is absent or false, this renders nothing and never
 * queries the database. Every finding is evidence for a human to review
 * (`vuln_evidence_label()`), never a pass/fail scan verdict, and every rendered value goes
 * through `e()`. The USB-presence row is omitted entirely (never fabricated as "No") when no
 * `usb_storage_present` metric sample exists yet.
 *
 * @param int   $agentId
 * @param array $agentRow may optionally carry a pre-decoded 'software' list (the caller's
 *              already-loaded inventory) to avoid a redundant query; if absent, the inventory
 *              is queried directly.
 */
function vuln_render_device_section(int $agentId, array $agentRow): void
{
    // cfg() is a FLAT top-level lookup and REQUIRES a key: cfg(string $key, $default = null)
    // (lib/bootstrap.php). Calling cfg() with no argument throws ArgumentCountError — a fatal that
    // `??` cannot rescue, because the error is raised before the coalesce ever runs.
    if (!(cfg('vuln', [])['enabled'] ?? false)) {
        return;
    }

    // ── OS security updates: latest agent_patch_status row, decoded for the pure core. ──
    $patchRow = null;
    try {
        $st = db()->prepare('SELECT last_scan_at, pending_json FROM agent_patch_status WHERE agent_id = ?');
        $st->execute([$agentId]);
        $row = $st->fetch();
        if ($row) {
            $pending = json_decode((string)($row['pending_json'] ?? ''), true);
            $patchRow = [
                'last_scan_at' => $row['last_scan_at'],
                'pending_json' => is_array($pending) ? $pending : [],
            ];
        }
    } catch (Throwable $e) {
        $patchRow = null;
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $findings = vuln_security_update_findings($patchRow, $now);

    // ── Curated third-party software: reuse the caller's inventory if it supplied one. ──
    $software = [];
    if (isset($agentRow['software']) && is_array($agentRow['software'])) {
        $software = $agentRow['software'];
    } else {
        try {
            $inv = db()->prepare('SELECT data_json FROM inventory WHERE agent_id = ?');
            $inv->execute([$agentId]);
            $invRow = $inv->fetch();
            if ($invRow) {
                $decoded = json_decode((string)$invRow['data_json'], true);
                if (is_array($decoded) && is_array($decoded['software'] ?? null)) {
                    $software = $decoded['software'];
                }
            }
        } catch (Throwable $e) {
            $software = [];
        }
    }
    $findings = array_merge($findings, vuln_curated_findings($software, vuln_curated_catalog()));

    // ── USB storage presence: latest sample only; omit the row entirely if none exists yet. ──
    $usbRow = null;
    try {
        $st = db()->prepare(
            "SELECT value, sampled_at FROM agent_metric_samples
              WHERE agent_id = ? AND metric_key = 'usb_storage_present'
              ORDER BY sampled_at DESC LIMIT 1"
        );
        $st->execute([$agentId]);
        $usbRow = $st->fetch() ?: null;
    } catch (Throwable $e) {
        $usbRow = null;
    }

    ?>
<section class="card">
  <h3>Security posture</h3>
  <p class="muted small"><?= e(vuln_evidence_label()) ?></p>
  <?php if ($findings): ?>
    <table class="grid mini">
      <thead><tr><th>Type</th><th>Detail</th></tr></thead>
      <tbody>
      <?php foreach ($findings as $f): ?>
        <tr>
        <?php if (($f['type'] ?? '') === 'os_updates'): ?>
          <td>OS updates</td>
          <td class="muted small">
            <?= (int)$f['security_pending'] ?> security update<?= (int)$f['security_pending'] === 1 ? '' : 's' ?> pending
            (<?= (int)$f['critical'] ?> critical) &mdash; last scan <?= (int)$f['oldest_scan_age_days'] ?> day<?= (int)$f['oldest_scan_age_days'] === 1 ? '' : 's' ?> ago
          </td>
        <?php else: ?>
          <td><?= e((string)($f['display'] ?? 'Software')) ?></td>
          <td class="muted small">
            installed <?= e((string)($f['installed_version'] ?? '')) ?>, fixed in <?= e((string)($f['fixed_version'] ?? '')) ?>
            (as of <?= e((string)($f['as_of'] ?? '')) ?>)
          </td>
        <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="muted small">No findings from the current evidence.</p>
  <?php endif; ?>
  <?php if ($usbRow): ?>
    <dl class="kv">
      <dt>USB storage present</dt>
      <dd><?= e(vuln_usb_presence_text((int)$usbRow['value'])) ?> <span class="muted small">(<?= e((string)$usbRow['sampled_at']) ?>)</span></dd>
    </dl>
  <?php endif; ?>
</section>
    <?php
}
