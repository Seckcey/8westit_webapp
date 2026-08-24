# Avast CloudCare compatibility for Milepost

This guide is for an administrator who can use the Avast Business or CloudCare
client on the local Windows endpoint but does not have access to the CloudCare
web console.

Milepost is designed to keep telemetry, enrollment, heartbeat, and realtime
management operating even when RustDesk remote-support provisioning is blocked.
An Avast detection against RustDesk should make remote support unavailable; it
should not require disabling Avast and should not take the Milepost service
offline.

## Security boundaries

Use the smallest exception that resolves a confirmed detection. Do not:

- disable Avast, stop Avast services, or turn off shields;
- change undocumented Avast registry values or service configuration;
- exclude all of `C:\Program Files`, `C:\Program Files (x86)`, or
  `C:\Windows\Temp`;
- allow every application or every remote address through the firewall;
- restore a quarantined file before verifying its source, signature, and hash.

Milepost does not automate Avast exceptions. Avast documents local manual
exceptions, but it does not document a supported local endpoint CLI or API for
persistently adding narrow File Shield or Behavior Shield exceptions. In
addition, a CloudCare console policy can override local settings. If a local
setting is unavailable, locked, or later disappears, a CloudCare console
administrator must make the corresponding narrow policy change.

Official Avast references:

- [Configure local antivirus exceptions](https://businesshelp.avast.com/Content/Products/AfB_Antivirus/ConfiguringSettings/ConfigAVExceptions.htm)
- [Configure Behavior Shield](https://businesshelp.avast.com/Content/Products/AfB_Antivirus/ConfiguringSettings/BehaviorShield.htm)
- [Configure CloudCare antivirus exclusions](https://businesshelp.avast.com/Content/Products/AfB_CloudCare/ConfiguringPolicies/ConfigAVExclusions.htm)
- [Configure application firewall rules](https://businesshelp.avast.com/Content/Products/AfB_Antivirus/ConfiguringSettings/ApplicationRules.htm)
- [Review and restore quarantined detections](https://businesshelp.avast.com/Content/Products/AfB_Antivirus/AntivirusManagement/ThreatDetections.htm)
- [Avast wildcard syntax](https://businesshelp.avast.com/Content/Products/General_Help/Additional/Wildcards.htm)

## Exact Milepost and RustDesk paths

The canonical 64-bit Milepost installation is:

```text
C:\Program Files\8 West IT\Agent\
C:\Program Files\8 West IT\Agent\EightWestAgent.exe
C:\Program Files\8 West IT\Agent\rustdesk-setup.exe
```

RustDesk installs separately at:

```text
C:\Program Files\RustDesk\
C:\Program Files\RustDesk\rustdesk.exe
```

Milepost 1.21.0 was accidentally packaged as x86. An endpoint being upgraded
from that release can temporarily also have:

```text
C:\Program Files (x86)\8 West IT\Agent\
C:\Program Files (x86)\8 West IT\Agent\EightWestAgent.exe
C:\Program Files (x86)\8 West IT\Agent\rustdesk-setup.exe
```

Both Milepost locations may temporarily need the same narrow exceptions while
an old 1.21.0 endpoint is being upgraded. Remove the legacy exceptions after the
upgrade is successful, the Milepost service points to the canonical x64
executable, and the old x86 tree no longer exists.

## Verify the files before adding an exception

Before treating a detection as a false positive:

1. Verify that `EightWestAgent.exe` has a valid Authenticode signature from
   `8 West Ventures, LLC`.
2. Verify that `rustdesk-setup.exe` has a valid upstream RustDesk vendor
   signature. Do not replace or re-sign it with the 8 West certificate.
3. For the RustDesk 1.4.8 installer currently pinned by Milepost, verify this
   SHA-256:

   ```text
   F0053229FA2A2459C8B86F326C3E7423018A72F010F9758DC21BE171B112D1B2
   ```

If the signature, signer, or expected hash does not match, do not run or restore
the file. Escalate it to 8 West IT.

## Add narrow local exceptions

Avast client labels vary slightly by release, but the documented local path is
`Menu > Settings > General > Exceptions`.

1. Open the local Avast Business or CloudCare client as a local administrator.
2. Open `Menu > Settings > General > Exceptions`.
3. Choose `Add Exception`. If `Add Advanced Exception` is available, use it
   to limit the exception to the component that recorded the detection.
4. Add the exact executable that Avast identified:

   - `C:\Program Files\8 West IT\Agent\EightWestAgent.exe`
   - `C:\Program Files\8 West IT\Agent\rustdesk-setup.exe`
   - `C:\Program Files\RustDesk\rustdesk.exe`

5. If an executable-only exception is insufficient and Avast records detections
   against supporting files, add only the relevant application folder. Avast's
   documented folder wildcard form uses a trailing `\*`:

   - `C:\Program Files\8 West IT\Agent\*`
   - `C:\Program Files\RustDesk\*`

6. During a 1.21.0 x86 upgrade only, the temporary legacy equivalents are:

   - `C:\Program Files (x86)\8 West IT\Agent\EightWestAgent.exe`
   - `C:\Program Files (x86)\8 West IT\Agent\rustdesk-setup.exe`
   - `C:\Program Files (x86)\8 West IT\Agent\*`

Use a Behavior Shield exception when Behavior Shield recorded the detection.
Use a File Shield exception when File Shield recorded it. Enable both only when
the local detection history shows that both components require them. If the
client offers CyberCapture or Hardened Mode scoping, apply an exception there
only when that named component blocked the verified executable.

Avast documents that Behavior Shield has more restrictive wildcard support
than ordinary file/path exclusions. Prefer the exact executable for Behavior
Shield and do not use a wildcard at the beginning or middle of its path.

Every local exception is reversible from the same Exceptions page. Record what
was added, why it was added, and remove temporary legacy exceptions after the
upgrade.

## Portal, realtime, and RustDesk network destinations

Milepost uses these management endpoints:

| Purpose | Destination | Endpoint connectivity |
| --- | --- | --- |
| Portal, enrollment, heartbeat, downloads | `https://support.8westit.com/` | Outbound TCP 443 |
| Realtime agent channel | `wss://rt.8westit.com/agent` | Outbound TCP 443 |
| RustDesk rendezvous/relay | `relay.8westit.com` | Outbound TCP 21115, 21116, and 21117; outbound UDP 21116 |

Only add a Web Shield URL exception when Avast's detection history identifies
the web component and the specific Milepost destination. Do not exclude all
HTTPS scanning. If the local UI requires URL-pattern syntax, keep it to:

```text
https://support.8westit.com/*
https://rt.8westit.com/*
```

The second entry represents the HTTPS/TLS host used by the realtime
`wss://rt.8westit.com/agent` channel. Do not add unrelated domains.

If Avast Firewall blocks connectivity, open the local client and go to
`Menu > Settings > Protection > Firewall > View Firewall Rules > Application Rules`.
Locate the exact executable, expand its rules, and choose `Add New Rule`. If it
is not listed, use `More > Allow new app` to select the exact executable, then
edit its rules so the finished configuration contains only the required narrow
entries. If the add-app flow created a broader default allow rule, replace it
with the narrow rules below.

Create these outbound application rules:

- for `EightWestAgent.exe`, Action `Allow`, Direction `Out`, Protocol `TCP`,
  Remote Port `443`;
- for `rustdesk.exe`, Action `Allow`, Direction `Out`, Protocol `TCP`, Remote
  Port `21115-21117`;
- for `rustdesk.exe`, Action `Allow`, Direction `Out`, Protocol `UDP`, Remote
  Port `21116`.

Avast's documented local Application Rules editor accepts an **IP Address**;
it does not document DNS hostnames in that field. Do not paste
`support.8westit.com`, `rt.8westit.com`, or `relay.8westit.com` into the IP
Address field and assume Avast will follow DNS changes. Immediately before
creating an address-scoped rule, resolve the current A and AAAA records with
these read-only commands:

```powershell
$milepostHosts = 'support.8westit.com', 'rt.8westit.com', 'relay.8westit.com'
foreach ($milepostHost in $milepostHosts) {
    Resolve-DnsName -Name $milepostHost -Type A -DnsOnly -ErrorAction Continue
    Resolve-DnsName -Name $milepostHost -Type AAAA -DnsOnly -ErrorAction Continue
}
```

Add only the current portal and realtime addresses to the
`EightWestAgent.exe` TCP 443 rule, and only the current relay addresses to the
two `rustdesk.exe` rules. Record the host, resolved addresses, and time. DNS
answers can change, so re-resolve them when connectivity changes and remove
stale addresses.

If current destination addresses cannot be maintained reliably, leave the
Address field unscoped but keep each rule limited to the exact executable,
outbound direction, protocol, and remote port(s) above. This is broader than an
IP-scoped rule because that executable can reach any address on those ports;
record that tradeoff and ask the CloudCare policy administrator for a managed
narrow rule when possible. Never replace it with a global port allow rule.

The RustDesk relay server may expose additional server-side/web-client ports,
but the Milepost Windows endpoint does not need a blanket TCP 21115-21119 rule.

## Quarantine and detection-history troubleshooting

1. Open the local Avast client and review its notifications and detection
   history. Note the detecting component, detection name, affected exact path,
   and time.
2. Open `Protection > Quarantine` if Avast moved the file.
3. Match the detection time with:

   - Windows System events from `Service Control Manager`;
   - Windows Application events from `.NET Runtime`,
     `Application Error`, or `Windows Error Reporting`;
   - `C:\ProgramData\8WestIT\Agent\agent.log`.

4. Verify the file as described above. For a confirmed false positive, use
   Avast's documented `Restore and add exception` action, then submit the
   suspected false positive to Avast for analysis when that option is
   available.
5. Confirm that the restored exception is limited to the exact application or
   folder. Never restore an unverified or mismatched file.

If a local exception is rejected or later overwritten, the endpoint is managed
by a CloudCare policy that must be changed by its console administrator.
Milepost cannot and should not override an explicit AV/EDR policy that prohibits
an RMM executable.

## Collect a read-only diagnostic report

Run the repository support script from an elevated PowerShell window so that
service and event-log details are available:

```powershell
powershell.exe -NoProfile -File .\agent\support\Get-MilepostEndpointDiagnostics.ps1
```

The script is read-only. It reports architecture, both uninstall registry
views, actual paths, signatures, the RustDesk setup hash, service states,
portal TCP 443 connectivity, SecurityCenter2 antivirus products, Avast
evidence, recent relevant events, legacy x86 detection, and a redacted tail of
`agent.log`.

It does not inspect persisted Milepost identity/configuration, print enrollment
credentials, change Avast, restart services, install software, or create an
output file. Review the console report before sharing it through a support
channel.

Do not collect or share a Windows Installer log from an enrollment-bearing
customer install. A legacy verbose (`/L*V`) log can include enrollment
material. Prefer the read-only report above. Milepost CI uses bounded status
and error logging only with synthetic identity data plus an automated secret
scan. If action-order evidence is specifically required, reproduce the upgrade
with synthetic identity data in an isolated lab; do not collect that diagnostic
from a customer endpoint.

Optional bounded collection parameters:

```powershell
powershell.exe -NoProfile -File .\agent\support\Get-MilepostEndpointDiagnostics.ps1 -EventLookbackHours 168 -LogTailLines 200
```

## Expected recovery

When only RustDesk is blocked:

- the `EightWestAgent` service remains Running and Automatic;
- Milepost telemetry and heartbeat continue;
- the portal continues to show the device online;
- remote support is degraded or unavailable;
- `agent.log` records the RustDesk failure and bounded retry;
- removing the confirmed narrow block allows a later RustDesk retry to
  provision successfully.

When Avast blocks `EightWestAgent.exe` itself, no in-process handler can log
after an external termination. The last successfully flushed startup phase,
Windows service/application events, and Avast detection time provide the best
available timeline. After the exact signed Milepost executable is allowed,
restart the Milepost service and confirm that it remains Running and resumes
heartbeat before retrying RustDesk.
