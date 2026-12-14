#!/bin/bash
# Bash exempts a standalone "! command" from errexit, including when the
# command succeeds. Require the predicate's actual negative status instead.
expect_rejection() {
  local observed_status=0
  "$@" || observed_status=$?
  if (( observed_status != 1 )); then
    printf 'Expected exit 1, got %s from %s (line %s)\n' "$observed_status" "$1" "${BASH_LINENO[0]}" >&2
    return 1
  fi
}
