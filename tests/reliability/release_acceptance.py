#!/usr/bin/env python3
"""Synthetic acceptance records test the gate; these are not release evidence."""
import copy
import importlib.util
import json
import runpy
import shutil
from pathlib import Path
import sys
import tempfile
import unittest
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('acceptance', Path(__file__).resolve().parents[2] / 'scripts/verify-acceptance.py')
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class AcceptanceGate(unittest.TestCase):
    def test_missing_stale_incomplete_and_changed_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ['source', 'scripts', 'tests']:
                (root / name).mkdir()
            (root / 'source/worker').write_text('original')
            (root / 'VERSION').write_text('2026.09.30.01\n')
            (root / 'zfs.snapsync.plg.in').write_text('fixture')
            package = root / 'package.txz'
            package.write_bytes(b'synthetic test package')
            shutil.copyfile(Path(__file__).resolve().parents[1]/'run.py', root/'tests/run.py')
            runner = runpy.run_path(str(root/'tests/run.py'))
            report = root / 'report.json'
            data = {'version': '2026.09.30.01', 'status': 'passed',
                    'inputDigest': gate.input_digest(root), 'packageSha256': gate.file_hash(package),
                    'checks': {}, 'platforms': {name: {'status': 'passed', 'version': version} for name, version in
                                  [('unraidMinimum', '6.12.0'), ('unraidCurrent', '7.2.0'), ('linuxReceiver', 'fixture')]}}
            def save(name, record):
                path = root / (name+'.json')
                path.write_text(json.dumps(record))
                data['checks'][name] = dict(data['checks'].get(name, {}), status='passed', evidence=path.name, sha256=gate.file_hash(path))
                report.write_text(json.dumps(data))
            for name, group in gate.RUNNERS.items():
                results = []
                for index, (profile, command) in enumerate(runner['suites'](group)):
                    log = root / f'{name}-{index}.log'
                    log.write_text('PASS: synthetic gate fixture')
                    results.append(dict(command=command, profile=profile, exitCode=0, phpDiagnostics=0, skips=0, missingSuccess=0,
                                        seconds=1.0, log=log.name, logSha256=gate.file_hash(log)))
                save(name, dict(inputDigest=data['inputDigest'], group=group, filter='', image='sha256:'+'b'*64, results=results))
            for name, scenarios in gate.SCENARIOS.items():
                record = dict(inputDigest=data['inputDigest'], gate=name, reviewer='Fixture reviewer',
                              platforms={k:v['version'] for k,v in data['platforms'].items()}, packageSha256=data['packageSha256'],
                              scenarios={k:dict(status='passed', observed='Synthetic result') for k in scenarios})
                if name == 'scale':
                    record['snapshots'] = 10000
                if name == 'soak':
                    data['checks']['soak'] = {'seconds': 172800}
                    record['samples'] = [dict(epoch=1000000+i*3600, auto=i, local=i, ssh=i, cleanup=i,
                        recoveries=i, rssBytes=1024, journalBytes=10, processes=1, flashWrites=0, unresolvedFailures=0)
                        for i in range(49)]
                    record['finalInventories'] = {k:dict(expected=3,verified=3,guidDigest='a'*64) for k in ['source','local','ssh']}
                save(name,record)
            gate.verify(root, report, package)
            for name, case, mutate in [
                    ('ci','filtered',lambda r:r.update(filter='syntax')),
                    ('ci','mutable',lambda r:r.update(image='runtime:latest')),
                    ('ci','missing',lambda r:r['results'].pop()),
                    ('ci','wrong command',lambda r:r['results'][0].update(command=['true'])),
                    ('ci','unrelated input',lambda r:r.update(inputDigest='0'*64)),
                    ('flash','wrong profile',lambda r:r['results'][0].update(profile='standard')),
                    ('local-zfs','failed',lambda r:r['results'][0].update(exitCode=1)),
                    ('local-zfs','skipped',lambda r:r['results'][0].update(skips=1)),
                    ('ssh-zfs','scenario absent',lambda r:r['scenarios'].pop('disconnect-resume')),
                    ('webgui','unreviewed',lambda r:r.update(reviewer=' ')),
                    ('lifecycle','failed test',lambda r:r['scenarios']['install'].update(status='failed')),
                    ('scale','small selection',lambda r:r.update(snapshots=10)),
                    ('soak','short measurement',lambda r:r['samples'].pop()),
                    ('soak','unmonitored gap',lambda r:r['samples'].pop(24)),
                    ('soak','intermediate writes',lambda r:r['samples'][24].update(flashWrites=1)),
                    ('soak','backwards clock',lambda r:r['samples'][1].update(epoch=1)),
                    ('soak','idle',lambda r:[s.update(ssh=0) for s in r['samples']]),
                    ('soak','lost data',lambda r:r['finalInventories']['ssh'].update(verified=2)),
                    ('soak','missing inventory',lambda r:r.pop('finalInventories'))]:
                original = json.loads((root/(name+'.json')).read_text())
                bad = copy.deepcopy(original)
                mutate(bad)
                save(name,bad)
                with self.subTest(case=case), self.assertRaises(ValueError):
                    gate.verify(root, report, package)
                save(name,original)
            for message in [b'Warning: broken', b'PHP Notice: missing', b'<b>Deprecated</b>: API', b'Fatal error: error', b'SKIP: no storage']:
                self.assertTrue(any(runner['log_problems'](b'PASS: fixture\n'+message).values()))
            self.assertEqual(runner['log_problems'](b'started but did not finish')['missingSuccess'],1)
            self.assertFalse(any(runner['log_problems'](b'Ran 2 tests in 1.0s\n\nOK\n').values()))
            log = root/'ci-0.log'
            log.write_text('PHP Warning: unexpected')
            original = json.loads((root/'ci.json').read_text())
            bad = copy.deepcopy(original)
            bad['results'][0]['logSha256']=gate.file_hash(log)
            save('ci',bad)
            with self.assertRaises(ValueError): gate.verify(root,report,package)
            log.write_text('PASS: synthetic gate fixture')
            save('ci',original)
            gate.verify(root,report,package)
            for case in ['missing', 'failed', 'short-soak', 'wrong-package', 'wrong-source', 'wrong-platform', 'outside-evidence', 'reused']:
                invalid = copy.deepcopy(data)
                if case == 'reused': invalid['checks']['ssh-zfs'] = invalid['checks']['ci']
                if case == 'missing': del invalid['checks']['ssh-zfs']
                if case == 'failed': invalid['checks']['flash']['status'] = 'skipped'
                if case == 'short-soak': invalid['checks']['soak']['seconds'] -= 1
                if case == 'wrong-package': invalid['packageSha256'] = '0' * 64
                if case == 'wrong-source': invalid['inputDigest'] = '0' * 64
                if case == 'wrong-platform': invalid['platforms']['unraidMinimum']['version'] = '6.12.1'
                if case == 'outside-evidence': invalid['checks']['ci']['evidence'] = '../outside'
                report.write_text(json.dumps(invalid))
                with self.subTest(case=case), self.assertRaises(ValueError):
                    gate.verify(root, report, package)
            report.write_text(json.dumps(data))
            (root/'ci.json').write_text('changed')
            with self.assertRaises(ValueError): gate.verify(root, report, package)
            self.assertNotEqual(data['inputDigest'], self.changed_input(root))

    def test_experimental_is_explicit_and_not_production_acceptance(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ['source', 'scripts', 'tests']:
                (root / name).mkdir()
            (root / 'VERSION').write_text('2026.09.28.01')
            (root / 'zfs.snapsync.plg.in').write_text('fixture')
            (root / 'README.md').write_text('Experimental release')
            package = root / 'package.txz'
            package.write_bytes(b'fixture')
            report = root / 'report.json'
            data = {'version': '2026.09.28.01', 'status': 'experimental',
                    'hostAcceptance': 'pending', 'releasePolicy': 'Experimental main',
                    'inputDigest': gate.input_digest(root), 'packageSha256': gate.file_hash(package)}
            report.write_text(json.dumps(data))
            gate.verify_experimental(root, report, package)
            with self.assertRaises(ValueError): gate.verify(root, report, package)
            for key, value in [('hostAcceptance', 'passed'), ('version', 'wrong'),
                               ('inputDigest', 'wrong'), ('packageSha256', 'wrong'), ('releasePolicy', '')]:
                invalid = dict(data, **{key: value})
                report.write_text(json.dumps(invalid))
                with self.assertRaises(ValueError): gate.verify_experimental(root, report, package)

    @staticmethod
    def changed_input(root):
        (root / 'source/worker').write_text('changed')
        return gate.input_digest(root)


if __name__ == '__main__': unittest.main()
