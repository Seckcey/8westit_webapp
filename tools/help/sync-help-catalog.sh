#!/usr/bin/env bash
# Install both release archives as one verified catalog.
set -euo pipefail
umask 022

die() { echo "$*" >&2; exit 1; }
usage() { die "usage: $0 --tag vX.Y.Z [--from <directory containing both release zips>]"; }

tag=''
from=''
while (( $# )); do
    [[ -n ${2:-} ]] || usage
    case "$1" in
        --tag) [[ -z $tag && $2 =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || usage; tag=$2 ;;
        --from) [[ -z $from && -d $2 ]] || usage; from=$2 ;;
        *) usage ;;
    esac
    shift 2
done
[[ -n $tag ]] || usage

portal=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../portal" && pwd -P)
work=$(mktemp -d -- "$portal/resources/.help-catalog.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
trap 'exit 1' HUP INT TERM
stage="$work/help"
repo=Seckcey/8_west_help_catalog
sha=''
if [[ -z $from ]]; then
    sha=$(gh api "repos/$repo/commits/$tag" --jq .sha)
    [[ $sha =~ ^[0-9a-f]{40}$ ]] || die 'could not resolve the catalog release commit'
    status=$(gh api "repos/$repo/compare/$sha...main" --jq .status)
    [[ $status == ahead || $status == identical ]] || die 'release commit is outside catalog main'
    gh release download "$tag" --repo "$repo" --dir "$work" \
        --pattern "help-customer-$tag.zip" --pattern "help-staff-$tag.zip"
    from=$work
fi

python=python3
case "$OSTYPE" in msys*|cygwin*) python=python ;; esac
"$python" - "$from" "$tag" "$stage" <<'PY'
from pathlib import Path
import stat
import sys
from zipfile import ZipFile

archives, tag, stage = sys.argv[1:]
for name in ('customer', 'staff'):
    dest = Path(stage, name)
    dest.mkdir(parents=True)
    expected = {f'{name}-index.json', 'help-manifest.json'}
    with ZipFile(Path(archives, f'help-{name}-{tag}.zip')) as archive:
        entries = archive.infolist()
        if len(entries) != 2 or {entry.orig_filename for entry in entries} != expected:
            sys.exit(f'unexpected entries in the {name} archive')
        for entry in entries:
            mode = stat.S_IFMT(entry.external_attr >> 16)
            if mode not in (0, stat.S_IFREG) or entry.external_attr & 0x410:  # DOS directory or reparse point
                sys.exit(f'expected a regular file in the {name} archive')
            (dest / entry.filename).write_bytes(archive.read(entry))
PY

# Validate the staged schema, audience boundary, version, byte count and hash with the runtime reader.
pins=$(php -- "$portal/lib/help_catalog.php" "$stage" "${tag#v}" <<'PHP'
<?php
require $argv[1];
help_catalog_use_dir($argv[2]);
foreach (['customer', 'staff'] as $name) {
    try {
        $index = help_catalog_index($name);
    } catch (HelpCatalogException) {
        fwrite(STDERR, "invalid $name catalog or manifest\n");
        exit(1);
    }
    if ($index['version'] !== $argv[3]) {
        fwrite(STDERR, "unexpected $name catalog version\n");
        exit(1);
    }
    printf("%s manifest sha256 %s\n", $name, hash_file('sha256', "$argv[2]/$name/help-manifest.json"));
}
PHP
)

if [[ -n $sha ]]; then
    # The committed manifest also pins the corresponding index from the downloaded release.
    for name in customer staff; do
        gh api -H 'Accept: application/vnd.github.raw+json' \
            "repos/$repo/contents/dist/$name/help-manifest.json?ref=$sha" > "$work/tag-manifest.json"
        cmp -- "$work/tag-manifest.json" "$stage/$name/help-manifest.json"
    done
fi

# Publish the parent directory in one operation. Never remove the live copy to make room.
"$python" - "$stage" "$portal/resources/help" <<'PY'
import ctypes
import os
from pathlib import Path
import stat
import sys

stage, dest = map(Path, sys.argv[1:])
if not os.path.lexists(dest):
    os.rename(stage, dest)
    sys.exit(0)

def regular(path, check):
    info = path.lstat()
    reparse = os.name == 'nt' and info.st_file_attributes & stat.FILE_ATTRIBUTE_REPARSE_POINT
    return check(info.st_mode) and not reparse

if not regular(dest, stat.S_ISDIR):
    sys.exit(f'unexpected catalog destination: {dest}')
names = {child.name for child in dest.iterdir()}
if names:
    if names != {'customer', 'staff'}:
        sys.exit(f'unexpected directories in {dest}')
    same = True
    for name in sorted(names):
        directory = dest / name
        if not regular(directory, stat.S_ISDIR):
            sys.exit(f'expected a regular directory: {directory}')
        files = {p.name for p in directory.iterdir()}
        if files != {f'{name}-index.json', 'help-manifest.json'}:
            sys.exit(f'unexpected files in {directory}')
        for filename in files:
            path = directory / filename
            if not regular(path, stat.S_ISREG):
                sys.exit(f'expected a regular file: {path}')
            if path.read_bytes() != (stage / name / filename).read_bytes():
                same = False
    if same:
        sys.exit(0)

if os.name == 'nt':
    from ctypes.wintypes import HANDLE
    files = ctypes.WinDLL('kernel32', use_last_error=True)
    ktm = ctypes.WinDLL('ktmw32', use_last_error=True)
    ktm.CreateTransaction.restype = HANDLE
    tx = HANDLE(ktm.CreateTransaction(None, None, 0, 0, 0, 0, None))
    if tx.value == HANDLE(-1).value:
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        for src, dst in ((dest, stage.parent / 'previous'), (stage, dest)):
            if not files.MoveFileTransactedW(str(src), str(dst), None, None, 0, tx):
                raise ctypes.WinError(ctypes.get_last_error())
        if not ktm.CommitTransaction(tx):
            raise ctypes.WinError(ctypes.get_last_error())
    finally:
        files.CloseHandle(tx)
else:
    libc = ctypes.CDLL(None, use_errno=True)
    src, dst = os.fsencode(stage), os.fsencode(dest)
    if sys.platform == 'darwin':
        result = libc.renamex_np(src, dst, 2)  # RENAME_SWAP
    else:
        result = libc.renameat2(-100, src, -100, dst, 2)  # AT_FDCWD, RENAME_EXCHANGE
    if result != 0:
        raise OSError(ctypes.get_errno(), os.strerror(ctypes.get_errno()))
PY

printf 'vendored %s\n%s\n' "$tag" "$pins"
if [[ -n $sha ]]; then printf 'source commit %s\n' "$sha"; fi
