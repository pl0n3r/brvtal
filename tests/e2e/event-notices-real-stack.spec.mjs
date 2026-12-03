import {test} from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import http from 'node:http';
import {createHash,createHmac,randomBytes} from 'node:crypto';
import {execFileSync,spawnSync} from 'node:child_process';
import {readFileSync,readdirSync,writeFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

const origin='https://127.0.0.1:4444', notice='/api/ticketing/admin-event-notices.php';
const check=(ok,label)=>assert.ok(ok,label);
const key=()=>randomBytes(16).toString('hex');
const db=sql=>execFileSync('mariadb',['--no-defaults','-h127.0.0.1','-ufixture','-pfixture',
  '--batch','--skip-column-names',process.env.DB_NAME,'-e',sql],{encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
const worker=()=>{
  const p=spawnSync('php',['/fixture/worker.php'],{encoding:'utf8',timeout:10000});
  check(!p.error && [0,1].includes(p.status) && !p.stderr,'worker subprocess');
  const r=JSON.parse(p.stdout);
  check(r.exit_code===p.status&&!p.stdout.includes('@'),'sanitized worker');
  return r.output;
};
async function call(page,path,body,csrf=true){
  return page.evaluate(async ({path,body,csrf})=>{
    const headers={};
    if(body!==undefined){
      headers['Content-Type']='application/json';
      if(csrf)headers['X-CSRF-Token']=(await (await fetch('/api/index.php/auth')).json()).csrf;
    }
    const r=await fetch(path,{method:body===undefined?'GET':'POST',headers,
      body:body===undefined?undefined:JSON.stringify(body)});
    return {status:r.status,body:await r.json()};
  },{path,body,csrf});
}
async function ok(page,path,body){
  const r=await call(page,path,body);
  check([200,201].includes(r.status)&&r.body.ok,path+' '+(body?.action||'')+' '+r.status+' '+(r.body.error||''));
  return r.body.data??r.body;
}
async function event(page,n){
  const date=new Date(Date.now()+30*86400000).toISOString().slice(0,19).replace('T',' ');
  const {id}=await ok(page,'/api/index.php/events',{title:'Synthetic event '+n,slug:'fixture-notice-'+n,
    event_date:date,city:'Pereira',venue:'Fixture venue',description:'Synthetic event only',status:'published'});
  const type=await ok(page,'/api/index.php/ticket_types',{event_id:id,name:'Fixture admission',price:'15000',currency:'COP',status:'active'});
  await ok(page,'/api/ticketing/admin-inventory.php?event_id='+id,{capacity:20,types:[{ticket_type_id:type.id,capacity:20,courtesy_capacity:10,door_price_cop:15000}]});
  return {id,type:type.id};
}
async function courtesy(page,e,email){
  await ok(page,'/api/ticketing/admin-courtesy.php',{action:'issue',event_id:e.id,ticket_type_id:e.type,
    recipient:email,category:'artist',reason:'Synthetic invitation',idempotency_key:key()});
}
async function purchase(page,e,email){
  const path='/api/ticketing/admin-pos.php';
  const shift=await ok(page,path,{action:'open',event_id:String(e.id),opening_cash_cop:'0'});
  const sale=await ok(page,path,{action:'prepare',shift_id:String(shift.shift_id),ticket_type_id:String(e.type),
    quantity:'1',method:'cash',idempotency_key:key()});
  await ok(page,path,{action:'confirm',sale_id:String(sale.sale_id),confirmation_token:sale.confirmation_token,confirm:true,buyer_email:email});
  await ok(page,path,{action:'close',shift_id:String(shift.shift_id),closing_cash_cop:String(sale.amount_cop)});
}
async function publish(page,version){
  const path='/api/admin-mail-templates.php', scope='ticketing', k='event_cancelled';
  const catalog=await ok(page,path+'?view=catalog');
  const active=await ok(page,path+'?view=active&key='+k+'&scope='+scope);
  const template_copy={...catalog.items.find(t=>t.key===k).defaults,subject:'Synthetic incident v'+version};
  const draft=await ok(page,path,{action:'save_draft',key:k,scope,template_copy,revision:active.revision});
  return ok(page,path,{action:'publish',key:k,scope,version_id:draft.version_id,revision:draft.revision});
}
const editor=id=>notice+'?operation=editor&event_id='+id;
const progress=(id,rev)=>notice+'?operation=progress&event_id='+id+'&revision='+rev;
const count=table=>Number(db('SELECT COUNT(*) FROM '+table));
const outboxes=()=>Number(db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE message_key LIKE 'event_notice:%'"));
const panel=page=>page.locator('[data-event-notices]');
async function capture(page,stage){
  for(const width of [390,1440]){
    await page.setViewportSize({width,height:900});
    const heading=stage==='draft'?'Vista previa actual de la plantilla':'Seguimiento de la revisión 2';
    await panel(page).getByText(heading,{exact:true}).locator('..').evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
    check(await panel(page).evaluate(el=>el.scrollWidth<=el.clientWidth+1),'responsive panel');
    await page.screenshot({path:'/evidence/'+stage+'-'+width+'.png'});
  }
}
async function press(page,label){
  await page.waitForFunction(()=>{const modal=document.querySelector('#eventModal');return modal?.classList.contains('open')&&
    !modal.inert&&window.BRVTALUnsavedChanges?.isDirty?.(modal)===false&&!modal.querySelector('#cc-saveBtn:disabled,#cc-top-saveBtn:disabled')});
  const response=page.waitForResponse(r=>r.url()===origin+notice&&r.request().method()==='POST');
  if(label==='Confirmar revisión')page.once('dialog',d=>d.accept());
  await panel(page).getByRole('button',{name:label,exact:true}).click();
  const r=await response;
  check(r.status()===200,'UI '+label+' '+r.status());
  return {request:r.request().postDataJSON(),data:(await r.json()).data};
}
async function run(){
  check(process.env.BRVTAL_NOTICE_ISOLATED==='1'&&/^brvtal_test_notice_[a-f0-9]{12}$/.test(process.env.DB_NAME),'isolated namespace');
  const ca=readFileSync('/fixture/ca.pem');
  const proxy=https.createServer({key:readFileSync('/fixture/server.key'),cert:readFileSync('/fixture/server.pem')},(req,res)=>{
    const upstream=http.request({host:'127.0.0.1',port:8080,path:req.url,method:req.method,
      headers:{...req.headers,host:'localhost','x-fixture-tls':'1'}},reply=>{res.writeHead(reply.statusCode,reply.headers);reply.pipe(res)});
    upstream.on('error',()=>{res.writeHead(502);res.end('{}')});req.pipe(upstream);
  });
  await new Promise(resolve=>proxy.listen(4444,'127.0.0.1',resolve));
  const request=(path,body,headers={})=>new Promise((resolve,reject)=>{
    const data=JSON.stringify(body);
    const r=https.request(origin+path,{ca,method:'POST',headers:{...headers,'Content-Type':'application/json','Content-Length':Buffer.byteLength(data)}},
      res=>{res.resume();res.on('end',()=>resolve(res.statusCode))});
    r.setTimeout(10000,()=>r.destroy());r.on('error',reject);r.end(data);
  });
  let browser;
  try{
    console.log('NOTICE_PHASE login');
    const {chromium}=createRequire(import.meta.url)('/opt/forms-browser/node_modules/playwright-core');
    browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--disable-dev-shm-usage','--disable-background-networking']});
    const login=async role=>{
      const ctx=await browser.newContext({viewport:{width:1440,height:900}});
      await ctx.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
      const p=await ctx.newPage();await p.goto(origin+'/discadmin/',{waitUntil:'domcontentloaded'});
      check(await p.evaluate(async role=>{const r=await fetch('/api/index.php/auth',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({email:role+'@example.invalid',password:'Notice synthetic password!'})});return r.ok&&(await r.json()).ok===true},role),'login '+role);
      return p;
    };
    const owner=await login('owner'),staff=await login('staff');
    console.log('NOTICE_PHASE real events and recipients');
    const a=await event(owner,1),b=await event(owner,2),emails=['paid@example.invalid','courtesy@example.invalid','second@example.invalid'];
    await purchase(owner,a,emails[0]);await purchase(owner,a,emails[0]);await courtesy(owner,a,emails[1]);await courtesy(owner,b,emails[2]);
    let drained=false;for(let i=0;i<12;i++){const r=worker();if(r.state==='idle'){drained=true;break}check(r.state==='accepted','seed mail accepted')}
    check(drained,'seed outbox drained');
    for(const e of [a,b])await ok(owner,'/api/ticketing/admin-refunds.php',{action:'declare_incident',event_id:e.id,cause:'cancelled'});
    const v1=await publish(owner,1);
    check((await call(staff,editor(a.id))).status===403,'staff denied');
    check((await call(owner,notice,{action:'draft',event_id:a.id,revision:0},false)).status===419,'CSRF denied');
    const before=await ok(owner,editor(a.id));
    check(before.counts?.candidate_recipients===2&&before.counts.orders_examined===3&&before.template_version_id===v1.version_id&&outboxes()===0,'preview scope');
    await owner.goto(origin+'/discadmin/?module=events&event_id='+a.id+'&view=notices',{waitUntil:'domcontentloaded'});
    const first=await press(owner,'Preparar borrador');
    check(first.data.revision===1&&JSON.stringify(first.data.common)===JSON.stringify(before.common)&&count('ticket_event_notice_recipients')===0&&outboxes()===0,'draft no intent or mail');
    await panel(owner).locator('dt').filter({hasText:/^Revisión$/}).locator('..').locator('dd').filter({hasText:/^1$/}).waitFor();
    await capture(owner,'draft');
    const v2=await publish(owner,2);
    const stale={action:'confirm',event_id:a.id,revision:1,audience_hmac:first.data.audience_hmac};
    check((await call(owner,notice,stale)).status===409&&outboxes()===0,'stale template rejected');
    await panel(owner).getByRole('button',{name:'Actualizar expediente',exact:true}).click();
    const draft=await press(owner,'Preparar borrador');
    check(draft.data.revision===2&&draft.data.template_version_id===v2.version_id,'new pinned revision');
    const confirmed=await press(owner,'Confirmar revisión');
    check(JSON.stringify(confirmed.data.common)===JSON.stringify(draft.data.common)&&confirmed.data.audience_hmac===draft.data.audience_hmac,'preview equals commit');
    await ok(owner,notice,confirmed.request);
    check(count('ticket_event_notice_recipients')===2&&outboxes()===0,'double confirmation unique intents');
    const bd=await ok(owner,notice,{action:'draft',event_id:b.id,revision:0});
    await ok(owner,notice,{action:'confirm',event_id:b.id,revision:bd.revision,audience_hmac:bd.audience_hmac});
    check((await publish(owner,3)).version_id!==v2.version_id,'new publication after confirmation');
    check(count('ticket_event_notice_recipients')===3,'two scopes');
    console.log('NOTICE_PHASE quota and retry');
    const quota='/tmp/brvtal-notice-quota-'+createHash('sha256').update(process.env.DB_NAME).digest('hex')+'.json';
    const quotaKey='recipient:'+createHash('sha256').update(emails[2]).digest('hex');
    writeFileSync(quota,JSON.stringify({[quotaKey]:Array(5).fill(Math.floor(Date.now()/1000))}));
    const initial=worker();
    check(initial.notices==='deferred'&&initial.state==='retry'&&outboxes()===2,'quota and transport failure');
    check((await ok(owner,progress(b.id,1))).counts.pending===1,'quota retains intent');
    writeFileSync(quota,JSON.stringify({[quotaKey]:[Math.floor(Date.now()/1000)-3601]}));
    for(let i=0;i<8;i++){
      db("UPDATE ticket_mail_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE message_key LIKE 'event_notice:%' AND state='retry'");
      const r=worker();if(r.state==='idle'&&r.notices==='idle')break;
      check(['retry','accepted','idle'].includes(r.state),'worker retry');
    }
    const rows=db("SELECT recipient_email,provider_message_id,template_version,subject,SHA2(body_text,256) FROM ticket_mail_outbox WHERE message_key LIKE 'event_notice:%' ORDER BY recipient_email").split('\n').map(r=>r.split('\t'));
    check(rows.length===3&&rows.every(r=>r[1].startsWith('notice-fixture-')&&r[2]===String(v2.version_id)&&r[3]===draft.data.common.subject&&r[4]===createHash('sha256').update(r[0]===emails[2]?bd.common.text:draft.data.common.text).digest('hex')),'pinned version and receipts');
    const mails=readFileSync('/fixture/mail.jsonl','utf8').trim().split('\n').map(JSON.parse).filter(m=>m.key.includes('event_notice:'));
    check(mails.length===6&&rows.every(r=>{const pair=mails.filter(m=>m.payload.to[0]===r[0]);return pair.length===2&&pair.every(m=>JSON.stringify(m.payload.to)===JSON.stringify([r[0]]))&&JSON.stringify(pair[0])===JSON.stringify(pair[1])}),'same idempotency and payload per retry');
    check((await call(staff,progress(a.id,2))).status===403,'staff progress denied');
    const pre=await ok(owner,progress(a.id,2));
    check(pre.recipient_count===2&&pre.counts.accepted===2&&pre.counts.delivered===0,'accepted is not delivered');
    console.log('NOTICE_PHASE authenticated late webhook and UI');
    for(const [i,row] of rows.entries()){
      const at=Math.floor(Date.now()/1000),id='notice-fixture-'+i;
      const body={type:'email.delivered',created_at:new Date(at*1000).toISOString(),data:{email_id:row[1]}};
      const sig='v1,'+createHmac('sha256',Buffer.alloc(32,115)).update(id+'.'+at+'.'+JSON.stringify(body)).digest('base64');
      const headers={'svix-id':id,'svix-timestamp':String(at),'svix-signature':sig};
      check(/^notice-fixture-[a-f0-9]{64}$/.test(row[1]),'fixture provider identity');
      const receipts=()=>Number(db(`SELECT COUNT(*) FROM ticket_mail_provider_events WHERE webhook_id='${id}' OR resend_email_id='${row[1]}'`));
      const delivery=()=>db(`SELECT delivery_state FROM ticket_mail_history WHERE resend_email_id='${row[1]}'`);
      check(receipts()===0&&delivery()==='accepted','pre-webhook history');
      check(await request('/api/ticketing/webhook-resend.php',body,{...headers,'svix-signature':'v1,invalid'})===401,'invalid signature rejected');
      check(receipts()===0&&delivery()==='accepted','invalid signature no receipt or transition');
      for(let n=0;n<2;n++){
        check(await request('/api/ticketing/webhook-resend.php',body,headers)===200,'signed replay');
        check(receipts()===1&&delivery()==='delivered','signed delivery recorded once');
      }
    }
    const after=await ok(owner,progress(a.id,2)),other=await ok(owner,progress(b.id,1));
    check(after.counts.delivered===2&&after.attempt_count===4&&other.counts.delivered===1&&other.attempt_count===2,'scoped history');
    check(Number(db("SELECT COUNT(*) FROM ticket_mail_provider_events WHERE webhook_id LIKE 'notice-fixture-%'"))===3,'deduplicated receipts');
    check(!emails.some(e=>JSON.stringify([after,other]).includes(e)),'no mailbox in progress');
    await panel(owner).getByRole('button',{name:'Actualizar expediente',exact:true}).click();
    await panel(owner).getByText('Seguimiento de la revisión 2',{exact:false}).first().waitFor();
    await panel(owner).locator('dt').filter({hasText:/^Entregados$/}).first().locator('..').locator('dd').filter({hasText:/^2$/}).waitFor();
    await capture(owner,'delivered');
    const logs=readFileSync('/fixture/php.log','utf8')+readdirSync('storage/logs',{withFileTypes:true}).filter(f=>f.isFile()).map(f=>readFileSync('storage/logs/'+f.name,'utf8')).join('');
    check(!emails.some(email=>logs.includes(email)),'no recipient PII in logs');
    check(worker().state==='idle'&&outboxes()===3,'no duplicate dispatch');
    console.log('NOTICE_STACK_RECEIPT: isolated real event notice lifecycle verified');
  }finally{await browser?.close();await new Promise(resolve=>proxy.close(resolve))}
}
if(process.argv[1]===fileURLToPath(import.meta.url)){
  test('Event notices real stack',{timeout:180000},async()=>{
    try{await run()}catch(e){console.log('fixture operation failed: '+(/^[a-zA-Z0-9 ,:._-]{1,120}$/.test(e?.message||'')?e.message:'sanitized assertion'));throw new Error('fixture operation failed')}
  });
}
