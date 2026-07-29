# Mission Control → Milepost DB tunnel — as-built record (2026-07-28)

**Status: LIVE.** mc.8westit.com is syncing from Milepost again as of
2026-07-28 11:55 UTC. This file records what is actually deployed — the
original step-by-step this replaced used port 3307 and system-level units;
the deployed version uses **port 13306** and **user-level systemd** (no root
needed on the VM).

## Why it broke

mc.8westit.com migrated from Linode (45.33.125.99) to the `coastline` VM on
2026-07-23. The AWS security group and the MySQL account were both pinned to
the old Linode IP, so every sync failed for 5 days. Rather than re-open port
3306 to a new IP (and re-break on any future move/IP change), MC now reaches
MySQL through an SSH tunnel. Port 3306 no longer needs any external exposure.

## Architecture

```
mission-control-lab-app-1 (docker)
  → host.docker.internal:13306 (host-gateway, set via extra_hosts in compose.yaml)
  → ssh -L 0.0.0.0:13306:127.0.0.1:3306  (user service mc-db-tunnel)
  → mc-tunnel@13.52.91.237               (tunnel-only sshd account)
  → 127.0.0.1:3306 mysqld                (user mission_control_readonly@127.0.0.1)
```

## Deployed pieces

**On the EC2 (13.52.91.237):**
- `mc-tunnel` user, nologin shell. `/home/mc-tunnel/.ssh/authorized_keys`:
  `no-agent-forwarding,no-pty,no-user-rc,no-X11-forwarding,permitopen="127.0.0.1:3306"`
  (Note: `restrict` must NOT be used — it silently disables forwarding even
  when `permitopen` is present.)
- MySQL: only `mission_control_readonly@127.0.0.1` remains (SELECT on
  `qygiabte_8westit_webapp.*`). The old `@45.33.125.99` account was dropped
  after verification. Password: see the 2026-07-28 chat / Frankie's records.

**On the VM (coastline), all user-level for `seckcey` (linger enabled):**
- Key: `~/.ssh/mc-tunnel-key` (600)
- Tunnel: `~/.config/systemd/user/mc-db-tunnel.service` → enabled, active
- Sync: `~/.config/systemd/user/mc-milepost-sync.{service,timer}` → every
  5 min, flock-guarded, runs:
  `docker compose -p mission-control-lab --env-file /srv/8west/secrets/mission-control/runtime.env --project-directory /srv/8west/apps/mission-control exec -T app php artisan mission-control:sync-milepost`
  (the `-p mission-control-lab` flag is REQUIRED — the project predates the
  directory name; without it compose invents empty containers)

**App wiring:**
- `/srv/8west/secrets/mission-control/runtime.env`:
  `MILEPOST_DB_HOST=host.docker.internal`, `MILEPOST_DB_PORT=13306`,
  user/password per above. Backups: `runtime.env.pre-tunnel-20260728T114556Z`
- `/srv/8west/apps/mission-control/compose.yaml`: `extra_hosts:
  ["host.docker.internal:host-gateway"]` on the app service.
  Backup: `compose.yaml.pre-tunnel-20260728T114556Z`

## Ops commands (on coastline, as seckcey)

```bash
systemctl --user status mc-db-tunnel          # tunnel state
journalctl --user -u mc-milepost-sync -n 20   # sync run history
systemctl --user list-timers mc-milepost-sync # next run
docker compose -p mission-control-lab --env-file /srv/8west/secrets/mission-control/runtime.env \
  --project-directory /srv/8west/apps/mission-control exec -T app \
  php artisan mission-control:sync-milepost   # manual sync
```

Verify in the UI: https://mc.8westit.com/operator/sync-status → "Current".

## Remaining task (AWS console, Frankie)

Remove the inbound security-group rule for TCP 3306 (45.33.125.99) on the
Milepost EC2 in us-west-1. Nothing external needs 3306 anymore.

## Recovery notes

- Port 3307 on coastline is occupied by another (root-owned) process — do not
  use it. 13306 is ours.
- If the feed breaks again: check `mc-db-tunnel` first, then run a manual
  sync and read the error. Do not re-open 3306 as a workaround.
