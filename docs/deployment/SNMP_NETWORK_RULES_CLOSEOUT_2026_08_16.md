# SNMP network rules production closeout — 2026-08-16

The protected four-table network-rules migration and default-off portal release were accepted on production
at `802266474d296b59cbe3e8bc570e3b3da978ff5d`. Signed-in acceptance confirmed the empty/default-off UI
before activation.

The bounded RPM canary used Agent 1.21.0 and the two approved SNMPv3 access points. An exact ShopAP
`wifi0ap1` outbound-discard policy (notifications off) evaluated only fresh complete interface evidence,
opened incident 1 from run 12 at 1.936877 packets/s, remained one incident across later breach samples,
and accepted a signed-in NOC acknowledgement by user 1. No delivery was queued or sent.

Recovery was proven without synthetic reports or device changes. Two additional notifications-off policies
opened from fresh evidence and both auto-resolved from run 34 at `2026-08-16 22:41:24 UTC`: `wifi1ap3`
outbound errors cleared at exactly 0.000000 packets/s, and `wifi0` outbound errors cleared at 0.118493
packets/s below its 0.14 clear threshold. Both retained `resolution_reason=recovered`.

Closeout disabled all three policies and notifications, removed the temporary rules/interface gates, and ran
the owner controller's exact stop path. Final audit: polling/interfaces/LLDP/discovery false, rules key
absent, zero enabled profiles, leases, unfinished runs, enabled policies, active incidents, or pending
deliveries; the pilot window and stop marker were absent and auto-stop was disarmed. The final config
SHA-256 was `5865c2550f839d0b761842045d5b5d50b340eb33b1289440253d14525a77ed15`.

One recoverable operator artifact remains as evidence of an earlier failed gate attempt:
`.snmp-health-pilot-operation.lock.erroneous-file-20260816T193637Z`. The live lock path was absent and every
later controller operation acquired and released the real lock normally.
