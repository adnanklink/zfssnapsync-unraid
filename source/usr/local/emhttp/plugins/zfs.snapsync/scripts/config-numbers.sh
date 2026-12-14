#!/bin/bash
# Only call with a fixed setting name and small, trusted decimal bounds.
# Canonicalize the stored value too, so later arithmetic cannot read octal.
zfsas_decimal_setting() {
  local -n setting="$1"
  local min="$2" max="$3" digits
  [[ "$setting" =~ ^0*([1-9][0-9]*|0)$ ]] || return 1
  digits="${BASH_REMATCH[1]}"
  (( ${#digits} <= ${#max} && digits >= min && digits <= max )) || return 1
  setting="$digits"
}
