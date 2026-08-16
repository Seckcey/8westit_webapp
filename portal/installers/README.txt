Out-of-band artifacts for the Agent Deployment console.

Never commit an installer or agent binary. A code merge is not permission to publish one of these
artifacts or enable its public delivery switch.

Windows
-------
Place the two generic MSI templates in this directory:

  agent-template-full.msi   (~24 MB, RustDesk bundled)
  agent-template-lite.msi   (~1 MB, agent downloads RustDesk on first run)

Build them on a Windows machine with agent\build-templates.ps1. Legacy delivery patches a client's
key into a template; immutable delivery serves reviewed, unchanged bytes under the evidence contract.

macOS
-----
Place signed/notarized release slices under installers/mac/ using the exact names required by
mac-install.php. Do not enable mac_agent until the real-Mac release gates and artifact checks pass.

Linux L1
--------
Place reviewed Debian packages under installers/linux/ with these exact names:

  milepost-agent-amd64.deb
  milepost-agent-arm64.deb

The linux_agent config must remain disabled until both package hashes and package_version match the
reviewed release. linux-install.php streams the same opened inode it hashes, and the root-run bootstrap
verifies SHA-256 plus Package, Version, Architecture, and the no-owned-config invariant before install.
The package must install an unprivileged milepost-agent systemd service. Signed APT repository metadata
and a real amd64/arm64 canary remain human release gates; this directory is not an APT repository.
