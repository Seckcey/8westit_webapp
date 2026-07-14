#!/usr/bin/env bash
# Milepost deploy — deterministic test harness (Phase 1E). Exercises build_release.sh + remote_apply.sh +
# receiver.sh + validate_gate.sh + revalidate_after_approval.sh + ssh_setup.sh + verify_archive.sh against
# THROWAWAY temp directories and STUBBED commands. No production network, no real SSH.
#
#   run_scenarios.sh <scenario>
#
# Exit 0 = the scenario passed; non-zero = failed (with a reason on stderr). The node wrapper
# (tests/repo/deploy_harness.test.js) runs one scenario per test.
#
# Security scenarios that need a genuinely malicious on-disk fixture (real symlink / hard link / unix
# permission enforcement) self-skip-as-PASS only where the OS cannot create the fixture (Windows dev). On
# the Linux CI runner they all execute for real.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
SCEN="${1:?usage: run_scenarios.sh <scenario>}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK" 2>/dev/null || true' EXIT

pass()      { echo "SCENARIO $SCEN: PASS"; exit 0; }
skip_pass() { echo "SCENARIO $SCEN: PASS ($*; enforced on Linux CI)"; exit 0; }
fail()      { echo "SCENARIO $SCEN: FAIL - $*" >&2; exit 1; }

REPO="" C0="" C1="" LIVE="" PUBLIC="" BACKUP="" STATE="" HTTP_OK="" HTTP_FAIL="" HTTP_TAMPER=""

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
  LIVE="$WORK/live/webapp/portal"; PUBLIC="$WORK/live"
  mkdir -p "$LIVE/lib" "$LIVE/public" "$LIVE/resources" "$LIVE/cron" "$LIVE/config"
  # clear any prior deployable content so repopulation is exact
  rm -rf "$LIVE/lib" "$LIVE/public" "$LIVE/resources" "$LIVE/cron"; mkdir -p "$LIVE/lib" "$LIVE/public" "$LIVE/resources" "$LIVE/cron"
  while IFS= read -r -d '' p; do
    app="${p#portal/}"; mkdir -p "$LIVE/$(dirname "$app")"; ( cd "$REPO" && git show "$c:$p" ) > "$LIVE/$app"
  done < <( cd "$REPO" && git ls-tree -r -z --name-only "$c" -- portal/lib portal/public portal/resources portal/cron )
  printf '<?php return ["db_pass"=>"SUPER-SECRET-DO-NOT-PRINT-0000"];\n' > "$LIVE/config/config.php"
}

setup_common() {
  make_repo
  populate_live_from "$C0"
  BACKUP="$WORK/backups"; mkdir -p "$BACKUP"            # OUTSIDE public_html
  STATE="$WORK/state/current.txt"; mkdir -p "$(dirname "$STATE")"
  HTTP_OK="$WORK/http_ok.sh";    printf '#!/usr/bin/env bash\nexit 0\n' > "$HTTP_OK"; chmod +x "$HTTP_OK"
  HTTP_FAIL="$WORK/http_fail.sh"; printf '#!/usr/bin/env bash\nexit 7\n' > "$HTTP_FAIL"; chmod +x "$HTTP_FAIL"
  HTTP_TAMPER="$WORK/http_tamper.sh"; printf '#!/usr/bin/env bash\nprintf "tampered" >> "%s/config/config.php"\nexit 0\n' "$LIVE" > "$HTTP_TAMPER"; chmod +x "$HTTP_TAMPER"
}

build() { # <cur> <tgt> <out>
  ( cd "$REPO" && bash "$DEPLOY/build_release.sh" "$1" "$2" "$3" ) ; }

# Run remote_apply against the throwaway roots. Extra KEY=VAL env overrides may be appended as $4..$N.
apply() { # <mode> <archive> [http-stub]
  local http="${3:-$HTTP_OK}"
  MP_PORTAL_ROOT="$LIVE" MP_PUBLIC_HTML_ROOT="$PUBLIC" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
  MP_BASE_URL="https://milepost.invalid" MP_HTTP_CHECK="bash $http" MP_PHP="php" \
    bash "$DEPLOY/remote_apply.sh" "$1" "$2"
}

apply_expect_reject() { # <mode> <archive> [grep-pattern]
  local out; out="$(apply "$1" "$2" 2>&1)" && fail "not rejected: $out"
  [[ -n "${3:-}" ]] && { echo "$out" | grep -qiE "$3" || fail "expected /$3/ in: $out"; }
  return 0
}

tar_dir() { tar --sort=name --owner=0 --group=0 --numeric-owner -C "$1" -czf "$2" files manifests 2>/dev/null || tar -C "$1" -czf "$2" files manifests; }

# Write strict metadata whose counts EXACTLY match the manifest line counts in <dir>.
write_meta() { # <dir> <cur> <tgt>
  local d="$1" cur="$2" tgt="$3" cn dn bn
  cn=$(wc -l < "$d/manifests/changed.tsv" 2>/dev/null | tr -d ' '); cn=${cn:-0}
  dn=$(wc -l < "$d/manifests/deletions.tsv" 2>/dev/null | tr -d ' '); dn=${dn:-0}
  bn=$(wc -l < "$d/manifests/baseline.tsv" 2>/dev/null | tr -d ' '); bn=${bn:-0}
  cat > "$d/manifests/release-metadata.json" <<J
{ "kind":"milepost-portal-release","schemaVersion":"1.0.0","targetSha":"$tgt","expectedCurrentSha":"$cur","generatedAtUtc":"2020-01-01T00:00:00Z","changedCount":$cn,"deletedCount":$dn,"baselineCount":$bn,"deployRootAppRelativeAreas":["lib","public","resources","cron"] }
J
}

# Craft a minimal VALID release tree at <dir> (one file lib/a.php, empty deletions/baseline, valid meta).
craft_tree() { # <dir>
  local T="$1" sha sz; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
  printf '<?php\n// a\n' > "$T/files/lib/a.php"
  sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
  printf 'lib/a.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv"
  : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"
  write_meta "$T" "$C0" "$C1"
}

# Local git repo with a bare origin (for the CI-gate scripts). Sets GREPO + GSHA.
setup_git_origin() {
  local R="$WORK/gitrepo" O="$WORK/origin.git"
  git init -q --bare "$O"
  git init -q "$R"
  ( cd "$R" && git config user.email a@b.invalid && git config user.name a && git config commit.gpgsign false
    printf 'x\n' > f.txt && git add -A && git commit -q -m init && git branch -M main && git remote add origin "$O" && git push -q origin main )
  GREPO="$R"; GSHA="$( cd "$R" && git rev-parse HEAD )"
}
# Fake `gh` that applies the code's --jq expression to $GH_RUNS_JSON (needs jq, present on ubuntu CI).
gh_stub() {
  mkdir -p "$WORK/bin"
  cat > "$WORK/bin/gh" <<'STUB'
#!/usr/bin/env bash
jqexpr=""
for ((i=1;i<=$#;i++)); do if [[ "${!i}" == "--jq" ]]; then j=$((i+1)); jqexpr="${!j}"; fi; done
if [[ -n "$jqexpr" ]]; then jq -r "$jqexpr" < "$GH_RUNS_JSON"; else cat "$GH_RUNS_JSON"; fi
STUB
  chmod +x "$WORK/bin/gh"
}

case "$SCEN" in

  # ---------------------------------------------------------------------------------------------- #
  # Original happy-path + core behaviors
  # ---------------------------------------------------------------------------------------------- #
  audit_success)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" || fail "audit should pass: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "no AUDIT OK: $out"
    pass ;;

  audit_drift)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"
    apply_expect_reject audit "$O/milepost-release.tar.gz" "MISMATCH|discrepanc"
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
    find "$LIVE" -name '*.mp-tmp.*' | grep -q . && fail "temp sibling left behind"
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
    out="$(apply deploy "$O/milepost-release.tar.gz" "$HTTP_TAMPER" 2>&1)" && fail "deploy should have failed"
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback occurred: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "b.php not restored (still shows MODIFIED)"
    [ ! -f "$LIVE/public/e.php" ] || fail "newly-created e.php not removed on rollback"
    [ -f "$LIVE/cron/d.php" ] || fail "deleted d.php not restored on rollback"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state advanced despite failure"
    find "$LIVE" -name '*.mp-tmp.*' | grep -q . && fail "temp sibling left behind on rollback"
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
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "state"
    pass ;;

  missing_baseline)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    rm -f "$STATE"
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
    T="$WORK/tam"; rm -rf "$T"; mkdir -p "$T"; tar -xzf "$O/milepost-release.tar.gz" -C "$T"
    printf 'TAMPERED EXTRA BYTES\n' >> "$T/files/public/b.php"
    A="$WORK/tampered.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject deploy "$A" "sha256 mismatch"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C1 — malicious archives (rejected BEFORE any member is written; sentinel proves no outside write)
  # ---------------------------------------------------------------------------------------------- #
  archive_member_traversal)
    setup_common; craft_tree "$WORK/mt"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; s_before="$(sha256sum "$SENT" | awk '{print $1}')"
    A="$WORK/mt.tar.gz"
    tar --transform='s|^files/lib/a.php|../../SENTINEL|' -C "$WORK/mt" -czf "$A" files manifests 2>/dev/null \
      || skip_pass "tar --transform unavailable"
    apply_expect_reject audit "$A" "disallowed entry|traversal"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$s_before" ] || fail "sentinel outside staging was modified"
    pass ;;

  archive_member_absolute)
    setup_common; craft_tree "$WORK/ma"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; s_before="$(sha256sum "$SENT" | awk '{print $1}')"
    A="$WORK/ma.tar.gz"
    tar -P --transform='s|^files/lib/a.php|/mp-evil-absolute|' -C "$WORK/ma" -czf "$A" files manifests 2>/dev/null \
      || skip_pass "tar --transform/-P unavailable"
    apply_expect_reject audit "$A" "disallowed entry|absolute"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$s_before" ] || fail "sentinel modified"
    pass ;;

  archive_symlink_member)
    setup_common; craft_tree "$WORK/sl"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; s_before="$(sha256sum "$SENT" | awk '{print $1}')"
    ln -s /etc/passwd "$WORK/sl/files/lib/link.php" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$WORK/sl/files/lib/link.php" ] || skip_pass "no real symlink created"
    A="$WORK/sl.tar.gz"; tar_dir "$WORK/sl" "$A"
    apply_expect_reject audit "$A" "link|regular"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$s_before" ] || fail "sentinel modified"
    pass ;;

  archive_hardlink_member)
    setup_common; craft_tree "$WORK/hl"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; s_before="$(sha256sum "$SENT" | awk '{print $1}')"
    ln "$WORK/hl/files/lib/a.php" "$WORK/hl/files/lib/hard.php" 2>/dev/null || skip_pass "hard links unsupported"
    links="$(stat -c '%h' "$WORK/hl/files/lib/a.php" 2>/dev/null || echo 1)"
    [ "${links:-1}" -gt 1 ] 2>/dev/null || skip_pass "hard link not created"
    printf 'lib/hard.php\t%s\t%s\n' "$(sha256sum "$WORK/hl/files/lib/hard.php" | awk '{print $1}')" "$(wc -c < "$WORK/hl/files/lib/hard.php" | tr -d ' ')" >> "$WORK/hl/manifests/changed.tsv"
    write_meta "$WORK/hl" "$C0" "$C1"
    A="$WORK/hl.tar.gz"; tar_dir "$WORK/hl" "$A"
    apply_expect_reject audit "$A" "link|regular"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$s_before" ] || fail "sentinel modified"
    pass ;;

  archive_oversize)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    out="$(MP_PORTAL_ROOT="$LIVE" MP_PUBLIC_HTML_ROOT="$PUBLIC" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_ARCHIVE_BYTES=50 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" \
      && fail "oversize archive accepted"
    echo "$out" | grep -qi "too large" || fail "size limit not reported: $out"
    pass ;;

  archive_empty)
    setup_common; : > "$WORK/empty.tar.gz"
    apply_expect_reject audit "$WORK/empty.tar.gz" "empty"
    pass ;;

  archive_unexpected_toplevel)
    setup_common; craft_tree "$WORK/ut"; mkdir -p "$WORK/ut/evil"; printf 'x\n' > "$WORK/ut/evil/x.php"
    A="$WORK/ut.tar.gz"; tar --sort=name -C "$WORK/ut" -czf "$A" files manifests evil 2>/dev/null || tar -C "$WORK/ut" -czf "$A" files manifests evil
    apply_expect_reject audit "$A" "disallowed entry"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C2 — CI gate (latest push run) + post-approval revalidation
  # ---------------------------------------------------------------------------------------------- #
  gate_pass)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    setup_git_origin; gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"}]}\n' "$GSHA" > "$WORK/runs.json"
    out="$( cd "$GREPO" && GH_RUNS_JSON="$WORK/runs.json" PATH="$WORK/bin:$PATH" \
      GITHUB_REF=refs/heads/main GITHUB_SHA="$GSHA" GITHUB_REPOSITORY=o/r GH_TOKEN=x \
      EXPECTED_SHA="$GSHA" EXPECTED_CURRENT_SHA=0000000000000000000000000000000000000000 \
      bash "$DEPLOY/validate_gate.sh" 2>&1 )" || fail "gate should PASS on a green latest run: $out"
    echo "$out" | grep -q "GATE OK" || fail "no GATE OK: $out"
    pass ;;

  latest_ci_failed)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    setup_git_origin; gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"},{"head_sha":"%s","event":"push","run_started_at":"2020-01-02T00:00:00Z","conclusion":"failure"}]}\n' "$GSHA" "$GSHA" > "$WORK/runs.json"
    ( cd "$GREPO" && GH_RUNS_JSON="$WORK/runs.json" PATH="$WORK/bin:$PATH" \
      GITHUB_REF=refs/heads/main GITHUB_SHA="$GSHA" GITHUB_REPOSITORY=o/r GH_TOKEN=x \
      EXPECTED_SHA="$GSHA" EXPECTED_CURRENT_SHA=0000000000000000000000000000000000000000 \
      bash "$DEPLOY/validate_gate.sh" >/dev/null 2>&1 ) && fail "gate accepted a newer FAILED run after an older success"
    pass ;;

  post_approval_drift)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    setup_git_origin; gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"}]}\n' "$GSHA" > "$WORK/runs.json"
    printf '{ "targetSha":"%s","expectedCurrentSha":"0000000000000000000000000000000000000000" }\n' "$GSHA" > "$WORK/meta.json"
    ( cd "$GREPO" && printf 'y\n' >> f.txt && git commit -qam more && git push -q origin main )   # main moves during approval
    out="$( cd "$GREPO" && GH_RUNS_JSON="$WORK/runs.json" PATH="$WORK/bin:$PATH" \
      GITHUB_REF=refs/heads/main GITHUB_SHA="$GSHA" GITHUB_REPOSITORY=o/r GH_TOKEN=x \
      EXPECTED_SHA="$GSHA" EXPECTED_CURRENT_SHA=0000000000000000000000000000000000000000 META_PATH="$WORK/meta.json" \
      bash "$DEPLOY/revalidate_after_approval.sh" 2>&1 )" && fail "revalidation accepted a stale tip"
    echo "$out" | grep -qi "no longer the tip" || fail "tip-drift not reported: $out"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C3 — race-free gate, state validation, count-not-in-exit
  # ---------------------------------------------------------------------------------------------- #
  live_drift_with_state)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"                       # state agrees...
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"                # ...but the live tree drifted
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "drift"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "a drifted deploy mutated the tree"
    pass ;;

  over_255_discrepancies)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    for i in $(seq 1 300); do printf 'x' > "$LIVE/lib/extra_$i.php"; done   # 300 unexpected files
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit passed despite 300 discrepancies"
    echo "$out" | grep -qiE "300 discrep|discrepanc" || fail "count not reported (exit-code wrap?): $out"
    pass ;;

  lock_before_baseline)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; mkdir -p "$BACKUP/.mp-deploy.lock"   # pre-hold the lock
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "lock"       # must fail on the lock, before mutating
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "mutated the tree despite lock contention"
    pass ;;

  state_extra_content)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\nEXTRA JUNK\n' "$C0" > "$STATE"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "state"
    pass ;;

  state_multiple_shas)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s %s\n' "$C0" "$C1" > "$STATE"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "state"
    pass ;;

  state_symlink)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    rm -f "$STATE"; printf '%s\n' "$C0" > "$WORK/realstate"
    ln -s "$WORK/realstate" "$STATE" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$STATE" ] || skip_pass "no real symlink created"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "symlink"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C4 — universal rollback (failure at the final state-write stage) + prior-state restoration
  # ---------------------------------------------------------------------------------------------- #
  state_write_failure_rollback)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    chmod 500 "$(dirname "$STATE")" 2>/dev/null || true
    if ( : > "$(dirname "$STATE")/.probe" ) 2>/dev/null; then rm -f "$(dirname "$STATE")/.probe"; chmod 755 "$(dirname "$STATE")"; skip_pass "unix perms not enforced"; fi
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" && { chmod 755 "$(dirname "$STATE")"; fail "deploy should fail when state cannot be written"; }
    chmod 755 "$(dirname "$STATE")" 2>/dev/null || true
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback on state-write failure: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "b.php not restored after state-write failure"
    [ ! -f "$LIVE/public/e.php" ] || fail "e.php not removed after rollback"
    [ -f "$LIVE/cron/d.php" ] || fail "d.php not restored after rollback"
    [ "$(cat "$STATE")" = "$C0" ] || fail "prior state not restored (expected C0)"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C5 — rename/move/copy delta, git tree-mode rejection, strict metadata
  # ---------------------------------------------------------------------------------------------- #
  rename_deploy)
    R="$WORK/rr"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"; printf '<?php\n// old\n' > "$R/portal/lib/old.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git mv portal/lib/old.php portal/lib/new.php && git commit -q -m ren ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -qx 'lib/new.php	'"$(sha256sum "$O/files/lib/new.php" | awk '{print $1}')"'	'"$(wc -c < "$O/files/lib/new.php" | tr -d ' ')" "$O/manifests/changed.tsv" || grep -q '^lib/new.php	' "$O/manifests/changed.tsv" || fail "renamed new path not added"
    grep -qx 'lib/old.php' "$O/manifests/deletions.tsv" || fail "renamed old path not deleted"
    pass ;;

  move_out_deploy)
    R="$WORK/mo"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib" "$R/portal/config"; printf '<?php\n// x\n' > "$R/portal/lib/x.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git mv portal/lib/x.php portal/config/x.php && git commit -q -m moveout ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -qx 'lib/x.php' "$O/manifests/deletions.tsv" || fail "move-out did not delete old deployable path"
    [ -s "$O/manifests/changed.tsv" ] && fail "move-out should not add anything (target is out of scope)"
    pass ;;

  move_in_deploy)
    R="$WORK/mi"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib" "$R/portal/config"; printf '<?php\n// y\n' > "$R/portal/config/y.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git mv portal/config/y.php portal/lib/y.php && git commit -q -m movein ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -q '^lib/y.php	' "$O/manifests/changed.tsv" || fail "move-in did not add the new deployable path"
    [ -s "$O/manifests/deletions.tsv" ] && fail "move-in should not delete anything (source was out of scope)"
    pass ;;

  copy_deploy)
    R="$WORK/cp"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"; printf '<?php\n// src identical content for copy detection\n' > "$R/portal/lib/src.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    cp "$R/portal/lib/src.php" "$R/portal/lib/copy.php"
    ( cd "$R" && git add -A && git commit -q -m copy ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -q '^lib/copy.php	' "$O/manifests/changed.tsv" || fail "copy destination not added"
    grep -qx 'lib/src.php' "$O/manifests/deletions.tsv" && fail "copy must NOT delete the source"
    pass ;;

  git_symlink_reject)
    R="$WORK/gs"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"; printf '<?php\n// base\n' > "$R/portal/lib/base.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    blob="$( cd "$R" && printf '/etc/passwd' | git hash-object -w --stdin )"
    ( cd "$R" && git update-index --add --cacheinfo 120000,"$blob",portal/lib/link.php && git commit -q -m symlink ); A1="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$WORK/rel" >/dev/null 2>&1 ) && fail "build accepted a git symlink-mode entry"
    pass ;;

  git_gitlink_reject)
    R="$WORK/gl"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"; printf '<?php\n// base\n' > "$R/portal/lib/base.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git update-index --add --cacheinfo 160000,0000000000000000000000000000000000000001,portal/lib/sub && git commit -q -m gitlink ); A1="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$WORK/rel" >/dev/null 2>&1 ) && fail "build accepted a gitlink/submodule entry"
    pass ;;

  metadata_count_mismatch)
    setup_common; craft_tree "$WORK/mc"
    # declare a wrong changedCount while the manifest has exactly one entry
    sed 's/"changedCount":1/"changedCount":5/' "$WORK/mc/manifests/release-metadata.json" > "$WORK/mc/manifests/rm.tmp" && mv "$WORK/mc/manifests/rm.tmp" "$WORK/mc/manifests/release-metadata.json"
    A="$WORK/mc.tar.gz"; tar_dir "$WORK/mc" "$A"
    apply_expect_reject audit "$A" "changedCount|metadata"
    pass ;;

  metadata_malformed_json)
    setup_common; craft_tree "$WORK/mj"
    printf '{ this is not valid json ]\n' > "$WORK/mj/manifests/release-metadata.json"
    A="$WORK/mj.tar.gz"; tar_dir "$WORK/mj" "$A"
    apply_expect_reject audit "$A" "metadata"
    pass ;;

  metadata_duplicate_key)
    setup_common; craft_tree "$WORK/dk"
    printf '{ "kind":"milepost-portal-release","kind":"evil","schemaVersion":"1.0.0","targetSha":"%s","expectedCurrentSha":"%s","generatedAtUtc":"2020-01-01T00:00:00Z","changedCount":1,"deletedCount":0,"baselineCount":0,"deployRootAppRelativeAreas":["lib","public","resources","cron"] }\n' "$C1" "$C0" > "$WORK/dk/manifests/release-metadata.json"
    A="$WORK/dk.tar.gz"; tar_dir "$WORK/dk" "$A"
    apply_expect_reject audit "$A" "duplicate JSON key|metadata"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C6 — canonical roots + script-local receiver config
  # ---------------------------------------------------------------------------------------------- #
  backup_inside_public_html)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    BAD="$PUBLIC/inside-backups"; mkdir -p "$BAD"; printf '%s\n' "$C0" > "$STATE"
    out="$(MP_PORTAL_ROOT="$LIVE" MP_PUBLIC_HTML_ROOT="$PUBLIC" MP_BACKUP_ROOT="$BAD" MP_STATE_FILE="$STATE" \
      MP_BASE_URL="https://milepost.invalid" MP_HTTP_CHECK="bash $HTTP_OK" MP_PHP="php" \
      bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "backup root inside public_html accepted"
    echo "$out" | grep -qi "public_html" || fail "containment violation not reported: $out"
    pass ;;

  state_inside_public_html)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    BADSTATE="$PUBLIC/inside-state/current.txt"; mkdir -p "$(dirname "$BADSTATE")"; printf '%s\n' "$C0" > "$BADSTATE"
    out="$(MP_PORTAL_ROOT="$LIVE" MP_PUBLIC_HTML_ROOT="$PUBLIC" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$BADSTATE" \
      MP_BASE_URL="https://milepost.invalid" MP_HTTP_CHECK="bash $HTTP_OK" MP_PHP="php" \
      bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "state file inside public_html accepted"
    echo "$out" | grep -qi "public_html" || fail "state containment violation not reported: $out"
    pass ;;

  receiver_config_override_rejected)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    INSTALL="$WORK/install"; mkdir -p "$INSTALL"
    cp "$DEPLOY/lib.sh" "$DEPLOY/remote_apply.sh" "$DEPLOY/receiver.sh" "$DEPLOY/verify_archive.sh" "$DEPLOY/validate_release_metadata.php" "$INSTALL/"
    { echo "MP_PORTAL_ROOT=\"$LIVE\""; echo "MP_PUBLIC_HTML_ROOT=\"$PUBLIC\""; echo "MP_BACKUP_ROOT=\"$BACKUP\""; echo "MP_STATE_FILE=\"$STATE\""; echo "MP_BASE_URL=\"https://milepost.invalid\""; echo "export MP_HTTP_CHECK=\"bash $HTTP_OK\""; } > "$INSTALL/receiver.conf"
    # An evil conf the CLIENT tries to force via env; it points at a bogus portal root.
    { echo "MP_PORTAL_ROOT=\"$WORK/nonexistent-evil\""; echo "MP_PUBLIC_HTML_ROOT=\"$WORK/nonexistent-evil\""; echo "MP_BACKUP_ROOT=\"$WORK/nonexistent-evil\""; echo "MP_STATE_FILE=\"$WORK/nonexistent-evil/s\""; echo "MP_BASE_URL=\"https://evil.invalid\""; } > "$WORK/evil.conf"
    out="$(MILEPOST_RECEIVER_CONF="$WORK/evil.conf" SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" \
      || fail "receiver failed with its own script-local conf: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not use its script-local conf (override honored?): $out"
    echo "$out" | grep -qi "evil" && fail "evil override path leaked into behavior: $out"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C7 — receiver hardening, SSH input validation, detached checksum
  # ---------------------------------------------------------------------------------------------- #
  ssh_var_injection)
    KEY="$WORK/k"; printf 'dummy\n' > "$KEY"; KH="$WORK/kh"; printf 'dummy\n' > "$KH"
    # newline injection in the host
    ( SSH_PRIVATE_KEY="x" SSH_KNOWN_HOSTS="x" MILEPOST_SSH_HOST="$(printf 'good\n  ProxyCommand evil')" MILEPOST_SSH_PORT=22 MILEPOST_SSH_USER=deploy \
      bash "$DEPLOY/ssh_setup.sh" >/dev/null 2>&1 ) && fail "ssh_setup accepted a newline-injected host"
    # out-of-range port
    ( SSH_PRIVATE_KEY="x" SSH_KNOWN_HOSTS="x" MILEPOST_SSH_HOST="host.example" MILEPOST_SSH_PORT=70000 MILEPOST_SSH_USER=deploy \
      bash "$DEPLOY/ssh_setup.sh" >/dev/null 2>&1 ) && fail "ssh_setup accepted an out-of-range port"
    # bad user
    ( SSH_PRIVATE_KEY="x" SSH_KNOWN_HOSTS="x" MILEPOST_SSH_HOST="host.example" MILEPOST_SSH_PORT=22 MILEPOST_SSH_USER="ev il;rm" \
      bash "$DEPLOY/ssh_setup.sh" >/dev/null 2>&1 ) && fail "ssh_setup accepted an invalid user"
    pass ;;

  archive_checksum_mismatch)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    A="$O/milepost-release.tar.gz"
    # (a) wrong hex
    printf '%s  %s\n' "0000000000000000000000000000000000000000000000000000000000000000" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted a wrong checksum"
    # (b) wrong filename
    printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "not-the-archive.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted a wrong filename"
    # (c) extra fields
    printf '%s  %s extra\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted extra fields"
    # (d) two lines
    { printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz"; echo junk; } > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted multiple lines"
    # (e) correct sidecar passes
    printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 || fail "verify rejected a correct sidecar"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C8 — acceptance URL safety
  # ---------------------------------------------------------------------------------------------- #
  unsafe_acceptance_url)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    for bad in "http://milepost.invalid" "https://user@milepost.invalid" "https://milepost.invalid/?x=1" "https://milepost.invalid/#f"; do
      out="$(MP_PORTAL_ROOT="$LIVE" MP_PUBLIC_HTML_ROOT="$PUBLIC" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
        MP_BASE_URL="$bad" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" deploy "$O/milepost-release.tar.gz" 2>&1)" \
        && fail "deploy accepted an unsafe acceptance URL: $bad"
      echo "$out" | grep -qi "https\|credential\|query\|fragment" || fail "URL rejection not reported for $bad: $out"
    done
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "an unsafe-URL deploy mutated the tree"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # Manifest-level attacks (rejected at manifest/inspection, before the baseline gate)
  # ---------------------------------------------------------------------------------------------- #
  path_traversal|absolute_path|duplicate_path|case_collision|forbidden_dir|binary_reject)
    setup_common; T="$WORK/mal"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"
    case "$SCEN" in
      path_traversal)  printf '%s\t%s\t%s\n' "../evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      absolute_path)   printf '%s\t%s\t%s\n' "/etc/evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      duplicate_path)  printf 'lib/a.php\t%s\t%s\nlib/a.php\t%s\t%s\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      case_collision)  cp "$T/files/lib/a.php" "$T/files/lib/A.php"; printf 'lib/a.php\t%s\t%s\nlib/A.php\t%s\t%s\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      forbidden_dir)   mkdir -p "$T/files/config"; cp "$T/files/lib/a.php" "$T/files/config/x.php"; printf 'config/x.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      binary_reject)   cp "$T/files/lib/a.php" "$T/files/lib/x.msi"; printf 'lib/x.msi\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
    esac
    write_meta "$T" "$C0" "$C1"
    A="$WORK/mal.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject audit "$A"
    pass ;;

  symlink_reject)
    setup_common; T="$WORK/sl2"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    ln -s /etc/passwd "$T/files/lib/link.php" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$T/files/lib/link.php" ] || skip_pass "no real symlink created"
    printf 'lib/a.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; write_meta "$T" "$C0" "$C1"
    A="$WORK/sl2.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject audit "$A" "link|regular|symlink"
    pass ;;

  php_lint_fail)
    setup_common; T="$WORK/pl"; rm -rf "$T"; mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php this is not valid php (((\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    printf 'lib/a.php\t%s\t%s\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; write_meta "$T" "$C0" "$C1"
    A="$WORK/pl.tar.gz"; tar_dir "$T" "$A"; printf '%s\n' "$C0" > "$STATE"
    before="$(cat "$LIVE/lib/a.php")"
    out="$(apply deploy "$A" 2>&1)" && fail "deploy accepted a php-lint failure"
    echo "$out" | grep -qi "php -l" || fail "php -l failure not reported: $out"
    [ "$(cat "$LIVE/lib/a.php")" = "$before" ] || fail "live changed despite php-lint failure"
    pass ;;

  lock_contention)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; mkdir -p "$BACKUP/.mp-deploy.lock"
    apply_expect_reject audit "$O/milepost-release.tar.gz" "lock"
    pass ;;

  forced_command_allow)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    INSTALL="$WORK/install"; mkdir -p "$INSTALL"
    cp "$DEPLOY/lib.sh" "$DEPLOY/remote_apply.sh" "$DEPLOY/receiver.sh" "$DEPLOY/verify_archive.sh" "$DEPLOY/validate_release_metadata.php" "$INSTALL/"
    { echo "MP_PORTAL_ROOT=\"$LIVE\""; echo "MP_PUBLIC_HTML_ROOT=\"$PUBLIC\""; echo "MP_BACKUP_ROOT=\"$BACKUP\""; echo "MP_STATE_FILE=\"$STATE\""; echo "MP_BASE_URL=\"https://milepost.invalid\""; echo "export MP_HTTP_CHECK=\"bash $HTTP_OK\""; } > "$INSTALL/receiver.conf"
    out="$(SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "receiver rejected a valid milepost-audit: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not run audit: $out"
    pass ;;

  forced_command_reject)
    setup_common
    INSTALL="$WORK/install"; mkdir -p "$INSTALL"
    cp "$DEPLOY/lib.sh" "$DEPLOY/remote_apply.sh" "$DEPLOY/receiver.sh" "$DEPLOY/verify_archive.sh" "$DEPLOY/validate_release_metadata.php" "$INSTALL/"
    { echo "MP_PORTAL_ROOT=\"$LIVE\""; echo "MP_PUBLIC_HTML_ROOT=\"$PUBLIC\""; echo "MP_BACKUP_ROOT=\"$BACKUP\""; echo "MP_STATE_FILE=\"$STATE\""; echo "MP_BASE_URL=\"https://milepost.invalid\""; } > "$INSTALL/receiver.conf"
    for badcmd in "rm -rf /" "milepost-audit; rm -rf /" "bash" "" "milepost-deployX" "scp -t /tmp"; do
      if SSH_ORIGINAL_COMMAND="$badcmd" bash "$INSTALL/receiver.sh" </dev/null >/dev/null 2>&1; then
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
