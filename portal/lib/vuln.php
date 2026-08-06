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
 * Build the (at most one) os_updates finding from a decoded agent_patch_status row.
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
        if (!is_string($classification) || !in_array($classification, $allowedClassifications, true)) {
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
