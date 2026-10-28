#!/bin/bash
# Install Westy Companion for Mac 0.1 from a reviewed, signed, notarized release zip. For dogfood,
# manual or MDM installs; the hosted installer runs the identical function below automatically when
# mac_agent.companion_sha256 is pinned. The companion needs the Milepost agent 0.6.0+ to connect.
#
#   sudo ./install-companion.sh --zip /path/to/westy-companion.zip --sha256 <64-hex release digest>
set -euo pipefail
PATH='/usr/bin:/bin:/usr/sbin:/sbin'; export PATH

ZIP=""
SHA=""
while [ $# -gt 0 ]; do
  case "$1" in
    --zip) ZIP="${2:-}"; shift 2 ;;
    --sha256) SHA="${2:-}"; shift 2 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
done
if [ "$(id -u)" != "0" ]; then
  echo "This installer must run as root (use sudo)." >&2
  exit 1
fi
if ! printf '%s' "$SHA" | grep -Eq '^[a-f0-9]{64}$'; then
  echo "Usage: sudo ./install-companion.sh --zip <westy-companion.zip> --sha256 <64 lowercase hex>" >&2
  exit 2
fi
if [ -z "$ZIP" ] || [ -L "$ZIP" ] || [ ! -f "$ZIP" ]; then
  echo "The companion zip must be a regular file." >&2
  exit 2
fi
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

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

COMPANION_STARTED=0
if install_westy_companion "$ZIP" "$SHA" "$TMP"; then
  if [ "$COMPANION_STARTED" = 1 ]; then
    echo "==> Westy Companion is in the menu bar and starts at each login."
  else
    echo "==> Westy Companion is installed and starts at the next login."
  fi
else
  echo "Westy Companion was not installed." >&2
  exit 1
fi
