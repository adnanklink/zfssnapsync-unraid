#!/bin/bash
set -euo pipefail
[[ -f /.dockerenv ]] || exit 77
ops=/tmp/zfs-snapsync-ops
mkdir -p "$ops"/{jobs,status,runtime_queue} /var/log/zfs-snapsync-failed-sends /boot/config/plugins/zfs.snapsync
export SENTINELS='tank/clients/payroll cache/demo sentinel.lan 192.0.2.42 2001:db8::42 /mnt/user/private PASSWORD=mypassword API_KEY=privatevalue TOKEN=xyz SECRET=something'
for file in /var/log/zfs_snapsync{,_send,.last}.log /boot/config/plugins/zfs.snapsync/{zfs_send,zfs_snapsync}.conf /boot/config/plugins/zfs.snapsync.plg "$ops"/{jobs,status,runtime_queue}/sentinel.lan /var/log/zfs-snapsync-failed-sends/sentinel.lan.log; do
  printf '%s\n' "$SENTINELS" > "$file"
done
printf 'Result: Partial coverage\nDatasets configured: 4\nConfigured datasets skipped because missing: 2\n' >> /var/log/zfs_snapsync.last.log
printf '#!/bin/bash\necho filesystem\necho snapshot\necho "$SENTINELS"\n' > /usr/local/bin/zfs
chmod +x /usr/local/bin/zfs
php /usr/local/emhttp/plugins/zfs.snapsync/php/diagnostics.php >/tmp/diagnostics.zip
python3 - <<'PYTEST'
import json,os,zipfile
from pathlib import Path
with zipfile.ZipFile('/tmp/diagnostics.zip') as archive:
    assert archive.namelist()==['summary.json']
    text=archive.read('summary.json').decode()
    for token in os.environ['SENTINELS'].split()+['payroll','privatevalue','mypassword','sentinel','xyz','something']:
        assert token not in text, token
    doc=json.loads(text)
    assert doc['storage']=={'filesystems':1,'volumes':0,'snapshots':1}
    assert doc['auto']['result']=='partial' and doc['auto']['configured']==4 and doc['auto']['missing']==2
    assert doc['coordinator']=={'available':False}
    assert all(doc[key]['files']==1 for key in ['jobs','status','queue','failedLogs'])
    assert not list(Path('/tmp').glob('snapsync-export-*'))
    assert not Path('/var/run/zfs-snapsync-coordinator/control.sock').exists()
print('PASS: unpacked diagnostics ZIP contains only aggregate runtime data, no sensitive sentinels')
PYTEST
