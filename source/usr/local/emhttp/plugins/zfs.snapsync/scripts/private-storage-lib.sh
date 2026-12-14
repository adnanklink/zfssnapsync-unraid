#!/bin/bash
# Linux runtime authority is private to the local privileged worker account.
# Check each parent before mkdir. Leave the system's sticky /tmp unchanged.
zfsas_private_dir() {
  local dir="$1" path='' part mode
  local -a parts
  [[ "$dir" == /* && "$dir" != / && "$dir" != /tmp && "$dir" != /var && "$dir" != /var/log && "$dir" != /var/run && "$dir" != /run ]] || return 1
  IFS=/ read -r -a parts <<< "$dir"
  for part in "${parts[@]:1}"; do
    [[ -n "$part" && "$part" != . && "$part" != .. ]] || return 1
    path+="/$part"
    if [[ "$path" == /var/run && -L "$path" && "$(readlink -f "$path")" == /run ]]; then continue; fi
    [[ ! -L "$path" ]] || return 1
    if [[ ! -d "$path" ]]; then mkdir -m 0700 "$path" 2>/dev/null || [[ -d "$path" && ! -L "$path" ]] || return 1; fi
    [[ -O "$path" && "$EUID" == 0 ]] || return 1
    mode="$(stat -c %a -- "$path")" || return 1
    if [[ "$path" == /tmp ]]; then (( 8#$mode & 01000 )) || return 1
    else (( (8#$mode & 0022) == 0 )) || return 1; fi
  done
  [[ "$mode" == 700 ]] || chmod 0700 "$dir"
}

zfsas_safe_runtime_file() {
  local path="$1"
  [[ ! -L "$path" && ( ! -e "$path" || ( -f "$path" && -O "$path" && "$(stat -c %h -- "$path")" == 1 ) ) ]]
}

# The boot hook and migrator run outside the coordinator. Keep a shared
# descriptor open through worker handoff and until all migration work exits.
# The manifest requires this same permanent lock exclusively for replacement.
zfsas_require_stable_install() {
  local runtime=/var/run/zfs-snapsync-coordinator
  local marker=/boot/config/plugins/zfs.snapsync/maintenance
  local fd
  zfsas_private_dir "$runtime" || return 1
  zfsas_safe_runtime_file "$runtime/install.lock" || return 1
  exec {fd}>>"$runtime/install.lock" || return 1
  if ! flock -n -s "$fd" || [[ -e "$marker" || -L "$marker" ]]; then
    echo 'SnapSync maintenance is active. Finish installation or removal before refreshing schedules or starting migration.' >&2
    exec {fd}>&-
    return 1
  fi
}
