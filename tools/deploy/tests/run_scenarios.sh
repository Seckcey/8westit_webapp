#!/usr/bin/env bash
# Milepost deploy — deterministic test harness (Phase 1E). Exercises build_release.sh + remote_apply.sh +
# receiver.sh against THROWAWAY temp directories and STUBBED commands. No production network, no real SSH.
#
#   run_scenarios.sh <scenario>
#
# Exit 0 = the scenario passed; non-zero = failed (with a reason on stderr). The node wrapper
# (tests/repo/deploy_harness.test.js) runs one scenario per test.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
SCEN="${1:?usage: run_scenarios.sh <scenario>}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK" 2>/dev/null || true' EXIT

pass() { echo "SCENARIO $SCEN: PASS"; exit 0; }
fail() { echo "SCENARIO $SCEN: FAIL - $*" >&2; exit 1; }

REPO="" C0="" C1="" LIVE="" BACKUP="" STATE="" HTTP_OK="" HTTP_FAIL="" HTTP_TAMPER=""

make_repo() {
  REPO="$WORK/repo"; mkdir -p "$REPO"
  ( cd "$REPO" && git init -q && git config user.email t@example.invalid && git config user.name t && git config commit.gpgsign false )
  mkdir -p "$REPO/portal/lib" "$REPO/portal/public" "$REPO/portal/resources" "$REPO/portal/cron" "$REPO/portal/config" "$REPO/portal/db"
  printf '<?php\n// lib a\n' > "$REPO/portal/lib/a.php"
  printf '<?php\n// public b\n' > "$REPO/portal/public/b.php"
  printf 'resource c v1\n' > "$REPO/portal/resources/c.txt"
  printf '<?php\n// cron d\n' > "$REPO/portal/cron/d.php"
  printf '<?php\n// sample config (never deployed)\n' > "$REPO/portal/config/config.sample.php"
  printf 'CREATE TABLE x();\n' > "$REPO/portal/db/schema.sql"
  ( cd "$REPO" && git add -A && git commit -q -m c0 )
  C0="$(cd "$REPO" && git rev-parse HEAD)"
  printf '<?php\n// public b MODIFIED\n' > "$REPO/portal/public/b.php"   # modify
  printf '<?php\n// new public e\n' > "$REPO/portal/public/e.php"        # add
  rm "$REPO/portal/cron/d.php"                                          # delete
  printf '<?php\n// config sample changed (still never deployed)\n' > "$REPO/portal/config/config.sample.php"
  ( cd "$REPO" && git add -A && git commit -q -m c1 )
  C1="$(cd "$REPO" && git rev-parse HEAD)"
}

populate_live_from() { # <commit>
  local c="$1" p app
  LIVE="$WORK/live/webapp/portal"; mkdir -p "$LIVE/lib" "$LIVE/public" "$LIVE/resources" "$LIVE/cron" "$LIVE/config"
  while IFS= read -r -d '' p; do
    app="${p#portal/}"; mkdir -p "$LIVE/$(dirname "$app")"; ( cd "$REPO" && git show "$c:$p" ) > "$LIVE/$app"
  done < <( cd "$REPO" && git ls-tree -r -z --name-only "$c" -- portal/lib portal/public portal/resources portal/cron )
  printf '<?php return ["db_pass"=>"SUPER-SECRET-DO-NOT-PRINT-0000"];\n' > "$LIVE/config/config.php"
}

setup_common() {
  make_repo
  populate_live_from "$C0"
  BACKUP="$WORK/backups"; mkdir -p "$BACKUP"            # OUTSIDE the live tree
  STATE="$WORK/state/current.txt"; mkdir -p "$(dirname "$STATE")"
  HTTP_OK="$WORK/http_ok.sh";    printf '#!/usr/bin/env bash\nexit 0\n' > "$HTTP_OK"; chmod +x "$HTTP_OK"
  HTTP_FAIL="$WORK/http_fail.sh"; printf '#!/usr/bin/env bash\nexit 7\n' > "$HTTP_FAIL"; chmod +x "$HTTP_FAIL"
  # stub that CORRUPTS config.php before returning ok (to exercise the config-preservation rollback)
  HTTP_TAMPER="$WORK/http_tamper.sh"; printf '#!/usr/bin/env bash\nprintf "tampered" >> "%s/config/config.php"\nexit 0\n' "$LIVE" > "$HTTP_TAMPER"; chmod +x "$HTTP_TAMPER"
}

build() { # <cur> <tgt> <out>
  ( cd "$REPO" && bash "$DEPLOY/build_release.sh" "$1" "$2" "$3" ) ; }

apply() { # <mode> <archive> [http] -> prints output, returns exit code
  local http="${3:-$HTTP_OK}"
  MP_PORTAL_ROOT="$LIVE" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
  MP_BASE_URL="https://milepost.invalid/status" MP_HTTP_CHECK="bash $http" MP_PHP="php" \
    bash "$DEPLOY/remote_apply.sh" "$1" "$2"
}

# Craft a raw release archive from a directory tree ($1) into $2.
tar_dir() { tar --sort=name --owner=0 --group=0 --numeric-owner -C "$1" -czf "$2" files manifests 2>/dev/null || tar -C "$1" -czf "$2" files manifests; }

meta_json() { # <cur> <tgt> -> stdout
  printf '{ "kind":"milepost-portal-release","schemaVersion":"1.0.0","targetSha":"%s","expectedCurrentSha":"%s","generatedAtUtc":"2020-01-01T00:00:00Z" }\n' "$2" "$1"
}

case "$SCEN" in

  audit_success)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" || fail "audit should pass: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "no AUDIT OK: $out"
    pass ;;

  audit_drift)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"                       # corrupt a live file
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit should have FAILED on drift: $out"
    echo "$out" | grep -qE "MISMATCH|discrepanc" || fail "drift not reported: $out"
    pass ;;

  noop_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C0" "$O" || fail "no-op build failed"
    printf '%s\n' "$C0" > "$STATE"
    before="$(cat "$LIVE/public/b.php")"
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" || fail "no-op deploy should pass: $out"
    [ "$(cat "$LIVE/public/b.php")" = "$before" ] || fail "no-op changed a file"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state should still be C0"
    pass ;;

  changed_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" || fail "deploy should pass: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" || fail "changed file not applied"
    [ -f "$LIVE/public/e.php" ] || fail "new file not created"
    [ ! -f "$LIVE/cron/d.php" ] || fail "deleted file still present"
    [ "$(cat "$STATE")" = "$C1" ] || fail "state not advanced to C1"
    ls "$BACKUP"/milepost-backup-* >/dev/null 2>&1 || fail "no backup retained"
    pass ;;

  new_file_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; apply deploy "$O/milepost-release.tar.gz" >/dev/null 2>&1 || fail "deploy failed"
    [ -f "$LIVE/public/e.php" ] && grep -q "new public e" "$LIVE/public/e.php" || fail "new file wrong"
    pass ;;

  deletion_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; apply deploy "$O/milepost-release.tar.gz" >/dev/null 2>&1 || fail "deploy failed"
    [ ! -f "$LIVE/cron/d.php" ] || fail "deletion not applied"
    find "$BACKUP" -path '*deleted*cron/d.php' | grep -q . || fail "deleted file not backed up"
    pass ;;

  config_preserved)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    csum_before="$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')"
    apply deploy "$O/milepost-release.tar.gz" >/dev/null 2>&1 || fail "deploy failed"
    csum_after="$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')"
    [ "$csum_before" = "$csum_after" ] || fail "config.php was modified"
    pass ;;

  rollback_on_failure)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    # HTTP stub tampers config.php mid-deploy; the config-preservation check must fail -> rollback.
    out="$(apply deploy "$O/milepost-release.tar.gz" "$HTTP_TAMPER" 2>&1)" && fail "deploy should have failed"
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback occurred: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "b.php not restored (still shows MODIFIED)"
    [ ! -f "$LIVE/public/e.php" ] || fail "newly-created e.php not removed on rollback"
    [ -f "$LIVE/cron/d.php" ] || fail "deleted d.php not restored on rollback"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state advanced despite failure"
    pass ;;

  acceptance_failure_rollback)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply deploy "$O/milepost-release.tar.gz" "$HTTP_FAIL" 2>&1)" && fail "deploy should fail on acceptance"
    echo "$out" | grep -qi "acceptance" || fail "acceptance failure not reported: $out"
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback: $out"
    [ ! -f "$LIVE/public/e.php" ] || fail "e.php not rolled back"
    [ -f "$LIVE/cron/d.php" ] || fail "d.php not restored"
    pass ;;

  state_mismatch)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "0000000000000000000000000000000000000000" > "$STATE"
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" && fail "deploy should refuse on state mismatch"
    echo "$out" | grep -qi "state" || fail "state mismatch not reported: $out"
    pass ;;

  missing_baseline)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    rm -f "$STATE"                                             # no state file; live matches C0 baseline
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" || fail "deploy should bootstrap when live matches baseline: $out"
    echo "$out" | grep -qi "bootstrap" || fail "no bootstrap message: $out"
    [ "$(cat "$STATE")" = "$C1" ] || fail "state not written after bootstrap deploy"
    pass ;;

  malformed_sha)
    setup_common
    build "notahexsha" "$C1" "$WORK/rel" >/dev/null 2>&1 && fail "build accepted a malformed SHA"
    pass ;;

  archive_hash_mismatch)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    # tamper a packaged file so its content no longer matches the manifest sha256
    T="$WORK/tam"; rm -rf "$T"; mkdir -p "$T"; tar -xzf "$O/milepost-release.tar.gz" -C "$T"
    printf 'TAMPERED EXTRA BYTES\n' >> "$T/files/public/b.php"
    A="$WORK/tampered.tar.gz"; tar_dir "$T" "$A"
    out="$(apply deploy "$A" 2>&1)" && fail "deploy accepted a tampered archive"
    echo "$out" | grep -qi "sha256 mismatch" || fail "hash mismatch not reported: $out"
    pass ;;

  path_traversal|absolute_path|duplicate_path|case_collision|forbidden_dir|binary_reject)
    setup_common; T="$WORK/mal"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    meta_json "$C0" "$C1" > "$T/manifests/release-metadata.json"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"
    case "$SCEN" in
      path_traversal)  printf '%s\t%s\t%s\n' "../evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv"; mkdir -p "$T/files"; cp "$T/files/lib/a.php" "$T/files/../evil.php" 2>/dev/null || true ;;
      absolute_path)   printf '%s\t%s\t%s\n' "/etc/evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      duplicate_path)  printf 'lib/a.php\t%s\t%s\nlib/a.php\t%s\t%s\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      case_collision)  cp "$T/files/lib/a.php" "$T/files/lib/A.php"; printf 'lib/a.php\t%s\t%s\nlib/A.php\t%s\t%s\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      forbidden_dir)   mkdir -p "$T/files/config"; cp "$T/files/lib/a.php" "$T/files/config/x.php"; printf 'config/x.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      binary_reject)   cp "$T/files/lib/a.php" "$T/files/lib/x.msi"; printf 'lib/x.msi\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
    esac
    A="$WORK/mal.tar.gz"; tar_dir "$T" "$A"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply deploy "$A" 2>&1)" && fail "$SCEN was NOT rejected"
    pass ;;

  symlink_reject)
    setup_common; T="$WORK/sl"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    ln -s /etc/passwd "$T/files/lib/link.php" 2>/dev/null || { echo "SCENARIO $SCEN: PASS (symlinks unsupported here; enforced on Linux CI)"; exit 0; }
    [ -L "$T/files/lib/link.php" ] || { echo "SCENARIO $SCEN: PASS (no real symlink created; enforced on Linux CI)"; exit 0; }
    printf 'lib/a.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; meta_json "$C0" "$C1" > "$T/manifests/release-metadata.json"
    A="$WORK/sl.tar.gz"; tar_dir "$T" "$A"; printf '%s\n' "$C0" > "$STATE"
    out="$(apply deploy "$A" 2>&1)" && fail "symlink archive was NOT rejected"
    echo "$out" | grep -qi "symlink" || fail "symlink not reported: $out"
    pass ;;

  php_lint_fail)
    setup_common; T="$WORK/pl"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php this is not valid php (((\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    printf 'lib/a.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; meta_json "$C0" "$C1" > "$T/manifests/release-metadata.json"
    A="$WORK/pl.tar.gz"; tar_dir "$T" "$A"; printf '%s\n' "$C0" > "$STATE"
    before="$(cat "$LIVE/lib/a.php")"
    out="$(apply deploy "$A" 2>&1)" && fail "deploy accepted a php-lint failure"
    echo "$out" | grep -qi "php -l" || fail "php -l failure not reported: $out"
    [ "$(cat "$LIVE/lib/a.php")" = "$before" ] || fail "live changed despite php-lint failure"
    pass ;;

  lock_contention)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; mkdir -p "$BACKUP/.mp-deploy.lock"    # pre-hold the lock
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "should refuse when lock held"
    echo "$out" | grep -qi "lock" || fail "lock contention not reported: $out"
    pass ;;

  forced_command_allow)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    conf="$WORK/receiver.conf"
    { echo "MP_PORTAL_ROOT=$LIVE"; echo "MP_BACKUP_ROOT=$BACKUP"; echo "MP_STATE_FILE=$STATE"; echo "MP_BASE_URL=https://milepost.invalid/status"; echo "export MP_HTTP_CHECK=\"bash $HTTP_OK\""; } > "$conf"
    out="$(MILEPOST_RECEIVER_CONF="$conf" SSH_ORIGINAL_COMMAND="milepost-audit" bash "$DEPLOY/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "receiver rejected a valid milepost-audit: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not run audit: $out"
    pass ;;

  forced_command_reject)
    setup_common
    conf="$WORK/receiver.conf"; { echo "MP_PORTAL_ROOT=$LIVE"; echo "MP_BACKUP_ROOT=$BACKUP"; echo "MP_STATE_FILE=$STATE"; echo "MP_BASE_URL=https://milepost.invalid"; } > "$conf"
    for badcmd in "rm -rf /" "milepost-audit; rm -rf /" "bash" "" "milepost-deployX" "scp -t /tmp"; do
      if MILEPOST_RECEIVER_CONF="$conf" SSH_ORIGINAL_COMMAND="$badcmd" bash "$DEPLOY/receiver.sh" </dev/null >/dev/null 2>&1; then
        fail "receiver ACCEPTED a disallowed command: '$badcmd'"
      fi
    done
    pass ;;

  no_secret_output)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    out_audit="$(apply audit "$O/milepost-release.tar.gz" 2>&1 || true)"
    populate_live_from "$C0"; printf '%s\n' "$C0" > "$STATE"
    out_deploy="$(apply deploy "$O/milepost-release.tar.gz" 2>&1 || true)"
    if printf '%s\n%s\n' "$out_audit" "$out_deploy" | grep -q "SUPER-SECRET-DO-NOT-PRINT"; then
      fail "config.php secret content leaked into output"
    fi
    pass ;;

  *) fail "unknown scenario: $SCEN" ;;
esac
