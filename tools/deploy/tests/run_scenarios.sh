#!/usr/bin/env bash
# Milepost deploy — deterministic test harness (Phase 1E). Exercises build_release.sh + remote_apply.sh +
# receiver.sh + validate_gate.sh + revalidate_after_approval.sh + ssh_setup.sh + verify_archive.sh + the
# lib.sh helpers against THROWAWAY temp directories. No production network, no real SSH.
#
#   run_scenarios.sh <scenario>
#
# Exit 0 = the scenario passed; non-zero = failed (with a reason on stderr). The node wrapper
# (tests/repo/deploy_harness.test.js) runs one scenario per test.
#
# Security scenarios that need a genuinely malicious on-disk fixture (real symlink / hard link / sparse
# file / unix permission enforcement) self-skip-as-PASS only where the OS cannot create the fixture
# (Windows dev). On the Linux CI runner they all execute for real.
set -uo pipefail

# Resolve both the repository root and the harness workspace before registering cleanup. A failed
# command substitution must never leave either value empty and then allow the harness to continue.
ROOT=""
if ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.." && pwd -P)"; then
  :
else
  root_status=$?
  printf 'REFUSED: could not resolve the repository root (status %s)\n' "$root_status" >&2
  exit "$root_status"
fi
if [[ -z "$ROOT" || "$ROOT" != /* || ! -d "$ROOT/tools/deploy" ]]; then
  printf 'REFUSED: resolved repository root is invalid\n' >&2
  exit 70
fi

DEPLOY="$ROOT/tools/deploy"
SCEN="${1:?usage: run_scenarios.sh <scenario>}"
APPROVED_TEMP_ROOT=""
WORK=""

# True when an absolute path contains an existing symlink component. This inspects the lexical path
# before canonicalization so a symlink cannot silently redirect a removal into another tree.
path_has_symlink_component() { # <absolute-path>
  local candidate="${1-}" component current="/"
  local -a components=()
  [[ "$candidate" == /* ]] || return 0
  IFS='/' read -r -a components <<< "${candidate#/}"
  for component in "${components[@]}"; do
    [[ -n "$component" ]] || continue
    current="${current%/}/$component"
    [[ ! -L "$current" ]] || return 0
    [[ -e "$current" ]] || break
  done
  return 1
}

# Reject path spellings that could change meaning across shells or platforms. Canonicalization below
# is a second, independent check; it is not used to make an unsafe lexical path acceptable.
temp_removal_path_shape_is_unsafe() { # <path>
  local candidate="${1-}"
  [[ -n "$candidate" && "$candidate" == /* && "$candidate" != "/" ]] || return 0
  [[ "$candidate" != *\\* && "$candidate" != *//* ]] || return 0
  [[ ! "$candidate" =~ [[:cntrl:]] ]] || return 0
  case "/${candidate#/}/" in
    */../*|*/./*) return 0 ;;
  esac
  return 1
}

# Remove only the canonical harness workspace or one of its canonical descendants. Exact repository,
# portal, public, backup, and state roots remain forbidden even though throwaway fixtures live below
# WORK. The second argument is required only for the final removal of WORK itself.
remove_approved_temp_tree() { # <target> [allow-work-root=0]
  local target="${1-}" allow_work_root="${2:-0}" canonical_target="" protected="" state_root=""
  if temp_removal_path_shape_is_unsafe "$target"; then
    printf 'REFUSED: unsafe recursive-removal path shape\n' >&2
    return 64
  fi
  if path_has_symlink_component "$target"; then
    printf 'REFUSED: recursive-removal path contains a symlink component\n' >&2
    return 65
  fi
  if canonical_target="$(realpath -m -- "$target" 2>/dev/null)"; then
    :
  else
    removal_status=$?
    printf 'REFUSED: recursive-removal path could not be canonicalized\n' >&2
    return "$removal_status"
  fi
  if [[ -z "$canonical_target" || "$canonical_target" != "$target" ]]; then
    printf 'REFUSED: recursive-removal path is not canonical\n' >&2
    return 66
  fi

  case "$canonical_target" in
    "$WORK")
      [[ "$allow_work_root" == "1" ]] || {
        printf 'REFUSED: harness workspace removal was not explicitly approved\n' >&2
        return 67
      }
      ;;
    "$WORK"/*) ;;
    *)
      printf 'REFUSED: recursive-removal path is outside the harness workspace\n' >&2
      return 68
      ;;
  esac

  if [[ -n "${STATE:-}" ]]; then state_root="$(dirname -- "$STATE")"; fi
  for protected in "$APPROVED_TEMP_ROOT" "$ROOT" "$ROOT/portal" \
                   "${REPO:-}" "${REPO:+$REPO/portal}" "${LIVE:-}" "${PUBLIC:-}" \
                   "${BACKUP:-}" "$state_root" "${STATE:-}"; do
    [[ -z "$protected" || "$canonical_target" != "$protected" ]] || {
      printf 'REFUSED: recursive removal of a protected root\n' >&2
      return 69
    }
  done

  rm -rf -- "${canonical_target:?canonical removal target required}"
}

# This function is invoked indirectly by the EXIT trap registered after WORK is validated. The Node
# probes below exercise both incoming-status preservation and cleanup-failure reporting.
# shellcheck disable=SC2329
cleanup_harness() {
  local incoming_status=$? cleanup_status=0
  trap - EXIT INT TERM
  if [[ -n "${WORK:-}" ]]; then
    if chmod -R u+rwx -- "$WORK" 2>/dev/null; then :; else
      printf 'WARNING: could not normalize harness workspace permissions before cleanup\n' >&2
    fi
    if remove_approved_temp_tree "$WORK" 1; then :; else cleanup_status=$?; fi
  fi
  if (( cleanup_status != 0 )); then
    printf 'REFUSED: harness workspace cleanup failed (status %s)\n' "$cleanup_status" >&2
    if (( incoming_status == 0 )); then exit "$cleanup_status"; fi
  fi
  exit "$incoming_status"
}

temp_root_candidate="${TMPDIR:-/tmp}"
if temp_removal_path_shape_is_unsafe "$temp_root_candidate" || path_has_symlink_component "$temp_root_candidate"; then
  printf 'REFUSED: approved temporary root is unsafe\n' >&2
  exit 71
fi
if APPROVED_TEMP_ROOT="$(realpath -e -- "$temp_root_candidate" 2>/dev/null)"; then
  :
else
  temp_root_status=$?
  printf 'REFUSED: approved temporary root could not be resolved (status %s)\n' "$temp_root_status" >&2
  exit "$temp_root_status"
fi
if [[ -z "$APPROVED_TEMP_ROOT" || ! -d "$APPROVED_TEMP_ROOT" ]]; then
  printf 'REFUSED: approved temporary root is not a directory\n' >&2
  exit 72
fi

if WORK="$(mktemp -d "${APPROVED_TEMP_ROOT%/}/milepost-deploy-harness.XXXXXXXX")"; then
  :
else
  mktemp_status=$?
  printf 'REFUSED: could not create the harness workspace (status %s)\n' "$mktemp_status" >&2
  exit "$mktemp_status"
fi
if [[ -z "$WORK" || ! -d "$WORK" || -L "$WORK" ]] || path_has_symlink_component "$WORK"; then
  printf 'REFUSED: mktemp returned an unsafe harness workspace\n' >&2
  exit 73
fi
if canonical_work="$(realpath -e -- "$WORK" 2>/dev/null)"; then
  :
else
  canonical_work_status=$?
  printf 'REFUSED: harness workspace could not be canonicalized (status %s)\n' "$canonical_work_status" >&2
  exit "$canonical_work_status"
fi
case "$canonical_work" in
  "$APPROVED_TEMP_ROOT"/milepost-deploy-harness.*) WORK="$canonical_work" ;;
  *) printf 'REFUSED: harness workspace is outside the approved temporary root\n' >&2; exit 74 ;;
esac

# These validated anchors define the only recursive-removal authority in this process. They must not be
# mutable after setup, or a later assignment could redirect the cleanup helper outside the approved root.
readonly APPROVED_TEMP_ROOT WORK

trap cleanup_harness EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

pass()      { echo "SCENARIO $SCEN: PASS"; exit 0; }
skip_pass() { echo "SCENARIO $SCEN: PASS ($*; enforced on Linux CI)"; exit 0; }
fail()      { echo "SCENARIO $SCEN: FAIL - $*" >&2; exit 1; }

REPO="" C0="" C1="" LIVE="" PUBLIC="" DOCROOT="" BACKUP="" STATE="" HTTP_OK="" HTTP_FAIL="" HTTP_TAMPER="" RTMP=""

# True only where the filesystem enforces the unix executable bit (Linux CI; not typical Windows dev).
perms_enforced() { local f="$WORK/.perm.$$"; : > "$f"; chmod +x "$f" 2>/dev/null; local r=1; [[ -x "$f" ]] && r=0; rm -f "$f"; return $r; }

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
  printf '<?php\n// public b MODIFIED\n' > "$REPO/portal/public/b.php"
  printf '<?php\n// new public e\n' > "$REPO/portal/public/e.php"
  rm "$REPO/portal/cron/d.php"
  printf '<?php\n// config sample changed (still never deployed)\n' > "$REPO/portal/config/config.sample.php"
  ( cd "$REPO" && git add -A && git commit -q -m c1 )
  C1="$(cd "$REPO" && git rev-parse HEAD)"
}

populate_live_from() { # <commit>
  local c="$1" p app mode
  # EC2 topology (Phase 1E.2): LIVE is the application root; DOCROOT is exactly LIVE/public (the Apache
  # DocumentRoot, a CHILD of the app root — the inverse of the old HostGator "portal nested under
  # public_html" model). PUBLIC is retained only as the throwaway fixture parent for the cleanup guard.
  LIVE="$WORK/live/apps/milepost/current"; PUBLIC="$WORK/live"; DOCROOT="$LIVE/public"
  remove_approved_temp_tree "$LIVE/lib" || fail "could not remove the throwaway live lib fixture"
  remove_approved_temp_tree "$LIVE/public" || fail "could not remove the throwaway live public fixture"
  remove_approved_temp_tree "$LIVE/resources" || fail "could not remove the throwaway live resources fixture"
  remove_approved_temp_tree "$LIVE/cron" || fail "could not remove the throwaway live cron fixture"
  mkdir -p "$LIVE/lib" "$LIVE/public" "$LIVE/resources" "$LIVE/cron" "$LIVE/config"
  # Mirror production: extract each file AND apply its git mode's executable bit (git show does not).
  while IFS= read -r -d '' p; do
    app="${p#portal/}"; mkdir -p "$LIVE/$(dirname "$app")"; ( cd "$REPO" && git show "$c:$p" ) > "$LIVE/$app"
    mode="$( cd "$REPO" && git ls-tree "$c" -- "$p" | awk '{print $1}' )"
    if [[ "$mode" == "100755" ]]; then chmod 0755 "$LIVE/$app"; else chmod 0644 "$LIVE/$app"; fi
  done < <( cd "$REPO" && git ls-tree -r -z --name-only "$c" -- portal/lib portal/public portal/resources portal/cron )
  printf '<?php return ["db_pass"=>"SUPER-SECRET-DO-NOT-PRINT-0000"];\n' > "$LIVE/config/config.php"
}

setup_common() {
  make_repo
  populate_live_from "$C0"
  BACKUP="$WORK/backups"; mkdir -p "$BACKUP"
  STATE="$WORK/state/current.txt"; mkdir -p "$(dirname "$STATE")"
  RTMP="$WORK/rtmp"; mkdir -p "$RTMP"
  HTTP_OK="$WORK/http_ok.sh";    printf '#!/usr/bin/env bash\nexit 0\n' > "$HTTP_OK"; chmod +x "$HTTP_OK"
  HTTP_FAIL="$WORK/http_fail.sh"; printf '#!/usr/bin/env bash\nexit 7\n' > "$HTTP_FAIL"; chmod +x "$HTTP_FAIL"
  HTTP_TAMPER="$WORK/http_tamper.sh"; printf '#!/usr/bin/env bash\nprintf "tampered" >> "%s/config/config.php"\nexit 0\n' "$LIVE" > "$HTTP_TAMPER"; chmod +x "$HTTP_TAMPER"
  # PHP-runtime bounce stubs: the OK stub logs so scenarios can assert it ran (and WHERE in the order);
  # the FAIL stub proves a failed bounce rolls the deploy back.
  RELOAD_LOG="$WORK/reload.log"; : > "$RELOAD_LOG"
  RELOAD_OK="$WORK/reload_ok.sh"; printf '#!/usr/bin/env bash\nprintf "RELOAD\\n" >> "%s"\nexit 0\n' "$RELOAD_LOG" > "$RELOAD_OK"; chmod +x "$RELOAD_OK"
  RELOAD_FAIL="$WORK/reload_fail.sh"; printf '#!/usr/bin/env bash\nexit 9\n' > "$RELOAD_FAIL"; chmod +x "$RELOAD_FAIL"
}

build() { ( cd "$REPO" && bash "$DEPLOY/build_release.sh" "$1" "$2" "$3" ) ; }

# Run remote_apply against the throwaway roots. TMPDIR is pinned so staging cleanup is observable.
apply() { # <mode> <archive> [test-http-stub] [test-reload-stub]
  local http="${3:-$HTTP_OK}" reload="${4:-${RELOAD_OK:-}}"
  [[ -n "$reload" ]] || { echo "apply(): no reload stub — this scenario's fixture must define RELOAD_OK (see setup_common)" >&2; return 70; }
  TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
  MP_BASE_URL="https://milepost.invalid" MP_TEST_HTTP_CHECK="bash $http" MP_RELOAD_CMD="bash $reload" MP_PHP="php" \
    bash "$DEPLOY/remote_apply.sh" "$1" "$2"
}

apply_expect_reject() { # <mode> <archive> [grep-pattern]
  local out; out="$(apply "$1" "$2" 2>&1)" && fail "not rejected: $out"
  if [[ -n "${3:-}" ]]; then
    echo "$out" | grep -qiE "$3" || fail "expected /$3/ in: $out"
  fi
  return 0
}

assert_staging_clean() { find "$RTMP" -maxdepth 1 -name 'tmp.*' 2>/dev/null | grep -q . && fail "staging temp dir was not removed"; return 0; }

tar_dir() { tar --sort=name --owner=0 --group=0 --numeric-owner -C "$1" -czf "$2" files manifests 2>/dev/null || tar -C "$1" -czf "$2" files manifests; }

write_meta() { # <dir> <cur> <tgt>
  local d="$1" cur="$2" tgt="$3" cn dn bn
  cn=$(wc -l < "$d/manifests/changed.tsv" 2>/dev/null | tr -d ' '); cn=${cn:-0}
  dn=$(wc -l < "$d/manifests/deletions.tsv" 2>/dev/null | tr -d ' '); dn=${dn:-0}
  bn=$(wc -l < "$d/manifests/baseline.tsv" 2>/dev/null | tr -d ' '); bn=${bn:-0}
  cat > "$d/manifests/release-metadata.json" <<J
{ "kind":"milepost-portal-release","schemaVersion":"1.0.0","targetSha":"$tgt","expectedCurrentSha":"$cur","generatedAtUtc":"2020-01-01T00:00:00Z","changedCount":$cn,"deletedCount":$dn,"baselineCount":$bn,"deployRootAppRelativeAreas":["lib","public","resources","cron"] }
J
}

# Minimal VALID release tree (one file lib/a.php with a proper 4-field manifest, empty deletions/baseline).
craft_tree() { # <dir>
  local T="$1" sha sz
  remove_approved_temp_tree "$T" || fail "could not reset the crafted release fixture"
  mkdir -p "$T/files/lib" "$T/manifests"
  printf '<?php\n// a\n' > "$T/files/lib/a.php"
  sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
  printf 'lib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$T/manifests/changed.tsv"
  : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"
  write_meta "$T" "$C0" "$C1"
}

# A fixed, valid-looking github.sha for the gate tests. The gate scripts no longer touch git for the tip
# (they read it from the REST API), so no throwaway git repo is required.
GSHA="1111111111111111111111111111111111111111"
# Fake `gh` distinguishing the two API endpoints by the request path:
#   .../git/ref/heads/main       -> the main-tip lookup. GH_MAIN_TIP controls the outcome:
#                                     unset    => API error (non-zero, no output)
#                                     EMPTY    => empty output (exit 0, nothing printed)
#                                     <value>  => that value (a valid or malformed SHA)
#   .../actions/workflows/ci.yml/runs... -> jq over $GH_RUNS_JSON (needs jq; present on ubuntu CI)
gh_stub() {
  mkdir -p "$WORK/bin"
  cat > "$WORK/bin/gh" <<'STUB'
#!/usr/bin/env bash
url=""; jqexpr=""
for ((i=1;i<=$#;i++)); do
  case "${!i}" in
    --jq) j=$((i+1)); jqexpr="${!j}" ;;
    repos/*) url="${!i}" ;;
  esac
done
case "$url" in
  */git/ref/heads/main)
    case "${GH_MAIN_TIP:-__unset__}" in
      __unset__) exit 1 ;;
      EMPTY)     printf ''; exit 0 ;;
      *)         printf '%s\n' "$GH_MAIN_TIP" ;;
    esac ;;
  */actions/workflows/ci.yml/runs*)
    jq -r "$jqexpr" < "$GH_RUNS_JSON" ;;
  *) exit 1 ;;
esac
STUB
  chmod +x "$WORK/bin/gh"
}
# Run a gate script with the fake gh on PATH and the given main-tip. GH_TOKEN and META_PATH may be set in
# the caller's environment (e.g. `META_PATH=... run_gate revalidate_after_approval.sh <tip>`).
run_gate() { # <script> <GH_MAIN_TIP-value>
  local script="$1" tip="$2"
  GH_MAIN_TIP="$tip" GH_RUNS_JSON="${GH_RUNS_JSON:-$WORK/runs.json}" PATH="$WORK/bin:$PATH" \
    GITHUB_REF=refs/heads/main GITHUB_SHA="$GSHA" GITHUB_REPOSITORY=o/r GH_TOKEN="${GH_TOKEN:-x}" \
    EXPECTED_SHA="$GSHA" EXPECTED_CURRENT_SHA=0000000000000000000000000000000000000000 META_PATH="${META_PATH:-}" \
    bash "$DEPLOY/$script"
}

# Copy the deploy tooling into a temp "install" dir with a script-local receiver.conf (built-in acceptance).
install_receiver() { # [extra-conf-line]
  INSTALL="$WORK/install"; mkdir -p "$INSTALL"
  cp "$DEPLOY/lib.sh" "$DEPLOY/remote_apply.sh" "$DEPLOY/receiver.sh" "$DEPLOY/verify_archive.sh" "$DEPLOY/validate_release_metadata.php" "$INSTALL/"
  { echo "MP_PORTAL_ROOT=\"$LIVE\""; echo "MP_DOCROOT=\"$DOCROOT\""; echo "MP_BACKUP_ROOT=\"$BACKUP\""; echo "MP_STATE_FILE=\"$STATE\""; echo "MP_BASE_URL=\"https://milepost.invalid\""; [[ -n "${1:-}" ]] && echo "$1"; [[ -n "${2:-}" ]] && echo "$2"; } > "$INSTALL/receiver.conf"
}

setup_ssh_fixture() {
  SSH_TEST_HOME="$WORK/ssh-home"
  SSH_TEST_BIN="$WORK/ssh-bin"
  SSH_KEYGEN_LOG="$WORK/ssh-keygen.log"
  mkdir -p "$SSH_TEST_HOME" "$SSH_TEST_BIN"
  cat > "$SSH_TEST_BIN/ssh-keygen" <<'STUB'
#!/usr/bin/env bash
case "${1:-}" in
  -y) exit "${SSH_KEYGEN_Y_STATUS:-0}" ;;
  -F)
    printf '%s\n' "${2:-}" >> "${SSH_KEYGEN_LOG:?}"
    [[ "${2:-}" == "${SSH_EXPECT_QUERY:?}" ]] || exit 92
    exit "${SSH_KEYGEN_F_STATUS:-0}"
    ;;
  *) exit 93 ;;
esac
STUB
  chmod +x "$SSH_TEST_BIN/ssh-keygen"
}

run_ssh_setup() { # <port> [key-validation-status] [known-host-status]
  local port="$1" key_status="${2:-0}" known_host_status="${3:-0}" expected_query="host.example"
  [[ "$port" == "22" ]] || expected_query="[host.example]:$port"
  HOME="$SSH_TEST_HOME" PATH="$SSH_TEST_BIN:$PATH" SSH_KEYGEN_LOG="$SSH_KEYGEN_LOG" \
    SSH_EXPECT_QUERY="$expected_query" SSH_KEYGEN_Y_STATUS="$key_status" \
    SSH_KEYGEN_F_STATUS="$known_host_status" SSH_PRIVATE_KEY="test-private-key" \
    SSH_KNOWN_HOSTS="test-pinned-host-key" MILEPOST_SSH_HOST="host.example" \
    MILEPOST_SSH_PORT="$port" MILEPOST_SSH_USER="deploy" bash "$DEPLOY/ssh_setup.sh"
}

# ---------------------------------------------------------------------------------------------- #
# R2 cold-window adapter fixtures. The harness stands in for the root carrier: a private MP_COLD_TEST_ROOT
# (this user, 0700) instead of root, the carrier's two existing token locks, and the carrier's leaf join (the
# C0 accepted source joined to the live baseline, with the exact prior uid/gid/mode) written as inverse.tsv.
# Real root ownership, the installed carrier and Linux metadata are later finite-stage/owner proof, not this.
# Lanes: lib.sh refuses MP_COLD_TEST_ROOT for EUID 0, so these stand-ins run NONROOT (the root test lane runs them
# as an unprivileged identity); cold_adapter_root_refuses_test_root is the root lane's own refusal check.
# ---------------------------------------------------------------------------------------------- #
COLD_OP="cccccccccccccccccccccccccccccccc"
cold_setup() {
  setup_common
  O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
  printf '%s\n' "$C0" > "$STATE"
  COLD_TEST_ROOT="$WORK/mp-cold-test.harness"; mkdir -m 0700 "$COLD_TEST_ROOT"
  COLD_ADAPTER="$WORK/cold-adapter"; mkdir -m 0755 "$COLD_ADAPTER"
  cp "$DEPLOY/lib.sh" "$DEPLOY/remote_apply.sh" "$DEPLOY/validate_release_metadata.php" "$COLD_ADAPTER/"
  COLD_SLOT="$COLD_TEST_ROOT/var/lib/8west-cold-window/$COLD_OP/milepost"
  mkdir -p "$COLD_SLOT"; chmod 0700 "$COLD_SLOT"
  cp "$O/milepost-release.tar.gz" "$COLD_SLOT/artifact"
  COLD_LOCK="$BACKUP/.mp-deploy.lock"; COLD_PILOT="$WORK/.snmp-health-pilot-operation.lock"
  mkdir "$COLD_LOCK" "$COLD_PILOT"
  printf 'cold-token-a\n' > "$COLD_LOCK/owner"; printf 'cold-token-b\n' > "$COLD_PILOT/owner"
}
cold() { # <prepare|apply|commit|inverse>
  local test_root="$COLD_TEST_ROOT"
  [[ -z "${COLD_NO_TEST_ROOT:-}" ]] || test_root=""
  TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
  MP_BASE_URL="https://milepost.invalid" MP_PHP="php" MP_COLD_TEST_ROOT="$test_root" \
  COLD_WINDOW_OPERATION="$COLD_OP" COLD_WINDOW_SLOT="$COLD_SLOT" \
  MP_COLD_LOCK_TOKEN="${COLD_TOKEN_A:-cold-token-a}" MP_COLD_PILOT_TOKEN="cold-token-b" \
  MP_COLD_TARGET_SHA="${COLD_TARGET:-$C1}" MP_COLD_EXPECTED_CURRENT="$C0" \
  MP_COLD_CURRENT_CONTRACT=legacy MP_COLD_TARGET_CONTRACT=fpm \
  MP_COLD_CODE_OWNER="$(id -un)" MP_COLD_CODE_GROUP="$(id -gn)" \
    bash "$COLD_ADAPTER/remote_apply.sh" "cold-$1" "$COLD_SLOT/artifact"
}
cold_carrier_join() { # the carrier's leaf join: accepted C0 bytes + exact prior physical metadata
  local op path sha
  : > "$COLD_SLOT/inverse.tsv"
  while IFS=$'\t' read -r op path sha; do
    case "$op" in
      replace|delete)
        mkdir -p "$COLD_SLOT/recovery/$(dirname "$path")"
        ( cd "$REPO" && git show "$C0:portal/$path" ) > "$COLD_SLOT/recovery/$path"
        [[ "$(sha256sum "$COLD_SLOT/recovery/$path" | awk '{print $1}')" == "$sha" ]] || fail "accepted source does not join live $path"
        printf 'restore\t%s\t%s\t%s\t%s\t0%s\n' "$path" "$sha" "$(stat -c %u "$LIVE/$path")" \
          "$(stat -c %g "$LIVE/$path")" "$(stat -c %a "$LIVE/$path")" >> "$COLD_SLOT/inverse.tsv" ;;
      create) printf 'remove\t%s\t%s\t-\t-\t-\n' "$path" "$sha" >> "$COLD_SLOT/inverse.tsv" ;;
    esac
  done < "$COLD_SLOT/plan.tsv"
}
cold_requires_linux() {
  if perms_enforced && command -v stat >/dev/null && stat -c %a "$WORK" >/dev/null 2>&1; then :; else
    skip_pass "cold adapter metadata needs Linux permission bits and GNU stat"
  fi
}

case "$SCEN" in

  # ---------------------------------------------------------------------------------------------- #
  # R2 cold window: fixed carrier phases, exact plan/inverse coverage, no backup copy, no lock release.
  # ---------------------------------------------------------------------------------------------- #
  cold_adapter_full_cycle)
    cold_setup; cold_requires_linux
    out="$(cold prepare 2>&1)" || fail "cold prepare failed: $out"
    grep -q $'^replace\tpublic/b.php\t' "$COLD_SLOT/plan.tsv" || fail "plan lacks the replaced leaf"
    grep -q $'^create\tpublic/e.php\t' "$COLD_SLOT/plan.tsv" || fail "plan lacks the created leaf"
    grep -q $'^delete\tcron/d.php\t' "$COLD_SLOT/plan.tsv" || fail "plan lacks the deleted leaf"
    grep -q MODIFIED "$LIVE/public/b.php" && fail "cold prepare mutated the live tree"
    cold_carrier_join
    out="$(cold apply 2>&1)" || fail "cold apply failed: $out"
    grep -q MODIFIED "$LIVE/public/b.php" || fail "changed leaf not applied"
    [[ -f "$LIVE/public/e.php" && ! -e "$LIVE/cron/d.php" ]] || fail "created/deleted leaves wrong"
    [[ "$(stat -c %a "$LIVE/public/b.php"):$(stat -c %a "$LIVE/public/e.php")" == "640:640" ]] \
      || fail "the fpm target contract (0640) was not applied to touched leaves"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "cold apply advanced the state before acceptance"
    out="$(cold commit 2>&1)" || fail "cold commit failed: $out"
    [[ "$(cat "$STATE")" == "$C1" ]] || fail "cold commit did not advance the state"
    ls "$BACKUP"/milepost-cold-receipt-*-"$COLD_OP"-"$C1".json >/dev/null 2>&1 || fail "no cold receipt"
    ls -d "$BACKUP"/milepost-backup-* >/dev/null 2>&1 && fail "a new pre-update backup copy appeared"
    [[ "$(cat "$COLD_LOCK/owner"):$(cat "$COLD_PILOT/owner")" == "cold-token-a:cold-token-b" ]] \
      || fail "the adapter released or changed the carrier's token locks"
    find "$LIVE" -name '*.mp-tmp.*' | grep -q . && fail "temp sibling left behind"
    pass ;;

  cold_adapter_inverse_restores_exact)
    cold_setup; cold_requires_linux
    b_before="$(sha256sum "$LIVE/public/b.php" | awk '{print $1}'):$(stat -c %a "$LIVE/public/b.php")"
    cfg_before="$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')"
    cold prepare >/dev/null 2>&1 || fail "prepare failed"; cold_carrier_join
    cold apply >/dev/null 2>&1 || fail "apply failed"
    grep -qE '^public/b\.php\.mp-tmp\.[0-9]+$' "$COLD_SLOT/op-temps.list" \
      || fail "cold apply did not journal its temp sibling before creating it"
    grep -qxF "leaf"$'\t'"public/b.php"$'\t'"$(stat -c %d:%i "$LIVE/public/b.php")" "$COLD_SLOT/op-temps.list" \
      || fail "cold apply did not journal the installed identity of the replaced leaf"
    grep -qxF "leaf"$'\t'"cron/d.php"$'\t'"deleted" "$COLD_SLOT/op-temps.list" || fail "cold apply did not journal its deletion"
    printf 'data written by the candidate runtime\n' > "$LIVE/resources/new-data.txt"
    # An operation temp an interrupted install would leave (journaled), and foreign/unknown temps it never created:
    # beside an operation leaf (another pid), in a data area and in the config area.
    own_tmp="$(head -n 1 "$COLD_SLOT/op-temps.list")"
    printf 'partial install\n' > "$LIVE/$own_tmp"
    for f in public/b.php.mp-tmp.1 resources/x.mp-tmp.999 config/config.php.mp-tmp.4242; do
      printf 'foreign %s\n' "$f" > "$LIVE/$f"
    done
    out="$(cold inverse 2>&1)" || fail "cold inverse failed: $out"
    [[ ! -e "$LIVE/$own_tmp" ]] || fail "the inverse left its own journaled temp $own_tmp"
    for f in public/b.php.mp-tmp.1 resources/x.mp-tmp.999 config/config.php.mp-tmp.4242; do
      [[ "$(cat "$LIVE/$f" 2>/dev/null)" == "foreign $f" ]] || fail "the inverse removed or changed foreign temp $f"
      echo "$out" | grep -qF "temp $f was not created by this operation" || fail "foreign temp $f not reported: $out"
    done
    [[ "$(sha256sum "$LIVE/public/b.php" | awk '{print $1}'):$(stat -c %a "$LIVE/public/b.php")" == "$b_before" ]] \
      || fail "replaced leaf not restored with its exact prior bytes and mode"
    [[ -f "$LIVE/cron/d.php" && "$(stat -c %a "$LIVE/cron/d.php")" == 644 ]] || fail "deleted leaf not restored exactly"
    [[ ! -e "$LIVE/public/e.php" ]] || fail "created leaf survived the inverse"
    [[ -f "$LIVE/resources/new-data.txt" ]] || fail "the inverse removed data it did not create"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "the inverse touched the state"
    [[ "$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')" == "$cfg_before" ]] || fail "config changed"
    pass ;;

  cold_adapter_inverse_verifies_after_state)
    # The inverse acts on a leaf only while it is exactly this operation's journaled after-state (or its own earlier
    # effect). A leaf the apply never reached keeps its verified prior state and is not rewritten. Any later or
    # foreign change is preserved as a HOLD (2), and the other leaves are still inverted exactly. One fixture, reset
    # in place for each case.
    cold_setup; cold_requires_linux
    for change in not-started partial-unreached rerun hold-partial-delete hold-unreached-mode hold-unreached-foreign \
        hold-created-bytes hold-created-mode hold-replaced-prior-bytes hold-replaced-mode hold-replaced-identity \
        hold-replaced-link hold-replaced-type hold-deleted-recreated; do
      populate_live_from "$C0"; printf '%s\n' "$C0" > "$STATE"
      remove_approved_temp_tree "$COLD_SLOT" || fail "$change: could not reset the cold slot"
      mkdir -m 0700 "$COLD_SLOT"; cp "$O/milepost-release.tar.gz" "$COLD_SLOT/artifact"
      cold prepare >/dev/null 2>&1 || fail "$change: prepare failed"; cold_carrier_join
      prior_b="$(sha256sum "$COLD_SLOT/recovery/public/b.php" | awk '{print $1}')"
      case "$change" in
        not-started|hold-unreached-*) ;;
        partial-unreached)   # the first install fails: no leaf is reached
          chmod 0555 "$LIVE/public"; cold apply >/dev/null 2>&1 && fail "$change: apply did not fail"; chmod 0755 "$LIVE/public" ;;
        hold-partial-delete) # both installs land, the journaled deletion does not: no after-proof for cron/d.php
          chmod 0555 "$LIVE/cron"; cold apply >/dev/null 2>&1 && fail "$change: apply did not fail"; chmod 0755 "$LIVE/cron" ;;
        *) cold apply >/dev/null 2>&1 || fail "$change: apply failed" ;;
      esac
      leaf=""
      case "$change" in
        rerun) out="$(cold inverse 2>&1)" || fail "$change: the first inverse failed: $out" ;;
        hold-partial-delete) leaf=cron/d.php ;;
        hold-unreached-mode) leaf=public/b.php; chmod 0600 "$LIVE/$leaf" ;;
        hold-unreached-foreign) leaf=public/e.php; printf 'foreign\n' > "$LIVE/$leaf" ;;
        hold-created-bytes) leaf=public/e.php; printf '// later owner edit\n' >> "$LIVE/$leaf" ;;
        hold-created-mode) leaf=public/e.php; chmod 0600 "$LIVE/$leaf" ;;
        hold-replaced-prior-bytes) leaf=public/b.php; cat -- "$COLD_SLOT/recovery/$leaf" > "$LIVE/$leaf" ;;
        hold-replaced-mode) leaf=public/b.php; chmod 0600 "$LIVE/$leaf" ;;
        hold-replaced-identity) leaf=public/b.php; cp -p -- "$LIVE/$leaf" "$LIVE/$leaf.owner"; mv -f -- "$LIVE/$leaf.owner" "$LIVE/$leaf" ;;
        hold-replaced-link) leaf=public/b.php; ln -- "$LIVE/$leaf" "$LIVE/resources/b.link" ;;
        hold-replaced-type) leaf=public/b.php; rm -f -- "$LIVE/$leaf"; mkdir -- "$LIVE/$leaf" ;;
        hold-deleted-recreated) leaf=cron/d.php; printf '<?php\n// recreated by the owner\n' > "$LIVE/$leaf" ;;
      esac
      kept="$(stat -c '%i' "$LIVE/public/b.php" "$LIVE/cron/d.php" 2>/dev/null)"
      [[ -z "$leaf" ]] || later="$(stat -c '%F %i %h %a' -- "$LIVE/$leaf"; cat -- "$LIVE/$leaf" 2>/dev/null)"
      out="$(cold inverse 2>&1)"; rc=$?
      if [[ -z "$leaf" ]]; then
        [[ "$rc" -eq 0 ]] || fail "$change: expected an exact inverse, got $rc: $out"
        [[ "$change" == rerun || "$change" == not-started || "$change" == partial-unreached ]] || fail "unknown case $change"
        [[ "$(stat -c '%i' "$LIVE/public/b.php" "$LIVE/cron/d.php" 2>/dev/null)" == "$kept" ]] \
          || fail "$change: an untouched or already inverted leaf was rewritten"
      else
        [[ "$rc" -eq 2 ]] || fail "$change: expected HOLD status 2, got $rc: $out"
        echo "$out" | grep -qF "leaf $leaf is not this operation's applied after-state" || fail "$change: $leaf not named: $out"
        [[ "$(stat -c '%F %i %h %a' -- "$LIVE/$leaf"; cat -- "$LIVE/$leaf" 2>/dev/null)" == "$later" ]] \
          || fail "$change: the later state of $leaf was not preserved exactly"
      fi
      if [[ "$leaf" != public/b.php ]]; then
        [[ "$(sha256sum "$LIVE/public/b.php" | awk '{print $1}'):$(stat -c %a "$LIVE/public/b.php")" == "$prior_b:644" ]] \
          || fail "$change: the replaced leaf is not exactly its prior state"
      fi
      [[ "$leaf" == public/e.php || ! -e "$LIVE/public/e.php" ]] || fail "$change: the created leaf survived"
      [[ "$leaf" == cron/d.php ]] || [[ -f "$LIVE/cron/d.php" && "$(stat -c %a "$LIVE/cron/d.php")" == 644 ]] \
        || fail "$change: the deleted leaf is not exactly its prior state"
      [[ "$(cat "$STATE")" == "$C0" ]] || fail "$change: the inverse touched the state"
    done
    # Created directories: a C2 release (C1 plus lib/m/g.php and public/n/f.php) makes apply create lib/m and public/n.
    # A directory is removed only while it is exactly the one journaled at its creation (identity, type, uid:gid,
    # mode), unchanged and empty; otherwise it is preserved as a HOLD (2) and every other entry is still inverted
    # exactly. This nonroot stand-in cannot chown, so the uid/gid cases make the JOURNALED owner differ instead.
    ( cd "$REPO" && mkdir -p portal/lib/m portal/public/n && printf '<?php\n// new lib g\n' > portal/lib/m/g.php \
      && printf '<?php\n// new public f\n' > portal/public/n/f.php && git add -A && git commit -q -m c2 ) || fail "c2 commit failed"
    C2="$(cd "$REPO" && git rev-parse HEAD)"; COLD_TARGET="$C2"
    build "$C0" "$C2" "$WORK/rel-dirs" || fail "c2 build failed"
    # The directory's later state: type, inode, owner, mode and its entries other than the applied leaf the inverse
    # still removes (or, for a file, its bytes).
    dir_state() { stat -c '%F %i %u:%g %a' -- "$LIVE/$dir"; find "$LIVE/$dir" -mindepth 1 ! -path "$LIVE/public/n/f.php" | sort
      cat -- "$LIVE/$dir" 2>/dev/null; }
    for change in dir-exact dir-hold-identity dir-hold-type dir-hold-uid dir-hold-gid dir-hold-mode dir-hold-nonempty \
        dir-hold-unproven; do
      populate_live_from "$C0"; printf '%s\n' "$C0" > "$STATE"
      remove_approved_temp_tree "$COLD_SLOT" || fail "$change: could not reset the cold slot"
      mkdir -m 0700 "$COLD_SLOT"; cp "$WORK/rel-dirs/milepost-release.tar.gz" "$COLD_SLOT/artifact"
      cold prepare >/dev/null 2>&1 || fail "$change: prepare failed"; cold_carrier_join
      cold apply >/dev/null 2>&1 || fail "$change: apply failed"
      prior_b="$(sha256sum "$COLD_SLOT/recovery/public/b.php" | awk '{print $1}')"
      for d in lib/m public/n; do
        grep -qxF "$d" "$COLD_SLOT/created-dirs.list" || fail "$change: $d was not journaled before its creation"
        grep -qxF "dir"$'\t'"$d"$'\t'"$(stat -c $'%d:%i\t%F\t%u:%g\t%a' -- "$LIVE/$d")" "$COLD_SLOT/created-dirs.list" \
          || fail "$change: the identity, type, owner and mode of the created $d were not journaled"
      done
      dir=public/n
      case "$change" in
        dir-exact) dir="" ;;
        dir-hold-identity)   # the same owner and mode, another directory: the owner moved the applied leaf into it
          mv -- "$LIVE/$dir" "$LIVE/$dir.old"; mkdir -m "$(stat -c %a "$LIVE/$dir.old")" -- "$LIVE/$dir"
          mv -- "$LIVE/$dir.old/f.php" "$LIVE/$dir/f.php"; rmdir -- "$LIVE/$dir.old" ;;
        dir-hold-type) rm -f -- "$LIVE/$dir/f.php"; rmdir -- "$LIVE/$dir"; printf 'owner file\n' > "$LIVE/$dir" ;;
        dir-hold-uid|dir-hold-gid)
          if awk -F'\t' -v OFS='\t' -v d="$dir" -v c="$change" '$1 == "dir" && $2 == d { split($5, o, ":")
            $5 = (c == "dir-hold-uid") ? (o[1] + 1) ":" o[2] : o[1] ":" (o[2] + 1) } 1' "$COLD_SLOT/created-dirs.list" > "$WORK/dirs.edit" \
            && cat -- "$WORK/dirs.edit" > "$COLD_SLOT/created-dirs.list"; then :; else
            fail "$change: could not set the journaled owner"
          fi ;;
        dir-hold-mode) chmod 0700 "$LIVE/$dir" ;;
        dir-hold-nonempty) printf 'owner data\n' > "$LIVE/$dir/owner.txt" ;;
        dir-hold-unproven)   # a crash between the creation and its record: the path is journaled, the proof is not
          grep -v "^dir"$'\t'"$dir"$'\t' "$COLD_SLOT/created-dirs.list" > "$WORK/dirs.edit"
          cat -- "$WORK/dirs.edit" > "$COLD_SLOT/created-dirs.list" ;;
      esac
      [[ -z "$dir" ]] || later="$(dir_state)"
      out="$(cold inverse 2>&1)"; rc=$?
      if [[ -z "$dir" ]]; then
        [[ "$rc" -eq 0 ]] || fail "$change: expected an exact inverse, got $rc: $out"
        [[ ! -e "$LIVE/lib/m" && ! -e "$LIVE/public/n" ]] || fail "$change: an own unchanged empty directory was not removed"
        grep -qxF "removed"$'\t'"public/n" "$COLD_SLOT/created-dirs.list" || fail "$change: the removal was not journaled"
        out="$(cold inverse 2>&1)" || fail "$change: a repeated inverse did not verify its own removals: $out"
      else
        [[ "$rc" -eq 2 ]] || fail "$change: expected HOLD status 2, got $rc: $out"
        echo "$out" | grep -qF "created directory $dir is not exactly the empty directory" || fail "$change: $dir not named: $out"
        [[ "$(dir_state)" == "$later" ]] || fail "$change: the later state of $dir was not preserved exactly"
        if [[ "$change" == dir-hold-type ]]; then
          echo "$out" | grep -qF "leaf public/n/f.php is not this operation's applied after-state" || fail "$change: the gone leaf not named: $out"
        else
          [[ ! -e "$LIVE/public/n/f.php" ]] || fail "$change: the unchanged created leaf in $dir was not removed"
        fi
      fi
      [[ ! -e "$LIVE/lib/m" ]] || fail "$change: the unchanged created directory lib/m was not removed"
      [[ "$(sha256sum "$LIVE/public/b.php" | awk '{print $1}'):$(stat -c %a "$LIVE/public/b.php")" == "$prior_b:644" ]] \
        || fail "$change: the replaced leaf is not exactly its prior state"
      [[ ! -e "$LIVE/public/e.php" ]] || fail "$change: the created leaf survived"
      [[ -f "$LIVE/cron/d.php" && "$(stat -c %a "$LIVE/cron/d.php")" == 644 ]] || fail "$change: the deleted leaf is not exactly its prior state"
      [[ "$(cat "$STATE")" == "$C0" ]] || fail "$change: the inverse touched the state"
    done
    # A substituted ancestor: a directory is moved (same filesystem, so every inode is kept) and replaced by a symlink to
    # its new location, so the leaf or directory under it still matches its journaled identity, bytes and metadata.
    # Nothing is decided or done through it: the entries under it HOLD (2), named, the moved tree and the symlink stay
    # exactly as they are, and every other entry is still inverted exactly. A C3 release (C2 plus a replaced
    # resources/c.txt and lib/m/k/h.php) makes apply also create the nested lib/m/k. A replaced leaf's parent existed
    # before the apply, so the restore case moves a pre-existing parent; the other two move an operation-created one.
    ( cd "$REPO" && mkdir -p portal/lib/m/k && printf 'resource c v3\n' > portal/resources/c.txt \
      && printf '<?php\n// new lib h\n' > portal/lib/m/k/h.php && git add -A && git commit -q -m c3 ) || fail "c3 commit failed"
    C3="$(cd "$REPO" && git rev-parse HEAD)"; COLD_TARGET="$C3"
    build "$C0" "$C3" "$WORK/rel-anc" || fail "c3 build failed"
    moved_state() { find "$moved" -exec stat -c '%n %F %i %u:%g %a %s %h' {} + | sort; find "$moved" -type f -exec sha256sum {} + | sort; }
    for change in anc-created-leaf anc-replaced-leaf anc-nested-dir; do
      populate_live_from "$C0"; printf '%s\n' "$C0" > "$STATE"
      remove_approved_temp_tree "$COLD_SLOT" || fail "$change: could not reset the cold slot"
      mkdir -m 0700 "$COLD_SLOT"; cp "$WORK/rel-anc/milepost-release.tar.gz" "$COLD_SLOT/artifact"
      cold prepare >/dev/null 2>&1 || fail "$change: prepare failed"; cold_carrier_join
      cold apply >/dev/null 2>&1 || fail "$change: apply failed"
      grep -qxF "dir"$'\t'"lib/m/k"$'\t'"$(stat -c $'%d:%i\t%F\t%u:%g\t%a' -- "$LIVE/lib/m/k")" "$COLD_SLOT/created-dirs.list" \
        || fail "$change: the nested created directory lib/m/k was not journaled"
      prior_b="$(sha256sum "$COLD_SLOT/recovery/public/b.php" | awk '{print $1}')"
      prior_c="$(sha256sum "$COLD_SLOT/recovery/resources/c.txt" | awk '{print $1}')"
      case "$change" in
        anc-created-leaf) anc=public/n
          named=("leaf public/n/f.php has a symlinked or escaping ancestor" "created directory public/n is not exactly") ;;
        anc-replaced-leaf) anc=resources
          named=("leaf resources/c.txt has a symlinked or escaping ancestor") ;;
        anc-nested-dir) anc=lib/m
          named=("leaf lib/m/g.php has a symlinked or escaping ancestor" "leaf lib/m/k/h.php has a symlinked or escaping ancestor"
            "created directory lib/m/k has a symlinked or escaping ancestor" "created directory lib/m is not exactly") ;;
      esac
      moved="$WORK/moved/${anc//\//-}"; mkdir -p "$WORK/moved"
      if mv -- "$LIVE/$anc" "$moved" && ln -s -- "$moved" "$LIVE/$anc"; then :; else fail "$change: could not substitute $anc"; fi
      later="$(moved_state)"
      out="$(cold inverse 2>&1)"; rc=$?
      [[ "$rc" -eq 2 ]] || fail "$change: expected HOLD status 2, got $rc: $out"
      for n in "${named[@]}"; do echo "$out" | grep -qF "$n" || fail "$change: not named ($n): $out"; done
      [[ "$(moved_state)" == "$later" ]] || fail "$change: the moved $anc or its contents changed"
      [[ -L "$LIVE/$anc" && "$(readlink -- "$LIVE/$anc")" == "$moved" ]] || fail "$change: the substituted $anc symlink was not kept"
      [[ "$(sha256sum "$LIVE/public/b.php" | awk '{print $1}'):$(stat -c %a "$LIVE/public/b.php")" == "$prior_b:644" ]] \
        || fail "$change: the replaced leaf public/b.php is not exactly its prior state"
      [[ "$anc" == resources ]] || [[ "$(sha256sum "$LIVE/resources/c.txt" | awk '{print $1}'):$(stat -c %a "$LIVE/resources/c.txt")" == "$prior_c:644" ]] \
        || fail "$change: the replaced leaf resources/c.txt is not exactly its prior state"
      [[ ! -e "$LIVE/public/e.php" ]] || fail "$change: the created leaf survived"
      [[ -f "$LIVE/cron/d.php" && "$(stat -c %a "$LIVE/cron/d.php")" == 644 ]] || fail "$change: the deleted leaf is not exactly its prior state"
      [[ "$anc" == public/n ]] || [[ ! -e "$LIVE/public/n" && ! -L "$LIVE/public/n" ]] || fail "$change: the created public/n was not removed"
      [[ "$anc" == lib/m ]] || [[ ! -e "$LIVE/lib/m" && ! -L "$LIVE/lib/m" ]] || fail "$change: the created lib/m was not removed"
      [[ "$(cat "$STATE")" == "$C0" ]] || fail "$change: the inverse touched the state"
      rm -f -- "$LIVE/$anc"; remove_approved_temp_tree "$WORK/moved" || fail "$change: could not remove the moved fixture"
    done
    pass ;;

  cold_adapter_refusals)
    cold_setup; cold_requires_linux
    out="$(MP_COLD_CURRENT_CONTRACT=legacy apply deploy "$O/milepost-release.tar.gz" 2>&1)" \
      && fail "the ordinary path accepted an inherited cold contract"
    echo "$out" | grep -q "refused on the ordinary path" || fail "wrong ordinary refusal: $out"
    out="$(COLD_NO_TEST_ROOT=1 cold prepare 2>&1)" && fail "a cold phase ran outside the carrier"
    echo "$out" | grep -qE "root carrier's child" || fail "wrong outside-carrier refusal: $out"
    out="$(COLD_TOKEN_A=someone-else cold prepare 2>&1)" && fail "a foreign token lock was accepted"
    echo "$out" | grep -q "held by another owner" || fail "wrong token refusal: $out"
    out="$(COLD_TARGET="$C0" cold prepare 2>&1)" && fail "a release outside the permit target was accepted"
    echo "$out" | grep -q "permit-bound target" || fail "wrong target refusal: $out"
    [[ ! -e "$COLD_SLOT/plan.tsv" ]] || fail "a refused prepare left a plan"
    cold prepare >/dev/null 2>&1 || fail "prepare failed"
    out="$(cold prepare 2>&1)" && fail "cold prepare was replayed"
    out="$(cold apply 2>&1)" && fail "cold apply ran without the carrier's inverse map"
    echo "$out" | grep -q "inverse map" || fail "wrong missing-map refusal: $out"
    cold_carrier_join
    printf 'restore\tlib/a.php\t%s\t0\t0\t0644\n' "$(sha256sum "$LIVE/lib/a.php" | awk '{print $1}')" >> "$COLD_SLOT/inverse.tsv"
    out="$(cold apply 2>&1)" && fail "an inverse map with an unplanned leaf was accepted"
    echo "$out" | grep -q "cover exactly" || fail "wrong coverage refusal: $out"
    cold_carrier_join
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"
    out="$(cold apply 2>&1)" && fail "cold apply ran over a drifted baseline"
    echo "$out" | grep -qE "drifted|discrepanc" || fail "wrong drift refusal: $out"
    grep -q MODIFIED "$LIVE/public/b.php" && fail "a refused cold apply mutated the live tree"
    out="$(cold commit 2>&1)" && fail "cold commit ran without an apply"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "a refused phase changed the state"
    pass ;;

  cold_adapter_root_refuses_test_root)
    # The root lane's own check: real root never honors the harness-only test root (lib.sh). It is a FAIL, never a
    # skip-as-pass, anywhere else; the four synthetic stand-ins above run nonroot even in the root lane.
    (( EUID == 0 )) || fail "this scenario proves the EUID 0 refusal and runs only as real root (the root lane)"
    cold_setup
    out="$(cold prepare 2>&1)" && fail "real root honored the harness test root: $out"
    echo "$out" | grep -q "never honored for real root" || fail "wrong root refusal: $out"
    [[ ! -e "$COLD_SLOT/plan.tsv" ]] || fail "a refused prepare left a plan"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "a refused phase changed the state"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # Harness self-protection: canonical cleanup, exact status preservation, and fail-closed setup.
  # ---------------------------------------------------------------------------------------------- #
  cleanup_guard_success)
    SAFE_TREE="$WORK/safe-removal/nested"; mkdir -p "$SAFE_TREE"; printf 'sentinel\n' > "$SAFE_TREE/file"
    remove_approved_temp_tree "$WORK/safe-removal" || fail "approved child cleanup failed"
    [[ ! -e "$WORK/safe-removal" ]] || fail "approved child cleanup left material behind"
    pass ;;

  cleanup_guard_adversarial)
    REPO="$WORK/protected-repo"; LIVE="$WORK/protected-public/portal"; PUBLIC="$WORK/protected-public"
    BACKUP="$WORK/protected-backup"; STATE="$WORK/protected-state/current.txt"
    mkdir -p "$REPO/portal" "$LIVE" "$BACKUP" "$(dirname -- "$STATE")"
    printf 'keep\n' > "$REPO/sentinel"; printf 'keep\n' > "$PUBLIC/sentinel"
    printf 'keep\n' > "$BACKUP/sentinel"; printf 'keep\n' > "$STATE"
    expect_cleanup_rejection() { # <target> <exact-status> <message-fragment>
      local target="$1" expected_status="$2" expected_message="$3" output="" rejection_status=0
      if output="$(remove_approved_temp_tree "$target" 2>&1)"; then
        fail "cleanup guard accepted unsafe target '$target'"
      else
        rejection_status=$?
      fi
      [[ "$rejection_status" -eq "$expected_status" ]] \
        || fail "cleanup guard rejected '$target' with $rejection_status, expected $expected_status: $output"
      [[ "$output" == *"$expected_message"* ]] \
        || fail "cleanup guard rejection for '$target' lacked '$expected_message': $output"
    }
    for unsafe_shape in "" "/" "." "relative" "$WORK/a/../b" "$WORK/./b"; do
      expect_cleanup_rejection "$unsafe_shape" 64 "unsafe recursive-removal path shape"
    done
    expect_cleanup_rejection "$WORK" 67 "workspace removal was not explicitly approved"
    for outside in "$APPROVED_TEMP_ROOT/outside-work" "$ROOT" "$ROOT/portal"; do
      expect_cleanup_rejection "$outside" 68 "outside the harness workspace"
    done
    for protected in "$REPO" "$REPO/portal" "$PUBLIC" "$LIVE" "$BACKUP" "$(dirname -- "$STATE")" "$STATE"; do
      expect_cleanup_rejection "$protected" 69 "protected root"
    done
    [[ -f "$REPO/sentinel" && -f "$PUBLIC/sentinel" && -f "$BACKUP/sentinel" && -f "$STATE" ]] \
      || fail "cleanup guard changed a protected fixture"

    SYMLINK_REAL="$WORK/symlink-real"; SYMLINK_PATH="$WORK/symlink-path"
    mkdir -p "$SYMLINK_REAL/child"
    ln -s "$SYMLINK_REAL" "$SYMLINK_PATH" 2>/dev/null || skip_pass "symlinks unsupported"
    [[ -L "$SYMLINK_PATH" ]] || skip_pass "no real symlink created"
    expect_cleanup_rejection "$SYMLINK_PATH" 65 "symlink component"
    expect_cleanup_rejection "$SYMLINK_PATH/child" 65 "symlink component"
    [[ -d "$SYMLINK_REAL/child" ]] || fail "symlink rejection changed the real target"
    pass ;;

  cleanup_exit_status_success)
    pass ;;

  cleanup_exit_status_failure)
    printf 'intentional harness failure\n' >&2
    exit 23 ;;

  # ---------------------------------------------------------------------------------------------- #
  # Core behaviors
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

  remote_staging_cleanup)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    if out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)"; then :; else
      audit_status=$?
      fail "successful audit path returned $audit_status: $out"
    fi
    assert_staging_clean
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"
    if out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)"; then
      fail "drifted audit unexpectedly succeeded: $out"
    else
      audit_status=$?
    fi
    [[ "$audit_status" -eq 1 ]] || fail "drifted audit returned $audit_status, expected 1"
    assert_staging_clean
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
    if [[ ! -f "$LIVE/public/e.php" ]] || ! grep -q "new public e" "$LIVE/public/e.php"; then
      fail "new file wrong"
    fi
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

  config_missing_releases_lock)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    rm -f "$LIVE/config/config.php"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit accepted a missing config"
    echo "$out" | grep -qi "config.php.*not found" || fail "missing-config refusal was not reported: $out"
    [ ! -e "$BACKUP/.mp-deploy.lock" ] || fail "missing-config refusal left the deployment lock behind"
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

  reload_runs_before_acceptance)
    # The PHP-runtime bounce must run AFTER the tree is live but BEFORE the acceptance probe, so the
    # probe tests the code Apache actually serves (not a stale pre-deploy image).
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    ORDER_HTTP="$WORK/order_http.sh"; printf '#!/usr/bin/env bash\nprintf "HTTP\\n" >> "%s"\nexit 0\n' "$RELOAD_LOG" > "$ORDER_HTTP"; chmod +x "$ORDER_HTTP"
    out="$(apply deploy "$O/milepost-release.tar.gz" "$ORDER_HTTP" 2>&1)" || fail "deploy should pass: $out"
    echo "$out" | grep -q "PHP-runtime bounce OK" || fail "bounce not reported: $out"
    [ "$(cat "$RELOAD_LOG")" = "$(printf 'RELOAD\nHTTP')" ] || fail "bounce did not run BEFORE acceptance: $(cat "$RELOAD_LOG")"
    pass ;;

  reload_failure_rolls_back)
    # A failed bounce must fail the deploy loudly and roll the tree back — never silently serve stale code.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    out="$(apply deploy "$O/milepost-release.tar.gz" "$HTTP_OK" "$RELOAD_FAIL" 2>&1)" && fail "deploy should fail when the runtime bounce fails"
    echo "$out" | grep -qi "bounce" || fail "bounce failure not reported: $out"
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback on bounce failure: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "b.php not restored (still MODIFIED)"
    [ ! -f "$LIVE/public/e.php" ] || fail "newly-created e.php not removed on rollback"
    [ -f "$LIVE/cron/d.php" ] || fail "deleted d.php not restored on rollback"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state advanced despite bounce failure"
    find "$LIVE" -name '*.mp-tmp.*' | grep -q . && fail "temp sibling left behind on rollback"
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
    T="$WORK/tam"; remove_approved_temp_tree "$T" || fail "could not reset tamper fixture"
    mkdir -p "$T"; tar -xzf "$O/milepost-release.tar.gz" -C "$T"
    printf 'TAMPERED EXTRA BYTES\n' >> "$T/files/public/b.php"
    A="$WORK/tampered.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject deploy "$A" "sha256 mismatch"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C11 — bounded archive resource use
  # ---------------------------------------------------------------------------------------------- #
  archive_decompression_bomb)
    setup_common; craft_tree "$WORK/db"
    SENT="$WORK/SENTINEL"; printf 'x\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    A="$WORK/db.tar.gz"; tar_dir "$WORK/db" "$A"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_UNCOMPRESSED_BYTES=1024 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" && fail "bomb not rejected"
    echo "$out" | grep -qi "decompression bomb\|exceeds" || fail "bomb not reported: $out"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel changed"
    assert_staging_clean; pass ;;

  archive_too_many_members)
    setup_common; T="$WORK/mm"; remove_approved_temp_tree "$T" || fail "could not reset member-cap fixture"
    mkdir -p "$T/files/lib" "$T/manifests"
    for i in 1 2 3 4 5 6; do printf '<?php // %s\n' "$i" > "$T/files/lib/f$i.php"; done
    : > "$T/manifests/changed.tsv"
    for i in 1 2 3 4 5 6; do sha="$(sha256sum "$T/files/lib/f$i.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/f$i.php" | tr -d ' ')"; printf 'lib/f%s.php\t%s\t%s\t100644\n' "$i" "$sha" "$sz" >> "$T/manifests/changed.tsv"; done
    : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; write_meta "$T" "$C0" "$C1"
    A="$WORK/mm.tar.gz"; tar_dir "$T" "$A"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_ARCHIVE_MEMBERS=3 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" && fail "too-many-members not rejected"
    echo "$out" | grep -qi "too many members" || fail "member cap not reported: $out"
    assert_staging_clean; pass ;;

  archive_member_too_large)
    setup_common; craft_tree "$WORK/ml"; printf 'this file is definitely longer than ten bytes\n' > "$WORK/ml/files/lib/a.php"
    sha="$(sha256sum "$WORK/ml/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$WORK/ml/files/lib/a.php" | tr -d ' ')"
    printf 'lib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$WORK/ml/manifests/changed.tsv"; write_meta "$WORK/ml" "$C0" "$C1"
    A="$WORK/ml.tar.gz"; tar_dir "$WORK/ml" "$A"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_FILE_BYTES=10 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" && fail "oversized member not rejected"
    echo "$out" | grep -qi "max file size" || fail "file cap not reported: $out"
    assert_staging_clean; pass ;;

  archive_total_too_large)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_TOTAL_BYTES=5 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "total cap not enforced"
    echo "$out" | grep -qi "total" || fail "total cap not reported: $out"
    assert_staging_clean; pass ;;

  archive_sparse_entry)
    setup_common; craft_tree "$WORK/sp"
    command -v truncate >/dev/null 2>&1 || skip_pass "truncate unavailable"
    truncate -s 200000 "$WORK/sp/files/lib/a.php" 2>/dev/null || skip_pass "sparse files unsupported"
    sha="$(sha256sum "$WORK/sp/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$WORK/sp/files/lib/a.php" | tr -d ' ')"
    printf 'lib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$WORK/sp/manifests/changed.tsv"; write_meta "$WORK/sp" "$C0" "$C1"
    A="$WORK/sp.tar.gz"; tar --sparse -C "$WORK/sp" -czf "$A" files manifests 2>/dev/null || tar -C "$WORK/sp" -czf "$A" files manifests
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" \
      MP_MAX_FILE_BYTES=1000 MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" && fail "sparse member not rejected"
    echo "$out" | grep -qi "max file size\|too large" || fail "sparse not bounded: $out"
    assert_staging_clean; pass ;;

  archive_truncated_listing)
    setup_common; craft_tree "$WORK/tr"; A="$WORK/tr.tar.gz"; tar_dir "$WORK/tr" "$A"
    SENT="$WORK/SENTINEL"; printf 'x\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    full="$(wc -c < "$A")"; head -c "$(( full / 2 ))" "$A" > "$A.cut"; mv "$A.cut" "$A"
    apply_expect_reject audit "$A" "corrupt|truncated|decompress"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel changed"
    assert_staging_clean; pass ;;

  archive_corrupt)
    setup_common; A="$WORK/corrupt.tar.gz"; head -c 4096 /dev/urandom > "$A" 2>/dev/null || printf 'not a gzip archive at all, just text bytes here\n' > "$A"
    apply_expect_reject audit "$A" "corrupt|decompress|listing"
    assert_staging_clean; pass ;;

  gzip_crc_corrupt)
    # Valid tar contents, but a corrupted gzip CRC/trailer byte. gzip streams the (valid) tar then fails
    # the CRC at the end -> we must refuse even though the partial bytes form a listable archive.
    setup_common; craft_tree "$WORK/gc"; A="$WORK/gc.tar.gz"; tar_dir "$WORK/gc" "$A"
    SENT="$WORK/SENTINEL"; printf 'x\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    sz="$(wc -c < "$A")"; trailer_offset="$(( sz - 5 ))"
    original_byte="$(od -An -tu1 -j "$trailer_offset" -N 1 "$A" | tr -d '[:space:]')"
    [[ "$original_byte" =~ ^[0-9]+$ && "$original_byte" -ge 0 && "$original_byte" -le 255 ]] \
      || fail "could not read the original gzip CRC byte"
    printf -v corrupted_byte '\\%03o' "$(( original_byte ^ 1 ))"
    printf '%b' "$corrupted_byte" | dd of="$A" bs=1 seek="$trailer_offset" count=1 conv=notrunc 2>/dev/null
    apply_expect_reject audit "$A" "decompress cleanly|crc|corrupt|did not decompress"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel changed"; assert_staging_clean; pass ;;

  gzip_truncated_footer)
    setup_common; craft_tree "$WORK/gt"; A="$WORK/gt.tar.gz"; tar_dir "$WORK/gt" "$A"
    SENT="$WORK/SENTINEL"; printf 'x\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    sz="$(wc -c < "$A")"; head -c "$(( sz - 6 ))" "$A" > "$A.cut"; mv "$A.cut" "$A"
    apply_expect_reject audit "$A" "decompress cleanly|corrupt|truncated|did not decompress"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel changed"; assert_staging_clean; pass ;;

  gzip_partial_corrupt)
    # Exercise the complete fixture construction in fresh harness workspaces. This keeps the Linux CI
    # proof at the same 50-iteration strength as an explicit local repetition without changing a workflow.
    repeat_count="${MILEPOST_GZIP_PARTIAL_REPEAT_COUNT:-}"
    if [[ -z "$repeat_count" && "${GITHUB_ACTIONS:-false}" == "true" ]]; then repeat_count=50; fi
    if [[ "${MILEPOST_GZIP_PARTIAL_SINGLE_ITERATION:-0}" != "1" && -n "$repeat_count" ]]; then
      [[ "$repeat_count" =~ ^[0-9]+$ ]] || fail "partial-gzip repeat count is not a positive integer"
      (( repeat_count >= 1 && repeat_count <= 50 )) || fail "partial-gzip repeat count must be from 1 through 50"
      iteration=1
      while (( iteration <= repeat_count )); do
        if repeat_output="$(MILEPOST_GZIP_PARTIAL_SINGLE_ITERATION=1 bash "$0" "$SCEN" 2>&1)"; then :; else
          repeat_status=$?
          fail "deterministic partial-gzip iteration $iteration failed (status $repeat_status): $repeat_output"
        fi
        [[ "$repeat_output" == *"SCENARIO $SCEN: PASS"* ]] \
          || fail "deterministic partial-gzip iteration $iteration did not report PASS: $repeat_output"
        iteration=$(( iteration + 1 ))
      done
      echo "SCENARIO $SCEN: $repeat_count consecutive deterministic iterations passed"
      pass
    fi

    setup_common; craft_tree "$WORK/gp"
    FIRST_MEMBER="$WORK/gp-first.tar.gz"
    tar_dir "$WORK/gp" "$FIRST_MEMBER" || fail "could not create the valid first gzip member"
    SECOND_PAYLOAD="$WORK/gp-second-payload.txt"
    SECOND_MEMBER="$WORK/gp-second-member.gz"; SECOND_TRUNCATED="$WORK/gp-second-member-truncated.gz"
    printf '%s\n' \
      'MILEPOST deterministic partial-gzip fixture' \
      'This controlled second member must emit bytes before its truncated trailer is rejected.' \
      '0123456789abcdef0123456789abcdef' > "$SECOND_PAYLOAD"
    gzip -n -c -- "$SECOND_PAYLOAD" > "$SECOND_MEMBER" || fail "could not create the controlled second gzip member"
    SECOND_MEMBER_SIZE="$(wc -c < "$SECOND_MEMBER" | tr -d ' ')"
    (( SECOND_MEMBER_SIZE > 8 )) || fail "controlled second gzip member is too small to have a trailer"
    head -c "$(( SECOND_MEMBER_SIZE - 4 ))" -- "$SECOND_MEMBER" > "$SECOND_TRUNCATED" \
      || fail "could not truncate the controlled second gzip member trailer"
    SECOND_TRUNCATED_SIZE="$(wc -c < "$SECOND_TRUNCATED" | tr -d ' ')"
    (( SECOND_TRUNCATED_SIZE == SECOND_MEMBER_SIZE - 4 )) || fail "second gzip member trailer was not truncated exactly"

    FIRST_PLAIN="$WORK/gp-first.tar"; FIRST_ERROR="$WORK/gp-first-gzip.stderr"
    if gzip -dc -- "$FIRST_MEMBER" > "$FIRST_PLAIN" 2> "$FIRST_ERROR"; then :; else
      first_gzip_status=$?
      fail "complete first gzip member did not decompress successfully (status $first_gzip_status)"
    fi
    [[ -s "$FIRST_PLAIN" ]] || fail "complete first gzip member emitted no decompressed bytes"
    tar -tf "$FIRST_PLAIN" >/dev/null 2>&1 || fail "complete first gzip member did not contain a valid tar"

    A="$WORK/gp.tar.gz"
    cat -- "$FIRST_MEMBER" "$SECOND_TRUNCATED" > "$A" || fail "could not concatenate the controlled gzip members"
    COMBINED_PLAIN="$WORK/gp-combined-output"; COMBINED_ERROR="$WORK/gp-combined-gzip.stderr"
    if gzip -dc -- "$A" > "$COMBINED_PLAIN" 2> "$COMBINED_ERROR"; then
      fail "concatenated archive with a truncated second member decompressed successfully"
    else
      combined_gzip_status=$?
    fi
    (( combined_gzip_status != 0 )) || fail "concatenated archive did not return a nonzero gzip status"
    [[ -s "$COMBINED_PLAIN" ]] || fail "failed concatenated decompression emitted no output"

    FIRST_PLAIN_SIZE="$(wc -c < "$FIRST_PLAIN" | tr -d ' ')"
    COMBINED_PLAIN_SIZE="$(wc -c < "$COMBINED_PLAIN" | tr -d ' ')"
    (( COMBINED_PLAIN_SIZE > FIRST_PLAIN_SIZE )) || fail "failed concatenated decompression emitted no second-member bytes"
    FIRST_PREFIX="$WORK/gp-combined-first-prefix"
    head -c "$FIRST_PLAIN_SIZE" -- "$COMBINED_PLAIN" > "$FIRST_PREFIX" \
      || fail "could not isolate the first-member decompressed output"
    cmp -s -- "$FIRST_PLAIN" "$FIRST_PREFIX" || fail "failed concatenated output did not contain the complete first member"
    SECOND_EMITTED="$WORK/gp-combined-second-output"
    dd if="$COMBINED_PLAIN" of="$SECOND_EMITTED" bs=1 skip="$FIRST_PLAIN_SIZE" 2>/dev/null
    [[ -s "$SECOND_EMITTED" ]] || fail "failed concatenated output contained no partial second-member bytes"
    SECOND_EMITTED_SIZE="$(wc -c < "$SECOND_EMITTED" | tr -d ' ')"
    SECOND_PAYLOAD_SIZE="$(wc -c < "$SECOND_PAYLOAD" | tr -d ' ')"
    (( SECOND_EMITTED_SIZE <= SECOND_PAYLOAD_SIZE )) || fail "failed concatenated output exceeded the controlled second payload"
    SECOND_EXPECTED_PREFIX="$WORK/gp-second-expected-prefix"
    head -c "$SECOND_EMITTED_SIZE" -- "$SECOND_PAYLOAD" > "$SECOND_EXPECTED_PREFIX" \
      || fail "could not isolate the controlled second-member prefix"
    cmp -s -- "$SECOND_EXPECTED_PREFIX" "$SECOND_EMITTED" || fail "failed concatenated output was not the controlled second-member prefix"

    SENT="$WORK/SENTINEL"; printf 'outside-write-sentinel\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    LIVE_BEFORE="$WORK/live-before"; cp -a "$LIVE" "$LIVE_BEFORE" || fail "could not snapshot the live portal fixture"
    [[ ! -e "$STATE" ]] || fail "partial-gzip fixture unexpectedly began with deployment state"
    [[ -z "$(find "$BACKUP" -mindepth 1 -print -quit 2>/dev/null)" ]] || fail "partial-gzip fixture unexpectedly began with backup material"
    ACCEPTANCE_MARKER="$WORK/gp-acceptance.marker"
    {
      printf '#!/usr/bin/env bash\n'
      printf ': > %q\n' "$ACCEPTANCE_MARKER"
      printf 'exit 0\n'
    } > "$HTTP_OK" || fail "could not install the acceptance marker stub"
    chmod +x "$HTTP_OK" || fail "could not make the acceptance marker stub executable"
    if out="$(apply audit "$A" 2>&1)"; then
      fail "remote_apply accepted partial output from failed gzip decompression: $out"
    else
      apply_status=$?
    fi
    (( apply_status == 1 )) || fail "remote_apply rejection returned $apply_status instead of fail-closed status 1: $out"
    [[ "$out" == *"gzip did not decompress cleanly"* && "$out" == *"refusing a partially-decompressed archive"* ]] \
      || fail "rejection was not specifically a gzip decompression failure: $out"
    if printf '%s\n' "$out" | grep -qiE 'AUDIT target=|AUDIT OK'; then
      fail "audit comparison branch ran after gzip decompression failure: $out"
    fi
    if printf '%s\n' "$out" | grep -qiE 'UNEXPECTED|MISMATCH|drift|discrepanc'; then
      fail "rejection relied on an audit drift diagnostic instead of gzip failure: $out"
    fi
    if printf '%s\n' "$out" | grep -qiE 'DEPLOY target=|DEPLOY OK|milepost-backup-|backup=|bootstrap|acceptance|deploy-receipt|state (write|commit)|ROLLBACK'; then
      fail "a mutation-capable marker appeared after gzip decompression failure: $out"
    fi
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "outside sentinel changed"
    diff -r "$LIVE_BEFORE" "$LIVE" >/dev/null || fail "live portal fixture changed after gzip decompression failure"
    [[ ! -e "$STATE" ]] || fail "deployment state was written after gzip decompression failure"
    [[ ! -e "$ACCEPTANCE_MARKER" ]] || fail "HTTP acceptance ran after gzip decompression failure"
    [[ -z "$(find "$BACKUP" -mindepth 1 -print -quit 2>/dev/null)" ]] || fail "backup, receipt, or lock material was created after gzip decompression failure"
    assert_staging_clean
    [[ -z "$(find "$RTMP" -mindepth 1 -print -quit 2>/dev/null)" ]] || fail "decompression staging remained after rejection"
    pass ;;

  uncompressed_at_limit)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    A="$O/milepost-release.tar.gz"; dsz="$(gzip -dc "$A" | wc -c | tr -d ' ')"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" MP_MAX_UNCOMPRESSED_BYTES="$dsz" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" || fail "archive exactly at the limit was rejected: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "at-limit archive not accepted: $out"
    pass ;;

  uncompressed_one_over)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    A="$O/milepost-release.tar.gz"; dsz="$(gzip -dc "$A" | wc -c | tr -d ' ')"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" MP_MAX_UNCOMPRESSED_BYTES="$(( dsz - 1 ))" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$A" 2>&1)" && fail "archive one byte over the limit was accepted"
    echo "$out" | grep -qiE "decompression bomb|exceeds" || fail "over-limit not reported: $out"
    assert_staging_clean; pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C1 — malicious archives (rejected before extraction; sentinel + staging proofs)
  # ---------------------------------------------------------------------------------------------- #
  archive_member_traversal)
    setup_common; craft_tree "$WORK/mt"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    A="$WORK/mt.tar.gz"
    tar --transform='s|^files/lib/a.php|../../SENTINEL|' -C "$WORK/mt" -czf "$A" files manifests 2>/dev/null || skip_pass "tar --transform unavailable"
    apply_expect_reject audit "$A" "disallowed entry|traversal"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel modified"
    assert_staging_clean; pass ;;

  archive_member_absolute)
    setup_common; craft_tree "$WORK/ma"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    A="$WORK/ma.tar.gz"
    tar -P --transform='s|^files/lib/a.php|/mp-evil-absolute|' -C "$WORK/ma" -czf "$A" files manifests 2>/dev/null || skip_pass "tar --transform/-P unavailable"
    apply_expect_reject audit "$A" "disallowed entry|absolute"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel modified"
    assert_staging_clean; pass ;;

  archive_symlink_member)
    setup_common; craft_tree "$WORK/sl"
    SENT="$WORK/SENTINEL"; printf 'do-not-touch\n' > "$SENT"; sb="$(sha256sum "$SENT" | awk '{print $1}')"
    ln -s /etc/passwd "$WORK/sl/files/lib/link.php" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$WORK/sl/files/lib/link.php" ] || skip_pass "no real symlink created"
    A="$WORK/sl.tar.gz"; tar_dir "$WORK/sl" "$A"
    apply_expect_reject audit "$A" "link|regular"
    [ "$(sha256sum "$SENT" | awk '{print $1}')" = "$sb" ] || fail "sentinel modified"
    assert_staging_clean; pass ;;

  archive_hardlink_member)
    setup_common; craft_tree "$WORK/hl"
    ln "$WORK/hl/files/lib/a.php" "$WORK/hl/files/lib/hard.php" 2>/dev/null || skip_pass "hard links unsupported"
    links="$(stat -c '%h' "$WORK/hl/files/lib/a.php" 2>/dev/null || echo 1)"; [ "${links:-1}" -gt 1 ] 2>/dev/null || skip_pass "hard link not created"
    printf 'lib/hard.php\t%s\t%s\t100644\n' "$(sha256sum "$WORK/hl/files/lib/hard.php" | awk '{print $1}')" "$(wc -c < "$WORK/hl/files/lib/hard.php" | tr -d ' ')" >> "$WORK/hl/manifests/changed.tsv"
    write_meta "$WORK/hl" "$C0" "$C1"; A="$WORK/hl.tar.gz"; tar_dir "$WORK/hl" "$A"
    apply_expect_reject audit "$A" "link|regular"
    assert_staging_clean; pass ;;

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
  # C2 + private-repo main-tip hotfix — the gate reads the main tip via the REST API (no git fetch)
  # ---------------------------------------------------------------------------------------------- #
  gate_pass)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"}]}\n' "$GSHA" > "$WORK/runs.json"
    out="$(run_gate validate_gate.sh "$GSHA" 2>&1)" || fail "gate should PASS on a matching API tip + green CI: $out"
    echo "$out" | grep -q "GATE OK" || fail "no GATE OK: $out"
    pass ;;

  gate_main_moved)
    # A valid API tip that DIFFERS from github.sha refuses (fails at the tip check, before the CI lookup).
    gh_stub
    out="$(run_gate validate_gate.sh 2222222222222222222222222222222222222222 2>&1)" && fail "gate accepted a moved main tip"
    echo "$out" | grep -qi "not the current tip" || fail "moved-tip not reported: $out"
    pass ;;

  gate_api_failure)
    gh_stub
    out="$(run_gate validate_gate.sh "" 2>&1)" && fail "gate accepted an API failure"   # unset GH_MAIN_TIP -> gh exits 1
    echo "$out" | grep -qi "could not resolve" || fail "API failure not reported: $out"
    pass ;;

  gate_malformed_tip)
    gh_stub
    out="$(run_gate validate_gate.sh "deadbeef" 2>&1)" && fail "gate accepted a malformed (non-40-hex) tip"
    echo "$out" | grep -qi "could not resolve" || fail "malformed tip not reported: $out"
    pass ;;

  gate_empty_tip)
    gh_stub
    out="$(run_gate validate_gate.sh "EMPTY" 2>&1)" && fail "gate accepted empty API output"
    echo "$out" | grep -qi "could not resolve" || fail "empty output not reported: $out"
    pass ;;

  gate_no_token_leak)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"}]}\n' "$GSHA" > "$WORK/runs.json"
    out="$(GH_TOKEN="SECRET-TOKEN-DO-NOT-PRINT-9999" run_gate validate_gate.sh "$GSHA" 2>&1)" || fail "gate should PASS: $out"
    echo "$out" | grep -q "SECRET-TOKEN-DO-NOT-PRINT" && fail "the GH token leaked into gate output"
    pass ;;

  no_git_fetch_in_gates)
    # The gate scripts must not EXECUTE `git fetch` (checkout carries no credentials). Strip full-line
    # comments so a comment that merely mentions git fetch does not count.
    grep -vE '^[[:space:]]*#' "$DEPLOY/validate_gate.sh" | grep -q "git fetch" && fail "validate_gate.sh still runs git fetch"
    grep -vE '^[[:space:]]*#' "$DEPLOY/revalidate_after_approval.sh" | grep -q "git fetch" && fail "revalidate_after_approval.sh still runs git fetch"
    grep -q "mp_get_remote_main_tip" "$DEPLOY/validate_gate.sh" || fail "validate_gate.sh must use the REST main-tip helper"
    grep -q "mp_get_remote_main_tip" "$DEPLOY/revalidate_after_approval.sh" || fail "revalidate must use the REST main-tip helper"
    pass ;;

  latest_ci_failed)
    command -v jq >/dev/null 2>&1 || skip_pass "jq unavailable"
    gh_stub
    printf '{"workflow_runs":[{"head_sha":"%s","event":"push","run_started_at":"2020-01-01T00:00:00Z","conclusion":"success"},{"head_sha":"%s","event":"push","run_started_at":"2020-01-02T00:00:00Z","conclusion":"failure"}]}\n' "$GSHA" "$GSHA" > "$WORK/runs.json"
    run_gate validate_gate.sh "$GSHA" >/dev/null 2>&1 && fail "gate accepted a newer FAILED run (tip ok, CI red)"
    pass ;;

  post_approval_drift)
    gh_stub
    printf '{ "targetSha":"%s","expectedCurrentSha":"0000000000000000000000000000000000000000" }\n' "$GSHA" > "$WORK/meta.json"
    # The API reports a DIFFERENT current main tip -> revalidation refuses before touching SSH.
    out="$(META_PATH="$WORK/meta.json" run_gate revalidate_after_approval.sh 3333333333333333333333333333333333333333 2>&1)" && fail "revalidation accepted a stale tip"
    echo "$out" | grep -qi "no longer the tip" || fail "tip-drift not reported: $out"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C3 — race-free gate, state validation, count-not-in-exit
  # ---------------------------------------------------------------------------------------------- #
  live_drift_with_state)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; printf 'DRIFT\n' >> "$LIVE/lib/a.php"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "drift"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "a drifted deploy mutated the tree"
    pass ;;

  over_255_discrepancies)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    for i in $(seq 1 300); do printf 'x' > "$LIVE/lib/extra_$i.php"; done
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit passed despite 300 discrepancies"
    echo "$out" | grep -qiE "300 discrep|discrepanc" || fail "count not reported (exit-code wrap?): $out"
    pass ;;

  lock_before_baseline)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; mkdir -p "$BACKUP/.mp-deploy.lock"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "lock"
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
  # C4/C17 — universal + verified rollback
  # ---------------------------------------------------------------------------------------------- #
  state_write_failure_rollback)
    perms_enforced || skip_pass "unix perms not enforced"
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    chmod 500 "$(dirname "$STATE")"
    out="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)" && { chmod 755 "$(dirname "$STATE")"; fail "deploy should fail when state cannot be written"; }
    chmod 755 "$(dirname "$STATE")"
    echo "$out" | grep -qi "ROLLBACK" || fail "no rollback on state-write failure: $out"
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "b.php not restored after state-write failure"
    [ ! -f "$LIVE/public/e.php" ] || fail "e.php not removed after rollback"
    [ -f "$LIVE/cron/d.php" ] || fail "d.php not restored after rollback"
    [ "$(cat "$STATE")" = "$C0" ] || fail "prior state not restored (expected C0)"
    pass ;;

  rollback_incomplete)
    perms_enforced || skip_pass "unix perms not enforced"
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    # Acceptance stub tampers config.php AND makes public/ read-only, so the rollback CANNOT restore
    # public/b.php or remove the created public/e.php -> verify_rollback fails -> ROLLBACK INCOMPLETE.
    cat > "$WORK/tamper_lock.sh" <<STUB
#!/usr/bin/env bash
printf "tampered" >> "$LIVE/config/config.php"
if chmod 500 "$LIVE/public" 2>/dev/null; then :; else exit 91; fi
exit 0
STUB
    chmod +x "$WORK/tamper_lock.sh"
    out="$(apply deploy "$O/milepost-release.tar.gz" "$WORK/tamper_lock.sh" 2>&1)" && { chmod -R u+rwx "$LIVE" 2>/dev/null; fail "deploy should have failed"; }
    chmod -R u+rwx "$LIVE" 2>/dev/null
    echo "$out" | grep -qi "ROLLBACK INCOMPLETE" || fail "ROLLBACK INCOMPLETE not reported: $out"
    echo "$out" | grep -qi "MANUAL RECOVERY" || fail "no manual-recovery guidance: $out"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state advanced despite incomplete rollback"
    ls "$BACKUP"/milepost-backup-* >/dev/null 2>&1 || fail "backup not preserved for manual recovery"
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
    grep -q '^lib/new.php	' "$O/manifests/changed.tsv" || fail "renamed new path not added"
    grep -qx 'lib/old.php' "$O/manifests/deletions.tsv" || fail "renamed old path not deleted"
    pass ;;

  move_out_deploy)
    R="$WORK/mo"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib" "$R/portal/config"; printf '<?php\n// x\n' > "$R/portal/lib/x.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git mv portal/lib/x.php portal/config/x.php && git commit -q -m moveout ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -qx 'lib/x.php' "$O/manifests/deletions.tsv" || fail "move-out did not delete old deployable path"
    [ -s "$O/manifests/changed.tsv" ] && fail "move-out should not add anything"
    pass ;;

  move_in_deploy)
    R="$WORK/mi"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib" "$R/portal/config"; printf '<?php\n// y\n' > "$R/portal/config/y.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    ( cd "$R" && git mv portal/config/y.php portal/lib/y.php && git commit -q -m movein ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -q '^lib/y.php	' "$O/manifests/changed.tsv" || fail "move-in did not add the new deployable path"
    [ -s "$O/manifests/deletions.tsv" ] && fail "move-in should not delete anything"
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
  # C13 — live-tree symlink/special escapes
  # ---------------------------------------------------------------------------------------------- #
  live_symlink_dir_escape)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    OUTSIDE="$WORK/outside"; mkdir -p "$OUTSIDE"; printf 'sentinel\n' > "$OUTSIDE/a.php"; sb="$(sha256sum "$OUTSIDE/a.php" | awk '{print $1}')"
    remove_approved_temp_tree "$LIVE/lib" || fail "could not reset live symlink fixture"
    ln -s "$OUTSIDE" "$LIVE/lib" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$LIVE/lib" ] || skip_pass "no real symlink created"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit accepted a symlinked deployable dir"
    echo "$out" | grep -qi "SPECIAL\|symlink" || fail "symlink dir not reported: $out"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "symlink|SPECIAL|drift"
    [ "$(sha256sum "$OUTSIDE/a.php" | awk '{print $1}')" = "$sb" ] || fail "outside sentinel changed"
    pass ;;

  live_special_fifo)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    command -v mkfifo >/dev/null 2>&1 || skip_pass "mkfifo unavailable"
    mkfifo "$LIVE/public/pipe.php" 2>/dev/null || skip_pass "fifo unsupported"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && { rm -f "$LIVE/public/pipe.php"; fail "audit ignored a FIFO in the tree"; }
    rm -f "$LIVE/public/pipe.php"
    echo "$out" | grep -qi "SPECIAL\|special" || fail "special file not reported: $out"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C19 — exact live Unix modes (only 644/755; other modes are drift)
  # ---------------------------------------------------------------------------------------------- #
  live_mode_0666|live_mode_0777)
    perms_enforced || skip_pass "unix perms not enforced"
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    case "$SCEN" in live_mode_0666) chmod 0666 "$LIVE/lib/a.php" ;; live_mode_0777) chmod 0777 "$LIVE/lib/a.php" ;; esac
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit accepted a non-644 live mode"
    echo "$out" | grep -qi "mode" || fail "exact-mode drift not reported: $out"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "mode|drift"
    pass ;;

  state_rollback_exact)
    # A failed deploy must leave the state file byte-for-byte (including trailing newline) unchanged.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"; cp "$STATE" "$WORK/state.orig"
    apply deploy "$O/milepost-release.tar.gz" "$HTTP_FAIL" >/dev/null 2>&1 && fail "deploy should fail on acceptance"
    cmp -s "$STATE" "$WORK/state.orig" || fail "state file not restored byte-for-byte after rollback"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C20 — reject live hard links
  # ---------------------------------------------------------------------------------------------- #
  live_hardlink_reject)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    OUTSIDE="$WORK/outside_inode"; printf 'shared inode sentinel\n' > "$OUTSIDE"; sb="$(sha256sum "$OUTSIDE" | awk '{print $1}')"
    rm -f "$LIVE/lib/a.php"; ln "$OUTSIDE" "$LIVE/lib/a.php" 2>/dev/null || skip_pass "hard links unsupported"
    links="$(stat -c '%h' "$LIVE/lib/a.php" 2>/dev/null || echo 1)"; [ "${links:-1}" -gt 1 ] 2>/dev/null || skip_pass "hard link not created"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" && fail "audit accepted a hard-linked live file"
    echo "$out" | grep -qi "SPECIAL\|hard" || fail "hard-linked file not reported: $out"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "hard|SPECIAL|drift"
    [ "$(sha256sum "$OUTSIDE" | awk '{print $1}')" = "$sb" ] || fail "outside inode/content changed"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C14 — strict baseline manifest
  # ---------------------------------------------------------------------------------------------- #
  baseline_bad_mode|baseline_dup_path|baseline_unsafe_path|baseline_bad_fields)
    setup_common; craft_tree "$WORK/bl"
    sha="$(sha256sum "$WORK/bl/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$WORK/bl/files/lib/a.php" | tr -d ' ')"
    case "$SCEN" in
      baseline_bad_mode)    printf 'lib/z.php\t%s\t%s\t100777\n' "$sha" "$sz" > "$WORK/bl/manifests/baseline.tsv" ;;
      baseline_dup_path)    printf 'lib/z.php\t%s\t%s\t100644\nlib/z.php\t%s\t%s\t100644\n' "$sha" "$sz" "$sha" "$sz" > "$WORK/bl/manifests/baseline.tsv" ;;
      baseline_unsafe_path) printf '../evil.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$WORK/bl/manifests/baseline.tsv" ;;
      baseline_bad_fields)  printf 'lib/z.php\t%s\t%s\t100644\textra\n' "$sha" "$sz" > "$WORK/bl/manifests/baseline.tsv" ;;
    esac
    write_meta "$WORK/bl" "$C0" "$C1"; A="$WORK/bl.tar.gz"; tar_dir "$WORK/bl" "$A"
    apply_expect_reject audit "$A" "baseline|duplicate"
    pass ;;

  changed_and_deleted_conflict)
    # A single app path must never be both changed and deleted (incompatible manifest roles).
    setup_common; craft_tree "$WORK/cd"
    printf 'lib/a.php\n' > "$WORK/cd/manifests/deletions.tsv"   # lib/a.php is already in changed.tsv
    write_meta "$WORK/cd" "$C0" "$C1"; A="$WORK/cd.tar.gz"; tar_dir "$WORK/cd" "$A"
    apply_expect_reject audit "$A" "both changed and deleted"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C15 — git file modes
  # ---------------------------------------------------------------------------------------------- #
  mode_new_executable)
    R="$WORK/mx"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"; printf '<?php\n// base\n' > "$R/portal/lib/base.php"
    ( cd "$R" && git add -A && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    printf '#!/bin/sh\necho hi\n' > "$R/portal/lib/tool.sh"
    ( cd "$R" && git add portal/lib/tool.sh && git update-index --chmod=+x portal/lib/tool.sh && git commit -q -m execadd ); A1="$( cd "$R" && git rev-parse HEAD )"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    grep -q '^lib/tool.sh	.*	100755$' "$O/manifests/changed.tsv" || fail "executable mode not recorded in changed.tsv"
    pass ;;

  mode_644_to_755|mode_755_to_644|mode_only_change|mode_rollback_restore)
    perms_enforced || skip_pass "unix perms not enforced"
    R="$WORK/mm2"; mkdir -p "$R"; ( cd "$R" && git init -q && git config user.email a@b.c && git config user.name a && git config commit.gpgsign false )
    mkdir -p "$R/portal/lib"
    if [[ "$SCEN" == "mode_755_to_644" ]]; then
      printf '#!/bin/sh\necho v0\n' > "$R/portal/lib/s.sh"; ( cd "$R" && git add portal/lib/s.sh && git update-index --chmod=+x portal/lib/s.sh )
    else
      printf '#!/bin/sh\necho v0\n' > "$R/portal/lib/s.sh"; ( cd "$R" && git add portal/lib/s.sh )
    fi
    ( cd "$R" && git commit -q -m c0 ); A0="$( cd "$R" && git rev-parse HEAD )"
    case "$SCEN" in
      mode_644_to_755)  printf '#!/bin/sh\necho v1\n' > "$R/portal/lib/s.sh"; ( cd "$R" && git add portal/lib/s.sh && git update-index --chmod=+x portal/lib/s.sh ) ;;
      mode_755_to_644)  printf '#!/bin/sh\necho v1\n' > "$R/portal/lib/s.sh"; ( cd "$R" && git add portal/lib/s.sh && git update-index --chmod=-x portal/lib/s.sh ) ;;
      mode_only_change) ( cd "$R" && git update-index --chmod=+x portal/lib/s.sh ) ;;
      mode_rollback_restore) printf '#!/bin/sh\necho v1\n' > "$R/portal/lib/s.sh"; ( cd "$R" && git add portal/lib/s.sh && git update-index --chmod=+x portal/lib/s.sh ) ;;
    esac
    ( cd "$R" && git commit -q -m c1 ); A1="$( cd "$R" && git rev-parse HEAD )"
    REPO="$R"; populate_live_from "$A0"
    BACKUP="$WORK/backups"; mkdir -p "$BACKUP"; STATE="$WORK/state/current.txt"; mkdir -p "$(dirname "$STATE")"; RTMP="$WORK/rtmp"; mkdir -p "$RTMP"
    HTTP_OK="$WORK/ok.sh"; printf '#!/usr/bin/env bash\nexit 0\n' > "$HTTP_OK"; chmod +x "$HTTP_OK"
    HTTP_FAIL="$WORK/f.sh"; printf '#!/usr/bin/env bash\nexit 7\n' > "$HTTP_FAIL"; chmod +x "$HTTP_FAIL"
    RELOAD_LOG="$WORK/reload.log"; : > "$RELOAD_LOG"
    RELOAD_OK="$WORK/reload_ok.sh"; printf '#!/usr/bin/env bash\nprintf "RELOAD\\n" >> "%s"\nexit 0\n' "$RELOAD_LOG" > "$RELOAD_OK"; chmod +x "$RELOAD_OK"
    O="$WORK/rel"; ( cd "$R" && bash "$DEPLOY/build_release.sh" "$A0" "$A1" "$O" ) || fail "build failed"
    printf '%s\n' "$A0" > "$STATE"
    if [[ "$SCEN" == "mode_rollback_restore" ]]; then
      before_exec=1; [[ -x "$LIVE/lib/s.sh" ]] || before_exec=0
      apply deploy "$O/milepost-release.tar.gz" "$HTTP_FAIL" >/dev/null 2>&1 && fail "deploy should have failed on acceptance"
      if [[ "$before_exec" == "1" ]]; then [[ -x "$LIVE/lib/s.sh" ]] || fail "old exec mode not restored on rollback"; else [[ ! -x "$LIVE/lib/s.sh" ]] || fail "old non-exec mode not restored on rollback"; fi
      pass
    fi
    apply deploy "$O/milepost-release.tar.gz" >/dev/null 2>&1 || fail "deploy failed"
    case "$SCEN" in
      mode_644_to_755|mode_only_change) [[ -x "$LIVE/lib/s.sh" ]] || fail "target executable mode not applied" ;;
      mode_755_to_644)                  [[ ! -x "$LIVE/lib/s.sh" ]] || fail "target non-executable mode not applied" ;;
    esac
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C16 — race-safe lock ownership
  # ---------------------------------------------------------------------------------------------- #
  lock_ownership_race)
    ( # shellcheck source=tools/deploy/lib.sh
      source "$DEPLOY/lib.sh"
      L="$WORK/lock.d"
      tA="$(mp_lock_acquire "$L")"                      # A acquires
      mp_lock_release "$L" "$tA"                          # A releases
      [[ -d "$L" ]] && { echo "lock not released by A" >&2; exit 1; }
      tB="$(mp_lock_acquire "$L")"                      # B acquires
      mp_lock_release "$L" "$tA"                          # A's LATE cleanup with A's token — must NOT remove B's lock
      [[ -d "$L" ]] || { echo "A's stale token removed B's lock" >&2; exit 1; }
      [[ "$(cat "$L/owner")" == "$tB" ]] || { echo "lock owner changed" >&2; exit 1; }
      mp_lock_release "$L" "$tB"                          # B releases its own
      [[ -d "$L" ]] && { echo "B could not release its own lock" >&2; exit 1; }
      exit 0
    ) || fail "lock ownership race not handled"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C6 — canonical roots + script-local receiver config
  # ---------------------------------------------------------------------------------------------- #
  backup_inside_app_root)
    # EC2 (Phase 1E.2): backups must resolve OUTSIDE the application root (which contains the served
    # DocumentRoot). A backup root inside the app root is refused.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    BAD="$LIVE/public/inside-backups"; mkdir -p "$BAD"; printf '%s\n' "$C0" > "$STATE"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BAD" MP_STATE_FILE="$STATE" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "backup root inside the application root accepted"
    echo "$out" | grep -qi "inside the application root" || fail "containment violation not reported: $out"
    pass ;;

  state_inside_app_root)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    BADSTATE="$LIVE/inside-state/current.txt"; mkdir -p "$(dirname "$BADSTATE")"; printf '%s\n' "$C0" > "$BADSTATE"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$BADSTATE" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "state file inside the application root accepted"
    echo "$out" | grep -qi "inside the application root" || fail "state containment violation not reported: $out"
    pass ;;

  receiver_config_override_rejected)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver
    { echo "MP_PORTAL_ROOT=\"$WORK/nonexistent-evil\""; echo "MP_DOCROOT=\"$WORK/nonexistent-evil/public\""; echo "MP_BACKUP_ROOT=\"$WORK/nonexistent-evil\""; echo "MP_STATE_FILE=\"$WORK/nonexistent-evil/s\""; echo "MP_BASE_URL=\"https://evil.invalid\""; } > "$WORK/evil.conf"
    out="$(MILEPOST_RECEIVER_CONF="$WORK/evil.conf" SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "receiver failed with its own conf: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not use its script-local conf: $out"
    echo "$out" | grep -qi "evil" && fail "evil override path leaked: $out"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # Phase 1E.2 — EC2 root retargeting (fail-closed DocumentRoot relationship + broad-root denylist)
  # ---------------------------------------------------------------------------------------------- #
  ec2_docroot_relationship_wrong)
    # The DocumentRoot MUST be exactly <application-root>/public. A different (even valid, existing) dir is
    # refused before anything is read or written.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    WRONGDOC="$WORK/wrong-docroot/a/b/c"; mkdir -p "$WRONGDOC"
    out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$WRONGDOC" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" audit "$O/milepost-release.tar.gz" 2>&1)" && fail "wrong DocumentRoot relationship accepted"
    echo "$out" | grep -qi "not exactly <application-root>/public" || fail "docroot relationship error not reported: $out"
    pass ;;

  ec2_broad_root_rejected)
    # Unit-test the fail-closed EC2 helpers directly (no filesystem needed): broad/critical/too-shallow
    # roots are refused; the founder-confirmed EC2 layout + deep throwaway paths are accepted; and the
    # DocumentRoot relationship helper accepts ONLY <app-root>/public.
    ( set -euo pipefail
      # shellcheck source=tools/deploy/lib.sh
      source "$DEPLOY/lib.sh"
      for broad in / /srv /srv/8west /srv/8west/apps /srv/8west/apps/milepost /home /home/acct /usr /var /tmp /opt /etc /srv/x; do
        mp_root_is_broad "$broad" || { echo "FAIL: '$broad' was not flagged broad" >&2; exit 1; }
      done
      for ok in /srv/8west/apps/milepost/current /srv/8west/apps/milepost/current/public /a/b/c/d /tmp/x/y/z/app; do
        ! mp_root_is_broad "$ok" || { echo "FAIL: '$ok' was wrongly flagged broad" >&2; exit 1; }
      done
      mp_docroot_matches_approot /srv/8west/apps/milepost/current /srv/8west/apps/milepost/current/public \
        || { echo "FAIL: valid docroot relationship rejected" >&2; exit 1; }
      ! mp_docroot_matches_approot /srv/8west/apps/milepost/current /srv/8west/apps/milepost/current/pub \
        || { echo "FAIL: wrong docroot relationship accepted" >&2; exit 1; }
      ! mp_docroot_matches_approot /a/b/c/d /a/b/c/e/public \
        || { echo "FAIL: unrelated docroot accepted" >&2; exit 1; }
    ) || fail "EC2 broad-root / docroot-relationship helper unit checks failed"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # Phase 1E.2 — ADOPT (first-EC2 state-only bootstrap): read-only w.r.t. the tree; refuses mismatch.
  # ---------------------------------------------------------------------------------------------- #
  adopt_success)
    setup_common; O="$WORK/rel"; build "$C0" "$C0" "$O" || fail "no-op adopt build failed"
    [ ! -e "$STATE" ] || rm -f "$STATE"     # no deployment state exists yet
    before_b="$(cat "$LIVE/public/b.php")"; before_cfg="$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')"
    out="$(apply adopt "$O/milepost-release.tar.gz" 2>&1)" || fail "adopt should succeed: $out"
    echo "$out" | grep -q "ADOPT OK" || fail "no ADOPT OK: $out"
    [ "$(cat "$STATE")" = "$C0" ] || fail "adopt did not record state=C0"
    [ "$(cat "$LIVE/public/b.php")" = "$before_b" ] || fail "adopt changed a deployable file"
    [ "$(sha256sum "$LIVE/config/config.php" | awk '{print $1}')" = "$before_cfg" ] || fail "adopt changed config.php"
    ls "$BACKUP"/milepost-adopt-receipt-* >/dev/null 2>&1 || fail "no adopt receipt written"
    find "$LIVE" -name '*.mp-tmp.*' | grep -q . && fail "adopt left a temp sibling behind"
    pass ;;

  adopt_state_exists)
    setup_common; O="$WORK/rel"; build "$C0" "$C0" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"          # deployment state already recorded
    apply_expect_reject adopt "$O/milepost-release.tar.gz" "already exists|one-time"
    [ "$(cat "$STATE")" = "$C0" ] || fail "adopt overwrote the existing accepted SHA"
    pass ;;

  adopt_mismatch)
    setup_common; O="$WORK/rel"; build "$C0" "$C0" "$O" || fail "build failed"
    [ ! -e "$STATE" ] || rm -f "$STATE"
    printf 'DRIFT\n' >> "$LIVE/lib/a.php"   # live no longer matches the accepted baseline
    apply_expect_reject adopt "$O/milepost-release.tar.gz" "does NOT match|discrepanc"
    [ ! -e "$STATE" ] || fail "adopt wrote state despite a live/baseline mismatch"
    find "$BACKUP" -name 'milepost-adopt-receipt-*' | grep -q . && fail "adopt wrote a receipt despite mismatch"
    pass ;;

  adopt_target_not_current)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"   # target C1 != current C0
    [ ! -e "$STATE" ] || rm -f "$STATE"
    apply_expect_reject adopt "$O/milepost-release.tar.gz" "target.*!= expected_current|state-only"
    [ ! -e "$STATE" ] || fail "adopt wrote state despite target != expected_current"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C12 — receiver temp cleanup + C17 no acceptance override
  # ---------------------------------------------------------------------------------------------- #
  receiver_cleanup_audit|receiver_cleanup_deploy|receiver_cleanup_validation_fail|receiver_cleanup_apply_fail)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    RECVTMP="$WORK/recvtmp"; mkdir -p "$RECVTMP"; install_receiver
    case "$SCEN" in
      receiver_cleanup_audit) cmd=milepost-audit; input="$O/milepost-release.tar.gz"; expected_status=0 ;;
      receiver_cleanup_deploy)
        cmd=milepost-deploy; input="$O/milepost-release.tar.gz"; expected_status=0
        CURL_BIN="$WORK/curl-bin"; mkdir -p "$CURL_BIN"
        cat > "$CURL_BIN/curl" <<'STUB'
#!/usr/bin/env bash
printf '200'
exit 0
STUB
        chmod +x "$CURL_BIN/curl"
        receiver_path="$CURL_BIN:$PATH"
        # The default bounce (sudo systemctl reload apache2) does not exist on a CI runner; the conf
        # override is exactly how an operator would pin a different SAPI, and exercises the export path.
        install_receiver 'MP_RELOAD_CMD="bash '"$RELOAD_OK"'"'
        ;;
      receiver_cleanup_validation_fail) cmd=milepost-audit; : > "$WORK/emptyarch"; input="$WORK/emptyarch"; expected_status=4 ;;
      receiver_cleanup_apply_fail) cmd=milepost-audit; printf 'DRIFT\n' >> "$LIVE/lib/a.php"; input="$O/milepost-release.tar.gz"; expected_status=1 ;;
    esac
    receiver_status=0
    if TMPDIR="$RECVTMP" PATH="${receiver_path:-$PATH}" SSH_ORIGINAL_COMMAND="$cmd" bash "$INSTALL/receiver.sh" < "$input" >/dev/null 2>&1; then
      receiver_status=0
    else
      receiver_status=$?
    fi
    [[ "$receiver_status" -eq "$expected_status" ]] || fail "receiver returned $receiver_status, expected $expected_status"
    find "$RECVTMP" -maxdepth 1 -name 'milepost-recv.*' 2>/dev/null | grep -q . && fail "receiver temp material not cleaned up"
    pass ;;

  receiver_no_http_override)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver 'export MP_TEST_HTTP_CHECK="bash '"$HTTP_OK"'"' 'MP_RELOAD_CMD="bash '"$RELOAD_OK"'"'
    # If the receiver forwarded the override, deploy would pass acceptance. It must NOT: the built-in HTTPS
    # probe runs against an unreachable host and the deploy fails at acceptance (then rolls back).
    out="$(SSH_ORIGINAL_COMMAND="milepost-deploy" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" && fail "deploy succeeded — receiver honored a test acceptance override"
    echo "$out" | grep -qi "acceptance" || fail "built-in acceptance did not run (override honored?): $out"
    [ "$(cat "$STATE")" = "$C0" ] || fail "state advanced despite failed acceptance"
    pass ;;

  receiver_reload_conf_wins)
    # An MP_RELOAD_CMD inherited from the SSH environment must be cleared (C21); the receiver.conf value —
    # and only that value — reaches remote_apply. Inherited "false" would fail the deploy if it leaked.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver 'MP_RELOAD_CMD="bash '"$RELOAD_OK"'"'
    CURL_BIN="$WORK/curl-bin2"; mkdir -p "$CURL_BIN"
    printf '#!/usr/bin/env bash\nprintf "200"\nexit 0\n' > "$CURL_BIN/curl"; chmod +x "$CURL_BIN/curl"
    out="$(MP_RELOAD_CMD="false" PATH="$CURL_BIN:$PATH" SSH_ORIGINAL_COMMAND="milepost-deploy" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "deploy failed though the conf bounce should win over inherited env: $out"
    grep -q "RELOAD" "$RELOAD_LOG" || fail "the conf-provided bounce command did not run"
    [ "$(cat "$STATE")" = "$C1" ] || fail "state not advanced on a good deploy"
    pass ;;

  receiver_env_cleared)
    # A hostile cap inherited from the SSH environment (NOT set in receiver.conf) must be cleared, so a
    # normal archive is accepted. If it leaked, remote_apply would reject on the tiny file cap.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver
    out="$(MP_MAX_FILE_BYTES=5 SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "hostile inherited env cap leaked through: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not clear the inherited env cap: $out"
    pass ;;

  receiver_cap_reaches_remote)
    # A cap SET in receiver.conf must reach remote_apply. A tiny per-file cap rejects a normal archive.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver 'MP_MAX_FILE_BYTES=10'
    out="$(SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" && fail "receiver.conf cap did not reach remote_apply"
    echo "$out" | grep -qi "max file size" || fail "conf-provided cap not enforced: $out"
    pass ;;

  receiver_cap_default_when_omitted)
    # An omitted cap uses the documented default; a normal archive passes.
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver
    out="$(SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "default caps rejected a normal archive: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "default cap path did not audit ok: $out"
    pass ;;

  caps_hard_ceiling)
    # A configured value above the hard ceiling is clamped to the ceiling (mp_limit).
    ( # shellcheck source=tools/deploy/lib.sh
      source "$DEPLOY/lib.sh"
      v="$(MP_MAX_FILE_BYTES=999999999999 mp_file_limit)"; [[ "$v" == "26214400" ]] || { echo "file cap not clamped: $v" >&2; exit 1; }
      v="$(MP_MAX_ARCHIVE_MEMBERS=999999 mp_members_limit)"; [[ "$v" == "50000" ]] || { echo "member cap not clamped: $v" >&2; exit 1; }
      v="$(MP_MAX_TOTAL_BYTES=999999999999 mp_total_limit)"; [[ "$v" == "209715200" ]] || { echo "total cap not clamped: $v" >&2; exit 1; }
      exit 0
    ) || fail "hard ceiling not enforced"
    pass ;;

  path_backslash_contracts)
    ( # shellcheck source=tools/deploy/lib.sh
      source "$DEPLOY/lib.sh"
      expect_path_rejection() { # <predicate> <value>
        local predicate="$1" value="$2" predicate_status=0
        declare -F "$predicate" >/dev/null || { echo "missing path predicate: $predicate" >&2; exit 1; }
        if "$predicate" "$value"; then
          echo "unsafe path was accepted by $predicate: $value" >&2
          exit 1
        else
          predicate_status=$?
        fi
        [[ "$predicate_status" -eq 1 ]] || {
          echo "$predicate failed unexpectedly with status $predicate_status" >&2
          exit 1
        }
      }
      one_backslash='lib\one.php'
      two_backslashes='lib\\two.php'
      archive_backslash='files/lib\one.php'
      mp_approot_path_is_safe 'lib/normal.php' || { echo "normal app path was rejected" >&2; exit 1; }
      expect_path_rejection mp_approot_path_is_safe "$one_backslash"
      expect_path_rejection mp_approot_path_is_safe "$two_backslashes"
      expect_path_rejection mp_archive_entry_ok "$archive_backslash"
      exit 0
    ) || fail "literal backslash path contract was not enforced"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C7 — receiver/SSH hardening, detached checksum
  # ---------------------------------------------------------------------------------------------- #
  ssh_setup_default_port|ssh_setup_custom_port)
    setup_ssh_fixture
    if [[ "$SCEN" == "ssh_setup_default_port" ]]; then port=22; expected_query='host.example'; else port=2222; expected_query='[host.example]:2222'; fi
    if out="$(run_ssh_setup "$port" 2>&1)"; then :; else
      ssh_status=$?
      fail "valid SSH setup returned $ssh_status: $out"
    fi
    [[ "$(cat "$SSH_KEYGEN_LOG")" == "$expected_query" ]] || fail "known_hosts lookup did not use '$expected_query'"
    CFG="$SSH_TEST_HOME/.ssh/milepost_config"
    grep -qx "  Port $port" "$CFG" || fail "SSH config did not preserve port $port"
    grep -qx '  StrictHostKeyChecking yes' "$CFG" || fail "strict host-key checking missing"
    grep -qx '  ClearAllForwardings yes' "$CFG" || fail "forwarding prohibition missing"
    [[ "$out" != *test-private-key* && "$out" != *test-pinned-host-key* ]] || fail "SSH setup leaked fixture credentials"
    pass ;;

  ssh_setup_key_validation_failure|ssh_setup_known_host_failure)
    setup_ssh_fixture
    if [[ "$SCEN" == "ssh_setup_key_validation_failure" ]]; then key_status=37; host_status=0; expected_text='private key'; else key_status=0; host_status=38; expected_text='known_hosts'; fi
    if out="$(run_ssh_setup 22 "$key_status" "$host_status" 2>&1)"; then
      fail "SSH setup accepted a failed validation branch"
    else
      ssh_status=$?
    fi
    [[ "$ssh_status" -eq 1 ]] || fail "validation refusal returned $ssh_status, expected 1"
    echo "$out" | grep -q "$expected_text" || fail "validation refusal reason was not reported: $out"
    [[ ! -e "$SSH_TEST_HOME/.ssh/milepost_config" ]] || fail "SSH config was written after validation failure"
    pass ;;

  ssh_setup_unexpected_failure_status)
    setup_ssh_fixture
    cat > "$SSH_TEST_BIN/mkdir" <<'STUB'
#!/usr/bin/env bash
exit 72
STUB
    chmod +x "$SSH_TEST_BIN/mkdir"
    if out="$(run_ssh_setup 22 2>&1)"; then
      fail "SSH setup ignored an unexpected mkdir failure"
    else
      ssh_status=$?
    fi
    [[ "$ssh_status" -eq 72 ]] || fail "unexpected setup failure returned $ssh_status, expected 72: $out"
    [[ ! -e "$SSH_TEST_HOME/.ssh" ]] || fail "unexpected setup failure left SSH material behind"
    pass ;;

  ssh_var_injection)
    setup_ssh_fixture
    invalid_hosts=("$(printf 'good\n  ProxyCommand evil')" "host.example" "host.example")
    invalid_ports=(22 70000 22)
    invalid_users=(deploy deploy 'ev il;rm')
    for index in 0 1 2; do
      if HOME="$SSH_TEST_HOME" PATH="$SSH_TEST_BIN:$PATH" SSH_PRIVATE_KEY=x SSH_KNOWN_HOSTS=x \
        MILEPOST_SSH_HOST="${invalid_hosts[$index]}" MILEPOST_SSH_PORT="${invalid_ports[$index]}" \
        MILEPOST_SSH_USER="${invalid_users[$index]}" bash "$DEPLOY/ssh_setup.sh" >/dev/null 2>&1; then
        fail "ssh_setup accepted invalid SSH input at index $index"
      else
        ssh_status=$?
      fi
      [[ "$ssh_status" -eq 1 ]] || fail "invalid SSH input returned $ssh_status, expected 1"
      [[ ! -e "$SSH_TEST_HOME/.ssh" ]] || fail "invalid SSH input wrote SSH material"
    done
    pass ;;

  archive_checksum_mismatch)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; A="$O/milepost-release.tar.gz"
    printf '%s  %s\n' "0000000000000000000000000000000000000000000000000000000000000000" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted a wrong checksum"
    printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "not-the-archive.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted a wrong filename"
    printf '%s  %s extra\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted extra fields"
    { printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz"; echo junk; } > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 && fail "verify accepted multiple lines"
    printf '%s  %s\n' "$(sha256sum "$A" | awk '{print $1}')" "milepost-release.tar.gz" > "$A.sha256"
    bash "$DEPLOY/verify_archive.sh" "$A" >/dev/null 2>&1 || fail "verify rejected a correct sidecar"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # C8 — acceptance URL safety
  # ---------------------------------------------------------------------------------------------- #
  unsafe_acceptance_url)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    for bad in "http://milepost.invalid" "https://user@milepost.invalid" "https://milepost.invalid/?x=1" "https://milepost.invalid/#f"; do
      out="$(TMPDIR="$RTMP" MP_PORTAL_ROOT="$LIVE" MP_DOCROOT="$DOCROOT" MP_BACKUP_ROOT="$BACKUP" MP_STATE_FILE="$STATE" MP_BASE_URL="$bad" MP_PHP="php" bash "$DEPLOY/remote_apply.sh" deploy "$O/milepost-release.tar.gz" 2>&1)" && fail "deploy accepted an unsafe acceptance URL: $bad"
      echo "$out" | grep -qi "https\|credential\|query\|fragment" || fail "URL rejection not reported for $bad: $out"
    done
    grep -q "MODIFIED" "$LIVE/public/b.php" && fail "an unsafe-URL deploy mutated the tree"
    pass ;;

  # ---------------------------------------------------------------------------------------------- #
  # Manifest-level attacks + original guards
  # ---------------------------------------------------------------------------------------------- #
  path_traversal|absolute_path|duplicate_path|case_collision|forbidden_dir|binary_reject)
    setup_common; T="$WORK/mal"; remove_approved_temp_tree "$T" || fail "could not reset malicious fixture"
    mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"
    case "$SCEN" in
      path_traversal)  printf '%s\t%s\t%s\t100644\n' "../evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      absolute_path)   printf '%s\t%s\t%s\t100644\n' "/etc/evil.php" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      duplicate_path)  printf 'lib/a.php\t%s\t%s\t100644\nlib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      case_collision)  cp "$T/files/lib/a.php" "$T/files/lib/A.php"; printf 'lib/a.php\t%s\t%s\t100644\nlib/A.php\t%s\t%s\t100644\n' "$sha" "$sz" "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      forbidden_dir)   mkdir -p "$T/files/config"; cp "$T/files/lib/a.php" "$T/files/config/x.php"; printf 'config/x.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
      binary_reject)   cp "$T/files/lib/a.php" "$T/files/lib/x.msi"; printf 'lib/x.msi\t%s\t%s\t100644\n' "$sha" "$sz" > "$T/manifests/changed.tsv" ;;
    esac
    write_meta "$T" "$C0" "$C1"; A="$WORK/mal.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject audit "$A"
    pass ;;

  symlink_reject)
    setup_common; T="$WORK/sl2"; remove_approved_temp_tree "$T" || fail "could not reset symlink fixture"
    mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    ln -s /etc/passwd "$T/files/lib/link.php" 2>/dev/null || skip_pass "symlinks unsupported"
    [ -L "$T/files/lib/link.php" ] || skip_pass "no real symlink created"
    printf 'lib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; write_meta "$T" "$C0" "$C1"
    A="$WORK/sl2.tar.gz"; tar_dir "$T" "$A"
    apply_expect_reject audit "$A" "link|regular|symlink"
    pass ;;

  php_lint_fail)
    setup_common; T="$WORK/pl"; remove_approved_temp_tree "$T" || fail "could not reset PHP lint fixture"
    mkdir -p "$T/files/lib" "$T/manifests"
    printf '<?php this is not valid php (((\n' > "$T/files/lib/a.php"; sha="$(sha256sum "$T/files/lib/a.php" | awk '{print $1}')"; sz="$(wc -c < "$T/files/lib/a.php" | tr -d ' ')"
    printf 'lib/a.php\t%s\t%s\t100644\n' "$sha" "$sz" > "$T/manifests/changed.tsv"; : > "$T/manifests/deletions.tsv"; : > "$T/manifests/baseline.tsv"; write_meta "$T" "$C0" "$C1"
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

  pilot_window_refuses_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    pilot_root="$(dirname "$LIVE")"; pilot_lock="$(dirname "$BACKUP")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    before="$(cat "$LIVE/public/b.php")"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "pilot window is present"
    [[ "$(cat "$LIVE/public/b.php")" == "$before" ]] || fail "deploy changed live code despite active pilot window"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "deploy advanced state despite active pilot window"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" ]] || fail "deploy removed the pilot window"
    [[ ! -e "$pilot_lock" ]] || fail "deploy stranded its pilot-operation lock after refusal"
    pass ;;

  pilot_stop_marker_refuses_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    pilot_root="$(dirname "$LIVE")"; pilot_lock="$(dirname "$BACKUP")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "pilot stop is in progress"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "deploy advanced state despite pilot stop marker"
    [[ -f "$pilot_root/snmp-health-pilot-stop-requested" ]] || fail "deploy removed the pilot stop marker"
    [[ ! -e "$pilot_lock" ]] || fail "deploy stranded its pilot-operation lock after stop refusal"
    pass ;;

  pilot_lock_contention_refuses_deploy)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    pilot_lock="$(dirname "$BACKUP")/.snmp-health-pilot-operation.lock"; foreign='lock-999-0123456789abcdef01234567'
    (umask 077; mkdir "$pilot_lock"; printf '%s\n' "$foreign" > "$pilot_lock/owner")
    apply_expect_reject deploy "$O/milepost-release.tar.gz" "pilot operation lock is held"
    [[ "$(cat "$pilot_lock/owner")" == "$foreign" ]] || fail "deploy changed a foreign pilot lock owner"
    [[ "$(cat "$STATE")" == "$C0" ]] || fail "deploy advanced state despite pilot lock contention"
    pass ;;

  pilot_audit_ignores_control_state)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"
    printf '%s\n' "$C0" > "$STATE"
    pilot_root="$(dirname "$LIVE")"; pilot_lock="$(dirname "$BACKUP")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    out="$(apply audit "$O/milepost-release.tar.gz" 2>&1)" || fail "read-only audit was blocked by pilot control state: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "audit did not report success"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" && -f "$pilot_root/snmp-health-pilot-stop-requested" ]] \
      || fail "audit changed pilot control state"
    [[ ! -e "$pilot_lock" ]] || fail "audit created the pilot-operation lock"
    pass ;;

  forced_command_allow)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    install_receiver
    out="$(SSH_ORIGINAL_COMMAND="milepost-audit" bash "$INSTALL/receiver.sh" < "$O/milepost-release.tar.gz" 2>&1)" || fail "receiver rejected a valid milepost-audit: $out"
    echo "$out" | grep -q "AUDIT OK" || fail "receiver did not run audit: $out"
    pass ;;

  forced_command_reject)
    setup_common; install_receiver
    for badcmd in "rm -rf /" "milepost-audit; rm -rf /" "bash" "" "milepost-deployX" "scp -t /tmp"; do
      receiver_status=0
      if SSH_ORIGINAL_COMMAND="$badcmd" bash "$INSTALL/receiver.sh" </dev/null >/dev/null 2>&1; then
        fail "receiver ACCEPTED a disallowed command: '$badcmd'"
      else
        receiver_status=$?
      fi
      [[ "$receiver_status" -eq 2 ]] || fail "receiver rejected '$badcmd' with status $receiver_status, expected 2"
    done
    pass ;;

  no_secret_output)
    setup_common; O="$WORK/rel"; build "$C0" "$C1" "$O" || fail "build failed"; printf '%s\n' "$C0" > "$STATE"
    if out_audit="$(apply audit "$O/milepost-release.tar.gz" 2>&1)"; then :; else audit_status=$?; fi
    populate_live_from "$C0"; printf '%s\n' "$C0" > "$STATE"
    if out_deploy="$(apply deploy "$O/milepost-release.tar.gz" 2>&1)"; then :; else deploy_status=$?; fi
    [[ "${audit_status:-0}" -eq 0 ]] || fail "secret-scan audit unexpectedly failed with status $audit_status"
    [[ "${deploy_status:-0}" -eq 0 ]] || fail "secret-scan deploy unexpectedly failed with status $deploy_status"
    if printf '%s\n%s\n' "$out_audit" "$out_deploy" | grep -q "SUPER-SECRET-DO-NOT-PRINT"; then fail "config.php secret content leaked into output"; fi
    pass ;;

  *) fail "unknown scenario: $SCEN" ;;
esac
