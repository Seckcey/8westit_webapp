# Public operations files containment

Audit reference: M19-03 (G22), with source prevention for the unsafe tunnel
example in M19-02. This candidate does not close the remaining G22 database,
relay, password or live network findings.

## Source release

The two old `portal/public/mc-tunnel-kit/` files move to `ops/mc-tunnel-kit/`.
The canonical release builder includes both old paths in `deletions.tsv`;
operator references are outside its deployable areas. Its normal exact-source
baseline, backup, rollback and release locks still apply. Removing an exclusion
from a packaging list would leave old files live; use the actual deletion
manifest. Public service units and this retired public namespace must be
refused in new/changed release entries while remaining legal deletion/baseline
paths for the containment release.

No schema, application configuration, agent job, tunnel service or listener
change is needed. The inactive example requires verified known-hosts and binds
loopback, but is not a replacement for the old Docker networking arrangement.

## Reversible immediate containment (release owner only)

If the source release must wait, the release owner can review
`ops/mc-tunnel-kit/deny-public-operations.conf` and include its exact block
inside **only Milepost's HTTP and HTTPS virtual hosts**. It denies the retired
`/mc-tunnel-kit` namespace, including the two files and directory listing.
It does not affect agents, installers, exports or other applications.

1. Verify the actual host, Milepost virtual-host names/DocumentRoot and current
   release. Resolve the loaded files using `apache2ctl -S` and their real paths;
   do not assume `sites-enabled` entries are symlinks to `sites-available`.
   A loaded regular file may differ from the available template. Preserve all
   existing gateway `ProxyPass` entries. Hold the established release lock.
   Save root-only copies of the exact loaded vhost/config files with metadata
   and SHA-256 receipts.
2. Add only the reviewed block/include to those vhosts. Run Apache's config
   test before a graceful reload. Do not stop shared Apache. A failed test
   means restore the saved files before any reload.
3. Verify GET and HEAD return 403 or 404 for `/mc-tunnel-kit`, its trailing
   slash, `README.md`, and `mc-db-tunnel.service` over HTTP and HTTPS. Check
   cached CDN responses too; purge only those routes if cached content still
   returns. Do not print retrieved operational bodies into evidence.
4. Verify Milepost's ordinary login route and one established agent health
   path still respond as expected. Record host, release, timestamps, statuses,
   config fingerprints and the exact rollback location without secret bytes.
5. If acceptance fails, restore those exact saved vhost/config bytes, config
   test and gracefully reload, then recheck the ordinary routes. This restores
   the earlier exposure too, so record it as unresolved, not contained.

The canonical source release can follow the temporary block. Once its deletion
manifest is applied and both files are absent, retain the narrow block as
defense in depth or remove only that block in a reviewed config change. Verify
403/404 again after removal and preserve the normal source rollback. Any
rollback that restores old source files must keep the block in effect.

## Acceptance and scope

Repository guards exercise the actual release allow/deny helper, confirm safe
ordinary artifacts remain accepted, reject reintroduction of the retired
namespace and public service units, and check the source relocation. A release
artifact receipt must prove both old paths are deletions and neither operations
reference enters the archive's `files/` tree. Live route and user-path evidence
is recorded separately by the release owner; source tests alone do not prove
production containment.

## Coordinator containment receipt

On October 6, 2026 Pacific (evidence timestamp `20261007T043507Z`), the
coordinator verified host `milepost-ec2` / `ip-172-31-31-195` and source release
`97221b2cd7842a392c04cdd49651063f61aa7cbf`. All four namespace routes returned
403 for public GET and HEAD over both HTTP and HTTPS after a successful config
test and graceful reload. Ordinary Milepost login remained 200, unauthenticated
jobs 401, Safeharbor portal 302 and ID 302. Protected evidence and rollback:
`/var/lib/8west-release-evidence/security-public-ops-20261007T043507Z`.

The first attempt targeted an available HTTPS template rather than the distinct
loaded regular file. Its failed public-route check triggered a complete config
rollback before the corrected application. This is why loaded-path resolution
is required above. This initial containment receipt is separate from the
subsequent source-release proof below.

On October 7 UTC, the coordinator normally merged PR609 and deployed
`054210ee23b012eebfc807793c1643bba8faf363` on the same verified host after main
CI `37573518670` and mobile CI `37573518674` passed. The source release deleted
exactly the two exposed files, changed no other application file and verified
all 437 remaining source hashes, modes, sizes and link counts. The protected
receiver helper SHA-256 is
`e70b79e1094ffe197b16108a6c428d6d22baf215f922927af0771d6372c80117`.
The retained deny block returned 403 for GET/HEAD on all four HTTPS routes;
ordinary route statuses remained as above. Protected release evidence:
`/var/lib/8west-release-evidence/security609-054210ee-20261007`.
Canonical source backup:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261007T050510Z-054210ee23b012eebfc807793c1643bba8faf363.ZEMcjT`.
M19-03 is closed with source and live verification; M19-02 live tunnel/network
posture remains a separate open finding.
