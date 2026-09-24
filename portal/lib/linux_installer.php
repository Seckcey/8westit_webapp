<?php
/** Pure helpers for the default-off, hash-pinned Linux agent delivery surface. */
declare(strict_types=1);

require_once __DIR__ . '/installer_delivery.php';

/** The delivery kill-switch accepts the literal PHP boolean true only. */
function mp_linux_delivery_enabled(mixed $config): bool
{
    return is_array($config) && ($config['enabled'] ?? null) === true;
}

function mp_linux_package_sha256(array $config, string $architecture): ?string
{
    if (!in_array($architecture, ['amd64', 'arm64'], true)) return null;
    $raw = $config['sha256_' . $architecture] ?? null;
    if (!is_string($raw)) return null;
    $digest = strtolower(trim($raw));
    return preg_match('/^[a-f0-9]{64}$/D', $digest) === 1 ? $digest : null;
}

function mp_linux_package_version(array $config): ?string
{
    $raw = $config['package_version'] ?? null;
    if (!is_string($raw)) return null;
    $version = trim($raw);
    return preg_match('/^[0-9][A-Za-z0-9.+:~\-]{0,63}$/D', $version) === 1 ? $version : null;
}

function mp_linux_source_commit(array $config): ?string
{
    $commit = $config['source_commit'] ?? null;
    return is_string($commit) && preg_match('/^[a-f0-9]{40}$/D', $commit) === 1 ? $commit : null;
}

/**
 * Render the root-run bootstrap. The ticket reaches curl through stdin configuration and never argv;
 * the enrollment key is fetched only for a fresh config and never appears in this response.
 */
function mp_linux_installer_script(
    string $baseUrl,
    string $ticket,
    string $packageVersion,
    string $shaAMD64,
    string $shaArm64,
    ?string $updatePublicKey = null,
    ?string $sourceCommit = null
): string {
    if (!id_portal_url_is_cmd_safe($baseUrl)) {
        throw new InvalidArgumentException('unsupported Linux installer base URL');
    }
    $sourceCommit = trim((string)$sourceCommit);
    if (preg_match('/^[a-f0-9]{40}$/D', $sourceCommit) !== 1) {
        throw new InvalidArgumentException('unexpected Linux source commit shape');
    }
    if (preg_match('/^[A-Za-z0-9_.-]+$/D', $ticket) !== 1) {
        throw new InvalidArgumentException('unexpected Linux install ticket shape');
    }
    if (preg_match('/^[0-9][A-Za-z0-9.+:~\-]{0,63}$/D', $packageVersion) !== 1) {
        throw new InvalidArgumentException('unexpected Linux package version shape');
    }
    foreach ([$shaAMD64, $shaArm64] as $digest) {
        if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('unexpected Linux package digest shape');
        }
    }
    $updatePublicKey = trim((string)$updatePublicKey);
    if ($updatePublicKey !== '') {
        $decodedUpdateKey = base64_decode($updatePublicKey, true);
        if (!is_string($decodedUpdateKey) || strlen($decodedUpdateKey) !== 32
            || base64_encode($decodedUpdateKey) !== $updatePublicKey) {
            throw new InvalidArgumentException('unexpected Linux update public key shape');
        }
    }

    $template = <<<'BASH'
#!/bin/bash
# Milepost Linux native agent installer (0.2.0).
# The short-lived install ticket is carried in a request header; the enrollment key is never in a URL.
set -euo pipefail

BASE='__MP_BASE_URL__'
TICKET='__MP_INSTALL_TICKET__'
EXPECTED_VERSION='__MP_PACKAGE_VERSION__'
EXPECTED_SHA_AMD64='__MP_SHA_AMD64__'
EXPECTED_SHA_ARM64='__MP_SHA_ARM64__'
UPDATE_PUBLIC_KEY='__MP_UPDATE_PUBLIC_KEY__'
SOURCE_COMMIT='__MP_SOURCE_COMMIT__'
PACKAGE_NAME='milepost-agent'
CONFIG_DIR='/etc/milepost-agent'
CONFIG_PATH="${CONFIG_DIR}/config.json"
CONFIG_TMP=''
UPDATE_KEY_PATH="${CONFIG_DIR}/update-public-key"
UPDATE_KEY_TMP=''
UPDATER_DIR='/var/lib/milepost-agent-updater'
CACHE_TMP=''
ROLLBACK_META_TMP=''

ticket_curl() {
  /usr/bin/curl --proto '=https' --config - "$@" <<CURLCFG
header = "Authorization: Milepost-Install ${TICKET}"
CURLCFG
}

if [ "$(/usr/bin/id -u)" != '0' ]; then
  echo 'This installer must run as root. Pipe the deployment command to sudo bash.' >&2
  exit 1
fi

for required in /usr/bin/awk /usr/bin/chmod /usr/bin/chown /usr/bin/curl /usr/bin/dpkg \
  /usr/bin/dpkg-deb /usr/bin/grep /usr/bin/id /usr/bin/install /usr/bin/mktemp /usr/bin/mv \
  /usr/bin/rm /usr/bin/sha256sum /usr/bin/sleep /usr/bin/stat /usr/bin/systemctl; do
  if [ ! -x "$required" ]; then
    echo "Required system tool is missing: ${required}" >&2
    exit 1
  fi
done

case "$(/usr/bin/dpkg --print-architecture)" in
  amd64) ARCH='amd64'; EXPECTED_SHA="$EXPECTED_SHA_AMD64" ;;
  arm64) ARCH='arm64'; EXPECTED_SHA="$EXPECTED_SHA_ARM64" ;;
  *) echo 'Unsupported architecture; Milepost L1 supports amd64 and arm64.' >&2; exit 1 ;;
esac

umask 077
TMP="$(/usr/bin/mktemp -d)"
# shellcheck disable=SC2329  # invoked indirectly by the EXIT trap below
cleanup() {
  if [ -n "$CONFIG_TMP" ]; then /usr/bin/rm -f -- "$CONFIG_TMP"; fi
  if [ -n "$UPDATE_KEY_TMP" ]; then /usr/bin/rm -f -- "$UPDATE_KEY_TMP"; fi
  if [ -n "$CACHE_TMP" ]; then /usr/bin/rm -f -- "$CACHE_TMP"; fi
  if [ -n "$ROLLBACK_META_TMP" ]; then /usr/bin/rm -f -- "$ROLLBACK_META_TMP"; fi
  /usr/bin/rm -rf -- "$TMP"
}
trap cleanup EXIT
DEB="${TMP}/${PACKAGE_NAME}.deb"

echo "==> Downloading ${PACKAGE_NAME} ${EXPECTED_VERSION} (${ARCH})"
ticket_curl --fail --show-error --silent --output "$DEB" "${BASE}/linux-install.php?package=${ARCH}"
ACTUAL_SHA="$(/usr/bin/sha256sum "$DEB" | /usr/bin/awk '{print tolower($1)}')"
if [ "$ACTUAL_SHA" != "$EXPECTED_SHA" ]; then
  echo 'Package integrity verification failed. Nothing was installed.' >&2
  exit 1
fi

ACTUAL_NAME="$(/usr/bin/dpkg-deb --field "$DEB" Package)"
ACTUAL_VERSION="$(/usr/bin/dpkg-deb --field "$DEB" Version)"
ACTUAL_ARCH="$(/usr/bin/dpkg-deb --field "$DEB" Architecture)"
if [ "$ACTUAL_NAME" != "$PACKAGE_NAME" ] || [ "$ACTUAL_VERSION" != "$EXPECTED_VERSION" ] || [ "$ACTUAL_ARCH" != "$ARCH" ]; then
  echo 'Package metadata verification failed. Nothing was installed.' >&2
  exit 1
fi
if /usr/bin/dpkg-deb --contents "$DEB" | /usr/bin/grep -Eq ' \./etc/milepost-agent/config\.json$'; then
  echo 'Package safety verification failed: the device identity file must remain installer-owned.' >&2
  exit 1
fi

require_safe_config_dir() {
  if [ -L "$CONFIG_DIR" ] || { [ -e "$CONFIG_DIR" ] && [ ! -d "$CONFIG_DIR" ]; }; then
    echo 'Refusing unsafe Milepost configuration directory.' >&2
    exit 1
  fi
  if [ -d "$CONFIG_DIR" ]; then
    DIR_UID="$(/usr/bin/stat -Lc '%u' -- "$CONFIG_DIR")"
    DIR_MODE="$(/usr/bin/stat -Lc '%a' -- "$CONFIG_DIR")"
    if [ "$DIR_UID" != '0' ] || (( (8#$DIR_MODE & 0022) != 0 )); then
      echo 'Refusing a Milepost configuration directory writable by an untrusted account.' >&2
      exit 1
    fi
  fi
}

# Package maintainer scripts may touch the configuration directory, so validate it before dpkg runs.
require_safe_config_dir
KEY=''
CONFIG_EXISTS=0
CONFIG_SHA_BEFORE=''
if [ -L "$CONFIG_PATH" ]; then
  echo 'Refusing to follow a symbolic link at the Milepost identity path.' >&2
  exit 1
fi
if [ -e "$CONFIG_PATH" ]; then
  if [ ! -f "$CONFIG_PATH" ] || [ ! -s "$CONFIG_PATH" ]; then
    echo 'Existing Milepost identity path is not a non-empty regular file.' >&2
    exit 1
  fi
  if [ "$(/usr/bin/stat -Lc '%U:%G:%a' -- "$CONFIG_PATH")" != 'root:milepost-agent:640' ]; then
    echo 'Existing Milepost identity file has unsafe ownership or permissions; it was not changed.' >&2
    exit 1
  fi
  CONFIG_EXISTS=1
  CONFIG_SHA_BEFORE="$(/usr/bin/sha256sum "$CONFIG_PATH" | /usr/bin/awk '{print tolower($1)}')"
else
  KEY="$(ticket_curl --fail --show-error --silent "${BASE}/linux-install.php?key=1")"
  if ! printf '%s' "$KEY" | /usr/bin/grep -Eq '^[a-fA-F0-9]{64}$'; then
    echo 'Enrollment failed: the portal did not return a valid key.' >&2
    exit 1
  fi
fi

echo '==> Installing package'
/usr/bin/dpkg --force-confold --install "$DEB"
require_safe_config_dir

if [ "$CONFIG_EXISTS" = '0' ]; then
  /usr/bin/install -d -o root -g milepost-agent -m 0750 -- "$CONFIG_DIR"
  if [ "$(/usr/bin/stat -Lc '%U:%G:%a' -- "$CONFIG_DIR")" != 'root:milepost-agent:750' ]; then
    echo 'Milepost configuration directory ownership could not be secured.' >&2
    exit 1
  fi
  if [ -e "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
    echo 'Refusing to overwrite a Milepost identity path created during installation.' >&2
    exit 1
  fi
  CONFIG_TMP="$(/usr/bin/mktemp "${CONFIG_DIR}/.config.json.XXXXXX")"
  # Bash builtin: neither the enrollment key nor the rendered JSON is placed in process argv.
  printf '{\n  "portal_url": "%s",\n  "enrollment_key": "%s"\n}\n' "$BASE" "$KEY" > "$CONFIG_TMP"
  /usr/bin/chown root:milepost-agent -- "$CONFIG_TMP"
  /usr/bin/chmod 0640 -- "$CONFIG_TMP"
  if [ -e "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
    echo 'Refusing to replace an identity path that appeared during configuration.' >&2
    exit 1
  fi
  /usr/bin/mv -T -- "$CONFIG_TMP" "$CONFIG_PATH"
  CONFIG_TMP=''
  unset KEY
else
  if [ -L "$CONFIG_PATH" ] || [ ! -f "$CONFIG_PATH" ] \
    || [ "$(/usr/bin/stat -Lc '%U:%G:%a' -- "$CONFIG_PATH")" != 'root:milepost-agent:640' ] \
    || [ "$(/usr/bin/sha256sum "$CONFIG_PATH" | /usr/bin/awk '{print tolower($1)}')" != "$CONFIG_SHA_BEFORE" ]; then
    echo 'The existing Milepost identity changed during package installation; the service was not started.' >&2
    exit 1
  fi
  echo '==> Preserving the existing device identity configuration'
fi

if [ -n "$UPDATE_PUBLIC_KEY" ]; then
  if [ -L "$UPDATE_KEY_PATH" ] || { [ -e "$UPDATE_KEY_PATH" ] && [ ! -f "$UPDATE_KEY_PATH" ]; }; then
    echo 'Refusing unsafe Milepost update public-key path.' >&2
    exit 1
  fi
  if [ -e "$UPDATE_KEY_PATH" ] \
    && [ "$(/usr/bin/stat -Lc '%U:%G:%a:%h' -- "$UPDATE_KEY_PATH")" != 'root:root:600:1' ]; then
    echo 'Existing Milepost update public key has unsafe ownership or permissions.' >&2
    exit 1
  fi
  UPDATE_KEY_TMP="$(/usr/bin/mktemp "${CONFIG_DIR}/.update-public-key.XXXXXX")"
  # Bash builtin keeps the configured trust anchor out of process argv.
  printf '%s\n' "$UPDATE_PUBLIC_KEY" > "$UPDATE_KEY_TMP"
  /usr/bin/chown root:root -- "$UPDATE_KEY_TMP"
  /usr/bin/chmod 0600 -- "$UPDATE_KEY_TMP"
  /usr/bin/mv -T -- "$UPDATE_KEY_TMP" "$UPDATE_KEY_PATH"
  UPDATE_KEY_TMP=''
fi

/usr/bin/systemctl daemon-reload
if /usr/bin/systemctl is-failed --quiet milepost-agent.service; then
  /usr/bin/systemctl reset-failed milepost-agent.service
fi
/usr/bin/systemctl enable --now milepost-agent.service
for _attempt in {1..20}; do
  if /usr/bin/systemctl is-active --quiet milepost-agent.service; then
    /usr/bin/install -d -o root -g root -m 0700 -- "$UPDATER_DIR"
    CACHE_TMP="$(/usr/bin/mktemp "${UPDATER_DIR}/.installed.deb.XXXXXX")"
    /usr/bin/install -o root -g root -m 0600 -- "$DEB" "$CACHE_TMP"
    if [ "$(/usr/bin/sha256sum "$CACHE_TMP" | /usr/bin/awk '{print tolower($1)}')" != "$EXPECTED_SHA" ] \
      || [ "$(/usr/bin/dpkg-deb --field "$CACHE_TMP" Package)" != "$PACKAGE_NAME" ] \
      || [ "$(/usr/bin/dpkg-deb --field "$CACHE_TMP" Version)" != "$EXPECTED_VERSION" ] \
      || [ "$(/usr/bin/dpkg-deb --field "$CACHE_TMP" Architecture)" != "$ARCH" ]; then
      echo 'The installed package could not be retained as a verified future rollback artifact.' >&2
      exit 1
    fi
    /usr/bin/mv -T -- "$CACHE_TMP" "${UPDATER_DIR}/installed.deb"
    CACHE_TMP=''
    ROLLBACK_META_TMP="$(/usr/bin/mktemp "${UPDATER_DIR}/.installed.json.XXXXXX")"
    printf '{"schema":"milepost.linux_rollback.v1","version":"%s","package_version":"%s","architecture":"%s","sha256":"%s","source_commit":"%s"}\n' \
      "${EXPECTED_VERSION%%-*}" "$EXPECTED_VERSION" "$ARCH" "$EXPECTED_SHA" "$SOURCE_COMMIT" > "$ROLLBACK_META_TMP"
    /usr/bin/chown root:root -- "$ROLLBACK_META_TMP"
    /usr/bin/chmod 0600 -- "$ROLLBACK_META_TMP"
    /usr/bin/mv -T -- "$ROLLBACK_META_TMP" "${UPDATER_DIR}/installed.json"
    ROLLBACK_META_TMP=''
    echo '==> Done. This Linux host should appear in Milepost within about one minute.'
    exit 0
  fi
  /usr/bin/sleep 3
done

echo 'The package installed, but milepost-agent.service did not become active.' >&2
echo 'Review: journalctl -u milepost-agent.service --no-pager' >&2
exit 1
BASH;

    $replacements = [
        '__MP_BASE_URL__' => $baseUrl,
        '__MP_INSTALL_TICKET__' => $ticket,
        '__MP_PACKAGE_VERSION__' => $packageVersion,
        '__MP_SHA_AMD64__' => $shaAMD64,
        '__MP_SHA_ARM64__' => $shaArm64,
        '__MP_UPDATE_PUBLIC_KEY__' => $updatePublicKey,
        '__MP_SOURCE_COMMIT__' => $sourceCommit,
    ];
    foreach ($replacements as $placeholder => $_) {
        if (substr_count($template, $placeholder) !== 1) {
            throw new LogicException('Linux installer template placeholder contract changed');
        }
    }
    return strtr($template, $replacements) . "\n";
}
