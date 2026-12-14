(() => {
  'use strict';
  const $=id=>document.getElementById(id), escape=ZfsasUI.escape, base='/plugins/zfs.snapsync/php/';
  const overview=document.querySelector('.zfsas-workspace').dataset.section==='overview';
  const terminal=new Set(['complete','completed','failed','canceled','skipped','recorded']);
  let snapshot=null, currentOperation=null, busy=false, logPoll=null,detailLogPoll=null,stagePoll=null;
  const phaseLabel=value=>({replication_schedule:'Check datasets',replication_snapshot:'Create source snapshot',replication_member:'Inspect destination',replication_inspect:'Inspect destination',replication_space:'Check destination space',resume_measurement:'Measure remaining stream',replication_transfer:'Transfer snapshot',replication_verify:'Verify received snapshot',replication_run_verify:'Verify all datasets',recovery_scan:'Inspect recovery membership',recovery_member_review:'Review interrupted snapshot',recovery_review_finish:'Complete recovery review',recovery_execute_start:'Start reviewed recovery',recovery_finish:'Verify recovery'}[value] || (value||'—').replaceAll('_',' '));
  const needsAttention=op=>op.needsAttention ?? ((op.state==='failed'||op.recoveryRequired)&&!op.attentionDismissed);
  const reviewingFailures=()=>$('activity-state')?.value==='failed';
  const failureHistory=()=>reviewingFailures() || $('activity-state')?.value==='reviewed';
  const active=operation=>!terminal.has(operation.state);
  const date=epoch=>epoch ? new Date(epoch*1000).toLocaleString(undefined,{timeZone:snapshot?.timezone || 'UTC',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'}) : 'Not recorded';
  const label=operation=>operation.failureResolved?'Failed · recovered':operation.state==='canceling'?'Stopping · cancellation saved':operation.stateLabel || ({retry_wait:'Waiting to retry',complete:'Completed',running:'Running',queued:'Queued',failed:'Failed',canceled:'Canceled',waiting:'Waiting'}[operation.state] || operation.state);
  function render(data) {
    snapshot=data;
    const available=Object.values(data.sources).every(source=>source.available);
    $('summary-availability').replaceChildren();
    for(const source of Object.values(data.sources)) if(!source.available) {
      const notice=document.createElement('p');notice.className='ui-notice';notice.textContent=source.message;$('summary-availability').append(notice);
    }
    if(data.service&&(!data.service.compatible||data.service.refreshPending)){const notice=document.createElement('p');notice.className='ui-notice';notice.textContent=data.service.message;$('summary-availability').append(notice);}
    document.querySelectorAll('[data-host-zone]').forEach(node=>node.textContent=data.timezone);
    $('activity-updated').textContent='Updated '+date(data.generatedAt);
    if(overview) {
      $('summary-active').textContent=data.operations.filter(active).length+(available?'':' + ?');
      $('summary-attention').textContent=data.operations.filter(needsAttention).length+(available?'':' + ?');
      $('summary-paused').textContent=data.sources.configuration?.available?data.pausedSchedules.length:'Unavailable';
      const upcoming=$('upcoming-schedules');
      if (!upcoming.contains(document.activeElement)) { upcoming.replaceChildren();
      for(const schedule of [...data.schedules].sort((a,b)=>(a.preview.nextScheduledTime||Infinity)-(b.preview.nextScheduledTime||Infinity)).slice(0,6)) {
        const item=document.createElement('div');item.className='ui-schedule-item';
        const name=document.createElement('strong');name.textContent=schedule.label;
        const when=document.createElement('p');when.className='muted';when.textContent=schedule.paused?'Paused until Resume':schedule.preview.nextScheduledText || 'Not scheduled';
        item.append(name,when);
        if(schedule.paused) {const resume=document.createElement('button');resume.type='button';resume.textContent='Resume schedule';resume.addEventListener('click',()=>resumeSchedule(schedule,resume));item.append(resume);}
        upcoming.append(item);
      }
      if(!data.schedules.length) upcoming.textContent=data.sources.configuration?.available?'No schedules configured.':'Schedule information unavailable.';
      }
      const attention=$('attention-list');
      if (!attention.contains(document.activeElement)) { attention.replaceChildren();
      const failures=data.operations.filter(needsAttention).slice(0,4);
      for(const op of failures) { const button=document.createElement('button');button.type='button';button.className='ui-attention-item';button.textContent=op.title+' · '+(op.source||label(op));button.addEventListener('click',()=>open(op.id,button));attention.append(button); }
      if(!failures.length) attention.textContent=available?'No failures in recent history.':'Status incomplete. See availability notices above.';
    }
    }
    rows();
    if(currentOperation && $('operation-detail').open && !busy) { const op=data.operations.find(op=>op.id===currentOperation.id);if(op) detail(op); }
    return data.operations.some(active);
  }
  function rows() {
    let operations=snapshot.operations;
    const type=$('activity-type')?.value,state=$('activity-state')?.value;
    if(type) operations=operations.filter(op=>op.type===type);
    if(state) operations=operations.filter(op=>state==='active'?active(op):state==='failed'?needsAttention(op):state==='reviewed'?(op.failureResolved||op.attentionDismissed):state==='complete'?['complete','completed'].includes(op.state):op.state===state);
    if(!overview) $('activity-history-scope').textContent=failureHistory()
      ? 'Retained failures this boot.'
      : 'Up to 120 recent operations this boot.';
    if(overview) operations=operations.slice(0,8);
    const body=$('operation-rows'), existing=new Map([...body.querySelectorAll('[data-operation]')].map(row=>[row.dataset.operation,row]));
    body.querySelector('[data-empty]')?.remove();
    if(!existing.size) body.replaceChildren();
    for(const op of operations) {
      let row=existing.get(op.id);
      if(!row) {row=document.createElement('tr');row.dataset.operation=op.id;row.innerHTML='<td><strong></strong><small class="ui-operation-kind"></small></td><td><code></code></td><td><span class="ui-badge"></span></td><td></td><td><button type="button">Details</button></td>';row.querySelector('button').addEventListener('click',event=>open(op.id,event.currentTarget));}
      existing.delete(op.id);
      row.cells[0].querySelector('strong').textContent=op.title;
      row.cells[0].querySelector('small').textContent=op.parentId?'Run '+op.parentId:op.type;
      row.cells[1].querySelector('code').textContent=[op.source,op.destination].filter(Boolean).join(' → ') || 'Configured datasets';
      const badge=row.cells[2].firstChild;badge.dataset.state=op.failureResolved?'recovered':['Waiting','Waiting to retry','Queued'].includes(op.stateLabel)?'waiting':op.state;badge.textContent=label(op);
      let activity=row.cells[2].querySelector('.ui-transfer-status');
      if(!activity){
        activity=document.createElement('div');activity.className='ui-transfer-status';
        activity.innerHTML='<small class="ui-transfer-phase"></small><progress max="100" aria-label="Estimated transfer progress"></progress><small class="ui-transfer-message"></small>';
        row.cells[2].append(activity);
      }
      const phase=activity.querySelector('.ui-transfer-phase'),bar=activity.querySelector('progress'),message=activity.querySelector('.ui-transfer-message');
      const phaseText=active(op) && (op.phase || op.blocked?.length) ? phaseLabel(op.phase || op.blocked.join(', ')) : '';
      const messageText=active(op)?op.message || '':'';
      if(phase.textContent!==phaseText)phase.textContent=phaseText;
      if(message.textContent!==messageText)message.textContent=messageText;
      phase.title=phaseText;message.title=messageText;
      activity.classList.toggle('is-replication',op.type==='replication');
      activity.classList.toggle('is-auto',op.type==='auto');
      // Reserve the same bar/text space while queued, checking resources and
      // transferring. Updating samples must not move the rows below this one.
      const showBar=active(op)&&op.type==='replication'&&(Number.isFinite(op.progress)||op.phase?.includes('transfer'));
      bar.style.visibility=showBar?'visible':'hidden';bar.setAttribute('aria-hidden',showBar?'false':'true');
      if(Number.isFinite(op.progress))bar.value=Math.max(0,Math.min(100,op.progress));else bar.removeAttribute('value');
      row.cells[3].textContent=date(op.createdAt);
      // Avoid detaching focused rows on routine refresh.
      if(row.parentElement!==body) body.append(row);
    }
    for(const row of existing.values()) row.remove();
    if(!operations.length) {
      const row=document.createElement('tr');row.dataset.empty='1';
      const complete=Object.values(snapshot.sources).every(source=>source.available);
      const message=reviewingFailures()?(complete?'No failures need attention in this selection.':'Failure history is incomplete. Check the status messages above.'):'No operations to show.';
      const cell=row.insertCell();cell.colSpan=5;cell.className='ui-empty';cell.textContent=message;body.append(row);
    }
  }
  function detail(op) {
    currentOperation=op;
    $('operation-title').textContent=op.title;
    const source=op.problem?.source || op.source || '';
    const destination=op.problem?.destination || op.destination;
    const target=[source,destination].filter(Boolean).join(' → ');
    const multipleSources=op.coordinator && !op.problem?.source && source.includes(', ');
    const targetMarkup=multipleSources
      ? '<details data-section="sources"><summary>'+source.split(', ').length+' source datasets</summary><code>'+escape(target)+'</code></details>'
      : target ? '<p class="ui-operation-target"><code>'+escape(target)+'</code></p>' : '';
    const phase=op.problem?.phase || op.phase;
    const entries=[['Phase',phase && phaseLabel(phase)],['Requested',op.createdAt && date(op.createdAt)],['Next retry',op.retryAt && date(op.retryAt)],['Waiting for',(op.blocked||[]).join(', ')],['Run',op.parentId||op.nativeId],...(op.sourceCleanupOf?[['Replication run',op.sourceCleanupOf]]:[]),...(op.sourceCleanupRunId?[['Source cleanup run',op.sourceCleanupRunId]]:[])];
    if(op.attentionDismissed)entries.push(['Needs attention','Dismissed for this alert; history and recovery protections remain intact.']);
    if(op.sourceCleanupOf)for(const [label,key] of [['Protected checkpoints','protectedReasons'],['Skipped checkpoints','skippedReasons']])entries.push([label,Object.entries(op.sourceCleanup?.[key]||{}).map(([reason,count])=>reason+' ('+count+')').join('; ')||'None recorded']);
    const content=$('operation-body');
    let metadata=$('operation-metadata');
    if(!metadata){metadata=document.createElement('div');metadata.id='operation-metadata';content.prepend(metadata);}
    const drawer=$('operation-detail'), scroll=drawer.scrollTop;
    const nextButton=$('next-failure');
    if(nextButton){
      const queue=snapshot.operations.filter(item=>needsAttention(item) && (!$('activity-type').value || item.type===$('activity-type').value));
      const index=queue.findIndex(item=>item.id===op.id);
      const next=queue[index+1];
      nextButton.hidden=!reviewingFailures() || !next;
      nextButton.onclick=next ? ()=>{ if(!busy) open(next.id,nextButton); } : null;
    }
    if (metadata.dataset.operation===op.id && metadata.dataset.resolved===String(!!op.failureResolved) && content.contains(document.activeElement)) return;
    metadata.dataset.resolved=String(!!op.failureResolved);
    const reviewInSummary = Boolean(op.problem && op.actions.includes('review_recovery'));
    const diagnostics = op.problem?.diagnosticAvailable && op.problem.diagnostic
      ? '<details data-section="error"><summary>Recorded ZFS error</summary><pre>'+escape(op.problem.diagnostic)+'</pre></details>' : '';
    const notice = op.failureResolved
      ? '<section class="ui-notice"><h3>Resolved by recovery</h3>'+
        (op.problem?'<p>Original failure: '+escape(op.problem.summary)+'</p>':'')+'</section>'
      : op.problem
      ? '<section class="ui-notice"><h3>'+escape(label(op))+'</h3><p>'+escape(op.problem.summary)+'</p><h3>Next action</h3><p>'+escape(op.problem.nextAction)+'</p>'+
        (reviewInSummary ? '<button type="button" data-review-recovery>Review recovery</button>' : '')+'</section>'
      : '<p class="ui-notice">'+escape(label(op))+((active(op) || op.state==='failed') && op.message?' · '+escape(op.message):'')+'</p>';
    const progress=Number.isFinite(op.progress)
      ? '<label>Reported progress<progress max="100" value="'+Math.max(0,Math.min(100,op.progress))+'"></progress>'+escape(op.progress)+'%</label>' : '';
    const recovery=op.type==='replication' && op.recoveryRequired && !reviewInSummary ? '<p>Recovery requires review before another transfer.</p>' : '';
    const fields=entries.filter(([,value])=>value).map(([key,value])=>'<dt>'+escape(key)+'</dt><dd>'+escape(value)+'</dd>').join('');
    const technical='<details data-technical data-section="technical"><summary>Technical details</summary><dl>'+fields+'</dl>'+diagnostics+
      '<a href="'+escape(ZfsasUI.workflowUrl(op.url))+'">Open workflow →</a></details>';
    const markup=targetMarkup+notice+progress+recovery+technical;
    if(metadata.dataset.operation!==op.id || metadata.dataset.markup!==markup){
      const expanded=metadata.dataset.operation===op.id ? [...metadata.querySelectorAll('details[open]')].map(node=>node.dataset.section) : [];
      metadata.innerHTML=markup;metadata.querySelectorAll('details').forEach(node=>node.open=expanded.includes(node.dataset.section));metadata.dataset.markup=markup;metadata.dataset.operation=op.id;
      metadata.querySelector('[data-review-recovery]')?.addEventListener('click',()=>perform(op,'review_recovery'));
      const related=op.sourceCleanupRunId||op.sourceCleanupOf;
      if(related){const button=document.createElement('button');button.type='button';button.textContent=op.sourceCleanupRunId?'View source cleanup':'View completed replication';button.addEventListener('click',()=>{if(snapshot.operations.some(item=>item.id==='coordinator:'+related))open('coordinator:'+related,button);else ZfsasUI.notice('Related run details are outside the current history window.');});metadata.append(button);}
    }
    drawer.scrollTop=scroll;
    const actions=$('operation-actions');
    const fingerprint=JSON.stringify([op.id,op.actions,reviewInSummary,op.attentionToken,snapshot.service]);
    if(actions.dataset.fingerprint!==fingerprint) {
      actions.replaceChildren();actions.dataset.fingerprint=fingerprint;
      for(const action of op.actions) {if(reviewInSummary && action==='review_recovery')continue;const button=document.createElement('button');button.type='button';button.textContent={review_recovery:'Review recovery',cancel:'Cancel run',retry:'Retry',clear_failed:'Clear failed record',dismiss_attention:'Dismiss from Needs attention',restore_attention:'Restore to Needs attention'}[action];if(action==='cancel')button.className='ui-danger';button.addEventListener('click',()=>perform(op,action));actions.append(button);}
      if(hasJobLog(op) && snapshot.service && (!snapshot.service.compatible || snapshot.service.refreshPending)){
        const reason=document.createElement('p');reason.textContent=snapshot.service.message;actions.append(reason);
      }
    }
  }

  function hasJobLog(op) { return op.coordinator || op.id.startsWith('coordinator:'); }

  function clearDiagnosticPanels() {
    stagePoll?.stop();
    detailLogPoll?.stop();
    $('operation-checklist')?.remove();
    $('operation-log-panel')?.remove();
  }

  function selectView(view,op) {
    clearDiagnosticPanels();
    for(const tab of $('operation-tabs').children) {
      const current=tab.id==='operation-tab-'+view;
      tab.setAttribute('aria-selected',String(current));
      tab.tabIndex=current?0:-1;
      $(tab.getAttribute('aria-controls')).hidden=!current;
    }
    if(view==='stages') showChecklist(op);
    if(view==='log') showDetailLog(op,$('operation-log-source').value==='shared');
  }

  const tabs=$('operation-tabs');
  tabs.addEventListener('click',event=>{
    const tab=event.target.closest('[role=tab]');
    if(!tab || tab.getAttribute('aria-selected')==='true')return;
    selectView(tab.id.slice('operation-tab-'.length),currentOperation);
  });
  tabs.addEventListener('keydown',event=>{
    const visible=[...tabs.children].filter(tab=>!tab.hidden);
    const index=visible.indexOf(event.target);
    const next={ArrowRight:(index+1)%visible.length,ArrowLeft:(index+visible.length-1)%visible.length,Home:0,End:visible.length-1}[event.key];
    if(next===undefined)return;
    event.preventDefault();visible[next].focus();visible[next].click();
  });
  $('operation-log-source').addEventListener('change',()=>{
    showDetailLog(currentOperation,$('operation-log-source').value==='shared');
  });

  function open(id,trigger) {
    const op=snapshot.operations.find(item=>item.id===id);
    if(!op)return;
    const jobLog=hasJobLog(op);
    $('operation-tab-stages').hidden=!(op.coordinator && ['replication','auto'].includes(op.type) && !op.sourceCleanupOf);
    const sharedLabel='Shared '+(op.logType||op.type)+' log (includes other jobs)';
    $('operation-log-source').options[1].textContent=sharedLabel;
    $('operation-log-source').value=jobLog?'job':'shared';
    $('operation-log-choice').hidden=!jobLog;
    $('operation-shared-label').textContent=sharedLabel;
    $('operation-shared-label').hidden=jobLog;
    $('operation-log-download').hidden=!op.logDownloadUrl;
    if(op.logDownloadUrl)$('operation-log-download').href=op.logDownloadUrl;
    $('operation-action-message').textContent='';
    selectView('summary',op);
    detail(op);
    if(!$('operation-detail').open)ZfsasUI.open($('operation-detail'),trigger);
    else $('operation-tab-summary').focus();
    $('operation-detail').scrollTop=0;
  }
  function cancelMessage(op) {
    if(op.sourceCleanupOf)return 'Cancel the remaining source cleanup? Replication has completed. Snapshots already deleted cannot be restored.';
    if(op.type==='retirement')return 'Cancel this retirement operation? Automation will stay stopped. Snapshots already deleted cannot be restored.';
    if(op.type==='batch')return 'Cancel this batch and its pending operations? Completed results will remain available.';
    if(op.type==='replication' && op.manual && !op.scheduleId)return 'Cancel this manual replication run? Completed receiver snapshots will be preserved.';
    return 'Cancel this whole run? Its schedule will remain paused until Resume.';
  }
  async function perform(op,action) {
    if(busy)return;
    if(action==='review_recovery'){ZfsasRecovery.open(op.nativeId,op.scheduleId);return;}
    if(action==='cancel' && !window.confirm(cancelMessage(op)))return;
    if(action==='retry' && op.coordinator===true && !window.confirm('Retry this captured snapshot and destination? Any interrupted receive will be validated before resuming.'))return;
    if(action==='clear_failed' && op.recoveryRequired && !window.confirm('Clear this recovery record after reviewing the preserved snapshots? Clearing releases its cleanup protection; it does not verify or remove those snapshots.'))return;
    busy=true; $('operation-actions').querySelectorAll('button').forEach(button=>button.disabled=true);
    try {
      if(action==='dismiss_attention'||action==='restore_attention'){
        const data=await ZfsasRequests.request('operation-action',base+'attention-action.php',{action,operation_id:op.id,attention_token:op.attentionToken,review:failureHistory()?'failures':''});
        $('operation-action-message').textContent=data.message;
        return;
      }
      const coordinator=op.coordinator===true||op.type==='auto'||op.type==='batch';
      const data=await ZfsasRequests.request('operation-action',base+(coordinator?'coordinator-action.php':'send-queue-action.php'),coordinator?{action,run_id:op.nativeId}:{action,job_id:op.nativeId});
      $('operation-action-message').textContent=action==='cancel'?'Cancellation saved. Waiting for verified worker shutdown.':data.message||'Request accepted.';
    }catch(error){$('operation-action-message').textContent=error.message;}
    finally{busy=false;$('operation-actions').dataset.fingerprint='';poll.refresh();}
  }
  async function resumeSchedule(schedule,button) {
    button.disabled=true;
    try {await ZfsasRequests.request('resume',base+(schedule.type==='auto'?'coordinator-action.php':'send-queue-action.php'),{action:'resume',job_id:schedule.id});poll.refresh();}
    catch(error){ZfsasUI.notice(error.message,true);button.disabled=false;}
  }
  async function showDetailLog(op,shared=false,offset='latest') {
    detailLogPoll?.stop();detailLogPoll=null;
    let panel=$('operation-log-panel');
    if(panel && panel.dataset.scope!==(shared?'shared':'job')) { panel.remove();panel=null; }
    if(!panel){panel=document.createElement('section');panel.id='operation-log-panel';panel.innerHTML='<p class="operation-log-notice"></p><pre id="operation-detail-log"></pre><div class="toolbar operation-log-pages"></div>';$('operation-view-log').append(panel);}
    const output=$('operation-detail-log'),scope=shared?'shared':'job';
    if(panel.dataset.scope!==scope){output.dataset.loaded='';panel.dataset.scope=scope;}
    panel.dataset.state='loading';panel.querySelector('.operation-log-notice').textContent='Loading…';
    if(!output.dataset.loaded)output.textContent='Loading log…';
    const url=shared?base+'workspace-log.php?type='+encodeURIComponent(op.logType||op.type):base+'operation-detail.php?operation_id='+encodeURIComponent(op.id)+'&offset='+offset;
    const render=data=>{
      if(currentOperation?.id!==op.id || !$('operation-detail').open || !panel.isConnected)return false;
      const first=!output.dataset.loaded,bottom=output.scrollHeight-output.scrollTop-output.clientHeight<20,scroll=output.scrollTop,drawer=$('operation-detail'),drawerScroll=drawer.scrollTop;
      const text=shared?data.content:(data.entries||[]).map(e=>date(e.at)+' · '+phaseLabel(e.phase)+' · '+e.state+'\n'+[e.source,e.destination].filter(Boolean).join(' → ')+'\n'+e.message+(e.exitCode!==null&&e.exitCode!==undefined?' (exit '+e.exitCode+')':'')+(e.diagnostic?'\nZFS diagnostics:\n'+e.diagnostic:'')+(e.output?'\nWorker output:\n'+e.output:'')).join('\n\n');
      if(output.textContent!==text)output.textContent=text||'No log is available for this boot.';
      panel.dataset.state=text?'ready':'empty';output.dataset.loaded='1';output.scrollTop=first||bottom?output.scrollHeight:scroll;drawer.scrollTop=drawerScroll;
      panel.querySelector('.operation-log-notice').textContent=shared?'':data.historyNotice;
      const pages=panel.querySelector('.operation-log-pages'),paging=JSON.stringify([shared,data.previousOffset,data.nextOffset]);
      if(pages.dataset.paging!==paging){pages.dataset.paging=paging;pages.replaceChildren();
      for(const [label,next] of shared?[]:[['Older entries',data.previousOffset],['Newer entries',data.nextOffset]]){
        if(next===null||next===undefined)continue;
        const button=document.createElement('button');button.type='button';button.textContent=label;button.onclick=()=>showDetailLog(op,false,next);pages.append(button);
      }
      }
      return shared?snapshot?.operations.some(item=>item.id===op.id&&active(item)):!terminal.has(data.state||snapshot?.operations.find(item=>item.id===op.id)?.state);
    };
    detailLogPoll=ZfsasRequests.poll('detail-log',()=>ZfsasRequests.request('detail-log',url),render,{stopWhenIdle:true,onError:error=>panelError(panel,error,()=>showDetailLog(op,shared,offset),!!output.dataset.loaded)});
  }
  function panelError(panel,error,retry,loaded=false) {
    panel.dataset.state=error.retryable===false?'unavailable':'error';
    const notice=panel.querySelector('.operation-log-notice, [data-panel-status]');
    notice.textContent=(loaded?'Loaded content is stale. ':'')+error.message;
    if(!loaded)panel.querySelector('pre')?.replaceChildren();
    panel.querySelector('[data-retry]')?.remove();
    if(error.retryable!==false){const button=document.createElement('button');button.type='button';button.dataset.retry='1';button.textContent='Retry loading';button.onclick=()=>{button.remove();retry();};notice.after(button);}
  }
  function showChecklist(op) {
    stagePoll?.stop();
    let panel=$('operation-checklist');
    if(!panel){panel=document.createElement('section');panel.id='operation-checklist';panel.innerHTML='<p data-panel-status role="status">Loading stages…</p><div data-stages></div>';$('operation-view-stages').append(panel);}
    const url=base+'operation-detail.php?operation_id='+encodeURIComponent(op.id)+'&offset=0';
    const stateLabel=state=>({completed:'Completed',running:'Running',waiting:'Waiting',retry_scheduled:'Retry scheduled',failed:'Failed',canceled:'Canceled',not_reached:'Not reached',not_required:'Not required'}[state]||state);
    const icon=state=>({completed:'✓',failed:'!',running:'▶',canceled:'×',not_required:'—'}[state]||'○');
    async function datasets(stage,offset=0){
      if(document.hidden)return;stage.dataset.offset=String(offset);
      const mine=String(Number(stage.dataset.generation||0)+1);stage.dataset.generation=mine;
      const status=stage.querySelector('[data-panel-status]');status.textContent='Loading datasets…';
      try{
        const data=await ZfsasRequests.request('stage-'+stage.dataset.stage,url+'&stage='+stage.dataset.stage+'&stage_offset='+offset);
        if(document.hidden||!stage.open||currentOperation?.id!==op.id||!panel.isConnected||!$('operation-detail').open||stage.dataset.generation!==mine)return;
        const page=data.checklist?.page;if(!page)return;
        const rows=stage.querySelector('ul');rows.replaceChildren();
        for(const item of page.rows){const li=document.createElement('li');li.textContent=item.dataset+' · '+stateLabel(item.state)+' · '+item.attempts+' attempts'+(item.message?' — '+item.message:'');rows.append(li);}
        status.textContent=page.total?(offset+1)+'–'+(offset+page.rows.length)+' of '+page.total+' datasets':'No dataset work was recorded for this stage.';
        const pages=stage.querySelector('[data-pages]');const paging=JSON.stringify([page.previousOffset,page.nextOffset]);if(pages.dataset.paging===paging)return;pages.dataset.paging=paging;pages.replaceChildren();
        for(const [label,next] of [['Previous datasets',page.previousOffset],['Next datasets',page.nextOffset]])if(next!==null){const button=document.createElement('button');button.type='button';button.textContent=label;button.onclick=()=>datasets(stage,next);pages.append(button);}
      }catch(error){if(currentOperation?.id===op.id&&panel.isConnected&&stage.dataset.generation===mine)panelError(stage,error,()=>datasets(stage,offset),!!stage.querySelector('li'));}
    }
    stagePoll=ZfsasRequests.poll('operation-stages',()=>ZfsasRequests.request('operation-stages',url),data=>{
      if(currentOperation?.id!==op.id||!panel.isConnected||!$('operation-detail').open)return false;
      const checklist=data.checklist;panel.querySelector('[data-panel-status]').textContent=checklist?.available?'':checklist?.message||'Checklist unavailable for this older record. Recorded information remains in technical details and logs.';
      for(const item of checklist?.stages||[]){
        let stage=panel.querySelector('[data-stage="'+item.id+'"]');
        if(!stage){stage=document.createElement('details');stage.dataset.stage=item.id;stage.innerHTML='<summary></summary><p data-panel-status role="status"></p><ul class="source-review-list"></ul><div data-pages class="toolbar"></div>';panel.querySelector('[data-stages]').append(stage);stage.addEventListener('toggle',()=>{if(stage.open)datasets(stage);});stage.open=item.state==='failed';}
        const fingerprint=JSON.stringify(item);if(stage.open&&stage.dataset.fingerprint&&stage.dataset.fingerprint!==fingerprint)datasets(stage,Number(stage.dataset.offset||0));stage.dataset.fingerprint=fingerprint;
        stage.querySelector('summary').textContent=icon(item.state)+' '+item.label+' · '+stateLabel(item.state)+' · '+item.datasets+' datasets'+(Object.keys(item.counts).length>1?' ('+Object.entries(item.counts).map(([state,count])=>count+' '+stateLabel(state).toLowerCase()).join(', ')+')':'');
      }
      panel.dataset.loaded='1';return !terminal.has(data.state);
    },{stopWhenIdle:true,onError:error=>panelError(panel,error,()=>showChecklist(op),!!panel.dataset.loaded)});
  }
  $('operation-detail').addEventListener('close',clearDiagnosticPanels);
  window.addEventListener('snapsync:recovery-started',()=>poll.refresh());
  if($('activity-type')) {const params=new URLSearchParams(location.search);$('activity-type').value=params.get('type')||'';$('activity-state').value=params.get('state')||'';}
  const poll=ZfsasRequests.poll('workspace-summary',()=>ZfsasRequests.request('workspace-summary',base+'workspace-summary.php'+(failureHistory()?'?review=failures':'')),render);
  ['activity-type','activity-state'].forEach(id=>$(id)?.addEventListener('change',()=>{
    const url=new URL(location.href);url.searchParams.set(id==='activity-type'?'type':'state',$(id).value);history.replaceState(null,'',url);
    if(snapshot)rows();
    if(id==='activity-state')poll.refresh();
  }));
  $('activity-refresh')?.addEventListener('click',()=>poll.refresh());
  const logs=$('activity-logs');
  function startLogs(){logPoll?.stop();logPoll=null;if(!logs?.open)return;logPoll=ZfsasRequests.poll('activity-log',()=>ZfsasRequests.request('activity-log',base+'workspace-log.php?type='+encodeURIComponent($('activity-log-type').value)),data=>{const node=$('activity-log-output'), bottom=node.scrollHeight-node.scrollTop-node.clientHeight<20;node.textContent=data.content||'No log is available for this boot.';if(bottom)node.scrollTop=node.scrollHeight;return snapshot?.operations.some(active);});}
  logs?.addEventListener('toggle',startLogs);$('activity-log-type')?.addEventListener('change',startLogs);$('activity-log-refresh')?.addEventListener('click',()=>logPoll?.refresh());
})();
