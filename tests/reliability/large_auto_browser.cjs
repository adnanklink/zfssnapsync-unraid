// Browser sends its real save request to PHP with the standard input variable limit.
const {chromium}=require('/opt/zfsas-tests/node_modules/playwright-core');
const {spawn}=require('node:child_process');
const fs=require('node:fs'),assert=require('node:assert/strict');
const dir='/boot/config/plugins/zfs.snapsync';
if(!fs.existsSync('/.dockerenv'))process.exit(77);
fs.mkdirSync(dir,{recursive:true});
fs.writeFileSync('/tmp/auto-router.php',[
 '<?php','$GLOBALS["csrf_token"]="fixture";',
 'if(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/"){require "/usr/local/emhttp/plugins/zfs.snapsync/php/workspace.php";return;}',
 'return false;'
].join('\n'));
const server=spawn('php',['-d','max_input_vars=1000','-S','127.0.0.1:8777','-t','/usr/local/emhttp','/tmp/auto-router.php'],{stdio:['ignore','ignore','pipe']});
let errors='';server.stderr.on('data',b=>{errors+=b;});
(async()=>{
 const browser=await chromium.launch({executablePath:'/usr/bin/chromium',args:['--no-sandbox']});
 try{
  for(const count of [550,1100]){
   fs.writeFileSync(dir+'/zfs_snapsync.conf','DATASETS=""\nPREFIX="auto-"\n');
   const page=await browser.newPage();
   const datasets=Array.from({length:count},(_,i)=>({dataset:'tank/data'+i,pool:'tank',sendDestination:false}));
   await page.route('**/dataset-inventory.php',r=>r.fulfill({json:{ok:true,datasets}}));
   await page.goto('http://127.0.0.1:8777/?section=automation');
   await page.getByRole('button',{name:'Set up automatic snapshots'}).click();
   await page.waitForFunction(n=>document.querySelectorAll('.zfsas-dataset-checkbox').length===n,count);
   assert.match(await page.locator('.zfsas-threshold-input').first().getAttribute('aria-label'),/tank\/data0.*K, M, G or T/);
   const first=page.locator('.zfsas-dataset-checkbox').first();
   await first.focus();await first.press('Space');assert(await first.isChecked());
   if(count>1000)await page.evaluate(()=>{
    for(const node of document.querySelectorAll('.zfsas-dataset-checkbox'))node.checked=true;
    document.querySelector('.zfsas-dataset-checkbox').dispatchEvent(new Event('change',{bubbles:true}));
   });
   const expected=count>1000?count:1;
   const response=page.waitForResponse(r=>r.url().endsWith('/save-settings.php') && r.request().postData()?.includes('dataset_selection='));
   await page.locator('#zfsas_settings_form').evaluate(form=>form.requestSubmit());
   const saved=await response,fields=new URLSearchParams(saved.request().postData());
   assert(fields.size<40 && fields.has('config_revision'));
   assert.equal(JSON.parse(fields.get('dataset_selection')).count,expected);
   assert.match(await saved.text(),/"saved"\s*:\s*true/);
   const csv=fs.readFileSync(dir+'/zfs_snapsync.conf','utf8').match(/^DATASETS="(.*)"$/m)[1];
   assert.equal(csv.split(',').length,expected);
   await page.close();
  }
  fs.writeFileSync(dir+'/zfs_snapsync.conf','DATASETS="tank/data:1G,tank/other:2G"\nPREFIX="auto-"\n');
  fs.writeFileSync(dir+'/zfs_send.conf','SEND_JOBS="aaaaaaaaaaaa|pool/source|tank/data|1d|0G|1|local"\n');
  const page=await browser.newPage();
  await page.route('**/dataset-inventory.php',r=>r.fulfill({json:{ok:true,datasets:[]}}));
  await page.goto('http://127.0.0.1:8777/?section=automation');
  const conflict=page.locator('input[aria-label="Select tank/data"]');
  assert(await conflict.isChecked() && await conflict.isEnabled());
  const save=async()=>{
   const response=page.waitForResponse(r=>r.url().endsWith('/save-settings.php') && r.request().postData()?.includes('dataset_selection='));
   await page.locator('#zfsas_settings_form').evaluate(form=>form.requestSubmit());
   return (await response).text();
  };
  assert.match(await save(),/conflicts with a local replication receiver/);
  assert.match(fs.readFileSync(dir+'/zfs_snapsync.conf','utf8'),/tank\/data:1G,tank\/other:2G/);
  await conflict.evaluate(box=>box.click());
  assert.match(await save(),/"saved"\s*:\s*true/);
  assert.match(fs.readFileSync(dir+'/zfs_snapsync.conf','utf8'),/DATASETS="tank\/other:2G"/);
  await page.close();
  assert.doesNotMatch(errors,/Input variables exceeded|Fatal error|PHP Warning/);
  console.log('PASS: Chromium through PHP HTTP with 550 and 1100 rows, keyboard, labels and exact saved selections');
 }finally{await browser.close();server.kill();}
})().catch(e=>{console.error(e,errors.slice(-1000));server.kill();process.exitCode=1;});
