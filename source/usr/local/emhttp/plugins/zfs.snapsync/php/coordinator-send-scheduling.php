<?php
require_once __DIR__.'/send-schedule.php';

/** Cache occurrences; no inventories or job-directory scans on the idle path. */
function zfsas_coordinator_send_tick(ZfsasCoordinatorState $journal, array $config, int $wall, array &$calendars): ?int
{
    $key=$config['revision'].'|'.$config['timezone']->getName();$next=null;
    if (($calendars['key'] ?? '')!==$key) {
        $calendars=['key'=>$key,'jobs'=>[],'errors'=>[],'valid'=>[]];
        $send=$config['send'];
        try {
            zfsas_send_worker_limits($send);
            zfsas_retention_days($send,true,true);
            $specs=zfsas_send_schedule_map($send);
            $calendars['policies']=['cleanup'=>zfsas_send_cleanup_policies($send),'source'=>zfsas_source_policies($send)];
        } catch (InvalidArgumentException $e) {
            $calendars['errors']['replication']=$e->getMessage().' Replication is suspended until repaired.';
            return null;
        }
        $jobs=zfsas_send_parse_jobs($send['SEND_JOBS'] ?? '',$errors,$warnings);
        foreach (array_merge($errors,$warnings) as $index=>$warning) {
            if (!str_starts_with($warning,'Upgrading')) $calendars['errors']['entry-'.$index]=substr($warning,0,256);
        }
        foreach ($jobs as $job) {
            $id=$job['id'];
            try {
                if (!in_array($job['transport'],['local','ssh'],true)) throw new InvalidArgumentException('Unsupported transport. Review this job.');
                if (!str_contains($job['destination'],'/')) throw new InvalidArgumentException('Receiver needs a parent dataset.');
                $calendars['valid'][$id]=[$job,zfsas_send_schedule_spec($send,$job,$specs)];
            } catch (InvalidArgumentException $error) {
                $calendars['errors'][$id]=$error->getMessage();
            }
        }
    }
    foreach ($calendars['valid'] as $id=>[$job,$spec]) {
        try {
            $calendar=$calendars['jobs'][$id] ?? [];
            if (!$calendar || $wall<$calendar['lastWall'] || $wall>=($calendar['next'] ?? PHP_INT_MAX)) {
                $calendar=['due'=>ZfsasSchedule::occurrence($spec,$wall,$config['timezone'],false),
                    'next'=>ZfsasSchedule::occurrence($spec,$wall,$config['timezone'],true)];
            }
            $calendar['lastWall']=$wall;
            $calendars['jobs'][$id]=$calendar;
            if ($calendar['next']!==null) $next=min($next ?? PHP_INT_MAX,$calendar['next']);
            if ($calendar['due']===null || ($journal->state['schedules'][$id]['accepted'] ?? PHP_INT_MIN)>=$calendar['due']
                || is_file(zfsas_ops_control_path('paused',$id))) continue;
            zfsas_coordinator_submit_schedule($journal,$job,$config+['policies'=>$calendars['policies']],$calendar['due']);
            unset($calendars['errors'][$id]);
        } catch (InvalidArgumentException $error) {
            // A publication error must still terminate this single writer.
            $calendars['errors'][$id]=$error->getMessage();
        }
    }
    return $next;
}
