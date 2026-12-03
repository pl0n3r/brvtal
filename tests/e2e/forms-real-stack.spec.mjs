// Executed by the isolated shell, never as an intercepted Playwright fixture.
import {test} from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import http from 'node:http';
import {createHash,createHmac,randomBytes} from 'node:crypto';
import {execFileSync,spawnSync} from 'node:child_process';
import {readFileSync,readdirSync,writeFileSync,renameSync} from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

const check=(ok,label)=>assert.ok(ok,label);
const pause=ms=>new Promise(resolve=>setTimeout(resolve,ms));
const origin='https://127.0.0.1:4444';
const attack='<img src=x onerror="window.formsXss=true"> synthetic message';
const fields={name:'Synthetic Visitor',email:'visitor@example.invalid',subject:'Synthetic subject',message:attack};
const db=sql=>execFileSync('mariadb',['--no-defaults','-h127.0.0.1','-ufixture','-pfixture',
  '--batch','--skip-column-names',process.env.DB_NAME,'-e',sql],{encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
const counts=()=>db('SELECT (SELECT COUNT(*) FROM form_entries),(SELECT COUNT(*) FROM form_notification_intents),(SELECT COUNT(*) FROM ticket_mail_outbox),(SELECT COUNT(*) FROM ticket_mail_history)');
const worker=()=>{
  const p=spawnSync('php',['/fixture/worker.php'],{encoding:'utf8',timeout:10000});
  check(!p.error && [0,1].includes(p.status) && !p.stderr,'worker subprocess');
  const result=JSON.parse(p.stdout);
  check(result.exit_code===p.status && !p.stdout.includes('@'),'sanitized worker output');
  return result;
};

async function adminCall(page,path,body){
  return page.evaluate(async ({path,body})=>{
    const headers={};
    if(body!==undefined){
      const session=await fetch('/api/index.php/auth');
      headers['X-CSRF-Token']=(await session.json()).csrf;
      headers['Content-Type']='application/json';
    }
    const r=await fetch(path,{method:body===undefined?'GET':'POST',headers,
      body:body===undefined?undefined:JSON.stringify(body)});
    const type=r.headers.get('content-type')||'';
    return {status:r.status,data:type.includes('json')?await r.json():await r.text(),
      attachment:r.headers.get('content-disposition')};
  },{path,body});
}
const cmsReceipt='FORMS_CMS_RECEIPT: published v1/v2, historical inbox, rollback, permissions, export and delivery verified';
const cmsValues=['=synthetic formula','Synthetic second answer'];
async function captureCms(page,stage,root){
  for(const width of [390,1440]){
    await page.setViewportSize({width,height:900});
    check(await root.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'CMS responsive form');
    await page.screenshot({path:'/evidence/'+stage+'-'+width+'.png',fullPage:true,animations:'disabled'});
  }
}
async function fillCms(page,version,value){
  const root=page.locator('[data-form-ref="active"]');
  await root.locator('form').waitFor();
  check(await root.evaluate(el=>JSON.parse(el.dataset.publicForm).version)===version,'real published version');
  await root.getByLabel(version===1?'Mensaje original':'Mensaje actualizado',{exact:false}).fill(value);
  await root.getByLabel('Acepto aviso',{exact:false}).check();
  await root.getByRole('button',{name:'Cargar desafío',exact:true}).click();
  await root.getByRole('button',{name:'Renovar desafío',exact:true}).waitFor();
  const question=root.locator('form > label');
  const m=/^(\d+) \+ (\d+) = \?$/.exec((await question.textContent()).trim());
  check(m,'signed generic challenge');
  await root.getByLabel(m[0],{exact:true}).fill(String(Number(m[1])+Number(m[2])));
  await pause(2200);
  return root;
}
function postHeaders(req){
  const h=req.headers();
  check(/^[a-f0-9]{32}$/.test(h['idempotency-key'])&&h['x-form-captcha-token'],'generic browser intent');
  return {'Origin':origin,'Idempotency-Key':h['idempotency-key'],'X-Form-Captcha-Token':h['x-form-captcha-token'],
    'X-Form-Captcha-Answer':h['x-form-captcha-answer'],'X-Form-Honeypot':h['x-form-honeypot']||''};
}
async function submitCms(page,root,path,request,race){
  const captured=page.waitForRequest(r=>r.url()===origin+path&&r.method()==='POST');
  const response=page.waitForResponse(r=>r.url()===origin+path&&r.request().method()==='POST');
  const click=root.getByRole('button',{name:'Enviar formulario',exact:true}).click();
  const req=await captured, headers=postHeaders(req), body=req.postDataJSON();
  if(race){
    const duplicate=await request(path,body,headers);
    check(duplicate.status===200&&duplicate.body.message==='FORM_RECEIVED','generic concurrent duplicate');
  }
  const res=await response;await click;
  check(res.status()===200&&(await res.json()).message==='FORM_RECEIVED','generic confirmed response');
  await root.getByText('Formulario recibido. Gracias.',{exact:true}).waitFor();
  return {headers,body};
}
function cmsIdentity(form,id,version,key){
  const digest=createHash('sha256').update('forms:'+id+':'+key).digest('hex');
  const row=db("SELECT LOWER(HEX(e.entry_id)) FROM form_entries e JOIN form_definition_versions v ON v.form_key=e.form_key AND v.version_number=e.version_number AND v.definition_sha256=e.definition_sha256 WHERE e.form_key='"+form+"' AND e.version_number="+version+" AND e.idempotency_digest=UNHEX('"+digest+"')");
  check(/^[a-f0-9]{32}$/.test(row),'browser key, version and DB definition identity');
  check(db("SELECT CONCAT(action_key,':',state) FROM form_notification_intents WHERE entry_id=UNHEX('"+row+"')")==='form_entry_received:pending','matching durable generic intent');
  return row;
}
async function deliverCms(form,id,request){
  const relation='form:'+form+':'+id;
  const where=" WHERE o.related_ref='"+relation+"'";
  const join=' FROM ticket_mail_outbox o JOIN ticket_mail_history h ON h.outbox_id=o.id AND h.message_key=o.message_key';
  const failed=worker();
  check(failed.output.forms==='enqueued'&&failed.output.state==='retry','generic provider outage');
  check(db("SELECT CONCAT(o.state,':',h.delivery_state)"+join+where)==='retry:queued','same generic outbox and history during retry');
  check(worker().output.state==='idle','generic retry not premature');
  db("UPDATE ticket_mail_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE related_ref='"+relation+"'");
  const accepted=worker();
  check(accepted.exit_code===0&&accepted.output.state==='accepted','generic delivery accepted');
  const provider=db('SELECT h.resend_email_id'+join+where);
  check(/^forms-fixture-[a-f0-9]{64}$/.test(provider)&&db('SELECT h.delivery_state'+join+where)==='accepted','same accepted history');
  const mails=readFileSync('/fixture/mail.jsonl','utf8').trim().split('\n').map(JSON.parse).filter(m=>m.key.includes(id));
  check(mails.length===2&&JSON.stringify(mails[0])===JSON.stringify(mails[1]),'generic retry same snapshot and key');
  check(mails[0].payload.to[0]==='forms@brvtal.invalid'&&mails[0].payload.html.includes('module=forms'),'generic internal notification');
  for(const value of cmsValues)check(!JSON.stringify(mails).includes(value),'no submitted value in generic mail');
  const at=Math.floor(Date.now()/1000),eventId='forms-fixture-'+id;
  const event={type:'email.delivered',created_at:new Date(at*1000).toISOString(),data:{email_id:provider}};
  const signature='v1,'+createHmac('sha256',Buffer.alloc(32,115)).update(eventId+'.'+at+'.'+JSON.stringify(event)).digest('base64');
  const headers={'svix-id':eventId,'svix-timestamp':String(at),'svix-signature':signature};
  for(let i=0;i<2;i++)check((await request('/api/ticketing/webhook-resend.php',event,headers)).status===200,'generic signed delivery webhook');
  check(db('SELECT h.delivery_state'+join+where)==='delivered'&&db("SELECT COUNT(*) FROM ticket_mail_provider_events WHERE webhook_id='"+eventId+"'")==='1','generic delivered deduplicated');
  check(db("SELECT state FROM form_notification_intents WHERE entry_id=UNHEX('"+id+"')")==='enqueued','durable generic handoff');
}
async function cmsFlow(browser,admin,nonOwner,request,armRace,wasReleased){
  console.log('FORMS_PHASE CMS definitions and page');
  const definitions='/api/admin-form-definitions.php', inbox='/api/admin-forms.php';
  const write=async body=>{const r=await adminCall(admin,definitions,body);check(r.status===200&&r.data.ok,'definition write');return r.data.data;};
  const privacy={notice_version:'fixture-v1',notice_text:'Aviso sintético v1',purpose_key:'fixture',retention_policy_key:'fixture'};
  const draft={title:'Formulario CMS v1',fields:[
    {id:'message',order:0,label:'Mensaje original',type:'text',required:true,max_length:100},
    {id:'consent_ok',order:1,label:'Acepto aviso',type:'consent',required:true,purpose:'privacy',notice_version:'fixture-v1'}],
    privacy,delivery:{actions:['form_entry_received']}};
  const create={action:'create',slug:'fixture-cms',draft};
  check((await adminCall(nonOwner,definitions,create)).status===403,'staff definition denied');
  check((await adminCall(admin,definitions,{...create,draft:{...draft,title:attack}})).status===422,'definition XSS denied');
  let row=await write(create);
  const form=row.form_key,id=row.public_id;
  check(/^f_[a-f0-9]{32}$/.test(form)&&/^[a-f0-9]{32}$/.test(id)&&row.state==='draft','generated definition identity');
  row=await write({action:'publish',form_key:form,revision:row.revision});
  check(row.published_version_number===1&&row.state==='active','publish v1');
  const approve=version=>{
    const policy={version_number:version,notice_version:'fixture-v'+version,purpose_key:'fixture',retention_policy_key:'fixture',retention_days:2};
    writeFileSync('/fixture/approvals.next',JSON.stringify({[id]:policy}),{mode:0o600});
    renameSync('/fixture/approvals.next','/fixture/approvals.json');
  };
  db("INSERT INTO settings(setting_key,setting_value,is_json) VALUES ('indexnow','{\"enabled\":false}',1) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_json=1");
  const pageWrite=await adminCall(admin,'/api/index.php/pages',{title:'Fixture CMS real',slug:'fixture-cms-real',locale:'es',status:'published',
    content_json:JSON.stringify({blocks:[{type:'heading',content:'Before CMS'},{type:'form_ref',public_id:id},{type:'text',content:'After CMS'}]})});
  check(pageWrite.status===201&&Number(pageWrite.data.id)>0,'published CMS through actual API');
  const location=origin+'/index.php?type=pages&slug=fixture-cms-real';
  const context=await browser.newContext({viewport:{width:390,height:900}});
  await context.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
  const page=await context.newPage();
  await page.goto(location,{waitUntil:'domcontentloaded'});
  await page.locator('[data-form-ref="preview"]').waitFor();
  check(await page.locator('[data-form-ref] form').count()===0,'unapproved publication remains inert');
  approve(1);
  await page.reload({waitUntil:'domcontentloaded'});
  const path=version=>'/api/forms.php?public_id='+id+'&version='+version;
  const root=await fillCms(page,1,cmsValues[0]);
  await captureCms(page,'cms-v1',root);
  armRace(path(1));
  const first=await submitCms(page,root,path(1),request,true);
  check(wasReleased()&&counts()==='2\t2\t1\t1','one generic entry despite simultaneous posts');
  const one=cmsIdentity(form,id,1,first.headers['Idempotency-Key']);
  const hash=db("SELECT LOWER(HEX(definition_sha256)) FROM form_definition_versions WHERE form_key='"+form+"' AND version_number=1");
  check((await request(path(1),{...first.body,message:attack},first.headers)).status===422,'generic payload XSS rejected server-side');
  const failKey=randomBytes(16).toString('hex');
  const challenge=await request(path(1),undefined,{'Origin':origin,'Idempotency-Key':failKey});
  check(challenge.status===200,'new real challenge for rollback');
  const m=/^(\d+) \+ (\d+) = \?$/.exec(challenge.body.data.question);
  check(m,'rollback challenge syntax');await pause(2200);
  db("CREATE TRIGGER fixture_cms_fail BEFORE INSERT ON form_notification_intents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'");
  try{
    const failure=await request(path(1),first.body,{'Origin':origin,'Idempotency-Key':failKey,
      'X-Form-Captcha-Token':challenge.body.data.captcha_token,'X-Form-Captcha-Answer':String(Number(m[1])+Number(m[2]))});
    check(failure.status===503&&failure.body.ok===false&&counts()==='2\t2\t1\t1','generic DB rollback with no confirmation');
  }finally{db('DROP TRIGGER fixture_cms_fail');}
  await deliverCms(form,one,request);
  check(counts()==='2\t2\t2\t2','v1 durable identity counts');
  console.log('FORMS_PHASE CMS historical version conflict');
  await page.reload({waitUntil:'domcontentloaded'});
  const stale=await fillCms(page,1,'Stale synthetic answer');
  const secondDraft={...draft,title:'Formulario CMS v2',privacy:{...privacy,notice_version:'fixture-v2',notice_text:'Aviso sintético v2'},
    fields:[{...draft.fields[0],label:'Mensaje actualizado'},{...draft.fields[1],notice_version:'fixture-v2'}]};
  row=await write({action:'save',form_key:form,revision:row.revision,slug:row.slug,draft:secondDraft});
  row=await write({action:'publish',form_key:form,revision:row.revision});
  check(row.published_version_number===2,'publish v2');
  approve(2);
  const conflict=page.waitForResponse(r=>r.url()===origin+path(1)&&r.request().method()==='POST');
  await stale.getByRole('button',{name:'Enviar formulario',exact:true}).click();
  const denied=await conflict;
  check(denied.status()===409&&(await denied.json()).error==='FORM_VERSION_CONFLICT','stale v1 submit conflict');
  await stale.getByRole('heading',{name:'Formulario CMS v2',exact:true}).waitFor();
  check(!await stale.getByLabel('Acepto aviso',{exact:false}).isChecked()&&counts()==='2\t2\t2\t2','fresh consent, no stale capture');
  const next=await fillCms(page,2,cmsValues[1]);await captureCms(page,'cms-v2',next);
  const second=await submitCms(page,next,path(2),request,false);
  const two=cmsIdentity(form,id,2,second.headers['Idempotency-Key']);
  check(one!==two&&db("SELECT LOWER(HEX(definition_sha256)) FROM form_definition_versions WHERE form_key='"+form+"' AND version_number=1")===hash,'immutable v1 definition');
  await deliverCms(form,two,request);
  console.log('FORMS_PHASE CMS historical inbox and export');
  const detail=entry=>inbox+'?view=detail&form_key='+form+'&entry_id='+entry;
  check((await request(detail(one))).status===401&&(await adminCall(nonOwner,detail(one))).status===403,'generic direct access denied');
  check((await adminCall(admin,inbox+'?view=detail&form_key=contact&entry_id='+one)).status===404,'wrong form scope denied');
  for(const [entry,version,label,value] of [[one,1,'Mensaje original',cmsValues[0]],[two,2,'Mensaje actualizado',cmsValues[1]]]){
    const r=await adminCall(admin,detail(entry));
    check(r.status===200&&Number(r.data.data.version_number)===version&&r.data.data.fields[0].label===label
      &&r.data.data.fields[0].value===value&&r.data.data.notifications[0].state==='enqueued','historical projection exact');
  }
  const transition={action:'transition',form_key:form,entry_id:one,expected_revision:0,state:'in_progress'};
  check((await adminCall(nonOwner,inbox,transition)).status===403,'staff management denied');
  check((await adminCall(admin,inbox,transition)).status===200&&(await adminCall(admin,inbox,transition)).status===409,'audited state and stale revision');
  check((await adminCall(admin,inbox,{action:'note',form_key:form,entry_id:one,expected_revision:1,note:attack})).status===200,'synthetic note');
  check(db("SELECT COUNT(*) FROM form_entry_management m JOIN admins a ON a.id=m.actor_admin_id WHERE m.entry_id=UNHEX('"+one+"') AND a.staff_role='superadmin'")==='2','management audit actor');
  const exportBody={action:'export',form_key:form};
  check((await adminCall(nonOwner,inbox,exportBody)).status===403,'staff export denied');
  const csv=await adminCall(admin,inbox,exportBody);
  check(csv.status===200&&csv.attachment==='attachment; filename="forms-responses.csv"'&&
    [one,two,'Mensaje original','Mensaje actualizado',"'"+cmsValues[0],cmsValues[1]].every(s=>csv.data.includes(s))&&!csv.data.includes(attack),'authorized historical CSV and formula neutralization');
  await admin.goto(origin+'/discadmin/?module=forms',{waitUntil:'domcontentloaded'});
  await admin.getByRole('button',{name:'Ver respuestas de '+form,exact:true}).click({timeout:15000});
  await admin.getByRole('button',{name:'Ver respuesta '+one,exact:true}).click();
  await admin.getByRole('heading',{name:'Detalle de respuesta'}).waitFor();
  const managed=await adminCall(admin,detail(one));
  check(managed.status===200&&managed.data.data.management_enabled===true
    &&managed.data.data.revision===2&&managed.data.data.notes.length===1
    &&managed.data.data.notes[0].note_text===attack,'historical management API snapshot');
  const workspace=admin.locator('[data-admin-module="forms"]');
  // Wait for the actual workspace render, not merely its initial heading.
  for(const [value,label] of [['Mensaje original','historical label'],[cmsValues[0],'historical value'],[attack,'historical note']]){
    try{await workspace.getByText(value,{exact:true}).waitFor({state:'visible',timeout:5000});}
    catch{
      console.log('FORMS_PHASE UI '+label+' revision type '+typeof managed.data.data.revision);
      throw new Error(label+' not visible');
    }
  }
  check(await admin.evaluate(()=>window.formsXss!==true),'historical UI XSS not executed');
  await captureCms(admin,'cms-history',workspace);
  row=await write({action:'disable',form_key:form,revision:row.revision});
  check(row.state==='disabled','disable through definition API');
  await page.reload({waitUntil:'domcontentloaded'});
  await page.locator('[data-form-ref="unavailable"]').waitFor();
  check(await page.locator('[data-form-ref] form').count()===0&&(await request(path(2),undefined,{'Origin':origin,'Idempotency-Key':randomBytes(16).toString('hex')})).status===409,'disabled page and API fail closed');
  check((await adminCall(admin,detail(one))).status===200&&counts()==='3\t3\t3\t3','historical retained without extra captures');
  check(db("SELECT COUNT(*) FROM admin_activity_log a JOIN admins u ON a.admin_id=u.id WHERE a.resource='form_definitions' AND u.staff_role='superadmin' AND a.action IN ('form_create','form_save','form_publish','form_disable') AND a.before_json IS NULL AND a.after_json IS NULL")==='5','minimal definition audit');
  const logs=readFileSync('/fixture/php.log','utf8')+readdirSync('storage/logs',{withFileTypes:true}).filter(f=>f.isFile()).map(f=>readFileSync('storage/logs/'+f.name,'utf8')).join('');
  for(const value of [...cmsValues,attack,'Stale synthetic answer'])check(!logs.includes(value),'no generic values in logs');
  await context.close();
  console.log(cmsReceipt);
}

async function run(){
  const rsvp=process.env.BRVTAL_FORMS_RSVP_ONLY==='1';
  check(process.env.BRVTAL_FORMS_ISOLATED==='1' && (rsvp?/^brvtal_test_forms_submit_[a-f0-9]{8}$/:/^brvtal_test_forms_[a-f0-9]{12}$/).test(process.env.DB_NAME),'isolated namespace');
  const ca=readFileSync('/fixture/ca.pem');
  const forward=(req,res)=>{
    const upstream=http.request({host:'127.0.0.1',port:8080,path:req.url,method:req.method,
      headers:{...req.headers,host:req.url.startsWith('/api/forms.php?')?new URL(origin).host:'localhost','x-fixture-tls':'1'}},reply=>{
      res.writeHead(reply.statusCode,reply.headers);reply.pipe(res);
    });
    upstream.on('error',()=>{res.writeHead(502);res.end('{}');});
    req.pipe(upstream);
  };
  let race=[],timer,armed=true,released=false,raceTarget='/api/contact.php';
  const proxy=https.createServer({key:readFileSync('/fixture/server.key'),cert:readFileSync('/fixture/server.pem')},(req,res)=>{
    if(armed && req.method==='POST' && req.url===raceTarget){
      race.push([req,res]);
      if(race.length===1) timer=setTimeout(()=>{armed=false;for(const [q,s] of race){q.resume();s.destroy();}race=[];},10000);
      if(race.length===2){clearTimeout(timer);armed=false;released=true;for(const pair of race) forward(...pair);race=[];}
      return;
    }
    forward(req,res);
  });
  await new Promise(resolve=>proxy.listen(4444,'127.0.0.1',resolve));
  const request=(path,body,headers={})=>new Promise((resolve,reject)=>{
    const data=body===undefined?undefined:JSON.stringify(body);
    const req=https.request(origin+path,{ca,method:data===undefined?'GET':'POST',
      headers:{...headers,...(data===undefined?{}:{'Content-Type':'application/json','Content-Length':Buffer.byteLength(data)})}},res=>{
      let raw='';res.setEncoding('utf8');res.on('data',part=>raw+=part);
      res.on('end',()=>{try{resolve({status:res.statusCode,body:JSON.parse(raw),headers:res.headers});}catch{reject(new Error('non JSON response'));}});
    });
    req.setTimeout(12000,()=>req.destroy());req.on('error',reject);req.end(data);
  });
  let browser;
  try{
    console.log('FORMS_PHASE startup');
    let ready=false;
    for(let i=0;i<40&&!ready;i++){try{ready=(await request('/api/contact.php')).status===200;}catch{}if(!ready)await pause(250);}
    check(ready,'HTTP readiness');
    const {chromium}=createRequire(import.meta.url)('/opt/forms-browser/node_modules/playwright-core');
    browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--disable-dev-shm-usage','--disable-background-networking']});
    if(rsvp){
      const {rsvpFlow}=await import('./public-event-rsvp.spec.mjs');
      await rsvpFlow(browser,adminCall,db,origin);return;
    }
    const context=await browser.newContext({viewport:{width:390,height:900}});
    // No response fixtures: only prevent external browser resource requests. Docker also has no external interface.
    await context.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    const page=await context.newPage();
    console.log('FORMS_PHASE contact');
    await page.goto(origin+'/contact',{waitUntil:'domcontentloaded'});
    const question=page.locator('[data-contact-captcha-question]');
    await question.waitFor({state:'visible'});
    const token=page.locator('[data-contact-captcha-token]');
    await page.waitForFunction(()=>!!document.querySelector('[data-contact-captcha-token]')?.value);
    const match=/^(\d+) \+ (\d+) = \?$/.exec((await question.textContent()).trim());
    check(match,'real signed challenge');
    const answer=String(Number(match[1])+Number(match[2]));
    for(const [key,value] of Object.entries(fields)) await page.locator('#brvtalContactForm [name="'+key+'"]').fill(value);
    await page.locator('[name="captcha_answer"]').fill(answer);
    await pause(2200);
    const captured=page.waitForRequest(r=>r.url()===origin+'/api/contact.php'&&r.method()==='POST');
    const response=page.waitForResponse(r=>r.url()===origin+'/api/contact.php'&&r.request().method()==='POST');
    const click=page.locator('#brvtalContactForm [type="submit"]').click();
    const initial=await captured, body=initial.postDataJSON(), key=initial.headers()['idempotency-key'];
    check(/^[a-f0-9]{32}$/.test(key)&&body.captcha_token===await token.inputValue(),'real browser intent');
    const duplicate=await request('/api/contact.php',body,{'Idempotency-Key':key});
    const first=await response;await click;
    check(released&&first.status()===200&&(await first.json()).message==='MESSAGE_RECEIVED'&&duplicate.status===200&&duplicate.body.message==='MESSAGE_RECEIVED','concurrent confirmed submit');
    await page.locator('[data-contact-status][data-state="success"]').waitFor();
    check(counts()==='1\t1\t0\t0','single durable entry and intent before worker');
    const id=db('SELECT LOWER(HEX(entry_id)) FROM form_entries');
    const digest=createHash('sha256').update('contact:'+key).digest('hex');
    check(/^[a-f0-9]{32}$/.test(id)&&db('SELECT LOWER(HEX(idempotency_digest)) FROM form_entries')===digest,'identity from browser key');
    check(db('SELECT CONCAT(action_key,":",state) FROM form_notification_intents')==='contact_notify_bridge:pending','bridge intent pending');
    for(const width of [390,1440]){await page.setViewportSize({width,height:900});await page.screenshot({path:'/evidence/contact-'+width+'.png',fullPage:true});}
    console.log('FORMS_PHASE negative contact');
    check((await request('/api/contact.php',body,{'Idempotency-Key':key})).body.message==='MESSAGE_RECEIVED','replay confirmed');
    const rejected=await request('/api/contact.php',{...body,website:'bot'},{'Idempotency-Key':randomBytes(16).toString('hex')});
    check(rejected.status===422&&rejected.body.ok===false,'honeypot rejected');
    db("CREATE TRIGGER fixture_fail BEFORE INSERT ON form_notification_intents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'");
    const failure=await request('/api/contact.php',body,{'Idempotency-Key':randomBytes(16).toString('hex')});
    db('DROP TRIGGER fixture_fail');
    check(failure.status===503&&failure.body.ok===false&&counts()==='1\t1\t0\t0','DB failure never confirms and rolls back');
    const limited=await request('/api/contact.php',body,{'Idempotency-Key':key});
    check(limited.status===429&&Number(limited.headers['retry-after'])>0&&counts()==='1\t1\t0\t0','rate limit');
    console.log('FORMS_PHASE authorization and inbox');
    const detail='/api/admin-forms.php?view=detail&form_key=contact&entry_id='+id;
    check((await request(detail)).status===401,'anonymous denied');
    const staff=await browser.newContext();
    await staff.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    const login=async(ctx,role)=>{
      const p=await ctx.newPage();await p.goto(origin+'/discadmin/',{waitUntil:'domcontentloaded'});
      const success=await p.evaluate(async role=>{const r=await fetch('/api/index.php/auth',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({email:role+'@example.invalid',password:'Forms synthetic password!'})});return r.ok&&(await r.json()).ok===true;},role);
      check(success,'real admin login '+role);return p;
    };
    const nonOwner=await login(staff,'staff');
    check(await nonOwner.evaluate(async path=>(await fetch(path)).status,detail)===403,'non-owner direct denied');
    const admin=await login(context,'owner');
    const openDetail=async()=>{
      await admin.goto(origin+'/discadmin/?module=forms',{waitUntil:'domcontentloaded'});
      await admin.getByRole('button',{name:'Ver respuestas de contact',exact:true}).click({timeout:15000});
      await admin.getByRole('button',{name:'Ver respuesta '+id,exact:true}).click();
      await admin.getByRole('heading',{name:'Detalle de respuesta'}).waitFor();
      check(await admin.getByText(attack,{exact:true}).isVisible() && await admin.evaluate(()=>window.formsXss!==true),'safe text projection');
    };
    await openDetail();
    check(await admin.getByText(/^Pendiente ·/).isVisible(),'pending visible');
    console.log('FORMS_PHASE worker outage and recovery');
    const failed=worker();
    check(failed.output.forms==='enqueued'&&failed.output.state==='retry'&&failed.exit_code===1,'provider 503 retry');
    check(counts()==='1\t1\t1\t1'&&db('SELECT state FROM form_notification_intents')==='enqueued','durable handoff');
    const joined=db('SELECT CONCAT(o.id,":",h.outbox_id,":",o.related_ref,":",o.state,":",h.delivery_state) FROM ticket_mail_outbox o JOIN ticket_mail_history h ON h.outbox_id=o.id AND h.message_key=o.message_key');
    check(joined==='1:1:form:contact:'+id+':retry:queued','same entry outbox and history');
    const firstMail=readFileSync('/fixture/mail.jsonl','utf8');
    check(worker().output.state==='idle'&&readFileSync('/fixture/mail.jsonl','utf8')===firstMail,'no premature retry');
    db('UPDATE ticket_mail_outbox SET next_attempt_at=UTC_TIMESTAMP()');
    const accepted=worker();check(accepted.output.state==='accepted'&&accepted.output.forms==='idle'&&accepted.exit_code===0,'worker recovered');
    const mails=readFileSync('/fixture/mail.jsonl','utf8').trim().split('\n').map(JSON.parse);
    check(mails.length===2&&JSON.stringify(mails[0])===JSON.stringify(mails[1])&&mails[0].key.includes(id),'same idempotency and snapshot');
    check(mails[0].payload.to[0]==='forms@brvtal.invalid'&&mails[0].payload.html.includes('module=forms'),'internal protected link');
    for(const value of Object.values(fields))check(!JSON.stringify(mails).includes(value),'no contact payload in mail');
    check(db('SELECT delivery_state FROM ticket_mail_history')==='accepted'&&worker().output.state==='idle','accepted not delivered, no extra work');
    const at=Math.floor(Date.now()/1000),eventId='forms-fixture-event',secret=Buffer.alloc(32,115);
    const event={type:'email.delivered',created_at:new Date(at*1000).toISOString(),data:{email_id:'forms-fixture-delivered'}};
    const signature='v1,'+createHmac('sha256',secret).update(eventId+'.'+at+'.'+JSON.stringify(event)).digest('base64');
    const headers={'svix-id':eventId,'svix-timestamp':String(at),'svix-signature':signature};
    const url='/api/ticketing/webhook-resend.php';
    check((await request(url,event,headers)).status===200&&(await request(url,event,headers)).status===200,'signed webhook replay');
    check(db('SELECT delivery_state FROM ticket_mail_history')==='delivered'&&db('SELECT COUNT(*) FROM ticket_mail_provider_events')==='1','authentic history projection');
    await openDetail();
    check(await admin.getByText(/^En cola \(no acredita envío\) ·/).isVisible(),'inbox does not invent provider status');
    for(const width of [390,1440]){await admin.setViewportSize({width,height:900});await admin.screenshot({path:'/evidence/inbox-'+width+'.png',fullPage:true});}
    check(counts()==='1\t1\t1\t1','no duplicate after all cycles');
    const logs=readFileSync('/fixture/php.log','utf8')+readdirSync('storage/logs',{withFileTypes:true}).filter(f=>f.isFile()).map(f=>readFileSync('storage/logs/'+f.name,'utf8')).join('');
    for(const value of Object.values(fields))check(!logs.includes(value),'no contact payload in logs');
    console.log('FORMS_STACK_RECEIPT: contact and inbox verified, retry accepted, delivered webhook deduplicated');
    await cmsFlow(browser,admin,nonOwner,request,path=>{raceTarget=path;armed=true;released=false;},()=>released);
    await staff.close();
  }finally{
    clearTimeout(timer);for(const [req,res] of race){req.resume();res.destroy();}
    if(browser)await browser.close();proxy.closeAllConnections();proxy.close();
  }
}
if(process.argv[1]===fileURLToPath(import.meta.url)){
  test('Forms real Contact and CMS stack',async()=>{try{await run();}catch(error){
    console.log('fixture operation failed: '+(/^[a-zA-Z0-9 ,:._-]{1,120}$/.test(error?.message||'')?error.message:'sanitized assertion'));
    throw new Error('fixture operation failed');
  }});
}
