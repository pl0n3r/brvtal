// Executed by the mandatory real-stack shell, not by the intercepted Playwright suite.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import http from 'node:http';
import { execFile, execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync, writeFileSync, renameSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import { checkinIssued } from './ticketing-checkin-real-stack.mjs';

const check = (condition, label) => assert.ok(Boolean(condition), label);
const sha = value => createHash('sha256').update(value).digest('hex');
const db = sql => execFileSync('mariadb', ['--no-defaults', '-h127.0.0.1', '-ufixture', '-pfixture',
  '--batch', '--skip-column-names', process.env.DB_NAME, '-e', sql], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const worker = () => JSON.parse(execFileSync('php', ['-d', 'curl.cainfo=/fixture/ca.pem', '/fixture/worker.php'],
  { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }));

async function run() {
  check(process.env.BRVTAL_T31_ISOLATED === '1' && /^brvtal_test_t31_[a-f0-9]{12}$/.test(process.env.DB_NAME), 'disposable fixture required');
  const ca = readFileSync('/fixture/ca.pem');
  let dropPrepare = false, droppedOrder = null;
  const forward = (req, res) => {
    const upstream = http.request({ host: '127.0.0.1', port: 8080, path: req.url, method: req.method,
      headers: { ...req.headers, host: 'localhost', 'x-fixture-tls': '1' } }, reply => {
      // Fault injection at the TLS transport boundary, only after PHP returns.
      if (dropPrepare && req.method === 'POST' && req.url === '/events/t31-fixture'
          && req.headers['x-brvtal-ticket-checkout'] === 'prepare') {
        dropPrepare = false;
        let raw = '';
        reply.setEncoding('utf8');
        reply.on('data', chunk => { raw += chunk; });
        reply.on('end', () => {
          try { droppedOrder = {status:reply.statusCode,body:JSON.parse(raw)}; }
          catch { droppedOrder = {status:reply.statusCode,body:null}; }
          res.destroy();
        });
        return;
      }
      res.writeHead(reply.statusCode, reply.headers);
      reply.pipe(res);
    });
    upstream.on('error', () => { res.writeHead(502); res.end('{}'); });
    req.pipe(upstream);
  };
  // Transport-only barrier: both genuine TLS POSTs arrive before either is forwarded.
  let race = null;
  const armDoorRace = (paths = ['/api/ticketing/checkin.php']) => {
    check(race === null, 'one door race at a time');
    const gate = { pending: [], released: false, paths };
    gate.timer = setTimeout(() => {
      race = null;
      for (const [req, res] of gate.pending) { req.resume(); res.destroy(); }
    }, 10000);
    race = gate;
    return () => gate.released;
  };
  const proxy = https.createServer({ key: readFileSync('/fixture/server.key'), cert: readFileSync('/fixture/server.pem') }, (req, res) => {
    if (race && req.method === 'POST' && race.paths.includes(req.url)) {
      race.pending.push([req,res]);
      if (race.pending.length === 2) {
        const gate = race;
        clearTimeout(gate.timer);
        race = null;
        gate.released = true;
        for (const [request,response] of gate.pending) forward(request,response);
      }
      return;
    }
    forward(req,res);
  });
  await new Promise(resolve => proxy.listen(4444, '127.0.0.1', resolve));
  const request = (path, session = {}, body, headers = {}, port = 4444) => new Promise((resolve, reject) => {
    const data = body === undefined ? undefined : JSON.stringify(body);
    const req = https.request({ hostname: '127.0.0.1', port, servername: 'localhost', ca, path,
      method: data === undefined ? 'GET' : 'POST',
      headers: { ...headers, ...(session.cookie ? { Cookie: session.cookie } : {}),
        ...(data === undefined ? {} : { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(data) }) } }, res => {
      if (res.headers['set-cookie']) {
        const cookies = res.headers['set-cookie'];
        session.cookie = (cookies.findLast(c => c.startsWith('BRVTAL_ADMIN=')) || cookies[0]).split(';')[0];
      }
      let raw = '';
      res.setEncoding('utf8');
      res.on('data', chunk => { raw += chunk; });
      res.on('end', () => { try { resolve({ status: res.statusCode, body: JSON.parse(raw), headers: res.headers }); } catch { reject(new Error('non-JSON HTTP response')); } });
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
  try {
    // Both TLS listeners must be ready before the first application assertion.
    let ready = false;
    for (let n = 0; n < 40 && !ready; n++) {
      try { ready = (await request('/api/ticketing/webhook-wompi.php', {}, undefined, {}, 4443)).status === 405; } catch { /* bounded startup only */ }
      if (!ready) await new Promise(resolve => setTimeout(resolve, 250));
    }
    check(ready, 'provider and PHP readiness');
    const buyer = await login('buyer@example.test');
    const other = await login('other@example.test');
    const event = '/index.php?type=events&slug=t31-fixture';
    const prepare = (session, key) => request(event, session, { lines: [{ ticket_type_id: 1, quantity: 1 }], method: 'CARD', idempotency_key: key },
      { 'X-CSRF-Token': session.csrf, 'X-Brvtal-Ticket-Checkout': 'prepare' });
    // The browser starts the actual checkout; PHP commits before the TLS response is lost.
    const { chromium } = createRequire(import.meta.url)('/opt/t31-browser/node_modules/playwright-core');
    const browser = await chromium.launch({ executablePath:'/usr/bin/chromium', headless:true, args:['--disable-dev-shm-usage','--disable-background-networking'] });
    const origin = 'https://127.0.0.1:4444';
    let order;
    try {
      const context = await browser.newContext({ viewport:{width:390,height:844} });
      check(buyer.cookie.startsWith('BRVTAL_BUYER='),'buyer cookie established by real login');
      await context.addCookies([{name:'BRVTAL_BUYER',value:buyer.cookie.slice('BRVTAL_BUYER='.length),domain:'127.0.0.1',path:'/',secure:true,httpOnly:true,sameSite:'Strict'}]);
      await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
      const page = await context.newPage();
      await page.addInitScript(() => { window.WidgetCheckout = function(config) { this.open = () => { window.fixturePayment = {amount:config.amountInCents,reference:config.reference}; }; }; });
      check((await page.goto(origin+'/events/t31-fixture',{waitUntil:'domcontentloaded'})).status()===200,'real event page on trusted TLS');
      await page.locator('[data-cart-type="1"] [data-cart-step="1"]').click();
      dropPrepare = true;
      await page.locator('[data-cart-pay]').click();
      await page.waitForFunction(() => document.querySelector('#ticket-checkout-status')?.textContent.includes('No fue posible'));
      order = droppedOrder;
      check(order?.status===200 && order.body?.ok && db('SELECT COUNT(*) FROM ticket_orders')==='1','commit before browser lost response');
      const saved = await page.evaluate(() => JSON.parse(sessionStorage.getItem('brvtal-checkout:'+location.pathname)));
      check(typeof saved?.intent==='string' && !saved.order_token && saved.method==='CARD' && saved.lines?.[0]?.quantity===1,'original intent survived transport loss');
      await page.locator('input[name="method"][value="NEQUI"]').check();
      check(await page.locator('[data-cart-pay]').isDisabled() && await page.evaluate(()=>!window.fixturePayment),'method edit cannot start another payment');
      db('UPDATE event_ticket_types SET price=789 WHERE id=1');
      await page.reload({waitUntil:'domcontentloaded'});
      check(await page.locator('[data-cart-pay]').count()===0,'public catalog exhausted after hold');
      const confirm = page.getByRole('button',{name:/Confirmar y pagar.*456/});
      await confirm.waitFor();
      check((await page.locator('[data-cart-recovery]').innerText()).includes('Tarjeta') && !await page.evaluate(()=>window.fixturePayment),'mobile frozen quote before confirmation');
      await page.setViewportSize({width:1440,height:900});
      const input = {lines:saved.lines,method:saved.method,idempotency_key:saved.intent};
      const snapshot = await page.evaluate(async input => {
        const auth = await fetch('/api/buyer/auth.php').then(r => r.json());
        const r = await fetch(location.pathname,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':auth.csrf,'X-BRVTAL-TICKET-CHECKOUT':'snapshot'},body:JSON.stringify(input)});
        return {status:r.status,body:await r.json()};
      }, input);
      check(snapshot.status===200 && snapshot.body.state==='reserved' && snapshot.body.snapshot?.order_token===order.body.order_token &&
        snapshot.body.snapshot?.total_cop===456 && snapshot.body.snapshot?.method==='CARD' && snapshot.body.snapshot?.lines?.[0]?.quantity===1 &&
        snapshot.body.can_start_payment===false,'server frozen snapshot after reload and price change');
      const foreign = await request(event,other,input,{'X-CSRF-Token':other.csrf,'X-Brvtal-Ticket-Checkout':'snapshot'});
      check(foreign.status===200 && foreign.body.state==='unverified' && !foreign.body.snapshot,'foreign buyer has no snapshot');
      await confirm.click();
      await page.waitForFunction(()=>!!window.fixturePayment);
      const replay = await page.evaluate(()=>window.fixturePayment);
      check(replay.reference===order.body.checkout.reference && replay.amount===45600,'explicit confirmation replays frozen reference and amount');
      check(db('SELECT COUNT(*) FROM ticket_orders')==='1' && db('SELECT COUNT(*) FROM ticket_inventory_holds')==='1' &&
        db('SELECT COUNT(*) FROM ticket_payment_attempts')==='1','no second order hold or attempt after confirmed replay');
      console.log('T31_RESERVATION_RECOVERY_STACK_PASS: real browser, lost response, immutable snapshot and single attempt');
    } finally { await browser.close(); }
    check(order.status === 200 && order.body.ok, 'public HTTP checkout');
    const { order_id: id, order_token: token, checkout } = order.body;
    check(Number.isSafeInteger(id) && id > 0 && /^[a-f0-9]{32}$/.test(token) && checkout.amount_in_cents === 45600 &&
      checkout.reference.startsWith('BW7-' + id + '-CARD-'), 'checkout identity and price');
    check(db('SELECT COUNT(*) FROM ticket_orders') === '1' &&
      db('SELECT CONCAT(status,":",total_cop,":",LOWER(HEX(public_id))) FROM ticket_orders WHERE id=' + id) === 'pending:456:' + token &&
      db('SELECT CONCAT(status,":",quantity) FROM ticket_inventory_holds') === 'active:1', 'pending order and reserved capacity');
    check((await prepare(other, 't31-checkout-fixture-002')).status === 409, 'capacity cannot be double reserved');
    check(worker().issue === 'idle' && db('SELECT COUNT(*) FROM ticket_entries') === '0', 'no unpaid issuance');
    const tx = { id: 'tx-dynamic', reference: checkout.reference, status: 'APPROVED', currency: 'COP', amount_in_cents: checkout.amount_in_cents };
    // Real confirmation endpoint under concurrent pending requests, before signed notification.
    writeFileSync('/fixture/dynamic-record.tmp', JSON.stringify({...tx,status:'PENDING'}), { mode: 0o600 });
    renameSync('/fixture/dynamic-record.tmp', '/fixture/dynamic-record.json');
    db("UPDATE ticket_payment_attempts SET updated_at_utc=UTC_TIMESTAMP(6)-INTERVAL 2 MINUTE");
    const financialTime=db('SELECT updated_at_utc FROM ticket_payment_attempts');
    const confirm='/api/ticketing/order-status.php?t='+token;
    const referenceQueries=()=>existsSync('/fixture/audit.jsonl') ? readFileSync('/fixture/audit.jsonl','utf8').split('\n').filter(x=>x.includes('"id":"reference-query"')).length : 0;
    const concurrentWorker = new Promise((resolve,reject) => {
      execFile('php',['-d','curl.cainfo=/fixture/ca.pem','/fixture/worker.php'],
        {encoding:'utf8',timeout:8000}, (error,stdout) => {
          if (error && error.code !== 1) return reject(new Error('concurrent worker unavailable'));
          try { resolve(JSON.parse(stdout)); } catch { reject(new Error('worker response unavailable')); }
        });
    });
    const [workerResult, ...burst]=await Promise.all([concurrentWorker,...Array.from({length:4},()=>request(confirm))]);
    check(['idle','not_approved'].includes(workerResult.reconcile)&&workerResult.issue==='idle',
      'actual worker shares pending reconciliation with public confirmation');
    check(burst.some(r=>r.status===200&&r.body.order?.state==='pending')&&burst.every(r=>r.status===503||r.status===200&&r.body.order?.state==='pending'),'concurrent status returns persisted pending or neutral unavailable');
    check(referenceQueries()===1&&db('SELECT request_count FROM ticket_wompi_reconcile_budget')==='1','one provider query under shared synthetic budget');
    check(db('SELECT updated_at_utc FROM ticket_payment_attempts')===financialTime&&db('SELECT COUNT(*) FROM ticket_issue_outbox')==='0','query preserves finance and issuance');
    db("UPDATE ticket_wompi_reconcile_claims SET last_started_at_utc=UTC_TIMESTAMP(6)-INTERVAL 2 MINUTE,claim_id=UNHEX(REPEAT('aa',16)),expires_at_utc=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND");
    check((await request(confirm)).body.order?.state==='pending'&&referenceQueries()===1,'exhausted budget returns persisted state');
    db("UPDATE ticket_wompi_reconcile_budget SET window_started_at_utc=UTC_TIMESTAMP(6)-INTERVAL 61 SECOND");
    check((await request(confirm)).body.order?.state==='pending'&&referenceQueries()===2&&db('SELECT COUNT(*) FROM ticket_wompi_reconcile_claims WHERE claim_id IS NOT NULL')==='0','abandoned claim recovers after window without extra admission');
    check((await request('/api/ticketing/order-status.php?t='+'0'.repeat(32))).status===404&&referenceQueries()===2,'unknown token never queries provider');
    // Independent fixture record established before notification; provider accepts no writes.
    writeFileSync('/fixture/dynamic-record.tmp', JSON.stringify(tx), { mode: 0o600 });
    renameSync('/fixture/dynamic-record.tmp', '/fixture/dynamic-record.json');
    const timestamp = Math.floor(Date.now() / 1000);
    const checksum = sha(tx.id + tx.status + tx.amount_in_cents + timestamp + 'test_events_fixture_only');
    const notice = { event: 'transaction.updated', environment: 'test', timestamp, data: { transaction: tx },
      signature: { properties: ['transaction.id', 'transaction.status', 'transaction.amount_in_cents'], checksum } };
    const hook = payload => request('/api/ticketing/webhook-wompi.php', {}, payload, {}, 4443);
    check((await hook({ ...notice, signature: { ...notice.signature, checksum: '0'.repeat(64) } })).status === 403, 'invalid signature rejected');
    check(db('SELECT COUNT(*) FROM ticket_payment_webhook_events') === '0' && db('SELECT COUNT(*) FROM ticket_issue_outbox') === '0' &&
      db('SELECT status FROM ticket_orders') === 'pending', 'invalid signature did not mutate payment or issuance');
    check((await hook(notice)).status === 200 && (await hook(notice)).status === 200, 'verified webhook and replay');
    check(db('SELECT status FROM ticket_orders') === 'paid' && db('SELECT status FROM ticket_inventory_holds') === 'consumed' &&
      db('SELECT COUNT(*) FROM ticket_payment_webhook_events') === '1' && db('SELECT COUNT(*) FROM ticket_issue_outbox') === '1' &&
      db('SELECT COUNT(*) FROM ticket_entries') === '0', 'payment admits exactly one durable issue job');
    check(worker().issue === 'issued', 'actual issuance worker');
    // Drain bounded queued test mail, never contact Resend.
    for (let n = 0; n < 5 && db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE state='queued'") !== '0'; n++) worker();
    check((await hook(notice)).status === 200 && worker().issue === 'idle', 'replay after issuance is idempotent');
    const account = await request('/api/buyer/account.php', buyer);
    const orders = account.body.data?.orders;
    const item = orders?.[0]?.items?.[0];
    check(account.status === 200 && orders.length === 1 && orders[0].order_number === id &&
      orders[0].public_id === token && orders[0].status === 'paid' && orders[0].total_cop === 456 &&
      orders[0].items.length === 1 && item.qr_stored && item.status === 'issued', 'buyer account identity');
    check(db('SELECT COUNT(*) FROM ticket_entries') === '1' && db('SELECT COUNT(*) FROM ticket_entry_credentials') === '1' &&
      db('SELECT LOWER(HEX(public_id)) FROM ticket_entries') === item.ticket_id &&
      db('SELECT state FROM ticket_issue_outbox') === 'done', 'entry and credential persisted once');
    const qr = await request('/api/buyer/account.php', buyer, { action: 'qr_stored', ticket_id: item.ticket_id }, { 'X-CSRF-Token': buyer.csrf });
    check(qr.status === 200 && qr.body.qr?.startsWith('BRVTAL:T1:' + item.ticket_id + ':'), 'authorized QR');
    check(db('SELECT LOWER(HEX(token_hash)) FROM ticket_entry_credentials') === sha(Buffer.from(qr.body.qr.split(':').at(-1), 'base64url')), 'QR digest matches credential');
    const foreign = await request('/api/buyer/account.php', other);
    const denied = await request('/api/buyer/account.php', other, { action: 'qr_stored', ticket_id: item.ticket_id }, { 'X-CSRF-Token': other.csrf });
    check(foreign.status === 200 && foreign.body.data?.orders?.length === 0 && denied.status === 404 && !denied.body.qr, 'foreign buyer cannot read order or QR');
    check(existsSync('/fixture/mail.jsonl'), 'mail captured');
    const mail = readFileSync('/fixture/mail.jsonl', 'utf8').trim().split('\n').map(JSON.parse);
    const receipt = mail.filter(x => x.key === 'order:' + id + ':payment_approved');
    check(receipt.length === 1 && receipt[0].payload.to[0] === 'buyer@example.test' &&
      receipt[0].payload.text.includes(qr.body.qr), 'one captured receipt contains same credential');
    check(db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE template_key='payment_approved' AND state='accepted'") === '1', 'mail receipt persisted');
    check(readFileSync('/fixture/audit.jsonl', 'utf8').includes('"id":"tx-dynamic","status":200'), 'independent TLS lookup observed');
    if (process.env.BRVTAL_T31_RECOVERY === '1') {
      const actions = '/api/ticketing/admin-actions.php', entries = '/api/ticketing/admin-entries.php';
      const staff = async name => {
        const session = {};
        const start = await request('/api/index.php/auth', session);
        check(start.status === 200 && start.body.authenticated === false, 'staff challenge');
        const response = await request('/api/index.php/auth', session, {email: name+'@example.test', password:'T31 staff fixture only!'});
        check(response.status === 200 && response.body.ok && /^[a-f0-9]{64}$/.test(response.body.csrf), 'staff login');
        session.csrf=response.body.csrf; return session;
      };
      const a=await staff('support-a'), b=await staff('support-b'), door=await staff('door-a');
      const post=(path,session,data)=>request(path,session,data,{'X-CSRF-Token':session.csrf});
      const key=()=>randomBytes(20).toString('hex');
      const resend=()=>({order_id:String(id),action:'resend',idempotency_key:key()});
      const first=resend(), second=resend(), entryId=Number(db('SELECT id FROM ticket_entries'));
      check(Number.isSafeInteger(entryId)&&entryId>0,'issued entry identity');
      const oldHash=db("SELECT payload_hash FROM ticket_mail_outbox WHERE message_key='order:"+id+":payment_approved'");
      const rotate={entry_id:entryId,action:'reissue',reason:'buyer_request',idempotency_key:key()};
      check((await post(actions,door,first)).status===403,'door cannot resend');
      const initial=await post(actions,a,first);
      check(initial.status===200&&initial.body.data?.email_queued===true,'first authenticated resend queued');
      check(db('SELECT COUNT(*) FROM ticket_entry_credentials')==='1','resend never rotates');
      const released=armDoorRace([actions,entries]);
      let [r1,r2]=await Promise.all([post(actions,a,second),post(entries,b,rotate)]);
      check(released(),'both authenticated POST requests arrived before forwarding');
      // InnoDB may reject one transaction on opposite lock order; retry the identical
      // request once, then prove exactly one receipt/rotation for each idempotency key.
      if(r1.status===503) r1=await post(actions,a,second);
      if(r2.status===503) r2=await post(entries,b,rotate);
      check(r1.status===200&&r1.body.data?.email_queued===true&&r2.status===200&&r2.body.data?.qr,'concurrent recovery and rotation');
      const replay=await post(actions,a,second);
      check(replay.status===200&&replay.body.data?.replayed===true&&replay.body.data.receipt_id===r1.body.data.receipt_id,'same resend receipt');
      const rotateReplay=await post(entries,b,rotate);
      check(rotateReplay.status===200&&rotateReplay.body.data?.replayed===true&&!rotateReplay.body.data.qr,'rotation replay has no bearer');
      const current=await post('/api/buyer/account.php',buyer,{action:'qr_stored',ticket_id:item.ticket_id});
      check(current.status===200&&current.body.qr===r2.body.data.qr&&current.body.qr!==qr.body.qr,'account recovers active rotated QR');
      check((await post('/api/buyer/account.php',other,{action:'qr_stored',ticket_id:item.ticket_id})).status===404,'foreign account denied after rotation');
      check(db('SELECT COUNT(*) FROM ticket_entry_credentials')==='2'&&db("SELECT COUNT(*) FROM ticket_entry_credentials WHERE status='active'")==='1'&&db('SELECT COUNT(*) FROM ticket_order_action_requests')==='2','exact receipts and one rotation');
      for(let n=0;n<8&&db("SELECT COUNT(*) FROM ticket_mail_outbox WHERE state='queued'")!=='0';n++) worker();
      const sent=readFileSync('/fixture/mail.jsonl','utf8').trim().split('\n').map(JSON.parse).filter(x=>x.key.startsWith('order:'+id+':resend:'));
      check(sent.length===2&&sent.every(x=>x.payload.to[0]==='buyer@example.test'&&['text','html'].every(f=>x.payload[f].includes('/buyer/')&&!x.payload[f].includes('BRVTAL:T1:')&&!x.payload[f].includes('token='))),'two mock deliveries contain only authenticated recovery');
      check(db("SELECT payload_hash FROM ticket_mail_outbox WHERE message_key='order:"+id+":payment_approved'")===oldHash&&db('SELECT status FROM ticket_orders')==='paid'&&db('SELECT status FROM ticket_inventory_holds')==='consumed','historic mail and financial state preserved');
      const start=execFileSync('php',['-r','echo (new DateTimeImmutable("now",new DateTimeZone("America/Bogota")))->modify("-5 minutes")->format("Y-m-d H:i:s");'],{encoding:'utf8'}).trim();
      check(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(start),'synthetic admission clock');
      db("UPDATE events SET event_date='"+start+"' WHERE id=1");
      const scan=token=>post('/api/ticketing/checkin.php',door,{event_id:1,device_id:'fixture-2101',request_id:randomBytes(16).toString('hex'),qr:token});
      const previous=await scan(qr.body.qr), admitted=await scan(current.body.qr), repeated=await scan(current.body.qr);
      check(previous.status===409&&previous.body.reason==='credential_revoked'&&admitted.status===200&&admitted.body.ok&&repeated.status===409&&repeated.body.reason==='already_used','old QR denied and current admitted exactly once');
      check(db("SELECT COUNT(*) FROM ticket_checkins WHERE outcome='accepted'")==='1','durable unique admission');
      console.log('T31_RESEND_STACK_PASS: authenticated recovery, concurrent rotation, immutable mail and single admission');
    } else {
      await checkinIssued({ check, db, request, qr: qr.body.qr, ticketId: item.ticket_id, armDoorRace });
      const staff = async name => {
        const session = {};
        const begin=await request('/api/index.php/auth',session);
        check(begin.status===200&&!begin.body.authenticated,'attendee staff challenge');
        const result=await request('/api/index.php/auth',session,{email:name+'@example.test',password:'T31 staff fixture only!'});
        check(result.status===200&&result.body.ok&&session.cookie?.startsWith('BRVTAL_ADMIN='),'attendee real login');
        return session;
      };
      const one=await staff('door-a'), two=await staff('door-b'), denied=await staff('no-door');
      const path='/api/ticketing/admin-attendees.php?event_id=1';
      const audit=db('SELECT COUNT(*) FROM ticket_checkins');
      const entryId=db('SELECT id FROM ticket_entries');
      const forbid=async(session,status,url=path)=>{
        const r=await request(url,session);
        check(r.status===status&&!r.body.ok&&!r.body.data&&r.headers['cache-control']?.includes('no-store'),'attendee denied without rows or counts');
      };
      await forbid({},401); await forbid(denied,403);
      const first=await request(path+'&limit=1',one);
      check(first.status===200&&first.body.read_only===true&&first.headers['cache-control']?.includes('no-store'),'attendee read-only no-store');
      const expected={folio:'E1-'+entryId,ticket_type_id:1,kind:'purchase',status:'used'};
      check(JSON.stringify(first.body.data.rows)===JSON.stringify([expected])&&!first.body.data.has_more,'used entry, strict projection');
      check(JSON.stringify((await request(path,two)).body.data)===JSON.stringify(first.body.data),'second global door operator');
      for(const query of ['event_id=2&folio=E1-'+entryId,'event_id=2&folio=E2-'+entryId,'event_id=2&cursor=E2-'+entryId]){
        const r=await request('/api/ticketing/admin-attendees.php?'+query,two);
        check(r.status===200&&JSON.stringify(r.body.data)==='{"rows":[],"has_more":false,"next_cursor":null}','foreign folio and cursor non-disclosure');
      }
      await forbid(one,422,path+'&limit=51');
      await forbid(one,422,path+'&q=buyer%40example.test');
      db("UPDATE admins SET staff_role='viewer' WHERE email='door-a@example.test'");
      await forbid(one,403);
      db("UPDATE admins SET is_active=0 WHERE email='door-b@example.test'");
      await forbid(two,401);
      check(db('SELECT COUNT(*) FROM ticket_checkins')===audit&&db('SELECT status FROM ticket_entries')==='used','attendee GET does not scan or mutate');
      console.log('T31_ATTENDEES_STACK_PASS');

    }
  } finally {
    if (race) {
      clearTimeout(race.timer);
      for (const [req,res] of race.pending) { req.resume(); res.destroy(); }
    }
    proxy.close();
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  // Do not print assertion operands, raw responses, SQL errors, QR or cookies.
  test('T31 real checkout, payment, issuance, mail and buyer isolation', async () => {
    try { await run(); } catch (error) {
      throw new Error(error instanceof Error && /^[a-zA-Z0-9 ,:._-]{1,120}$/.test(error.message)
        ? error.message : 'fixture operation failed');
    }
  });
}
