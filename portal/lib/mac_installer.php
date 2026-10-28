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

/** The optional Westy Companion zip digest, or null when the companion is not bundled. */
function mp_mac_companion_sha256(array $config): ?string
{
    $raw = $config['companion_sha256'] ?? null;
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
    string $shaAMD64,
    string $updatePublicKey = '',
    string $companionSha = ''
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
    if ($companionSha !== '' && preg_match('/^[a-f0-9]{64}$/D', $companionSha) !== 1) {
        throw new InvalidArgumentException('unexpected Westy Companion digest shape');
    }
    if ($updatePublicKey !== '') {
        $decodedKey = base64_decode($updatePublicKey, true);
        if (!is_string($decodedKey) || strlen($decodedKey) !== 32
            || base64_encode($decodedKey) !== $updatePublicKey) {
            throw new InvalidArgumentException('unexpected Mac update public key');
        }
    }

    $template = <<<'BASH'
#!/bin/bash
# Milepost macOS agent installer (0.6.0 — native operations, managed Remote In, and Westy Companion).
# Delivered by mac-install.php. The enrollment key is fetched over a short-lived, ticket-authed
# request and written only to a root-only config — it is never in this URL.
set -euo pipefail
PATH='/usr/bin:/bin:/usr/sbin:/sbin'; export PATH

BASE='__MP_BASE_URL__'
TICKET='__MP_INSTALL_TICKET__'
EXPECTED_VERSION="0.6.0"
EXPECTED_SHA_ARM64="__MP_SHA_ARM64__"
EXPECTED_SHA_AMD64="__MP_SHA_AMD64__"
UPDATE_PUBLIC_KEY="__MP_UPDATE_PUBLIC_KEY__"
EXPECTED_COMPANION_SHA="__MP_COMPANION_SHA__"
LABEL="com.8westit.agent"
WATCHDOG_LABEL="com.8westit.agent-update-watchdog"
RUNTIME_DIR="/Library/Application Support/8WestIT/AgentRuntime"
BIN_DEST="${RUNTIME_DIR}/milepost-agent"
WATCHDOG_BIN="${RUNTIME_DIR}/milepost-agent-watchdog"
LEGACY_BIN="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"
WATCHDOG_PLIST="/Library/LaunchDaemons/${WATCHDOG_LABEL}.plist"
POLICY_DEST="${SUPPORT_DIR}/operations-policy.json"
UPDATE_KEY_DIR="/Library/Application Support/Milepost"
UPDATE_KEY_DEST="${UPDATE_KEY_DIR}/update-public-key"
UPDATE_ROOT="${UPDATE_KEY_DIR}/updates"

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

echo "==> Preparing isolated native-operation identity"
if ! /usr/bin/dscl . -read /Groups/_milepostjobs >/dev/null 2>&1; then
  JOB_ID=499
  while [ "$JOB_ID" -ge 401 ]; do
    if ! /usr/bin/dscl . -search /Users UniqueID "$JOB_ID" 2>/dev/null | /usr/bin/grep -q . \
       && ! /usr/bin/dscl . -search /Groups PrimaryGroupID "$JOB_ID" 2>/dev/null | /usr/bin/grep -q .; then
      break
    fi
    JOB_ID=$((JOB_ID - 1))
  done
  [ "$JOB_ID" -ge 401 ] || { echo "No safe local ID is available for _milepostjobs." >&2; exit 1; }
  /usr/bin/dscl . -create /Groups/_milepostjobs
  /usr/bin/dscl . -create /Groups/_milepostjobs PrimaryGroupID "$JOB_ID"
fi
JOB_GID="$(/usr/bin/dscl . -read /Groups/_milepostjobs PrimaryGroupID | /usr/bin/awk '{print $2}')"
if ! /usr/bin/dscl . -read /Users/_milepostjobs >/dev/null 2>&1; then
  /usr/bin/dscl . -create /Users/_milepostjobs
  /usr/bin/dscl . -create /Users/_milepostjobs UniqueID "$JOB_GID"
  /usr/bin/dscl . -create /Users/_milepostjobs PrimaryGroupID "$JOB_GID"
  /usr/bin/dscl . -create /Users/_milepostjobs UserShell /usr/bin/false
  /usr/bin/dscl . -create /Users/_milepostjobs NFSHomeDirectory /var/empty
  /usr/bin/dscl . -create /Users/_milepostjobs RealName "Milepost isolated operations"
  /usr/bin/dscl . -create /Users/_milepostjobs IsHidden 1
  /usr/bin/dscl . -create /Users/_milepostjobs Password '*'
fi
JOB_UID="$(/usr/bin/dscl . -read /Users/_milepostjobs UniqueID | /usr/bin/awk '{print $2}')"
USER_GID="$(/usr/bin/dscl . -read /Users/_milepostjobs PrimaryGroupID | /usr/bin/awk '{print $2}')"
case "$JOB_UID:$USER_GID:$JOB_GID" in *[!0-9:]*|0:*|*:0:*|*::*) echo "_milepostjobs identity is invalid." >&2; exit 1;; esac
[ "$USER_GID" = "$JOB_GID" ] || { echo "_milepostjobs group binding is invalid." >&2; exit 1; }

echo "==> Installing with rollback protection"
for protected in "/Library/Application Support/8WestIT" "$RUNTIME_DIR" "$SUPPORT_DIR" "$BIN_DEST" "$WATCHDOG_BIN" "$PLIST_DEST" "$WATCHDOG_PLIST" "$POLICY_DEST" "$UPDATE_KEY_DIR" "$UPDATE_KEY_DEST" "$UPDATE_ROOT"; do
  [ ! -L "$protected" ] || { echo "Protected installer path is linked: $protected" >&2; exit 1; }
done
install -d -o root -g wheel -m 0755 "/Library/Application Support/8WestIT" "$RUNTIME_DIR"
install -d -o root -g wheel -m 0700 "$SUPPORT_DIR"
install -d -o root -g wheel -m 0755 "$LOG_DIR"
[ ! -L /var/tmp/milepost-jobs ] || { echo "Protected job workspace path is linked." >&2; exit 1; }
install -d -o root -g wheel -m 0711 /var/tmp/milepost-jobs
HAD_BIN=0; HAD_WATCHDOG_BIN=0; HAD_PLIST=0; HAD_WATCHDOG_PLIST=0; HAD_CONFIG=0; HAD_POLICY=0; HAD_UPDATE_KEY=0
[ ! -f "$BIN_DEST" ] || { cp -p "$BIN_DEST" "$TMP/old-bin"; HAD_BIN=1; }
[ ! -f "$WATCHDOG_BIN" ] || { cp -p "$WATCHDOG_BIN" "$TMP/old-watchdog-bin"; HAD_WATCHDOG_BIN=1; }
[ ! -f "$PLIST_DEST" ] || { cp -p "$PLIST_DEST" "$TMP/old-plist"; HAD_PLIST=1; }
[ ! -f "$WATCHDOG_PLIST" ] || { cp -p "$WATCHDOG_PLIST" "$TMP/old-watchdog-plist"; HAD_WATCHDOG_PLIST=1; }
[ ! -f "$SUPPORT_DIR/config.json" ] || { cp -p "$SUPPORT_DIR/config.json" "$TMP/old-config"; HAD_CONFIG=1; }
[ ! -f "$POLICY_DEST" ] || { cp -p "$POLICY_DEST" "$TMP/old-policy"; HAD_POLICY=1; }
[ ! -f "$UPDATE_KEY_DEST" ] || { cp -p "$UPDATE_KEY_DEST" "$TMP/old-update-key"; HAD_UPDATE_KEY=1; }
STATE_SHA=''
[ ! -f "$SUPPORT_DIR/state.json" ] || STATE_SHA="$(/usr/bin/shasum -a 256 "$SUPPORT_DIR/state.json" | /usr/bin/awk '{print $1}')"
INSTALLING=1; SUCCESS=0
rollback_install() {
  /bin/launchctl bootout system "$PLIST_DEST" >/dev/null 2>&1 || true
  /bin/launchctl bootout system "$WATCHDOG_PLIST" >/dev/null 2>&1 || true
  if [ "$HAD_BIN" = 1 ]; then install -o root -g wheel -m 0755 "$TMP/old-bin" "$BIN_DEST"; else rm -f "$BIN_DEST"; fi
  if [ "$HAD_WATCHDOG_BIN" = 1 ]; then install -o root -g wheel -m 0755 "$TMP/old-watchdog-bin" "$WATCHDOG_BIN"; else rm -f "$WATCHDOG_BIN"; fi
  if [ "$HAD_PLIST" = 1 ]; then install -o root -g wheel -m 0644 "$TMP/old-plist" "$PLIST_DEST"; else rm -f "$PLIST_DEST"; fi
  if [ "$HAD_WATCHDOG_PLIST" = 1 ]; then install -o root -g wheel -m 0644 "$TMP/old-watchdog-plist" "$WATCHDOG_PLIST"; else rm -f "$WATCHDOG_PLIST"; fi
  if [ "$HAD_CONFIG" = 1 ]; then install -o root -g wheel -m 0600 "$TMP/old-config" "$SUPPORT_DIR/config.json"; else rm -f "$SUPPORT_DIR/config.json"; fi
  if [ "$HAD_POLICY" = 1 ]; then install -o root -g wheel -m 0600 "$TMP/old-policy" "$POLICY_DEST"; else rm -f "$POLICY_DEST"; fi
  if [ "$HAD_UPDATE_KEY" = 1 ]; then install -o root -g wheel -m 0600 "$TMP/old-update-key" "$UPDATE_KEY_DEST"; else rm -f "$UPDATE_KEY_DEST"; fi
  [ "$HAD_PLIST" != 1 ] || /bin/launchctl bootstrap system "$PLIST_DEST" >/dev/null 2>&1 || true
  [ "$HAD_WATCHDOG_PLIST" != 1 ] || /bin/launchctl bootstrap system "$WATCHDOG_PLIST" >/dev/null 2>&1 || true
}
cleanup() {
  status=$?
  set +e
  if [ "$INSTALLING" = 1 ] && [ "$SUCCESS" != 1 ]; then rollback_install; echo "Installation failed; the previous agent was restored." >&2; fi
  rm -rf "$TMP"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

/bin/launchctl bootout system "$PLIST_DEST" >/dev/null 2>&1 || true
/bin/launchctl bootout system "$WATCHDOG_PLIST" >/dev/null 2>&1 || true
install -o root -g wheel -m 0755 "$TMP/milepost-agent" "$RUNTIME_DIR/.milepost-agent.new"
mv -f "$RUNTIME_DIR/.milepost-agent.new" "$BIN_DEST"
install -o root -g wheel -m 0755 "$TMP/milepost-agent" "$RUNTIME_DIR/.milepost-agent-watchdog.new"
mv -f "$RUNTIME_DIR/.milepost-agent-watchdog.new" "$WATCHDOG_BIN"

# Existing config and state are identity-bearing upgrade material. Never rewrite either during an upgrade.
if [ "$HAD_CONFIG" != 1 ]; then
  umask 077
  cat > "$SUPPORT_DIR/config.json" <<JSON
{
  "portal_url": "${BASE}",
  "enrollment_key": "${KEY}"
}
JSON
  chmod 600 "$SUPPORT_DIR/config.json"
fi
if [ "$HAD_POLICY" != 1 ]; then
  printf '%s\n' '{"schema":"milepost.macos_operations_policy.v1","service_labels":[],"allow_reboot":true}' > "$POLICY_DEST"
  chmod 600 "$POLICY_DEST"
fi
if [ -n "$UPDATE_PUBLIC_KEY" ]; then
  install -d -o root -g wheel -m 0700 "$UPDATE_KEY_DIR"
  printf '%s\n' "$UPDATE_PUBLIC_KEY" > "$UPDATE_KEY_DIR/.update-public-key.new"
  chown root:wheel "$UPDATE_KEY_DIR/.update-public-key.new"; chmod 600 "$UPDATE_KEY_DIR/.update-public-key.new"
  mv -f "$UPDATE_KEY_DIR/.update-public-key.new" "$UPDATE_KEY_DEST"
fi
install -d -o root -g wheel -m 0700 "$UPDATE_ROOT" "$UPDATE_ROOT/backups"

cat > "$TMP/new-plist" <<'PLIST'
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
install -o root -g wheel -m 0644 "$TMP/new-plist" "$PLIST_DEST"

cat > "$TMP/new-watchdog-plist" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.8westit.agent-update-watchdog</string>
    <key>ProgramArguments</key>
    <array>
        <string>/Library/Application Support/8WestIT/AgentRuntime/milepost-agent-watchdog</string>
        <string>--internal-update-watchdog</string>
    </array>
    <key>RunAtLoad</key>
    <true/>
    <key>StartInterval</key>
    <integer>15</integer>
    <key>ThrottleInterval</key>
    <integer>10</integer>
    <key>StandardOutPath</key>
    <string>/Library/Logs/8WestIT/update-watchdog.log</string>
    <key>StandardErrorPath</key>
    <string>/Library/Logs/8WestIT/update-watchdog.log</string>
    <key>ProcessType</key>
    <string>Background</string>
</dict>
</plist>
PLIST
install -o root -g wheel -m 0644 "$TMP/new-watchdog-plist" "$WATCHDOG_PLIST"

# A fresh install enrolls before launchd starts. An upgrade deliberately skips -once: the preserved
# state.json bearer + UUID remain authoritative and the daemon resumes that exact agent row.
ENROLLED=0
if [ -z "$STATE_SHA" ]; then
  echo "==> Enrolling now..."
  if "$BIN_DEST" -once; then ENROLLED=1; else echo "Initial enrollment did not complete; the daemon will retry automatically." >&2; fi
else
  CURRENT_STATE_SHA="$(/usr/bin/shasum -a 256 "$SUPPORT_DIR/state.json" | /usr/bin/awk '{print $1}')"
  [ "$CURRENT_STATE_SHA" = "$STATE_SHA" ] || { echo "Existing agent identity changed during upgrade; refusing." >&2; exit 1; }
fi

/bin/launchctl bootstrap system "$PLIST_DEST"
/bin/launchctl enable "system/${LABEL}" 2>/dev/null || true
/bin/launchctl bootstrap system "$WATCHDOG_PLIST"
/bin/launchctl enable "system/${WATCHDOG_LABEL}" 2>/dev/null || true
/bin/sleep 2
/bin/launchctl print "system/${LABEL}" >/dev/null
/bin/launchctl print "system/${WATCHDOG_LABEL}" >/dev/null
[ "$("$BIN_DEST" -version)" = "milepost-agent (macOS) ${EXPECTED_VERSION}" ] || exit 1
[ "$("$WATCHDOG_BIN" -version)" = "milepost-agent (macOS) ${EXPECTED_VERSION}" ] || exit 1
# A crash loop still starts: launchd restarts it with a new pid or holds it in "spawn scheduled".
# Commit only when one agent process keeps running for about 45 seconds.
agent_stays_running() {
  local info state pid first="" checks=0
  while [ "$checks" -lt 15 ]; do
    info="$(/bin/launchctl print "system/${LABEL}" 2>/dev/null)" || return 1
    state="$(printf '%s\n' "$info" | /usr/bin/awk -F' = ' '/^\tstate = /{print $2; exit}')"
    pid="$(printf '%s\n' "$info" | /usr/bin/awk -F' = ' '/^\tpid = /{print $2; exit}')"
    [ "$state" = running ] || return 1
    case "$pid" in ''|*[!0-9]*) return 1;; esac
    [ -z "$first" ] || [ "$pid" = "$first" ] || return 1
    first="$pid"; checks=$((checks + 1))
    /bin/sleep 3
  done
}
echo "==> Checking that the agent stays running"
if ! agent_stays_running; then
  echo "The Milepost agent did not stay running. Its last log line:" >&2
  /usr/bin/tail -n 1 "${LOG_DIR}/agent.log" 2>/dev/null | /usr/bin/cut -c1-300 >&2 || true
  exit 1
fi
rm -f "$LEGACY_BIN"
SUCCESS=1
# The agent is committed. Westy Companion is optional and can never roll the agent back.
#WESTY-COMPANION-INSTALL-BEGIN
# Westy Companion for Mac: verify the pinned app and start it at every user's login. The release pin
# and a valid code signature are required; notarization is optional, as for the agent itself.
# Optional: any failure leaves the agent installed and reports why the companion was skipped.
install_westy_companion() {
  local zip="$1" expected="$2" work="$3"
  local app="/Applications/Westy Companion.app" label="com.8westit.westy-companion"
  local plist="/Library/LaunchAgents/com.8westit.westy-companion.plist"
  local staged actual identifier version console_uid
  actual="$(/usr/bin/shasum -a 256 "$zip" | /usr/bin/awk '{print tolower($1)}')" || return 1
  if [ "$actual" != "$expected" ]; then echo "Westy Companion integrity verification failed." >&2; return 1; fi
  /bin/mkdir -m 0700 "$work/westy-companion" || return 1
  /usr/bin/ditto -x -k "$zip" "$work/westy-companion" || return 1
  staged="$work/westy-companion/Westy Companion.app"
  if [ ! -d "$staged" ] || [ -L "$staged" ]; then echo "Westy Companion archive is malformed." >&2; return 1; fi
  identifier="$(/usr/bin/plutil -extract CFBundleIdentifier raw "$staged/Contents/Info.plist")" || return 1
  version="$(/usr/bin/plutil -extract CFBundleShortVersionString raw "$staged/Contents/Info.plist")" || return 1
  if [ "$identifier" != "$label" ] || [ "$version" != "0.1.0" ]; then echo "Westy Companion bundle identity is unexpected." >&2; return 1; fi
  /usr/bin/codesign --verify --strict --deep "$staged" || { echo "Westy Companion signature verification failed." >&2; return 1; }
  /usr/sbin/spctl --assess --type execute "$staged" >/dev/null 2>&1 || echo "Westy Companion is not notarized; installing it on its release pin and code signature."
  if [ -e "$app" ] || [ -L "$app" ]; then
    if [ -L "$app" ] || [ "$(/usr/bin/plutil -extract CFBundleIdentifier raw "$app/Contents/Info.plist" 2>/dev/null)" != "$label" ]; then
      echo "Another item already uses the Westy Companion name; it was left untouched." >&2; return 1
    fi
    /bin/mv "$app" "$work/westy-companion-previous.app" || return 1
  fi
  if ! /usr/bin/ditto "$staged" "$app" || ! /usr/sbin/chown -R root:wheel "$app" || ! /bin/chmod -R u+rwX,go+rX,go-w "$app"; then
    /bin/rm -rf "$app"
    if [ -d "$work/westy-companion-previous.app" ]; then /bin/mv "$work/westy-companion-previous.app" "$app"; fi
    echo "Westy Companion could not be copied into Applications." >&2; return 1
  fi
  /bin/cat > "$work/westy-companion.plist" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.8westit.westy-companion</string>
    <key>ProgramArguments</key>
    <array>
        <string>/Applications/Westy Companion.app/Contents/MacOS/WestyCompanion</string>
    </array>
    <key>RunAtLoad</key>
    <true/>
    <key>LimitLoadToSessionType</key>
    <string>Aqua</string>
    <key>ProcessType</key>
    <string>Interactive</string>
    <key>AssociatedBundleIdentifiers</key>
    <string>com.8westit.westy-companion</string>
</dict>
</plist>
PLIST
  install -o root -g wheel -m 0644 "$work/westy-companion.plist" "$plist" || return 1
  # Start it now for the person at the console only once the agent's Westy socket exists, so it
  # can connect; otherwise it starts at the next login, as it does for every other user.
  COMPANION_STARTED=0
  console_uid="$(/usr/bin/stat -f '%u' /dev/console 2>/dev/null || true)"
  case "$console_uid" in
    ''|*[!0-9]*) ;;
    *)
      if [ "$console_uid" -ge 501 ] && [ -S /var/run/com.8westit.agent/westy.sock ]; then
        /bin/launchctl bootout "gui/${console_uid}/${label}" >/dev/null 2>&1 || true
        if /bin/launchctl bootstrap "gui/${console_uid}" "$plist" >/dev/null 2>&1; then COMPANION_STARTED=1; fi
      fi
      ;;
  esac
  return 0
}
#WESTY-COMPANION-INSTALL-END
COMPANION_NOTE=""
COMPANION_STARTED=0
if [ -n "$EXPECTED_COMPANION_SHA" ]; then
  echo "==> Installing Westy Companion"
  if ticket_curl -fsSL "${BASE}/mac-install.php?companion=1" -o "$TMP/westy-companion.zip" \
    && install_westy_companion "$TMP/westy-companion.zip" "$EXPECTED_COMPANION_SHA" "$TMP"; then
    if [ "$COMPANION_STARTED" = 1 ]; then
      COMPANION_NOTE="==> Westy Companion is in the menu bar (it also starts at each login)."
    else
      COMPANION_NOTE="==> Westy Companion is installed and starts at the next login."
    fi
  else
    COMPANION_NOTE="Westy Companion was not installed. The agent is unaffected; contact 8 West IT."
  fi
fi
if [ "$ENROLLED" = "1" ]; then
  echo "==> Done. This Mac appears on your Milepost dashboard within ~1 minute."
elif [ -n "$STATE_SHA" ]; then
  echo "==> Upgraded in place. Existing Milepost UUID and bearer state were preserved."
else
  echo "==> Installed. Enrollment is pending; the daemon is running and will retry."
fi
if [ -n "$COMPANION_NOTE" ]; then echo "$COMPANION_NOTE"; fi
BASH;

    $replacements = [
        '__MP_BASE_URL__' => $baseUrl,
        '__MP_INSTALL_TICKET__' => $ticket,
        '__MP_SHA_ARM64__' => $shaArm64,
        '__MP_SHA_AMD64__' => $shaAMD64,
        '__MP_UPDATE_PUBLIC_KEY__' => $updatePublicKey,
        '__MP_COMPANION_SHA__' => $companionSha,
    ];
    foreach ($replacements as $placeholder => $_) {
        if (substr_count($template, $placeholder) !== 1) {
            throw new LogicException('Mac installer template placeholder contract changed');
        }
    }
    return strtr($template, $replacements) . "\n";
}
