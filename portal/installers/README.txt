Out-of-band artifacts for the Agent Deployment console.

Never commit an installer or agent binary. A code merge is not permission to publish one of these
artifacts or enable its public delivery switch.

Windows
-------
Keep the release-pinned MSI templates here for agents using the update path without a catalog pin:

  agent-template-full.msi   (~24 MB, RustDesk bundled)
  agent-template-lite.msi   (~1 MB, agent downloads RustDesk on first run)

Windows setup links carry a signed share token. With installer_delivery.mode set to immutable, the
link downloads a .cmd bootstrap that fetches the verified installer. A pinned core catalog makes
the signed core MSI the primary download in either mode. Its bytes come from the published package.
With legacy mode and no core catalog pin, the portal serves no Windows installer.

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
