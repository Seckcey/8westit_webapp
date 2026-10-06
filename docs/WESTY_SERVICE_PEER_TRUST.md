# Westy service peer verification

## Problem and scope

On 8WV-FRANKIE, the installed 1.26.1 companion reported that it could not verify
the computer connection. The coordinator reproduced `OpenProcess(0x1000)`
returning `ERROR_ACCESS_DENIED` (5) from the ordinary AzureAD user to the
LocalSystem agent. Both installed executables had valid, matching signatures;
the expected companion path and absence of reparse points were separately
checked. This receipt identifies a local trust failure, not a provider outage.

The 1.26.2 fix changes how the ordinary companion authenticates the service end
of its existing local pairing pipe. The 1.26.3 continuation below repairs the
broker's logon SID lookup after that check. Neither change installs anything,
changes service or process ACLs, requests elevation, adds a service command,
transfers handles, exposes agent credentials, changes consent, or enables
another pipe operation.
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

## Logon identity correction (1.26.3)

After signed 1.26.2 was installed, the reported failure changed to the generic
connection message. The coordinator found no pairing/native requests in the
current and previous private support access logs and verified backend readiness
without creating a pairing. That narrowed investigation to the handshake; the
message change alone did not prove successful peer verification or connection.

The broker searched `WindowsIdentity.Groups` for a logon SID, then returned
silently when absent. The .NET Framework implementation deliberately excludes
groups marked `SE_GROUP_LOGON_ID`, so this collection cannot supply that SID.
A real net48 named-pipe regression reproduces the missing managed-group value
and a present dedicated native logon value for the same Identification token.
The earlier hypothesis that reading the pipe first was required to make
`RunAsClient` work did not reproduce and is not the diagnosed cause.

`DesktopPairingIdentity` now queries `GetTokenInformation(TokenLogonSid)` on
the actual impersonated pipe token, alongside its user SID. The token's
`TokenSessionId` must match the verified client process session. SYSTEM,
anonymous, missing identities, missing/malformed logon records, disabled or
deny-only records and session mismatches fail closed. Native buffers are bounded
and freed; the SID pointer, revision, subauthority count, logon shape and flags
are checked before use. The helper neither opens a substitute process token nor
accepts a caller-supplied identity. Identification SQOS and all path/signature
checks remain unchanged; impersonation is reverted before the authenticated HTTP
call. The exact, bounded pair request is read before token inspection, following
the documented pipe sequence.

Admitted attempts now write `phase=desktop_pairing` checkpoints to the existing
protected agent log. `stage` is one of `listen`, `peer`, `request`, `identity`,
`api`, `reply`; `outcome` is a fixed result with elapsed milliseconds and, on
error, exception type/HRESULT, optional native code and numeric HTTP status.
No SID, username, pairing value, credential, URL, request/response, exception
message, stack or inner message is logged. The existing log location and ACL
are unchanged. Rate-limited attempts are still dropped before work begins.

`api/started` means the broker reached its API stage; only backend evidence
establishes receipt. `reply/sent` means a bounded response was written, including
backend refusals; it is not successful pairing, sign-in or consent. A known
local failure can return only `{ok:false,reason:<fixed code>}` after companion
trust and the exact request passed. No reply is appended after a write starts,
and reporting never extends the deadline. The UI distinguishes Windows identity,
agent readiness, incomplete local exchange, backend failure and timeout. Existing
15-second overall, 10-second API and companion read limits remain unchanged.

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
That fixture now invokes the production identity helper as SYSTEM and compares
the resulting user/logon identities with the actual client's process token,
entirely in memory. It proves the old managed-group lookup omits the logon SID,
Identification SQOS persists, a wrong session is refused and impersonation is
reverted. Only a fixed fixture refusal result leaves the service; no identity or
successful pairing material is exported. Independent local pipe tests cover
anonymous clients, malformed native records and diagnostics privacy.

Real Windows file checks use two already signed runner binaries with distinct
certificate thumbprints. Both pass individually; cross-publisher, unsigned
agent, unsigned companion, wrong process path/session and reparse-ancestor
checks fail. No artifact is signed and no trust store is modified. All test
pairing values are synthetic and never printed. Test services, processes, user
and task directories are cleaned up; the runner itself is disposable.

The hosted client is a standard user created by the test harness, not Frankie's
AzureAD interactive session. These tests do not establish successful pairing of
a signed production candidate, browser sign-in, correct tenant binding, provider
responses or endpoint consent. The 115 portable consent/contract/message checks,
Windows launch/MSI tests and repository CI remain applicable.

## Coordinator acceptance

Keep this PR open for review and ordinary CI. Do not use it to trigger signing,
installation or endpoint settings changes. After integration, the coordinator
must select an exact candidate SHA and a separately reviewed signing sequence.
The candidate advances the agent project and runtime fallback to **1.26.3** and
the MSI to **1.26.3.0**. This is the smallest patch increment above the installed
1.26.2 that permits the existing MSI major upgrade. The matching version guards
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
[companion acceptance guide](WESTY_COMPANION_LAUNCH.md). The installed 1.26.2
laptop remains unchanged by this implementation task.

## Windows API references

- [.NET Framework WindowsIdentity.Groups filtering](https://github.com/Microsoft/referencesource/blob/main/mscorlib/system/security/principal/windowsidentity.cs)
- [TokenLogonSid and TokenSessionId](https://learn.microsoft.com/en-us/windows/win32/api/winnt/ne-winnt-token_information_class)
- [GetTokenInformation buffer and access contract](https://learn.microsoft.com/en-us/windows/win32/api/securitybaseapi/nf-securitybaseapi-gettokeninformation)
- [Named-pipe client impersonation](https://learn.microsoft.com/en-us/windows/win32/api/namedpipeapi/nf-namedpipeapi-impersonatenamedpipeclient)
- [Service security and access rights](https://learn.microsoft.com/en-us/windows/win32/services/service-security-and-access-rights)
- [QueryServiceStatusEx and PID validity](https://learn.microsoft.com/en-us/windows/win32/api/winsvc/nf-winsvc-queryservicestatusex)
- [QueryServiceConfigW and running-service configuration semantics](https://learn.microsoft.com/en-us/windows/win32/api/winsvc/nf-winsvc-queryserviceconfigw)
- [GetNamedPipeServerProcessId](https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-getnamedpipeserverprocessid)
- [GetNamedPipeServerSessionId](https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-getnamedpipeserversessionid)
