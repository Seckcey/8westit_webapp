#!/usr/bin/env bash
# Milepost deploy — restricted SSH client setup (Phase 1E), run in the deployment job AFTER environment
# approval and AFTER every gate has passed. Writes the deployment key and PINNED known_hosts (the EC2
# production host's key) from environment secrets and an ssh config that enforces batch, identities-only,
# strict host-key checking, no forwardings, no TTY, and public-key-only auth. No trust on first use, no
# ssh-keyscan, no secret is ever printed, and no `set -x`.
set -euo pipefail
: "${SSH_PRIVATE_KEY:?}"; : "${SSH_KNOWN_HOSTS:?}"
: "${MILEPOST_SSH_HOST:?}"; : "${MILEPOST_SSH_PORT:?}"; : "${MILEPOST_SSH_USER:?}"

# --- C7: strictly validate host/port/user BEFORE writing any config (reject injection) -------------
# Single-line shapes only; any control character, whitespace, or newline is rejected by these patterns.
[[ "$MILEPOST_SSH_HOST" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,253}[A-Za-z0-9])?$ ]] \
  || { echo "REFUSED: MILEPOST_SSH_HOST has an invalid shape"; exit 1; }
[[ "$MILEPOST_SSH_USER" =~ ^[A-Za-z0-9._-]{1,64}$ ]] \
  || { echo "REFUSED: MILEPOST_SSH_USER has an invalid shape"; exit 1; }
if [[ ! "$MILEPOST_SSH_PORT" =~ ^[0-9]{1,5}$ ]]; then
  echo "REFUSED: MILEPOST_SSH_PORT must be an integer 1-65535"
  exit 1
fi
if (( MILEPOST_SSH_PORT < 1 || MILEPOST_SSH_PORT > 65535 )); then
  echo "REFUSED: MILEPOST_SSH_PORT must be an integer 1-65535"
  exit 1
fi

umask 077
mkdir -p "$HOME/.ssh"
KEY="$HOME/.ssh/milepost_deploy"
KH="$HOME/.ssh/milepost_known_hosts"
CFG="$HOME/.ssh/milepost_config"

# Write the key + known_hosts to files WITHOUT echoing their contents anywhere.
printf '%s\n' "$SSH_PRIVATE_KEY" > "$KEY"
printf '%s\n' "$SSH_KNOWN_HOSTS" > "$KH"
chmod 600 "$KEY" "$KH"

# --- C7: validate the private key + known_hosts without printing them ------------------------------
command -v ssh-keygen >/dev/null 2>&1 || { echo "REFUSED: ssh-keygen is required to validate the deploy key"; exit 1; }
# -y derives the public key from the private key: it fails on a malformed or passphrase-protected key.
# Output (the derived PUBLIC key) is discarded so nothing sensitive is printed.
ssh-keygen -y -P '' -f "$KEY" >/dev/null 2>&1 || { echo "REFUSED: the provided SSH private key is invalid or passphrase-protected"; exit 1; }
[[ -s "$KH" ]] || { echo "REFUSED: known_hosts is empty"; exit 1; }
# The pinned known_hosts must actually contain an entry usable for the configured host/port.
if [[ "$MILEPOST_SSH_PORT" == "22" ]]; then KH_QUERY="$MILEPOST_SSH_HOST"; else KH_QUERY="[$MILEPOST_SSH_HOST]:$MILEPOST_SSH_PORT"; fi
ssh-keygen -F "$KH_QUERY" -f "$KH" >/dev/null 2>&1 || { echo "REFUSED: known_hosts has no pinned entry for $KH_QUERY"; exit 1; }

cat > "$CFG" <<CFGEOF
Host milepost-production
  HostName $MILEPOST_SSH_HOST
  Port $MILEPOST_SSH_PORT
  User $MILEPOST_SSH_USER
  IdentityFile $KEY
  IdentitiesOnly yes
  BatchMode yes
  RequestTTY no
  StrictHostKeyChecking yes
  UserKnownHostsFile $KH
  PubkeyAuthentication yes
  PasswordAuthentication no
  KbdInteractiveAuthentication no
  PreferredAuthentications publickey
  ClearAllForwardings yes
  ForwardAgent no
  ForwardX11 no
CFGEOF
chmod 600 "$CFG"
echo "ssh configured: identities-only, batch mode, strict host-key checking, pinned known_hosts, no forwardings, publickey-only"
