#!/usr/bin/env python3
"""Non-destructive simulation for Dataset Migrator boot recovery."""
from __future__ import annotations

import os
import json
import stat
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WORKER = ROOT / "source/usr/local/sbin/zfs_snapsync_migrate_datasets"


def write_executable(path: Path, content: str) -> None:
    path.write_text(content, encoding="utf-8")
    path.chmod(path.stat().st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)


def main(case: str) -> None:
    with tempfile.TemporaryDirectory(prefix="zfsas-migrator-recovery-") as tmp:
        root = Path(tmp)
        plugin_root = root / "plugin"
        fakebin = root / "fakebin"
        temp_source = root / "mnt/user/app.__migration_tmp__.123.456.78"
        destination = root / "mnt/user/app"
        operation_log = root / "operations.log"
        plugin_root.mkdir(parents=True)
        fakebin.mkdir()
        temp_source.mkdir(parents=True)
        destination.mkdir(parents=True)

        (temp_source / "kept.txt").write_text("fresh data\n", encoding="utf-8")
        (temp_source / "nested").mkdir()
        (temp_source / "nested" / "file.txt").write_text("nested fresh\n", encoding="utf-8")
        if case.startswith("real-"):
            (temp_source / "kept.txt").chmod(0o640)
            (temp_source / "link").symlink_to("nested/file.txt")
            os.link(temp_source / "kept.txt", temp_source / "hard link\nwith newline")
            if case == "real-conflict":
                (destination / "kept.txt").write_text("late write\n")
        checkpoint = plugin_root / "recovery.env"
        ids = ["a"*64, "b"*64]
        empty = case in ("empty", "normal", "drift", "normal-fail")
        containers = [] if empty else [
            dict(id=cid, name=name, policy=policy, max=maximum, disabled="1", dependencies=dependency)
            for cid, name, policy, maximum, dependency in [
                (ids[0], "app-db", "always", "0", ""), (ids[1], "app-web", "on-failure", "3", "0")]]
        data = dict(version=3, dataset="tank/user",datasetGuid="11",mount=str(destination.parent),
                    phase="dataset_created",index="0",source=str(destination),temporary=str(temp_source),
                    inode=str(temp_source.stat().st_ino),target="tank/user/app",targetGuid="22",started="100",
                    batch="" if empty else "0\n1",containers=containers)
        if case=="legacy":
            checkpoint.write_text('RECOVERY_VERSION="2"\ntouch "' + str(root/"evaluated") + '"\n')
        else:
            checkpoint.write_text(json.dumps(data))
        if case=="conflict":
            (destination/"late.txt").write_text("new data")
        if case=="insecure":
            checkpoint.chmod(0o666)
        if case=="hardlinked":
            os.link(checkpoint,root/"other-checkpoint")

        common = """#!/bin/bash
set -eu
echo "$(basename "$0") $*" >> "$OPS"
"""
        write_executable(fakebin/"zfs",common+"""
last="${@: -1}"
case "$1" in
  list)
    if [[ "$*" == *" -o avail "* ]]; then echo 9999999999
    elif [[ "$*" == *"name,mountpoint"* ]]; then printf 'tank/user\\t%s\\n' "$(dirname "$DEST")"
    elif [[ "$last" == tank/user/app ]]; then echo tank/user/app
    else echo tank/user; fi ;;
  get)
    case "$*" in
      *" guid "*) if [[ "$last" == tank/user ]]; then echo 11; elif [[ "$CASE" == replaced && -e "$TMP/awake" ]]; then echo 33; else echo 22; fi ;;
      *" mounted "*) if [[ "$CASE" == unmounted ]]; then echo no; else echo yes; fi ;;
      *) if [[ "$last" == tank/user ]]; then dirname "$DEST"; else echo "$DEST"; fi ;;
    esac ;;
  create)
    mkdir "$DEST"
    if [[ "$CASE" == create-race ]]; then echo unrelated > "$DEST/foreign"; exit 1; fi
    if [[ "$CASE" == occupied ]]; then echo unrelated > "$DEST/foreign"; fi ;;
  *) exit 2 ;;
esac
""")
        write_executable(fakebin/"findmnt",common+"""
if [[ "$*" == *"$DEST "* ]]; then echo tank/user/app; else echo tank/user; fi
if [[ "$CASE" == mount-error ]]; then exit 1; fi
""")
        write_executable(fakebin/"docker",common+"""
id="${@: -1}"
case "$1" in
  info) exit 0 ;;
  update) if [[ "$CASE" == policy && "$2" == --restart=always ]]; then exit 1; fi ;;
  stop) echo false > "$TMP/$id" ;;
  start) if [[ "$CASE" == restart ]]; then exit 1; fi; echo true > "$TMP/$id" ;;
  inspect)
    if [[ "$CASE" == inspect ]]; then exit 1; fi
    if [[ "$3" == *Mounts* ]]; then
      cat "$TMP/$id.json"
    elif [[ "$3" == *RestartPolicy* ]]; then
      if [[ "$CASE" == policy-drift ]]; then echo no:0
      elif [[ "$id" == a* ]]; then echo always:0
      else echo on-failure:3; fi
    else cat "$TMP/$id"; fi ;;
  ps)
    if [[ "$CASE" == inventory ]]; then exit 1; fi
    for details in "$TMP"/*.json; do
      [[ -f "$details" ]] || continue
      if [[ "$(cat "${details%.json}")" == true ]]; then basename "$details" .json; fi
    done ;;
  *) exit 2 ;;
esac
""")
        write_executable(fakebin/"rsync",common+"""
if [[ "$CASE" == real-* ]]; then exec /usr/bin/rsync "$@"; fi
if [[ "$*" == *--itemize-changes* ]]; then
  if [[ "$CASE" == verify ]]; then exit 23; fi
  if [[ "$CASE" == difference ]]; then echo 'changed'; fi
  exit 0
fi
if [[ "$CASE" == io-error ]]; then exit 11; fi
if [[ "$CASE" == fail || "$CASE" == normal-fail ]]; then exit 23; fi
cp -a -n "${@: -2:1}." "$DEST/"
if [[ "$CASE" == wrong ]]; then echo 'wrong data' > "$DEST/kept.txt"; fi
""")
        write_executable(fakebin/"sleep",common+'touch "$TMP/awake"\n')
        if case=="hash":
            write_executable(fakebin/"sha256sum",common+'if [[ "$1" == -z ]]; then exit 1; fi; exec /usr/bin/sha256sum "$@"\n')
        if case=="sync":
            write_executable(fakebin/"sync",common+'exit 1\n')
        if case in ("late-source", "late-target", "checkpoint-error"):
            write_executable(fakebin/"sync",common+"""
if grep -q '"phase":"finalizing"' "$TMP/plugin/recovery.env"; then
  case "$CASE" in
    late-source) echo late > "$DEST".__migration_tmp__.123.456.78/late ;;
    late-target) echo late > "$DEST"/late ;;
    checkpoint-error) exit 1 ;;
  esac
fi
exec /usr/bin/sync "$@"
""")
        env = dict(os.environ,PATH=str(fakebin)+":"+os.environ["PATH"],TMP=str(root),CASE=case,
                   DEST=str(destination),OPS=str(operation_log),ZFSAS_MIGRATOR_PLUGIN_ROOT=str(plugin_root),
                   ZFSAS_MIGRATOR_LOCK_FILE=str(root/"migrator.lock"),ZFSAS_MIGRATOR_LOG_FILE=str(root/"worker.log"),
                   ZFSAS_MIGRATOR_LOG_ARCHIVE_FILE=str(root/"archive.log"),ZFSAS_OPS_ROOT=str(root/"ops"),
                   ZFSAS_MIGRATOR_RECOVERY_BOOT_DELAY_SECONDS="0",ZFSAS_MIGRATOR_RESTART_RETRY_DELAY="0")
        for cid in ids:
            (root/cid).write_text("true")
        args = ["--recover-pending"]
        if case in ("normal","drift","normal-fail","io-error","create-race","occupied","real-normal","real-containers","mount-drift"):
            checkpoint.unlink()
            destination.rmdir()
            temp_source.rename(destination)
            if case in ("real-containers", "mount-drift"):
                for i, info in enumerate(containers):
                    mount = destination.parent if i == 0 else destination / "nested"
                    (root/(info["id"]+".json")).write_text(json.dumps([
                        "/"+info["name"], {"Name":info["policy"], "MaximumRetryCount":int(info["max"])},
                        "bridge", None, "app-db:service_started:false" if i else "",
                        [{"Type":"bind", "Source":str(mount)}]]))
            digest = subprocess.check_output(["php","-r", """
                require '/usr/local/emhttp/plugins/zfs.snapsync/php/migration-plan.php';
                $p=zfsas_migrate_preview_dataset('tank/user',$error,false);
                echo zfsas_migration_plan($p)['digest'];
            """],env=env,text=True)
            args = ["--dataset","tank/user","--review",digest]
            if case=="drift":
                (destination.parent/"unreviewed").mkdir()
            if case=="mount-drift":
                (root/(ids[1]+".json")).unlink()
        result=subprocess.run([str(WORKER),*args],env=env,timeout=30,text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
        ops=operation_log.read_text() if operation_log.exists() else ""
        detail=f"{case} exit {result.returncode}\n{result.stdout}\n{ops}"
        assert "destroy" not in ops and not (root/"evaluated").exists(),detail
        status=(plugin_root/"status.env").read_text()
        if case not in ("success","empty","normal","real-normal","real-recovery","real-containers"):
            assert result.returncode and 'STATE="failed"' in status,detail
            if case in ("drift","mount-drift"):
                assert "zfs create" not in ops and "docker stop" not in ops and (destination/"kept.txt").is_file(),detail
                assert "reviewed migration plan changed" in result.stdout,detail
                return
            assert checkpoint.exists(),detail
            if case in ("restart","policy","policy-drift"):
                assert json.loads(checkpoint.read_text())["phase"]=="containers",detail
                env["CASE"]="retry"
                subprocess.run([str(WORKER),"--recover-pending"],env=env,check=True,timeout=30,stdout=subprocess.PIPE)
                assert not checkpoint.exists() and operation_log.read_text().count("rsync -aHAXx")==1,detail
            else:
                original=next(destination.parent.glob("app.__migration_tmp__.*"))
                assert (original/"kept.txt").read_text()=="fresh data\n",detail
                if case=="create-race":
                    assert (destination/"foreign").read_text()=="unrelated\n" and "rsync" not in ops,detail
                if case=="occupied":
                    assert json.loads(checkpoint.read_text())["targetGuid"]=="",detail
                    replay=subprocess.run([str(WORKER),"--recover-pending"],env=env,timeout=30,stdout=subprocess.PIPE)
                    assert replay.returncode and "rsync" not in operation_log.read_text() and (destination/"foreign").read_text()=="unrelated\n",detail
                if case.startswith("late-"):
                    assert ((original if case=="late-source" else destination)/"late").read_text()=="late\n",detail
                if case=="real-conflict":
                    assert (destination/"kept.txt").read_text()=="late write\n",detail
                if case=="io-error":
                    assert ops.count("rsync -aHAXx")==1,detail
                if case=="conflict":
                    assert (destination/"late.txt").read_text()=="new data",detail
                if case in ("legacy","insecure","hardlinked","inventory","replaced","unmounted","inspect","mount-error"):
                    assert "rsync" not in ops,detail
            return
        assert result.returncode==0 and 'STATE="complete"' in status,detail
        assert not checkpoint.exists() and not list(destination.parent.glob("app.__migration_tmp__.*")),detail
        assert (destination/"kept.txt").read_text()=="fresh data\n" and (destination/"nested/file.txt").read_text()=="nested fresh\n",detail
        if case.startswith("real-"):
            assert (destination/"link").readlink()==Path("nested/file.txt"),detail
            assert (destination/"kept.txt").samefile(destination/"hard link\nwith newline"),detail
            assert stat.S_IMODE((destination/"kept.txt").stat().st_mode)==0o640,detail
        if case in ("success","real-containers"):
            order=(["sleep 0"] if case=="success" else [])+["docker stop "+ids[1],"docker stop "+ids[0],"rsync -aHAXx --ignore-existing",
                   "rsync -aHAXcnx","docker start "+ids[0],"docker start "+ids[1],
                   "docker update --restart=always "+ids[0],"docker update --restart=on-failure:3 "+ids[1]]
            pos=0
            for marker in order:
                assert marker in ops[pos:],detail
                pos=ops.index(marker,pos)+len(marker)
        if empty:
            assert "docker start" not in ops and "docker stop" not in ops,detail


if __name__ == "__main__":
    for scenario in ("normal","normal-fail","drift","success","fail","wrong","verify","difference","hash","sync",
                     "empty","restart","mount-error","io-error","create-race","policy","inspect","inventory","replaced","unmounted","conflict","legacy","insecure",
                     "occupied","late-source","late-target","policy-drift","checkpoint-error","hardlinked","real-normal","real-recovery","real-conflict",
                     "real-containers","mount-drift"):
        main(scenario)
    print("PASS: reviewed migration and fail-closed copy, reboot, ownership and service recovery")
