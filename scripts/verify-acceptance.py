#!/usr/bin/env python3
"""Reject missing, stale or incomplete production acceptance evidence."""
import argparse
import hashlib
import json
import math
import os
import re
import runpy
from pathlib import Path
import stat
import sys

CHECKS = {'ci', 'local-zfs', 'ssh-zfs', 'cleanup', 'replanning', 'lifecycle', 'flash', 'scale', 'webgui', 'soak'}


def file_hash(path):
    result = hashlib.sha256()
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            result.update(chunk)
    return result.hexdigest()


def input_digest(root):
    rows = []
    for name in ['source', 'scripts', 'tests', 'VERSION', 'zfs.snapsync.plg.in']:
        base = root / name
        paths = [base, *sorted(base.rglob('*'))] if base.is_dir() else [base]
        for path in paths:
            if '__pycache__' in path.parts or path.suffix == '.pyc':
                continue
            mode = path.lstat().st_mode
            value = os.readlink(path) if path.is_symlink() else file_hash(path) if path.is_file() else None
            canonical_mode = 0o777 if path.is_symlink() else 0o755 if path.is_dir() or mode & 0o111 else 0o644
            rows.append([path.relative_to(root).as_posix(), stat.S_IFMT(mode), canonical_mode, value])
    return hashlib.sha256(json.dumps(rows, separators=(',', ':')).encode()).hexdigest()


RUNNERS = {'ci': 'ci', 'flash': 'flash', 'local-zfs': 'zfs'}
SCENARIOS = {
    'ssh-zfs': {'recursive', 'incremental', 'disconnect-resume', 'changed-receiver', 'restore-content', 'interrupted-restore'},
    'cleanup': {'source-retention', 'destination-retention', 'holds-clones', 'shared-cancel', 'retirement', 'offline-receiver'},
    'replanning': {'partial-auto', 'identity-change', 'uncertain-result', 'schedule-change'},
    'lifecycle': {'install', 'busy-upgrade', 'daemon-loss', 'reboot-pause', 'remove-reinstall', 'failed-copy-reboot', 'service-restore', 'account-permissions'},
    'scale': {'snapshot-selection', 'active-behind-history', 'cancellation', 'memory-latency'},
    'webgui': {'external-auth', 'settings', 'keyboard', 'responsive-themes', 'stale-retry'},
    'soak': {'idle', 'planned-fault', 'recovery', 'flash-trace', 'final-integrity'},
}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def verify_runner(runner, group, data, directory, root):
    require(data.get('group') == group and data.get('filter') == '', 'Wrong or filtered runner group')
    require(re.fullmatch(r'sha256:[0-9a-f]{64}', str(data.get('image'))), 'Missing immutable image ID')
    expected = list(runner['suites'](group))
    results = data.get('results')
    require(isinstance(results, list) and len(results) == len(expected) > 0, 'Incomplete suite inventory')
    seen = set()
    for (profile, command), row in zip(expected, results):
        require(row.get('profile') == profile and row.get('command') == command, 'Unexpected command or profile')
        require(type(row.get('exitCode')) is int and row['exitCode'] == 0, 'Failed suite')
        duration = row.get('seconds')
        require(type(duration) in (int, float) and math.isfinite(duration) and duration > 0, 'Missing suite duration')
        log = (directory / row.get('log', '')).resolve()
        require(log.is_relative_to(root.resolve()) and log.is_relative_to(directory) and log.is_file() and log not in seen,
                'Missing or repeated suite log')
        seen.add(log)
        require(log.stat().st_size and file_hash(log) == row.get('logSha256'), 'Missing or changed suite log')
        for key, count in runner['log_problems'](log.read_bytes()).items():
            require(count == 0 and type(row.get(key)) is int and row[key] == count, 'Suite diagnostic or skip')


def verify_soak(data, declared):
    samples = data.get('samples')
    require(isinstance(samples, list) and len(samples) >= 2, 'Missing soak measurements')
    work = ('auto', 'local', 'ssh', 'cleanup', 'recoveries')
    for index, sample in enumerate(samples):
        for key in (*work, 'epoch', 'rssBytes', 'journalBytes', 'processes', 'flashWrites', 'unresolvedFailures'):
            require(type(sample.get(key)) is int and sample[key] >= 0, 'Missing soak measurement ' + key)
        require(sample['rssBytes'] and sample['processes'] and sample['epoch'], 'Missing live soak data')
        require(sample['flashWrites'] == 0, 'Unexpected flash write during soak')
        if index:
            prev = samples[index-1]
            require(0 < sample['epoch'] - prev['epoch'] <= 3600, 'Soak samples must be ordered and at most one hour apart')
            require(all(sample[k] >= prev[k] for k in work), 'Inconsistent soak work counters')
    start, end = samples[0], samples[-1]
    span = end['epoch'] - start['epoch']
    require(type(declared) is int and span >= 172800 and span == declared, 'Measured soak duration must agree and cover at least 48 hours')
    require(all(end[k] > start[k] for k in work), 'Missing successful soak activity')
    require(end['unresolvedFailures'] == 0, 'Unresolved failures at end of soak')
    for endpoint in ('source', 'local', 'ssh'):
        inventory = data.get('finalInventories', {}).get(endpoint, {})
        count = inventory.get('expected')
        require(type(count) is int and count > 0 and type(inventory.get('verified')) is int and
                inventory['verified'] == count and re.fullmatch('[0-9a-f]{64}', str(inventory.get('guidDigest'))),
                'Unverified ending inventory ' + endpoint)


def verify_host(name, data, report):
    require(data.get('gate') == name and data.get('packageSha256') == report['packageSha256'], 'Wrong host candidate or gate')
    require(isinstance(data.get('reviewer'), str) and data['reviewer'].strip(), 'Missing human reviewer')
    require(data.get('platforms') == {k: v['version'] for k, v in report['platforms'].items()}, 'Host evidence platform mismatch')
    scenarios = data.get('scenarios')
    require(isinstance(scenarios, dict) and SCENARIOS[name].issubset(scenarios), 'Missing scenarios for ' + name)
    for result in scenarios.values():
        require(result.get('status') == 'passed' and isinstance(result.get('observed'), str)
                and result['observed'].strip(), 'Host scenario failed or lacks observed result')
    if name == 'scale':
        require(type(data.get('snapshots')) is int and data['snapshots'] >= 10000, 'Insufficient scale')
    if name == 'soak':
        verify_soak(data, report['checks'][name].get('seconds'))


def verify(root, report_path, package):
    report = json.loads(report_path.read_text())
    if report.get('version') != (root / 'VERSION').read_text().strip() or report.get('status') != 'passed':
        raise ValueError('Acceptance must pass for the exact release version')
    if report.get('inputDigest') != input_digest(root):
        raise ValueError('Acceptance is stale: implementation, tests or packaging inputs changed')
    if report.get('packageSha256') != file_hash(package):
        raise ValueError('Acceptance belongs to different package bytes')
    checks = report.get('checks', {})
    if not CHECKS.issubset(checks):
        raise ValueError('Required acceptance checks are missing: ' + ', '.join(sorted(CHECKS - checks.keys())))
    runner = runpy.run_path(str(root / 'tests/run.py'))
    seen = set()
    for name in sorted(CHECKS):
        item = checks[name]
        if item.get('status') != 'passed':
            raise ValueError('Acceptance did not pass: ' + name)
        evidence = item.get('evidence', '')
        path = (root / evidence).resolve()
        if not evidence or not path.is_relative_to(root.resolve()) or not path.is_file():
            raise ValueError('Missing repository acceptance evidence: ' + name)
        if item.get('sha256') != file_hash(path):
            raise ValueError('Acceptance evidence changed: ' + name)
        require(path not in seen, 'Reused evidence file')
        seen.add(path)
        data = json.loads(path.read_text())
        require(isinstance(data, dict) and data.get('inputDigest') == report['inputDigest'], 'Wrong evidence input digest')
        if name in RUNNERS:
            verify_runner(runner, RUNNERS[name], data, path.parent, root)
        else:
            verify_host(name, data, report)
    platforms = report.get('platforms', {})
    for name in ['unraidMinimum', 'unraidCurrent', 'linuxReceiver']:
        item = platforms.get(name, {})
        if item.get('status') != 'passed' or not item.get('version'):
            raise ValueError('Missing passing platform acceptance: ' + name)
    if platforms['unraidMinimum']['version'] != '6.12.0' or not re.fullmatch(r'7\.\d+\.\d+', platforms['unraidCurrent']['version']):
        raise ValueError('The agreed Unraid compatibility matrix is incomplete')


def verify_experimental(root, report_path, package):
    report = json.loads(report_path.read_text())
    if report.get('status') != 'experimental' or report.get('hostAcceptance') != 'pending':
        raise ValueError('Experimental release must explicitly disclose pending host acceptance')
    if report.get('version') != (root / 'VERSION').read_text().strip():
        raise ValueError('Experimental version mismatch')
    if report.get('inputDigest') != input_digest(root) or report.get('packageSha256') != file_hash(package):
        raise ValueError('Experimental record does not match current inputs and package')
    if not report.get('releasePolicy'):
        raise ValueError('Experimental release policy is required')
    if 'experimental' not in (root / 'README.md').read_text().lower():
        raise ValueError('README must label the experimental release')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
    parser.add_argument('--digest', action='store_true')
    parser.add_argument('--allow-experimental', action='store_true')
    parser.add_argument('report', type=Path, nargs='?')
    parser.add_argument('package', type=Path, nargs='?')
    args = parser.parse_args()
    if args.digest:
        print(input_digest(args.root))
        return
    if not args.report or not args.package:
        parser.error('report and package are required unless --digest is used')
    if args.allow_experimental and json.loads(args.report.read_text()).get('status') == 'experimental':
        verify_experimental(args.root, args.report, args.package)
        print('Verified experimental release identity; host acceptance is pending')
        return
    verify(args.root, args.report, args.package)
    print('Verified complete acceptance evidence for these exact release inputs and package bytes')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, TypeError, KeyError, AttributeError) as error:
        sys.exit('Release blocked: ' + str(error))
