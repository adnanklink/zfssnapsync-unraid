const {chromium}=require('/opt/zfsas-tests/node_modules/playwright-core');
const {execFileSync}=require('node:child_process');const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const plugin=path.resolve(__dirname,'../../source/usr/local/emhttp/plugins/zfs.snapsync');
(async()=>{
 const browser=await chromium.launch({executablePath:'/usr/bin/chromium',args:['--no-sandbox']});
 try{
  const page=await browser.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
  let dismissed=false,mutations=0,showRetirement=false;
  const logCursors=[];
  const op={id:'coordinator:failed',nativeId:'failed',coordinator:true,type:'replication',title:'Failed replication',state:'failed',recoveryRequired:true,createdAt:123,source:'tank/data',attentionToken:'a'.repeat(64),url:'?section=replication',logType:'replication'};
  const html=execFileSync('php',['-r','$_GET["section"]="overview";require $argv[1];',plugin+'/php/workspace.php'],{encoding:'utf8'});
  await page.route('http://attention.test/**',async route=>{
   const request=route.request(),url=new URL(request.url());
   if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html});
   if(url.searchParams.get('section')==='activity')return route.fulfill({contentType:'text/html',body:execFileSync('php',['-r','$_GET["section"]="activity";require $argv[1];',plugin+'/php/workspace.php'],{encoding:'utf8'})});
   if(/\.(js|css)$/.test(url.pathname))return route.fulfill({contentType:url.pathname.endsWith('.js')?'application/javascript':'text/css',body:fs.readFileSync(plugin+'/'+(url.pathname.endsWith('.js')?'js/':'css/')+path.basename(url.pathname),'utf8')});
   let data={ok:true};
   if(url.pathname.endsWith('workspace-summary.php'))data={ok:true,generatedAt:123,timezone:'UTC',sources:{configuration:{available:true}},schedules:[],pausedSchedules:[],operations:[{...op,attentionDismissed:dismissed,needsAttention:!dismissed,actions:[dismissed?'restore_attention':'dismiss_attention']}]};
   if(showRetirement && data.operations)data.operations.push(
     {...op,id:'coordinator:retire',nativeId:'retire',type:'retirement',title:'Dataset retirement',state:'running',
      actions:['cancel'],url:'/Settings/ZFSSnapSync?section=snapshots',logType:'coordinator'},
     {...op,id:'coordinator:past',nativeId:'past',type:'retirement',title:'Earlier retirement',actions:[],
      problem:{summary:'Failed to inspect',nextAction:'Review snapshots',diagnosticAvailable:true,diagnostic:'cannot open <example> & inspect'}});
   if(url.pathname.endsWith('operation-detail.php')){
    const cursor=url.searchParams.get('offset');logCursors.push(cursor);
    const older=cursor==='before-8';
    data={ok:true,state:'failed',entries:[{at:123,phase:'retirement_inspect',state:'failed',message:older?'First error':'Last error'}],
      previousOffset:older?null:'before-8',nextOffset:older?8:null,historyNotice:'Local log'};
   }
   if(url.searchParams.get('review')==='failures'){
    data.operations=[
      {...op,id:'coordinator:new',title:'New failure',needsAttention:true,actions:[]},
      {...op,id:'coordinator:old',title:'Older failure',needsAttention:true,actions:[]},
      {...op,id:'coordinator:resolved',title:'Recovered failure',recoveryRequired:false,failureResolved:true,needsAttention:false,actions:[]}
    ];
   }
   if(request.method()==='POST'){
    assert(url.pathname.endsWith('attention-action.php'),'Dismissal reached worker mutation endpoint');mutations++;
    const body=new URLSearchParams(request.postData());assert.equal(body.get('operation_id'),op.id);assert.equal(body.get('attention_token'),op.attentionToken);dismissed=body.get('action')==='dismiss_attention';data={ok:true,message:'History and recovery protections are preserved.'};
   }
   return route.fulfill({contentType:'text/plain',body:'ZFSAS_JSON_BEGIN'+JSON.stringify(data)+'ZFSAS_JSON_END'});
  });
  await page.goto('http://attention.test/');await page.waitForFunction(()=>document.getElementById('summary-attention').textContent==='1');
  await page.locator('.ui-attention-item').click();await page.getByRole('button',{name:'Dismiss from Needs attention',exact:true}).click();
  await page.waitForFunction(()=>document.getElementById('summary-attention').textContent==='0');
  assert.equal(await page.locator('.ui-attention-item').count(),0);assert.equal(await page.locator('tr[data-operation="coordinator:failed"]').count(),1);
  assert.match(await page.locator('#operation-body').textContent(),/Recovery requires review/);
  await page.getByRole('button',{name:'Restore to Needs attention',exact:true}).click();await page.waitForFunction(()=>document.getElementById('summary-attention').textContent==='1');
  await page.getByRole('button',{name:'Dismiss from Needs attention',exact:true}).click();await page.waitForFunction(()=>document.getElementById('summary-attention').textContent==='0');
  await page.reload();await page.waitForFunction(()=>document.getElementById('summary-attention').textContent==='0');
  assert.equal(await page.locator('tr[data-operation="coordinator:failed"]').count(),1);assert.equal(mutations,3);assert.deepEqual(errors,[]);
  await page.getByRole('link',{name:'Review failures'}).click();
  await page.locator('tr[data-operation="coordinator:new"] button').click();
  assert.equal(await page.locator('#operation-title').textContent(),'New failure');
  await page.getByRole('button',{name:'Next failure'}).click();
  assert.equal(await page.locator('#operation-title').textContent(),'Older failure');
  assert(await page.locator('#next-failure').isHidden());
  await page.getByRole('button',{name:'Close operation details'}).click();
  assert.equal(await page.locator('[data-operation="coordinator:resolved"]').count(),0);
  await page.selectOption('#activity-state','reviewed');
  await page.locator('[data-operation="coordinator:resolved"] button').click();
  assert.match(await page.locator('#operation-body').textContent(),/Resolved by recovery/);
  assert.equal(await page.getByRole('button',{name:'Review recovery',exact:true}).count(),0);
  await page.getByRole('button',{name:'Close operation details'}).click();
  showRetirement=true;
  await page.selectOption('#activity-state','');
  await page.selectOption('#activity-type','retirement');
  await page.locator('[data-operation="coordinator:retire"] button').click();
  assert.equal(await page.locator('tr[data-operation]').count(),2);
  assert.doesNotMatch(await page.locator('#operation-body').textContent(),/another transfer/);
  assert.equal(await page.locator('#operation-metadata a').getAttribute('href'),'/Settings/ZFSSnapSync?section=snapshots');
  let warning;
  page.once('dialog',async dialog=>{warning=dialog.message();await dialog.dismiss();});
  await page.getByRole('button',{name:'Cancel run',exact:true}).click();
  assert.match(warning,/retirement.*stay stopped.*cannot be restored/);
  await page.getByRole('button',{name:'Close operation details'}).click();
  await page.locator('[data-operation="coordinator:past"] button').click();
  await page.locator('[data-technical] > summary').click();
  await page.locator('[data-section="error"] summary').click();
  assert.equal(await page.locator('[data-section="error"] pre').innerText(),'cannot open <example> & inspect');
  await page.getByRole('tab',{name:'Log',exact:true}).click();
  await page.getByRole('button',{name:'Older entries'}).click();
  await page.getByRole('button',{name:'Newer entries'}).waitFor();
  assert.match(await page.locator('#operation-detail-log').innerText(),/First error/);
  await page.getByRole('button',{name:'Newer entries'}).click();
  await page.getByRole('button',{name:'Older entries'}).waitFor();
  assert.match(await page.locator('#operation-detail-log').innerText(),/Last error/);
  assert.deepEqual(logCursors,['latest','before-8','8']);
  assert.deepEqual(errors,[]);
  assert.equal(mutations,3,'Reviewing the queue submitted work');
  console.log('PASS: retirement filtering, safe cancellation prompt, escaped diagnostics and log cursors in Chromium');
  console.log('PASS: Chromium dismiss/restore, attention counts, retained history/recovery and dismissal across reload');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
