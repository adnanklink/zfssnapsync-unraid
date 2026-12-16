<?php
require_once __DIR__.'/operation-diagnostics.php';
require_once __DIR__.'/endpoint-identity.php';
require_once __DIR__.'/response-helpers.php';
final class ZfsasReplicationCommandError extends RuntimeException
{
    public string $diagnostic;
    public function __construct(string $message,string $diagnostic,int $code){$this->diagnostic=zfsas_diagnostic_text($diagnostic);parent::__construct($message,$code);}
}

/** Read-only preparation for the standalone replication pipeline. */
final class ZfsasReplicationInspection
{
    public static function validate(array $request): void
    {
        if (array_diff(array_keys($request), ['sourceSnapshot','sourceGuid','destination','destinationGuid','destinationParentGuid','createDestination','allowResume','transport','purpose'])
            || !in_array($request['transport'] ?? 'local',['local','ssh'],true)) {
            throw new InvalidArgumentException('Invalid replication transport or request fields.');
        }
        if (!in_array($request['purpose'] ?? 'backup', ['backup','restore'], true)) { throw new InvalidArgumentException('Invalid receive purpose.'); }
        foreach (['sourceSnapshot','destination'] as $field) {
            if (!is_string($request[$field] ?? null)) { throw new InvalidArgumentException('Missing replication target.'); }
        }
        $source = explode('@', $request['sourceSnapshot']);
        if (count($source) !== 2 || !preg_match('/^[A-Za-z0-9_.:+-]+$/D', $source[1])) { throw new InvalidArgumentException('Invalid source snapshot.'); }
        foreach ([$source[0], $request['destination']] as $dataset) {
            if (!zfsas_is_valid_dataset_name($dataset)) { throw new InvalidArgumentException('Invalid dataset.'); }
        }
        if (($request['transport'] ?? 'local')==='local' && ($source[0] === $request['destination'] || str_starts_with($request['destination'], $source[0] . '/')
            || str_starts_with($source[0], $request['destination'] . '/'))) {
            throw new InvalidArgumentException('Source and destination trees overlap.');
        }
        foreach (['sourceGuid','destinationGuid','destinationParentGuid'] as $field) {
            if (!isset($request[$field]) && $field !== 'sourceGuid') { continue; }
            if (!is_string($request[$field] ?? null) || !preg_match('/^[0-9]{1,20}$/D', $request[$field])) { throw new InvalidArgumentException('Invalid captured GUID.'); }
        }
    }

    private static function receiverAbsent(array $request, callable $read): bool
    {
        if (empty($request['createDestination'])) { return false; }
        if ($request['createDestination'] !== true || isset($request['destinationGuid']) || !isset($request['destinationParentGuid'])
            || !str_contains($request['destination'],'/')) { throw new InvalidArgumentException('New receiver requires an existing, captured parent dataset.'); }
        $parent = substr($request['destination'],0,strrpos($request['destination'],'/'));
        if (self::guid($read,$parent) !== $request['destinationParentGuid']) { throw new InvalidArgumentException('Receiver parent identity changed.'); }
        $text = trim($read(['list','-H','-o','name','-r','-d','1','--',$parent]));
        $names = $text === '' ? [] : explode("\n",$text);
        if (!in_array($parent,$names,true) || count($names)>50000) { throw new RuntimeException('Incomplete receiver parent inventory.'); }
        foreach ($names as $name) {
            if ($name !== $parent && (!str_starts_with($name,$parent.'/') || str_contains(substr($name,strlen($parent)+1),'/'))) {
                throw new RuntimeException('Unexpected receiver parent inventory.');
            }
        }
        return !in_array($request['destination'],$names,true);
    }

    /** Each command is bounded and remains in the granted worker process group. */
    public static function command(array $arguments, int $timeout=15): string
    {
        return self::boundedCommand('zfs',$arguments,$timeout);
    }

    public static function poolCommand(array $arguments): string
    {
        return self::boundedCommand('zpool',$arguments);
    }

    /** Count a source stream in the owned worker group. Only wc's count reaches PHP. */
    public static function measureResumeBytes(string $token): int
    {
        try {
            // Like the transfer itself, a sequential read may exceed the metadata timeout.
            $count = trim(self::boundedCommand('/bin/bash', [
                '-o', 'pipefail', '-c', 'zfs send -t "$1" | wc -c', 'snapsync-measure', $token,
            ], 0));
        } catch (ZfsasReplicationCommandError $error) {
            throw new ZfsasReplicationCommandError('Could not read the complete remaining stream.',
                str_replace($token, '[redacted]', $error->diagnostic), $error->getCode());
        }
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $count)) {
            throw new RuntimeException('The stream count was empty or outside the supported range.');
        }
        return (int)$count;
    }

    public static function autoMutation(string $action,string $snapshot): void
    {
        if(!in_array($action,['snapshot','destroy'],true))throw new InvalidArgumentException('Unsupported Auto mutation.');
        self::boundedCommand('zfs',[$action,'--',$snapshot],120);
    }

    private static function boundedCommand(string $program,array $arguments,int $timeout=15): string
    {
        $process = proc_open(array_merge(['/usr/bin/timeout','--foreground','--signal=TERM','--kill-after=2',(string)$timeout,$program], $arguments),
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('Unable to start ZFS inspection.'); }
        foreach ($pipes as $pipe) { stream_set_blocking($pipe, false); }
        $output = ''; $error = ''; $exit = null;
        try {
            while (true) {
                $output .= stream_get_contents($pipes[1]); $error .= stream_get_contents($pipes[2]);
                if (strlen($output) > 8 * 1048576 || strlen($error) > 65536) {
                    // timeout's TERM handler forwards the signal to its command;
                    // the executor retains group ownership until all children stop.
                    proc_terminate($process, 15);
                    throw new RuntimeException('Inspection output exceeds the bounded inventory limit.');
                }
                $status = proc_get_status($process);
                if (!$status['running']) { $exit = $status['exitcode']; break; }
                $read = [$pipes[1],$pipes[2]]; $write = $except = null;
                @stream_select($read, $write, $except, 0, 100000);
            }
            $output .= stream_get_contents($pipes[1]); $error .= stream_get_contents($pipes[2]);
            if (strlen($output) > 8 * 1048576 || strlen($error) > 65536) { throw new RuntimeException('Inspection output exceeds the bounded inventory limit.'); }
            if ($exit !== 0) { throw new ZfsasReplicationCommandError(in_array($exit,[124,137],true) ? 'ZFS inspection timed out.' : 'ZFS inspection failed; receiver or dataset metadata is unavailable.',$error,(int)$exit); }
            return in_array('-nvt',$arguments,true) ? $output . $error : $output;
        } finally { foreach ($pipes as $pipe) { fclose($pipe); } proc_close($process); }
    }

    private static function guid(callable $read, string $name): string
    {
        $value = trim($read(['get','-H','-p','-o','value','guid','--',$name]));
        if (!preg_match('/^[0-9]{1,20}$/D', $value)) { throw new RuntimeException('Incomplete dataset identity metadata.'); }
        return $value;
    }

    private static function inventory(callable $read, string $dataset): array
    {
        $text = $read(['list','-H','-p','-t','snapshot','-o','name,guid,createtxg','-d','1','--',$dataset]);
        $rows = [];
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            if ($line === '') { continue; }
            $fields = explode("\t",$line);
            if (count($fields) !== 3 || !str_starts_with($fields[0], $dataset . '@')
                || !preg_match('/^[A-Za-z0-9_.:+-]+$/D',substr($fields[0],strlen($dataset)+1))
                || !preg_match('/^[0-9]{1,20}$/D',$fields[1]) || !preg_match('/^[0-9]{1,20}$/D',$fields[2])
                || isset($rows[$fields[0]])) { throw new RuntimeException('Incomplete or conflicting snapshot inventory.'); }
            $rows[$fields[0]] = ['snapshot'=>$fields[0], 'guid'=>$fields[1], 'txg'=>$fields[2]];
            if (count($rows) > 50000) { throw new RuntimeException('Snapshot inventory exceeds the preparation limit.'); }
        }
        return $rows;
    }

    private static function tokenGuid(string $value): string
    {
        if (preg_match('/^[0-9]{1,20}$/D',$value)) { return ltrim($value,'0') ?: '0'; }
        if (!preg_match('/^0x[0-9a-fA-F]{1,16}$/D',$value)) { throw new InvalidArgumentException('Incomplete resume GUID metadata.'); }
        $decimal = '0';
        foreach (str_split(substr($value,2)) as $digit) {
            $carry = hexdec($digit); $next = '';
            for ($i=strlen($decimal)-1;$i>=0;$i--) { $n=(int)$decimal[$i]*16+$carry; $next=($n%10).$next; $carry=intdiv($n,10); }
            $decimal=($carry ? (string)$carry : '').$next;
        }
        return ltrim($decimal,'0') ?: '0';
    }

    private static function inspectResume(array $request, callable $read, string $token, string $sourceGuid, string $destinationGuid, callable $readReceiver, string $receiverEndpoint): array
    {
        if (($request['allowResume'] ?? false) !== true) {
            return ['outcome'=>'validation_failure','recoveryRequired'=>true,
                'failureCode'=>'interrupted_receive','message'=>'An earlier transfer is unfinished at the destination. Review recovery before sending another snapshot.',
                'inspection'=>['receiverEndpoint'=>$receiverEndpoint,'sourceDatasetGuid'=>$sourceGuid,'destinationDatasetGuid'=>$destinationGuid,'resumeRequired'=>true,'resumeHash'=>hash('sha256',$token)]];
        }
        $metadata = $read(['send','-nvt',$token]); $fields = [];
        foreach (explode("\n",$metadata) as $line) {
            if (preg_match('/^\s*(toname|toguid|fromguid)\s*=\s*(\S+)\s*$/D',$line,$match)) {
                if (isset($fields[$match[1]])) { throw new InvalidArgumentException('Conflicting resume metadata.'); }
                $fields[$match[1]]=$match[2];
            }
        }
        if (($fields['toname'] ?? '') !== $request['sourceSnapshot'] || self::tokenGuid($fields['toguid'] ?? '') !== $request['sourceGuid']) {
            throw new InvalidArgumentException('Resume token targets a different snapshot identity.');
        }
        $source=explode('@',$request['sourceSnapshot'])[0]; $destination=$request['destination'];
        if (self::guid($read,$request['sourceSnapshot']) !== $request['sourceGuid']) { throw new InvalidArgumentException('Resume source snapshot identity changed.'); }
        $reference = static fn($role,$dataset,$datasetGuid,$snapshot,$guid,$endpoint='local')=>compact('role','dataset','datasetGuid','snapshot','guid','endpoint');
        $references=[$reference('source',$source,$sourceGuid,$request['sourceSnapshot'],$request['sourceGuid'])];
        $from=self::tokenGuid($fields['fromguid'] ?? '0'); $base=null;
        if ($from !== '0') {
            $sources=self::inventory($read,$source); $destinations=self::inventory($readReceiver,$destination);
            foreach ($sources as $row) {
                if ($row['guid'] !== $from) { continue; }
                $target=$destination.'@'.explode('@',$row['snapshot'])[1];
                if (($destinations[$target]['guid'] ?? '') !== $from) { continue; }
                $base=$row+['destinationSnapshot'=>$target]; break;
            }
            if (!$base || self::guid($read,$base['snapshot']) !== $from || self::guid($readReceiver,$base['destinationSnapshot']) !== $from) {
                throw new InvalidArgumentException('Resume base is absent or its source/receiver GUID differs.');
            }
            $references[]=$reference('base',$source,$sourceGuid,$base['snapshot'],$from);
            $references[]=$reference('resume',$destination,$destinationGuid,$base['destinationSnapshot'],$from,$receiverEndpoint);
        }
        if (self::guid($read,$source) !== $sourceGuid || self::guid($readReceiver,$destination) !== $destinationGuid
            || trim($readReceiver(['get','-H','-o','value','receive_resume_token','--',$destination])) !== $token) {
            throw new InvalidArgumentException('Resume identities changed during validation.');
        }
        return ['outcome'=>'success','inspection'=>['receiverEndpoint'=>$receiverEndpoint,'mode'=>'resume','sourceDatasetGuid'=>$sourceGuid,'destinationDatasetGuid'=>$destinationGuid,
            'sourceSnapshot'=>$request['sourceSnapshot'],'sourceGuid'=>$request['sourceGuid'],'base'=>$base,
            'destinationSnapshot'=>$destination.'@'.explode('@',$request['sourceSnapshot'])[1],
            'resumeRequired'=>true,'resumeHash'=>hash('sha256',$token),'references'=>$references]];
    }

    public static function inspect(array $request, ?callable $read = null, ?callable $readReceiver = null, string $receiverEndpoint = 'local'): array
    {
        self::validate($request); $read ??= [self::class,'command'];
        if (($request['transport'] ?? 'local')==='ssh') {
            if ($readReceiver===null) { throw new InvalidArgumentException('SSH inspection requires a verified receiver reader.'); }
            if ($receiverEndpoint==='local') { self::validate(array_replace($request,['transport'=>'local'])); }
        }
        $readReceiver ??= $read; ZfsasEndpointIdentity::validate($receiverEndpoint);
        $source = explode('@',$request['sourceSnapshot'])[0]; $destination = $request['destination'];
        $sourceGuid = self::guid($read,$source);
        if (self::receiverAbsent($request,$readReceiver)) {
            if (self::guid($read,$request['sourceSnapshot']) !== $request['sourceGuid']) { throw new InvalidArgumentException('Selected source snapshot identity changed.'); }
            if (!self::receiverAbsent($request,$readReceiver) || self::guid($read,$source) !== $sourceGuid) { throw new InvalidArgumentException('Replication identities changed during new receiver inspection.'); }
            return ['outcome'=>'success','inspection'=>['receiverEndpoint'=>$receiverEndpoint,'mode'=>'full','sourceDatasetGuid'=>$sourceGuid,'destinationDatasetGuid'=>null,
                'sourceSnapshot'=>$request['sourceSnapshot'],'sourceGuid'=>$request['sourceGuid'],'destinationSnapshot'=>$destination.'@'.explode('@',$request['sourceSnapshot'])[1],
                'base'=>null,'sourceCount'=>1,'destinationCount'=>0,'resumeRequired'=>false,
                'references'=>[['role'=>'source','endpoint'=>'local','dataset'=>$source,'datasetGuid'=>$sourceGuid,'snapshot'=>$request['sourceSnapshot'],'guid'=>$request['sourceGuid']]]]];
        }
        $destinationGuid = self::guid($readReceiver,$destination);
        if ($sourceGuid === $destinationGuid) { throw new InvalidArgumentException('Source and receiver identify the same dataset.'); }
        if (isset($request['destinationGuid']) && $request['destinationGuid'] !== $destinationGuid) { throw new InvalidArgumentException('Destination identity changed; review replication again.'); }
        $resume = trim($readReceiver(['get','-H','-o','value','receive_resume_token','--',$destination]));
        if ($resume === '') { throw new RuntimeException('Incomplete receiver resume metadata.'); }
        if ($resume !== '-') {
            return self::inspectResume($request,$read,$resume,$sourceGuid,$destinationGuid,$readReceiver,$receiverEndpoint);
        }
        $sources = self::inventory($read,$source); $destinations = self::inventory($readReceiver,$destination);
        $selected = $sources[$request['sourceSnapshot']] ?? null;
        if (!$selected || $selected['guid'] !== $request['sourceGuid']) { throw new InvalidArgumentException('Selected source snapshot is missing or its GUID changed.'); }
        $bases = []; $conflicts = [];
        foreach ($sources as $snapshot => $row) {
            $target = $destination . '@' . substr($snapshot,strlen($source)+1);
            if (!isset($destinations[$target])) { continue; }
            if ($destinations[$target]['guid'] !== $row['guid']) { $conflicts[] = $target; continue; }
            if (self::compareDecimal($row['txg'],$selected['txg']) < 0) { $bases[] = $row + ['destinationSnapshot'=>$target]; }
        }
        usort($bases,fn($a,$b)=>self::compareDecimal($b['txg'],$a['txg']));
        $base = $bases[0] ?? null;
        $reference = static fn($role,$dataset,$datasetGuid,$snapshot,$guid,$endpoint='local') => compact('role','dataset','datasetGuid','snapshot','guid','endpoint');
        $references = [$reference('source',$source,$sourceGuid,$selected['snapshot'],$selected['guid'])];
        if ($base) {
            $references[] = $reference('base',$source,$sourceGuid,$base['snapshot'],$base['guid']);
            $references[] = $reference('checkpoint',$destination,$destinationGuid,$base['destinationSnapshot'],$base['guid'],$receiverEndpoint);
        }
        // Receiver TXGs are comparable only within the receiver pool. Never compare
        // them with source TXGs or infer that rollback is safe from name ordering.
        $target = $destination . '@' . substr($selected['snapshot'],strlen($source)+1);
        $completed = $destinations[$target] ?? null;
        if ($completed && $completed['guid'] !== $selected['guid']) {
            throw new InvalidArgumentException('Receiver snapshot name has a different GUID; automatic replacement is forbidden.');
        }
        if (!empty($request['createDestination']) && !$completed) { throw new InvalidArgumentException('New receiver path is now occupied; existing datasets will not be replaced.'); }
        $latest = null;
        foreach ($destinations as $row) {
            if ($latest === null || self::compareDecimal($row['txg'],$latest['txg']) > 0) { $latest = $row; }
        }
        if ($completed) {
            $mode = 'already_received';
            $references[] = $reference('checkpoint',$destination,$destinationGuid,$target,$completed['guid'],$receiverEndpoint);
        } elseif ($base) {
            $checkpoint = $destinations[$base['destinationSnapshot']];
            foreach ($destinations as $row) {
                if ($row['snapshot'] !== $checkpoint['snapshot']
                    && self::compareDecimal($row['txg'],$checkpoint['txg']) >= 0) {
                    throw new InvalidArgumentException('Receiver has snapshots at or after the incremental base; review divergence without forced rollback.');
                }
            }
            $mode = 'incremental';
        } elseif ($destinations) {
            throw new InvalidArgumentException('Receiver has snapshots but no verified common base; automatic reseeding is forbidden.');
        } else {
            // Empty snapshot inventory does not prove an existing filesystem is
            // empty. Full receive needs a separate, explicit receiver admission.
            $mode = 'full_requires_receiver_approval';
        }
        // Identity is checked again after inventory to reject replacement races.
        if (self::guid($read,$source) !== $sourceGuid || self::guid($readReceiver,$destination) !== $destinationGuid
            || self::guid($read,$selected['snapshot']) !== $selected['guid']) { throw new InvalidArgumentException('Replication identities changed during inspection.'); }
        if ($base && (self::guid($read,$base['snapshot']) !== $base['guid']
            || self::guid($readReceiver,$base['destinationSnapshot']) !== $base['guid'])) {
            throw new InvalidArgumentException('Incremental base identities changed during inspection.');
        }
        if ($completed && self::guid($readReceiver,$target) !== $selected['guid']) {
            throw new InvalidArgumentException('Completed receiver snapshot changed during inspection.');
        }
        if (self::inventory($readReceiver,$destination) !== $destinations) {
            throw new InvalidArgumentException('Receiver snapshot inventory changed during inspection; replan before mutation.');
        }
        if (trim($readReceiver(['get','-H','-o','value','receive_resume_token','--',$destination])) !== '-') {
            throw new InvalidArgumentException('Receiver resume state changed during inspection; review the interrupted transfer.');
        }
        return ['outcome'=>'success','message'=>'Read-only replication inspection completed; transfer admission still requires a validated plan.',
            'inspection'=>['receiverEndpoint'=>$receiverEndpoint,'sourceDatasetGuid'=>$sourceGuid,'destinationDatasetGuid'=>$destinationGuid,
                'sourceSnapshot'=>$selected['snapshot'],'sourceGuid'=>$selected['guid'], 'base'=>$base,
                'mode'=>$mode,'destinationSnapshot'=>$target,'latestDestinationSnapshot'=>$latest,
                'sourceCount'=>count($sources),'destinationCount'=>count($destinations),
                'conflictCount'=>count($conflicts),'resumeRequired'=>false,'references'=>$references]];
    }

    private static function compareDecimal(string $a, string $b): int
    {
        $a=ltrim($a,'0'); $b=ltrim($b,'0');
        return strlen($a) <=> strlen($b) ?: strcmp($a,$b);
    }
}
