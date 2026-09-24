<?php
/**
 * Pure helpers for the default-off macOS agent delivery surface.
 *
 * The rendered Bash is kept here, away from request/DB state, so CI can render the exact bytes and
 * run bash -n plus ShellCheck without issuing a share token or touching an enrollment record.
 */
declare(strict_types=1);

require_once __DIR__ . '/installer_delivery.php';

/** Return one required, canonical operator-configured binary digest. */
function mp_mac_binary_sha256(array $config, string $architecture): ?string
{
    if (!in_array($architecture, ['arm64', 'amd64'], true)) return null;
    $raw = $config['sha256_' . $architecture] ?? null;
    if (!is_string($raw)) return null;
    $digest = strtolower(trim($raw));
    return preg_match('/^[a-f0-9]{64}$/D', $digest) === 1 ? $digest : null;
}

/**
 * Render the exact root-run installer delivered after share-token authorization.
 *
 * Every replacement uses a closed grammar that excludes quotes, backslashes, shell metacharacters,
 * whitespace, query strings, and fragments. The ticket enters curl through stdin configuration and
 * never a process argument. The unattended enrollment key is fetched later and never enters this
 * renderer.
 */
function mp_mac_installer_script(
    string $baseUrl,
    string $ticket,
    string $shaArm64,
    string $shaAMD64
): string {
    if (!id_portal_url_is_cmd_safe($baseUrl)) {
        throw new InvalidArgumentException('unsupported Mac installer base URL');
    }
    if (preg_match('/^[A-Za-z0-9_.-]+$/D', $ticket) !== 1) {
        throw new InvalidArgumentException('unexpected Mac install ticket shape');
    }
    foreach ([$shaArm64, $shaAMD64] as $digest) {
        if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('unexpected Mac agent digest shape');
        }
    }

    $template = <<<'BASH'
#!/bin/bash
# Milepost macOS agent installer (0.4.0 — presence, inventory, host health, gated Remote In readiness).
# Delivered by mac-install.php. The enrollment key is fetched over a short-lived, ticket-authed
# request and written only to a root-only config — it is never in this URL.
set -euo pipefail

BASE='__MP_BASE_URL__'
TICKET='__MP_INSTALL_TICKET__'
EXPECTED_VERSION="0.4.0"
EXPECTED_SHA_ARM64="__MP_SHA_ARM64__"
EXPECTED_SHA_AMD64="__MP_SHA_AMD64__"
LABEL="com.8westit.agent"
RUNTIME_DIR="/Library/Application Support/8WestIT/AgentRuntime"
BIN_DEST="${RUNTIME_DIR}/milepost-agent"
LEGACY_BIN="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"

ticket_curl() {
  /usr/bin/curl --proto '=https' --proto-redir '=https' --config - "$@" <<CURLCFG
header = "Authorization: Milepost-Install ${TICKET}"
CURLCFG
}

if [ "$(id -u)" != "0" ]; then
  echo "This installer must run as root. Re-run:" >&2
  echo "  curl -fsSL --proto '=https' --proto-redir '=https' \"${BASE}/mac-install.php?t=<token>\" | sudo bash" >&2
  exit 1
fi

case "$(uname -m)" in
  arm64)  ARCH=arm64; EXPECTED_SHA="$EXPECTED_SHA_ARM64" ;;
  x86_64) ARCH=amd64; EXPECTED_SHA="$EXPECTED_SHA_AMD64" ;;
  *) echo "Unsupported CPU: $(uname -m)" >&2; exit 1 ;;
esac

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
echo "==> Downloading Milepost agent (${ARCH})"
ticket_curl -fsSL "${BASE}/mac-install.php?bin=${ARCH}" -o "$TMP/milepost-agent"
ACTUAL_SHA="$(/usr/bin/shasum -a 256 "$TMP/milepost-agent" | /usr/bin/awk '{print tolower($1)}')"
if [ "$ACTUAL_SHA" != "$EXPECTED_SHA" ]; then
  echo "Agent integrity verification failed. Nothing was executed or installed." >&2; exit 1
fi
chmod 0755 "$TMP/milepost-agent"
if [ "$("$TMP/milepost-agent" -version)" != "milepost-agent (macOS) ${EXPECTED_VERSION}" ]; then
  echo "Agent version verification failed; expected ${EXPECTED_VERSION}. Nothing was installed." >&2; exit 1
fi
KEY="$(ticket_curl -fsS "${BASE}/mac-install.php?key=1")"
if ! printf '%s' "$KEY" | grep -Eq '^[a-fA-F0-9]{64}$'; then
  echo "Enrollment failed: the portal did not return a valid key (link expired?)." >&2; exit 1
fi

echo "==> Installing"
install -d -o root -g wheel -m 0755 "/Library/Application Support/8WestIT" "$RUNTIME_DIR"
install -d -o root -g wheel -m 0700 "$SUPPORT_DIR"
install -d -o root -g wheel -m 0755 "$LOG_DIR"
install -o root -g wheel -m 0755 "$TMP/milepost-agent" "$BIN_DEST"

umask 077
cat > "$SUPPORT_DIR/config.json" <<JSON
{
  "portal_url": "${BASE}",
  "enrollment_key": "${KEY}"
}
JSON
chmod 600 "$SUPPORT_DIR/config.json"

cat > "$PLIST_DEST" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.8westit.agent</string>
    <key>ProgramArguments</key>
    <array>
        <string>/Library/Application Support/8WestIT/AgentRuntime/milepost-agent</string>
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
PLIST
chmod 644 "$PLIST_DEST"

launchctl bootout system "$PLIST_DEST" 2>/dev/null || true

# Enroll BEFORE starting the daemon: -once persists the agent identity (UUID + token), so the
# daemon reuses it instead of racing this run into a second enrollment (= duplicate dashboard row).
echo "==> Enrolling now..."
ENROLLED=0
if "$BIN_DEST" -once; then
  ENROLLED=1
else
  echo "Initial enrollment did not complete; the daemon will retry automatically." >&2
fi

launchctl bootstrap system "$PLIST_DEST"
launchctl enable "system/${LABEL}" 2>/dev/null || true
rm -f "$LEGACY_BIN"
if [ "$ENROLLED" = "1" ]; then
  echo "==> Done. This Mac appears on your Milepost dashboard within ~1 minute."
else
  echo "==> Installed. Enrollment is pending; the daemon is running and will retry."
fi
BASH;

    $replacements = [
        '__MP_BASE_URL__' => $baseUrl,
        '__MP_INSTALL_TICKET__' => $ticket,
        '__MP_SHA_ARM64__' => $shaArm64,
        '__MP_SHA_AMD64__' => $shaAMD64,
    ];
    foreach ($replacements as $placeholder => $_) {
        if (substr_count($template, $placeholder) !== 1) {
            throw new LogicException('Mac installer template placeholder contract changed');
        }
    }
    return strtr($template, $replacements) . "\n";
}
