<?php
/**
 * Public macOS agent installer endpoint (Phase 7, Slice 7.1b).
 *
 * Mirrors download.php's immutable-delivery philosophy for the Mac agent: the SHAREABLE one-liner carries
 * only a signed deployment-share token — never the raw enrollment key. The key and the binary are handed
 * out ONLY over a short-lived, ticket-authenticated sub-request, exactly like the Windows immutable path.
 *
 *   1. GET /mac-install.php?t=<share-token>                 (public; the client's one-liner pipes this to bash)
 *        → validates the token, re-checks the deployment row, issues a fresh install TICKET, and emits a
 *          bash installer script that embeds the ticket (NOT the key). Run as:
 *              curl -fsSL "https://<host>/mac-install.php?t=<token>" | sudo bash
 *
 *   2. GET /mac-install.php?bin=arm64|amd64                 (Authorization: Milepost-Install <ticket>)
 *        → streams the exact, unmodified universal-slice binary from APP_ROOT/installers/mac/.
 *
 *   3. GET /mac-install.php?key=1                           (Authorization: Milepost-Install <ticket>)
 *        → returns the raw enrollment key as text/plain, no-store. The key travels only in this
 *          ticket-authenticated response body — never in the shareable URL, the audit, or any log.
 *
 * The whole endpoint is behind the DEFAULT-OFF `mac_agent.enabled` kill-switch: while off, every mode
 * fails closed with a generic 404 (never revealing whether a deployment exists).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/tenancy.php';   // T-4: the enrollment-key resolvers
enforce_https();

/** Generic, existence-hiding failure. Identical text for disabled/unknown/expired — never leaks state. */
function mac_fail(int $code = 404): void
{
    http_response_code($code);
    exit('This install link is not valid or has been disabled.');
}

// ── Kill-switch (DEFAULT OFF). While off, the endpoint does not exist. ──────────────────────────────
$macCfg = cfg('mac_agent');
if (!is_array($macCfg) || empty($macCfg['enabled'])) { mac_fail(404); }

// Token security relies entirely on app_secret — fail closed if it is empty, too short, or the sample.
if (!id_app_secret_ok(cfg('app_secret', ''))) { mac_fail(404); }
$subkey = id_derive_subkey((string)cfg('app_secret', ''));

$baseUrl = rtrim((string)cfg('base_url', ''), '/');
if (!id_is_https_url($baseUrl)) { http_response_code(500); exit('Portal base URL is not configured for HTTPS.'); }

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));

/* ── Mode 2 + 3: ticket-authenticated binary / key. ─────────────────────────────────────────────── */
$wantBin = isset($_GET['bin']);
$wantKey = isset($_GET['key']);
if ($wantBin || $wantKey) {
    $ticket = id_extract_install_ticket($_SERVER);
    if ($ticket === null) { mac_fail(404); }
    $rowId = id_verify_install_ticket($subkey, $ticket, time());
    if ($rowId === null) { mac_fail(404); }

    // T-4: the registered resolver (key row named by the VERIFIED ticket). is_active/expiry stay
    // checked by id_row_is_valid() after the fetch, exactly as before.
    $dep = tenant_resolve_by('enrollment_key_id', $rowId);
    if (!id_row_is_valid($dep, time())) { mac_fail(404); }

    if ($wantBin) {
        $arch = (string)$_GET['bin'];
        if ($arch !== 'arm64' && $arch !== 'amd64') { mac_fail(404); }
        $path = APP_ROOT . '/installers/mac/milepost-agent-' . $arch;
        // realpath must stay inside installers/mac (defence in depth against traversal, though $arch is
        // already whitelisted to two literals).
        $real = realpath($path);
        $baseDir = realpath(APP_ROOT . '/installers/mac');
        if ($real === false || $baseDir === false || strpos($real, $baseDir) !== 0 || !is_file($real)) {
            http_response_code(503);
            exit('Agent binary is not available yet. (Admin: place milepost-agent-' . $arch . ' in installers/mac.)');
        }
        foreach (id_no_store_headers() as $h) { header($h); }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="milepost-agent"');
        header('Content-Length: ' . (string)filesize($real));
        readfile($real);
        exit;
    }

    // Mode 3: raw key, ticket-authenticated only.
    $key = (string)($dep['key_value'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $key)) { mac_fail(404); }
    foreach (id_no_store_headers() as $h) { header($h); }
    header('Content-Type: text/plain; charset=utf-8');
    echo $key;
    exit;
}

/* ── Mode 1: share token → emit the bash installer (with a fresh install ticket, never the key). ──── */
$rowId = id_verify_share_token($subkey, (string)($_GET['t'] ?? ''));
if ($rowId === null) { mac_fail(404); }

// T-4: the registered resolver (share-token row id; validity checked after the fetch, as before).
$dep = tenant_resolve_by('enrollment_key_id', $rowId);
if (!id_row_is_valid($dep, time())) { mac_fail(404); }

$ticket = id_make_install_ticket($subkey, (int)$dep['id'], $deliveryCfg['install_ticket_ttl_seconds'], time());

// Audit records the client only — never the key or the ticket.
audit(null, null, 'mac_agent_download', 'client=' . (string)($dep['client_name'] ?? ''));

// Values embedded below are safe: $baseUrl is a validated https URL from config; $ticket matches
// /^[A-Za-z0-9_.-]+$/ (id_make_install_ticket output). Neither can break out of the double-quoted shell
// assignments. The plist heredoc is a single-quoted ('PLIST') block so nothing inside it is expanded.
$plist = <<<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.8westit.agent</string>
    <key>ProgramArguments</key>
    <array>
        <string>/usr/local/bin/milepost-agent</string>
    </array>
    <key>RunAtLoad</key>
    <true/>
    <key>KeepAlive</key>
    <true/>
    <key>ThrottleInterval</key>
    <integer>30</integer>
    <key>StandardOutPath</key>
    <string>/Library/Logs/8WestIT/agent.log</string>
    <key>StandardErrorPath</key>
    <string>/Library/Logs/8WestIT/agent.log</string>
    <key>ProcessType</key>
    <string>Background</string>
</dict>
</plist>
PLIST;

$script = "#!/bin/bash\n"
    . "# Milepost macOS agent installer (Slice 7.1 — presence + inventory; no remote-in).\n"
    . "# Delivered by mac-install.php. The enrollment key is fetched over a short-lived, ticket-authed\n"
    . "# request and written only to a root-only config — it is never in this URL.\n"
    . "set -euo pipefail\n"
    . "\n"
    . "BASE=\"{$baseUrl}\"\n"
    . "TICKET=\"{$ticket}\"\n"
    . "LABEL=\"com.8westit.agent\"\n"
    . "BIN_DEST=\"/usr/local/bin/milepost-agent\"\n"
    . "SUPPORT_DIR=\"/Library/Application Support/8WestIT/Agent\"\n"
    . "LOG_DIR=\"/Library/Logs/8WestIT\"\n"
    . "PLIST_DEST=\"/Library/LaunchDaemons/\${LABEL}.plist\"\n"
    . "AUTH=\"Authorization: Milepost-Install \${TICKET}\"\n"
    . "\n"
    . "if [ \"\$(id -u)\" != \"0\" ]; then\n"
    . "  echo \"This installer must run as root. Re-run:\" >&2\n"
    . "  echo \"  curl -fsSL \\\"\${BASE}/mac-install.php?t=<token>\\\" | sudo bash\" >&2\n"
    . "  exit 1\n"
    . "fi\n"
    . "\n"
    . "case \"\$(uname -m)\" in\n"
    . "  arm64)  ARCH=arm64 ;;\n"
    . "  x86_64) ARCH=amd64 ;;\n"
    . "  *) echo \"Unsupported CPU: \$(uname -m)\" >&2; exit 1 ;;\n"
    . "esac\n"
    . "\n"
    . "TMP=\"\$(mktemp -d)\"; trap 'rm -rf \"\$TMP\"' EXIT\n"
    . "echo \"==> Downloading Milepost agent (\${ARCH})\"\n"
    . "curl -fsSL -H \"\$AUTH\" \"\${BASE}/mac-install.php?bin=\${ARCH}\" -o \"\$TMP/milepost-agent\"\n"
    . "KEY=\"\$(curl -fsS -H \"\$AUTH\" \"\${BASE}/mac-install.php?key=1\")\"\n"
    . "if ! printf '%s' \"\$KEY\" | grep -Eq '^[a-fA-F0-9]{64}\$'; then\n"
    . "  echo \"Enrollment failed: the portal did not return a valid key (link expired?).\" >&2; exit 1\n"
    . "fi\n"
    . "\n"
    . "echo \"==> Installing\"\n"
    . "install -d -m 0755 \"\$(dirname \"\$BIN_DEST\")\"\n"
    . "install -d -m 0700 \"\$SUPPORT_DIR\"\n"
    . "install -d -m 0755 \"\$LOG_DIR\"\n"
    . "install -m 0755 \"\$TMP/milepost-agent\" \"\$BIN_DEST\"\n"
    . "\n"
    . "umask 077\n"
    . "cat > \"\$SUPPORT_DIR/config.json\" <<JSON\n"
    . "{\n"
    . "  \"portal_url\": \"\${BASE}\",\n"
    . "  \"enrollment_key\": \"\${KEY}\"\n"
    . "}\n"
    . "JSON\n"
    . "chmod 600 \"\$SUPPORT_DIR/config.json\"\n"
    . "\n"
    . "cat > \"\$PLIST_DEST\" <<'PLIST'\n"
    . $plist . "\n"
    . "PLIST\n"
    . "chmod 644 \"\$PLIST_DEST\"\n"
    . "\n"
    . "launchctl bootout system \"\$PLIST_DEST\" 2>/dev/null || true\n"
    . "\n"
    . "# Enroll BEFORE starting the daemon: -once persists the agent identity (UUID + token), so the\n"
    . "# daemon reuses it instead of racing this run into a second enrollment (= duplicate dashboard row).\n"
    . "echo \"==> Enrolling now...\"\n"
    . "\"\$BIN_DEST\" -once || true\n"
    . "\n"
    . "launchctl bootstrap system \"\$PLIST_DEST\"\n"
    . "launchctl enable \"system/\${LABEL}\" 2>/dev/null || true\n"
    . "echo \"==> Done. This Mac appears on your Milepost dashboard within ~1 minute.\"\n";

foreach (id_no_store_headers() as $h) { header($h); }
header('Content-Type: text/plain; charset=utf-8');
header('Content-Length: ' . (string)strlen($script));
echo $script;
