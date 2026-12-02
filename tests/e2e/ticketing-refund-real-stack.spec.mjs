// T31 #2020: real HTTP, synthetic payment, durable partial refund and door rejection.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import http from 'node:http';
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync, writeFileSync, renameSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const check = (condition, label) => assert.ok(Boolean(condition), label);
const sha = value => createHash('sha256').update(value).digest('hex');
const db = sql => execFileSync('mariadb', ['--no-defaults', '-h127.0.0.1', '-ufixture', '-pfixture',
  '--batch', '--skip-column-names', process.env.DB_NAME, '-e', sql], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const worker = () => JSON.parse(execFileSync('php', ['-d', 'curl.cainfo=/fixture/ca.pem', '/fixture/worker.php'],
  { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }));

import { createRequire } from 'node:module';

async function run() {
  check(process.env.BRVTAL_T31_ISOLATED === '1' && process.env.BRVTAL_T31_REFUND === '1' &&
    !process.env.BRVTAL_INTEGRATION_TESTS && /^brvtal_test_t31_[a-f0-9]{12}$/.test(process.env.DB_NAME),
    'disposable refund fixture required');
  const ca = readFileSync('/fixture/ca.pem');
  const listen = (_port, upstreamPort) => https.createServer({ key: readFileSync('/fixture/server.key'), cert: readFileSync('/fixture/server.pem') }, (req, res) => {
    const upstream = http.request({ host: '127.0.0.1', port: upstreamPort, path: req.url, method: req.method,
      headers: { ...req.headers, host: 'localhost', 'x-fixture-tls': '1' } }, reply => {
      res.writeHead(reply.statusCode, reply.headers);
      reply.pipe(res);
    });
    upstream.on('error', () => { res.writeHead(502); res.end('{}'); });
    req.pipe(upstream);
  });
  const proxies = [[4444,8080],[4445,8081],[4446,8082]].map(([port,upstreamPort]) => [port,listen(port,upstreamPort)]);
  await Promise.all(proxies.map(([port,server]) => new Promise(resolve => server.listen(port,'127.0.0.1',resolve))));
  const request = (path, session = {}, body, headers = {}, port = 4444) => new Promise((resolve, reject) => {
    const data = body === undefined ? undefined : JSON.stringify(body);
    const req = https.request({ hostname: '127.0.0.1', port, servername: 'localhost', ca, path,
      method: data === undefined ? 'GET' : 'POST',
      headers: { ...headers, ...(session.cookie ? { Cookie: session.cookie } : {}),
        ...(data === undefined ? {} : { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(data) }) } }, res => {
      if (res.headers['set-cookie']) session.cookie = (res.headers['set-cookie'].findLast(c=>c.startsWith('BRVTAL_ADMIN=')) || res.headers['set-cookie'][0]).split(';')[0];
      let raw = '';
      res.setEncoding('utf8');
      res.on('data', chunk => { raw += chunk; });
      res.on('end', () => { try { resolve({ status: res.statusCode, body: JSON.parse(raw) }); } catch { reject(new Error('non-JSON HTTP response')); } });
    });
    req.setTimeout(8000, () => req.destroy());
    req.on('error', () => reject(new Error('local HTTPS request failed')));
    req.end(data);
  });
  const login = async email => {
    const session = {};
    const start = await request('/api/buyer/auth.php', session);
    check(start.status === 200 && typeof start.body.csrf === 'string', 'auth challenge');
    const result = await request('/api/buyer/auth.php', session, { action: 'login', email, password: 'T31 fixture password only!' },
      { 'X-CSRF-Token': start.body.csrf });
    check(result.status === 200 && result.body.ok && typeof result.body.csrf === 'string', 'verified buyer login');
    session.csrf = result.body.csrf;
    return session;
  };
  const staff = async name => {
    const session = {};
    check((await request('/api/index.php/auth',session)).status===200,'staff challenge');
    const result=await request('/api/index.php/auth',session,{email:name+'@example.test',password:'T31 staff fixture only!'});
    check(result.status===200 && result.body.ok && /^[a-f0-9]{64}$/.test(result.body.csrf) &&
      session.cookie?.startsWith('BRVTAL_ADMIN=') && Number.isSafeInteger(result.body.admin?.id),'staff login');
    session.csrf=result.body.csrf;
    session.id=result.body.admin.id;
    return session;
  };
  const post=(path,session,body,port=4444,csrf=session.csrf)=>request(path,session,body,{'X-CSRF-Token':csrf},port);
  const buyerRoute='/api/buyer/refunds.php', staffRoute='/api/ticketing/admin-refunds.php';
  const accountRoute='/api/buyer/account.php', event='/index.php?type=events&slug=t31-fixture';
  const error=(response,status,code)=>check(response.status===status&&response.body.ok===false&&response.body.error===code,'rejection '+code);
  const php=code=>execFileSync('php',['-r',code],{encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  try {
    let ready=false;
    for(let n=0;n<40&&!ready;n++){
      try {ready=(await request('/api/ticketing/webhook-wompi.php',{},undefined,{},4443)).status===405;} catch { /* bounded startup */ }
      if(!ready) await new Promise(resolve=>setTimeout(resolve,250));
    }
    check(ready,'provider readiness');
    const buyer=await login('buyer@example.test'), other=await login('other@example.test');
    const owner=await staff('refund-owner'), finance=await staff('refund-finance'), door=await staff('door-a');
    const prepare=(session,key,quantity)=>request(event,session,{lines:[{ticket_type_id:1,quantity}],method:'CARD',idempotency_key:key},
      {'X-CSRF-Token':session.csrf,'X-Brvtal-Ticket-Checkout':'prepare'});
    const order=await prepare(buyer,'t31-refund-checkout-001',2);
    check(order.status===200&&order.body.ok,'real checkout');
    const {order_id:id,order_token:token,checkout}=order.body;
    check(Number.isSafeInteger(id)&&id>0&&/^[a-f0-9]{32}$/.test(token)&&checkout.amount_in_cents===91200,'order identity and amount');
    check(db('SELECT COUNT(*) FROM ticket_orders')==='1'&&db('SELECT COUNT(*) FROM ticket_entries')==='0','no seeded paid order or ticket');
    const tx={id:'tx-dynamic',reference:checkout.reference,status:'APPROVED',currency:'COP',amount_in_cents:checkout.amount_in_cents};
    writeFileSync('/fixture/dynamic-record.tmp',JSON.stringify(tx),{mode:0o600});
    renameSync('/fixture/dynamic-record.tmp','/fixture/dynamic-record.json');
    const timestamp=Math.floor(Date.now()/1000);
    const notice={event:'transaction.updated',environment:'test',timestamp,data:{transaction:tx},signature:{
      properties:['transaction.id','transaction.status','transaction.amount_in_cents'],
      checksum:sha(tx.id+tx.status+tx.amount_in_cents+timestamp+'test_events_fixture_only')}};
    const hook=()=>request('/api/ticketing/webhook-wompi.php',{},notice,{},4443);
    check((await hook()).status===200&&(await hook()).status===200,'signed synthetic webhook and replay');
    check(worker().issue==='issued'&&db('SELECT COUNT(*) FROM ticket_entries')==='2','worker issues two credentials');
    for(let n=0;n<8&&db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE state='queued'")!=='0';n++) worker();
    check(db("SELECT COUNT(*) FROM ticket_entry_credentials WHERE status='active'")==='2','two active credentials');
    const items=async()=>{
      const result=await request(accountRoute,buyer);
      const orders=result.body.data?.orders;
      check(result.status===200&&orders?.length===1&&orders[0].public_id===token&&orders[0].order_number===id&&orders[0].status==='paid','same paid order in account');
      return orders[0].items;
    };
    const initial=await items();
    check(initial.length===2&&initial.every(x=>/^[a-f0-9]{32}$/.test(x.ticket_id)&&x.status==='issued'&&x.qr_stored),'two issued entries in account');
    const [returned,remaining]=initial.map(x=>x.ticket_id);
    check(returned!==remaining,'distinct ticket identities');
    const getQr=ref=>post(accountRoute,buyer,{action:'qr_stored',ticket_id:ref});
    const qr=await getQr(returned), keep=await getQr(remaining);
    check(qr.status===200&&keep.status===200&&qr.body.qr?.startsWith('BRVTAL:T1:'+returned+':')&&
      keep.body.qr?.startsWith('BRVTAL:T1:'+remaining+':'),'original credentials from account');
    const providerBefore=readFileSync('/fixture/audit.jsonl','utf8');
    check(providerBefore.includes('"id":"tx-dynamic","status":200'),'independent provider verification');
    const input={order_id:token,entry_ids:[returned],reason:'Cancelacion fixture T31',idempotency_key:'t31-refund-request-001'};
    error(await post(buyerRoute,buyer,input,4445),423,'REFUND_SANDBOX_ONLY');
    error(await post(buyerRoute,buyer,input),403,'ORDER_NOT_REFUNDABLE');
    error(await post(buyerRoute,buyer,input,4444,'invalid'),403,'CSRF_INVALID');
    const incident={action:'declare_incident',event_id:1,cause:'cancelled'};
    error(await post(staffRoute,finance,incident),403,'FORBIDDEN');
    const noCsrf=await post(staffRoute,owner,incident,4444,'invalid');
    check(noCsrf.status===419&&db('SELECT COUNT(*) FROM ticket_refund_event_decisions')==='0','staff CSRF before declaration');
    const declared=await post(staffRoute,owner,incident);
    check(declared.status===200&&declared.body.data?.cause==='cancelled'&&db('SELECT owner_admin_id FROM ticket_refund_event_decisions')===String(owner.id),'owner declares cancellation');
    error(await post(buyerRoute,other,input),403,'ORDER_NOT_REFUNDABLE');
    const foreign=await request(buyerRoute,other);
    check(foreign.status===200&&foreign.body.data?.length===0,'foreign refund list empty');
    const asked=await post(buyerRoute,buyer,input);
    const rid=asked.body.data?.id;
    check(asked.status===201&&Number.isSafeInteger(rid)&&rid>0&&asked.body.data.status==='requested'&&asked.body.data.amount_cop===456,'server calculates partial refund');
    const replay=await post(buyerRoute,buyer,input);
    check(replay.status===201&&replay.body.data?.id===rid&&replay.body.data?.replayed===true,'request replay');
    error(await post(buyerRoute,buyer,{...input,reason:'Otro motivo fixture'}),409,'IDEMPOTENCY_CONFLICT');
    error(await post(buyerRoute,buyer,{...input,idempotency_key:'t31-refund-request-002'}),409,'REFUND_CLAIM_CONFLICT');
    const list=await request(staffRoute,finance);
    check(list.status===200&&list.body.can_decide===false&&list.body.data?.some(row=>Number(row.id)===rid&&row.status==='requested'&&!row.can_manual_confirm),'finance read only');
    error(await post(staffRoute,finance,{id:rid,action:'approve'}),403,'FORBIDDEN');
    const approved=await post(staffRoute,owner,{id:rid,action:'approve'});
    check(approved.status===200&&approved.body.data?.status==='approved','owner approval');
    const ownerList=await request(staffRoute,owner);
    check(ownerList.body.data?.some(row=>Number(row.id)===rid&&row.can_manual_confirm===true&&row.payment_evidence?.channel==='wompi'),'verified Wompi action');
    const confirm={id:rid,action:'manual_confirm',receipt:'WOMPI-T31-SYNTHETIC-01'};
    const usage=()=>php("require 'config/bootstrap.php'; require 'config/ticketing_inventory.php'; echo brvtal_ticket_inventory_usage(db(),1,1,gmdate('Y-m-d H:i:s'))['sold'];");
    const state=()=>db("SELECT CONCAT((SELECT status FROM ticket_refunds WHERE id="+rid+"),':',"+
      "(SELECT COUNT(*) FROM ticket_refund_adjustments),':',(SELECT COUNT(*) FROM ticket_refund_audit),':',"+
      "(SELECT COUNT(*) FROM ticket_mail_outbox WHERE template_key='refund'),':',"+
      "(SELECT GROUP_CONCAT(CONCAT(e.status,'/',c.status) ORDER BY e.id) FROM ticket_entries e JOIN ticket_entry_credentials c ON c.entry_id=e.id))");
    const before=state();
    check(before==='approved:0:2:0:issued/active,issued/active'&&usage()==='2','approval does not refund or release capacity');
    error(await post(staffRoute,owner,confirm,4446),403,'REFUND_INVALID_STATE');
    check(state()===before,'manual flag closed without mutation');
    // Publish a genuine fixture version, then corrupt only that version to exercise
    // failure after revocation/adjustment but before mail enqueue; restore in finally.
    const version=Number(php("require 'config/bootstrap.php'; require 'config/mail_template_store.php'; "+
      "$d=brvtal_mail_template_catalog()['refund']['defaults']; $d['subject']='T31 refund published'; "+
      "$v=brvtal_mail_template_save_draft(db(),'refund','ticketing',$d,"+owner.id+",0); "+
      "$p=brvtal_mail_template_publish(db(),'refund','ticketing',$v['version_id'],"+owner.id+",1); echo $p['version_id'];"));
    check(Number.isSafeInteger(version)&&version>0,'published fixture template');
    const original=db('SELECT HEX(document_json) FROM mail_template_versions WHERE id='+version);
    check(/^[A-Fa-f0-9]+$/.test(original),'template backup');
    db("UPDATE mail_template_versions SET document_json='{\"invalid\":true}' WHERE id="+version);
    try {
      error(await post(staffRoute,owner,confirm),503,'REFUNDS_UNAVAILABLE');
      check(state()===before&&usage()==='2','render failure rolls back refund, credential, inventory and mail');
    } finally { db("UPDATE mail_template_versions SET document_json=UNHEX('"+original+"') WHERE id="+version); }
    const confirmed=await post(staffRoute,owner,confirm);
    check(confirmed.status===200&&confirmed.body.data?.status==='refunded'&&confirmed.body.data?.replayed===false,'manual synthetic confirmation');
    const final=state();
    check(usage()==='1'&&db('SELECT CONCAT(order_id,":",event_id,":",amount_cop) FROM ticket_refund_adjustments WHERE refund_id='+rid)===id+':1:456','single exact financial and inventory adjustment');
    check(db("SELECT CONCAT(e.status,':',c.status,':',c.revoked_at_utc IS NOT NULL) FROM ticket_entries e JOIN ticket_entry_credentials c ON c.entry_id=e.id WHERE e.public_id=UNHEX('"+returned+"')")==='refunded:revoked:1','same returned credential revoked');
    check(db("SELECT CONCAT(e.status,':',c.status) FROM ticket_entries e JOIN ticket_entry_credentials c ON c.entry_id=e.id WHERE e.public_id=UNHEX('"+remaining+"')")==='issued:active','other credential unchanged');
    check(db("SELECT GROUP_CONCAT(next_status ORDER BY id) FROM ticket_refund_audit WHERE refund_id="+rid)==='requested,approved,refunded','exact audit transitions');
    const repeated=await post(staffRoute,owner,confirm);
    check(repeated.status===200&&repeated.body.data?.replayed===true,'confirmation replay');
    error(await post(staffRoute,owner,{...confirm,receipt:'WOMPI-T31-CONFLICT'}),403,'REFUND_RECEIPT_CONFLICT');
    check(state()===final&&usage()==='1','no duplicate mutation');
    const visible=await items();
    check(visible.find(x=>x.ticket_id===returned)?.status==='refunded'&&!visible.find(x=>x.ticket_id===returned)?.qr_stored&&
      visible.find(x=>x.ticket_id===remaining)?.status==='issued','account reflects partial refund');
    check((await getQr(returned)).status===404&&(await getQr(remaining)).body.qr===keep.body.qr,'returned QR unavailable; other QR unchanged');
    const key='order:'+id+':refund:'+rid;
    check(db("SELECT CONCAT(COUNT(*),':',MAX(template_version),':',MAX(state)) FROM ticket_mail_outbox WHERE message_key='"+key+"'")==='1:'+version+':queued','one refund outbox with published version');
    for(let n=0;n<8&&db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE state='queued'")!=='0';n++) worker();
    const mail=readFileSync('/fixture/mail.jsonl','utf8').trim().split('\n').map(JSON.parse).filter(x=>x.key===key);
    check(mail.length===1&&mail[0].payload.to[0]==='buyer@example.test'&&mail[0].payload.subject==='T31 refund published','one captured refund delivery');
    const blocked=await prepare(other,'t31-refund-checkout-002',1);
    check([403,409,422].includes(blocked.status)&&blocked.body.ok===false&&db('SELECT COUNT(*) FROM ticket_orders')==='1','no resale after cancellation despite credit');
    const start=php('echo (new DateTimeImmutable("now",new DateTimeZone("America/Bogota")))->modify("-5 minutes")->format("Y-m-d H:i:s");');
    check(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(start),'fixture clock');
    db("UPDATE events SET event_date='"+start+"' WHERE id=1");
    const scan=await post('/api/ticketing/checkin.php',door,{event_id:1,device_id:'t31-refund',request_id:randomBytes(16).toString('hex'),qr:qr.body.qr});
    check(scan.status===409&&scan.body.reason==='event_closed','real scanner denies original QR; incident takes precedence');
    const {chromium}=createRequire(import.meta.url)('/opt/t31-browser/node_modules/playwright-core');
    const browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--disable-dev-shm-usage','--disable-background-networking']});
    try {
      const context=await browser.newContext({viewport:{width:390,height:844}});
      await context.addCookies([{name:'BRVTAL_ADMIN',value:door.cookie.slice('BRVTAL_ADMIN='.length),domain:'127.0.0.1',path:'/',secure:true,httpOnly:true,sameSite:'Strict'}]);
      const page=await context.newPage();
      check((await page.goto('https://127.0.0.1:4444/t31-door-fixture'))?.status()===200,'real door UI');
      await page.locator('[data-door-mounted="true"]').waitFor();
      await page.locator('[data-door-event]').selectOption('1');
      await page.locator('[name="qr"]').fill(qr.body.qr);
      const response=page.waitForResponse(x=>x.url().endsWith('/api/ticketing/checkin.php')&&x.request().method()==='POST');
      await page.locator('[data-door-submit]').click();
      check((await response).status()===409,'UI receives real rejection');
      await page.waitForFunction(()=>document.querySelector('[data-door-result]')?.dataset.state==='deny');
      check((await page.locator('[data-door-result]').innerText()).includes('Acceso denegado'),'door visibly denies access');
    } finally { await browser.close(); }
    check(db("SELECT COUNT(*) FROM ticket_checkins WHERE outcome='accepted'")==='0'&&
      db("SELECT COUNT(*) FROM ticket_checkins WHERE outcome='rejected' AND reason_code='event_closed'")==='2','both denials audited');
    check(readFileSync('/fixture/audit.jsonl','utf8')===providerBefore,'refund makes no provider calls');
  } finally { for(const [,server] of proxies) server.close(); }
}

if(process.argv[1]===fileURLToPath(import.meta.url)){
  test('T31 real refund, manual confirmation and QR revocation',async()=>{
    try { await run(); console.log('T31_REFUND_STACK_PASS'); }
    catch(error){ throw new Error(error instanceof Error&&/^[a-zA-Z0-9 ,:._-]{1,120}$/.test(error.message)?error.message:'fixture operation failed'); }
  });
}
