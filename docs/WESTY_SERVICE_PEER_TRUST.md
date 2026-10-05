# Westy service peer verification

## Problem and scope

On 8WV-FRANKIE, the installed 1.26.1 companion reported that it could not verify
the computer connection. The coordinator reproduced `OpenProcess(0x1000)`
returning `ERROR_ACCESS_DENIED` (5) from the ordinary AzureAD user to the
LocalSystem agent. Both installed executables had valid, matching signatures;
the expected companion path and absence of reparse points were separately
checked. This receipt identifies a local trust failure, not a provider outage.

The fix changes only how the ordinary companion authenticates the service end
of its existing local pairing pipe. It does not install anything, change service
or process ACLs, request elevation, add a service command, transfer handles,
expose agent credentials, change consent, or enable another pipe operation.
The 8 West IT 365 coordinator owns review, signing, release and endpoint acceptance.

## Trust decision

`ServicePeerIdentity` opens the **local** SCM with `SC_MANAGER_CONNECT`, then
the fixed service name `EightWestAgent` with only `SERVICE_QUERY_CONFIG |
SERVICE_QUERY_STATUS`. These query rights are normally available to local
authenticated users under Windows' default service descriptor. A hardened
machine that denies them fails closed; the application does not repair its ACL.

For the same open pipe connection it requires all of the following:

1. The kernel's pipe server PID is nonzero and its server session is 0.
2. The SCM reports that PID for `EightWestAgent`, in `SERVICE_RUNNING` and
   `SERVICE_WIN32_OWN_PROCESS`. Shared, interactive, stopped, paused and pending
   services are refused. The configured service type must also be own-process
   and its account must be `LocalSystem`.
3. The SCM command is exactly the quoted installed
   `%ProgramFiles%\8 West IT\Agent\EightWestAgent.exe` path (case insensitive),
   after resolving Program Files locally. Arguments, aliases, environment
   variables in the stored command, unquoted commands, other paths and other
   service names are not accepted.
4. The executing companion is at the exact installed
   `Agent\Westy\WestyDesktop.exe` path. The existing file checks still require
   both files and every ancestor to be free of reparse points, successful
   `WinVerifyTrust` with the existing revocation policy, and matching signer
   certificate thumbprints. This is certificate equality, not display-name
   equality. There is no runtime test switch or unsigned fallback.

Status is checked on either side of the configuration query. The same SCM
handle, connected pipe and original server PID are retained. Identity is
rechecked after signature verification and again after the bounded pipe read,
before parsing or retaining the pairing response. A stopped service, changed
PID or changed configuration is refused. A restart requires a new connection
and the complete trust decision. The kernel identity is captured once while
connected: an orderly broker close after its one complete reply does not
invalidate those bytes. The same client handle cannot reconnect to another
server. Incomplete replies and read failures are still refused.

The service still checks the companion's actual process image with
`OpenProcess`/`QueryFullProcessImageName`, its interactive session, exact path,
signature and publisher. LocalSystem can perform that direction of inspection.
Its pipe impersonation obtains the Windows user and logon SIDs with the
existing identification-only SQOS; the client supplies neither SID.

## Threat analysis and limits

| Attempt | Decision |
| --- | --- |
| User process squats on the pipe name | Kernel server PID/session does not match the fixed running service. No request is sent before verification. |
| Different service creates a pipe, including another SYSTEM service | Its PID does not match `EightWestAgent`; querying the actual service by fixed name is mandatory. |
| Expected service stopped, restarting, shared-process or misconfigured | State, PID, service type, account or exact command check fails. |
| Wrong or relocated companion; unsigned/tampered binary; different signer; reparse ancestor | Existing path/file/Authenticode/publisher checks refuse it. |
| Service changes while signatures or reply are being read | SCM recheck uses the same service handle and original kernel PID; stale status/config cannot authorize a response. An incomplete reply is refused; normal close after a complete reply is allowed. |
| Caller sends observation, shell, input, file, approval, token or HTTP operation | `DesktopPairingProtocol.Allows` accepts only the existing two-key `westy-desktop-v1` / `pair` request. No new operation exists. |
| Malformed reply | Size/newline, strict UTF-8, object/key/type, contract, ID, capability, HTTPS URL and expiry validation precede retention. Unknown fields are refused. No raw reply is logged. |

SCM configuration is **administrator-controlled trust metadata**, not a
measurement of loaded image bytes. Microsoft documents that changing the
configuration of a running service can describe its next start. This design
trusts the fixed administrator-installed service registration and the protected
installation, together with the kernel pipe identity. It does not defend
against an administrator/SYSTEM attacker replacing the service registration,
signer trust, loaded code or installed files. That attacker could also subvert
the previous file-based verifier. A release must restart the service onto its
reviewed signed candidate; a config query alone is not evidence of deployment.

There is no cached attestation or self-reported executable path from the pipe.
The optional broker's rate/length/time bounds, interactive-only client access
and omission of `CreateNewInstance`, response allowlist, agent credential
boundary, and consent/Stop/replay protections remain in force. Local denial of
service by pipe squatting or exhausting connections remains possible; this
change gives such a caller no service authority or pairing capability.

## Validation

`WestyDesktop.Peer.Tests` links the production trust/transport sources. Its
policy mode tests states, types, PID/session/account/command mismatch, companion
path, publisher comparison, the exact pair allowlist and malformed responses.
These are deterministic policy tests, not a live endpoint proof.

The `Windows companion launch` workflow also runs `Test-ServicePeer.ps1`, which
refuses to run outside a disposable GitHub-hosted Windows runner. It creates an
unsigned, backend-free **fixture** service, an unsigned fixture companion at the
expected paths, and a temporary local Users-only account. It changes no service
or process ACL and enables no privilege. It asserts the actual client token is
non-elevated/non-administrator, the old process-open call fails with error 5,
and the new SCM/pipe identity calls succeed. The complete production verifier
must then reject the unsigned fixture. Additional real calls refuse config
drift, another service and a service restart while a connection is held.
An orderly write-then-close fixture also verifies that rechecking the fixed
service accepts a complete reply even after the broker closes its pipe end.

Real Windows file checks use two already signed runner binaries with distinct
certificate thumbprints. Both pass individually; cross-publisher, unsigned
agent, unsigned companion, wrong process path/session and reparse-ancestor
checks fail. No artifact is signed and no trust store is modified. All test
pairing values are synthetic and never printed. Test services, processes, user
and task directories are cleaned up; the runner itself is disposable.

The hosted client is a standard user created by the test harness, not Frankie's
AzureAD interactive session. These tests do not establish successful pairing of
a signed production candidate, browser sign-in, correct tenant binding, provider
responses or endpoint consent. Existing 110 portable consent/contract checks,
Windows launch/MSI tests and repository CI remain applicable.

## Coordinator acceptance

Keep this PR open for review and ordinary CI. Do not use it to trigger signing,
installation or endpoint settings changes. After integration, the coordinator
must select an exact candidate SHA and a separately reviewed signing sequence.
The candidate advances the agent project and runtime fallback to **1.26.2** and
the MSI to **1.26.2.0**. This is the smallest patch increment above the installed
1.26.1 that permits the existing MSI major upgrade. The matching version guards
are aligned; no capability minimum, signing policy or old authorization receipt
changes. The companion's independent assembly remains 0.1.0.

On the authorized endpoint, verify hostname, candidate hashes/signatures and
same publisher, installed paths, actual running service PID/session and reviewed
SCM command. Start Westy through the normal interactive user without UAC and
confirm the peer-verification message is resolved. Do not loosen an ACL to make
it pass. Retain only result codes and public release/process metadata, never
pipe responses, pairing capabilities, agent tokens or protected configuration.

Then perform the genuine user sign-in, association, originating-surface replies,
Stop/reconnect and no-replay checks in the
[companion acceptance guide](WESTY_COMPANION_LAUNCH.md). The installed 1.26.1
laptop remains unchanged by this implementation task.

## Windows API references

- [Service security and access rights](https://learn.microsoft.com/en-us/windows/win32/services/service-security-and-access-rights)
- [QueryServiceStatusEx and PID validity](https://learn.microsoft.com/en-us/windows/win32/api/winsvc/nf-winsvc-queryservicestatusex)
- [QueryServiceConfigW and running-service configuration semantics](https://learn.microsoft.com/en-us/windows/win32/api/winsvc/nf-winsvc-queryserviceconfigw)
- [GetNamedPipeServerProcessId](https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-getnamedpipeserverprocessid)
- [GetNamedPipeServerSessionId](https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-getnamedpipeserversessionid)
