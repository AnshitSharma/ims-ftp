#!/usr/bin/env bash
# Runs .github/deploy/apply.sh against a throwaway folder: adds, updates, deletes, dry run, and a
# failed delete list. Usage: bash tests/deploy_apply_test.sh [path to apply.sh]
set -uo pipefail

script="$(realpath "${1:-$(dirname "$0")/../.github/deploy/apply.sh}")"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
export HOME="$work/home"
site="$HOME/site"
manifest="$HOME/.deploy-state/test.manifest"
mkdir -p "$site"
fails=0

check() { if eval "$2"; then echo "  PASS  $1"; else echo "  FAIL  $1"; fails=$((fails + 1)); fi; }

# bundle <dry-run> <file>...   each file's content is its own name plus $version
bundle() {
  rm -rf "$work/b"; mkdir -p "$work/b/files"
  printf '%s' "$site" > "$work/b/target"
  printf 'test' > "$work/b/state-name"
  printf '%s' "$1" > "$work/b/dry-run"
  printf 'abc' > "$work/b/commit"
  shift
  : > "$work/b/manifest"
  for f in "$@"; do
    mkdir -p "$work/b/files/$(dirname "$f")"
    echo "$f $version" > "$work/b/files/$f"
    echo "$f" >> "$work/b/manifest"
  done
}
run() { out="$(bash "$script" "$work/b" 2>&1)"; rc=$?; }

version=1
echo keep > "$site/.env"
bundle 0 a.php dir/b.php "dir/c d.php"; run
check "first deploy adds everything" '[ $rc -eq 0 ] && [[ $out == *"added 3, updated 0, deleted 0"* ]]'

bundle 1 a.php; run
check "a dry run lists the deletes" '[[ $out == *"delete dir/b.php"* && $out == *"delete dir/c d.php"* && $out == *"deleted 2"* ]]'
check "a dry run changes nothing" '[ $rc -eq 0 ] && [ -f "$site/dir/b.php" ] && [ "$(wc -l < "$manifest")" -eq 3 ]'

mkdir "$work/bin"
printf '#!/bin/sh\nexit 1\n' > "$work/bin/comm"; chmod +x "$work/bin/comm"
bundle 0 a.php
PATH="$work/bin:$PATH" run
check "a delete list that cannot be built fails the run" '[ $rc -ne 0 ] && [[ $out == *"failed 1"* ]]'
check "and the old manifest is kept for the next try" '[ "$(wc -l < "$manifest")" -eq 3 ]'

version=2
bundle 0 a.php; run
check "the next deploy updates and deletes" '[ $rc -eq 0 ] && [[ $out == *"updated 1, deleted 2"* ]]'
check "removed files are gone" '[ ! -e "$site/dir/b.php" ] && [ ! -e "$site/dir/c d.php" ]'
check "a file git never tracked stays" '[ "$(cat "$site/.env")" = keep ]'

bundle 0; run
check "an empty bundle is refused" '[ $rc -ne 0 ] && [ -f "$site/a.php" ]'
check "no process substitution, which the server cannot run" '! grep -q "<(" "$script"'

[ "$fails" -eq 0 ] && echo "all passed"
exit "$fails"
