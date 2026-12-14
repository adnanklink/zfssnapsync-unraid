#!/bin/bash
set -euo pipefail
[[ -f /.dockerenv ]] || { echo 'Run through tests/run.py.' >&2; exit 1; }
while IFS= read -r -d '' file; do php -l "$file" > /dev/null; done < <(find source tests -name '*.php' -print0)
while IFS= read -r -d '' file; do node --check "$file"; done < <(find source tests -type f \( -name '*.js' -o -name '*.cjs' \) -print0)
test_shell=()
while IFS= read -r -d '' file; do
  if [[ "$file" == *.sh ]] || head -1 "$file" | grep -qE '^#!.*(bash|/sh)'; then
    bash -n "$file"
    shellcheck --severity=error "$file"
    if [[ "$file" == tests/* ]]; then test_shell+=("$file"); fi
  fi
done < <(find source scripts tests -type f ! -path '*/screenshots/*' -print0)
# A standalone negated command cannot make an errexit test fail.
shellcheck --include=SC2251 "${test_shell[@]}"
python3 - <<'PY'
import ast
import json
import subprocess
from pathlib import Path

# ShellCheck 0.9 reports SC2310 on all conditional function invocations,
# including pure predicates. Only the reviewed read-only queries below may be
# used as predicates. Any new conditional worker call fails verification.
migrator = Path("source/usr/local/sbin/zfs_snapsync_migrate_datasets")
predicates = {
    "list_has_word", "container_has_pending_folders", "next_pending_folder_index",
    "find_mdcmd", "get_unraid_array_status", "parity_sync_in_progress",
    "mover_process_matches", "mover_is_running", "dataset_exists",
}
result = subprocess.run(["shellcheck", "--enable=check-set-e-suppressed", "--include=SC2310",
                         "--format=json", str(migrator)], capture_output=True, text=True)
if result.returncode not in (0, 1):
    raise SystemExit(result.stderr)
lines = migrator.read_text().splitlines()
for diagnostic in json.loads(result.stdout):
    line = lines[diagnostic["line"]-1]
    called = line[diagnostic["column"]-1:diagnostic["endColumn"]-1]
    if called not in predicates:
        raise SystemExit(f"Unchecked conditional function at line {diagnostic['line']}: {line}")
for root in ('tests', 'scripts'):
    for path in Path(root).rglob('*.py'):
        ast.parse(path.read_text(), filename=str(path))
PY
printf '%s\n' 'PASS: PHP, JavaScript, Python, Bash syntax and ShellCheck error, assertion and migration checks'
