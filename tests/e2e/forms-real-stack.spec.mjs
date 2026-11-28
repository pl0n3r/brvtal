// Executed by the isolated shell, never as an intercepted Playwright fixture.
import {test} from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import http from 'node:http';
import {createHash,createHmac,randomBytes} from 'node:crypto';
import {execFileSync,spawnSync} from 'node:child_process';
import {readFileSync,readdirSync} from 'node:fs';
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
async function run(){
  check(process.env.BRVTAL_FORMS_ISOLATED==='1' && /^brvtal_test_forms_[a-f0-9]{12}$/.test(process.env.DB_NAME),'isolated namespace');
  const ca=readFileSync('/fixture/ca.pem');
  const forward=(req,res)=>{
    const upstream=http.request({host:'127.0.0.1',port:8080,path:req.url,method:req.method,
      headers:{...req.headers,host:'localhost','x-fixture-tls':'1'}},reply=>{
      res.writeHead(reply.statusCode,reply.headers);reply.pipe(res);
    });
    upstream.on('error',()=>{res.writeHead(502);res.end('{}');});
    req.pipe(upstream);
  };
  let race=[],timer,armed=true,released=false;
  const proxy=https.createServer({key:readFileSync('/fixture/server.key'),cert:readFileSync('/fixture/server.pem')},(req,res)=>{
    if(armed && req.method==='POST' && req.url==='/api/contact.php'){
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
    await staff.close();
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
  }finally{
    clearTimeout(timer);for(const [req,res] of race){req.resume();res.destroy();}
    if(browser)await browser.close();proxy.closeAllConnections();proxy.close();
  }
}
if(process.argv[1]===fileURLToPath(import.meta.url)){
  test('Forms real contact stack',async()=>{try{await run();}catch(error){
    console.log('fixture operation failed: '+(/^[a-zA-Z0-9 ,:._-]{1,120}$/.test(error?.message||'')?error.message:'sanitized assertion'));
    throw new Error('fixture operation failed');
  }});
}
