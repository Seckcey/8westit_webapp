#!/usr/bin/env bash
# Milepost deploy — restricted SSH client setup (Phase 1E), run in the deployment job AFTER environment
# approval. Writes the deployment key and PINNED known_hosts from environment secrets and an ssh config
# that enforces batch, identities-only, strict host-key checking, and public-key-only auth. No trust on
# first use, no ssh-keyscan, no secret is ever printed, and no `set -x`.
set -euo pipefail
: "${SSH_PRIVATE_KEY:?}"; : "${SSH_KNOWN_HOSTS:?}"
: "${MILEPOST_SSH_HOST:?}"; : "${MILEPOST_SSH_PORT:?}"; : "${MILEPOST_SSH_USER:?}"

umask 077
mkdir -p "$HOME/.ssh"
KEY="$HOME/.ssh/milepost_deploy"
KH="$HOME/.ssh/milepost_known_hosts"
CFG="$HOME/.ssh/milepost_config"

# Write the key + known_hosts to files WITHOUT echoing their contents anywhere.
printf '%s\n' "$SSH_PRIVATE_KEY" > "$KEY"
printf '%s\n' "$SSH_KNOWN_HOSTS" > "$KH"
chmod 600 "$KEY" "$KH"

cat > "$CFG" <<CFGEOF
Host milepost-production
  HostName $MILEPOST_SSH_HOST
  Port $MILEPOST_SSH_PORT
  User $MILEPOST_SSH_USER
  IdentityFile $KEY
  IdentitiesOnly yes
  BatchMode yes
  StrictHostKeyChecking yes
  UserKnownHostsFile $KH
  PubkeyAuthentication yes
  PasswordAuthentication no
  KbdInteractiveAuthentication no
  PreferredAuthentications publickey
  ForwardAgent no
  ForwardX11 no
CFGEOF
chmod 600 "$CFG"
echo "ssh configured: identities-only, batch mode, strict host-key checking, pinned known_hosts, publickey-only"
