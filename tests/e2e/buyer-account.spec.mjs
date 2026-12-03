import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';

test.use({locale:'es-CO',timezoneId:'America/Bogota'});

const root = process.cwd();
const html = readFileSync(join(root, 'buyer/index.php'), 'utf8');
const config = readFileSync(join(root, 'config/buyer_account.php'), 'utf8');
const api = readFileSync(join(root, 'api/buyer/account.php'), 'utf8');
const url = 'http://127.0.0.1:4173/buyer/index.php';
const base = { public_id:'0123456789abcdef0123456789abcdef', event_title:'Noche sintética', event_date:'2026-12-12 21:00:00', venue:'Club sintético', currency:'COP', total_cop:25000, created_at_utc:'2026-11-01 21:00:00' };
const paid = { ...base, order_number:77, status:'paid', payment_channel:'wompi', payment_status:'verified', items:[
  {name:'General',quantity:1,ticket_id:'abcdefabcdefabcdefabcdefabcdefab',status:'issued',qr_requires_original_token:true},
  {name:'General',quantity:1,ticket_id:'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',status:'used',qr_requires_original_token:true},
  {name:'General',quantity:1,ticket_id:'cccccccccccccccccccccccccccccccc',status:'revoked',qr_requires_original_token:false},
]};
async function fakeAccount(page, rows, qrStatus=200, markup=html) {
  const requests = [];
  await page.route(url, route=>route.fulfill({ contentType:'text/html', body:markup }));
  await page.route('**/api/buyer/auth.php', route=>route.fulfill({ contentType:'application/json', body:JSON.stringify({ok:true,authenticated:true,csrf:'fake-csrf'}) }));
  await page.route('**/api/buyer/account.php**', route=>{
    requests.push({method:route.request().method(),url:route.request().url(),headers:route.request().headers(),data:route.request().postDataJSON?.()});
    if(route.request().method()==='POST') return route.fulfill({status:qrStatus,contentType:'application/json',body:JSON.stringify(qrStatus===200
      ? {ok:true,qr:'BRVTAL:T1:'+route.request().postDataJSON().ticket_id+':'+'A'.repeat(43),filename:'entrada.txt'}
      : {ok:false,error:'TICKET_UNAVAILABLE'})});
    const pageNo=Number(new URL(route.request().url()).searchParams.get('page')||0);
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:{orders:pageNo?[]:rows,has_more:!!rows.length&&!pageNo,page:pageNo}})});
  });
  return requests;
}

test('T14 protects buyer, order and credential boundaries without Resend coupling', () => {
  expect(api).toContain('brvtalBuyerSessionStart()');
  expect(api).toContain('brvtalBuyerAccountAuthorized($db,$buyer)');
  expect(api).toContain('brvtalBuyerCsrfValid(');
  expect(api).toContain("'TICKET_UNAVAILABLE'");
  expect(api).toContain('Cache-Control: private, no-store');
  expect(config).toContain('o.buyer_id=?');
  expect(config).toContain('t.public_id=UNHEX(?) AND o.buyer_id=?');
  expect(config).toContain('brvtal_ticket_issue_download($db,$buyerId');
  expect(config).not.toMatch(/resend|admin_id|UPDATE ticket_|DELETE FROM ticket_/i);
  expect(api).not.toMatch(/admin_id|password_hash|ticket_payment_attempts|resend/i);
});

test('mobile: empty orders and filters are clear and do not reveal a QR', async ({page}) => {
  await page.setViewportSize({width:390,height:780});
  const calls=await fakeAccount(page,[]);
  await page.goto(url);
  await expect(page.getByRole('heading',{name:'Mis compras'})).toBeVisible();
  await expect(page.getByRole('status').first()).toHaveText('');
  await expect(page.getByRole('heading',{name:'Todavía no tienes compras'})).toBeVisible();
  await expect(page.getByRole('heading',{name:'Todavía no tienes compras'})).toHaveAttribute('aria-live','polite');
  await expect(page.getByRole('region',{name:'Entrada QR'})).toBeHidden();
  await page.getByLabel('Desde').fill('2026-11-01');
  await page.getByRole('button',{name:'Aplicar filtros'}).click();
  await expect(page.getByRole('heading',{name:'No encontramos compras con esos filtros'})).toBeVisible();
  expect(calls.some(x=>x.url.includes('from=2026-11-01'))).toBe(true);
});

test('desktop: pending, expired, used, revoked, paid and secure scannable PNG download', async ({page}) => {
  await page.setViewportSize({width:1280,height:900});
  const calls=await fakeAccount(page,[paid,{...base,public_id:'p',status:'pending',payment_channel:'none',payment_status:'no_payment',items:[]},
    {...base,public_id:'e',status:'expired',payment_channel:'none',payment_status:'no_payment',items:[]},
    {...base,public_id:'f',status:'failed',payment_channel:'none',payment_status:'no_payment',items:[]}]);
  await page.goto(url);
  await expect(page.getByText('Noche sintética').first()).toBeVisible();
  await expect(page.getByText('Pago pendiente').first()).toBeVisible();
  // #1950: the order number matches the Wompi reference BW7-<n>-….
  await expect(page.getByText(/^Pedido #77 · /)).toBeVisible();
  await expect(page.getByText(/Expirado/)).toBeVisible();
  await expect(page.getByText(/Rechazado/)).toBeVisible();
  await expect(page.getByText(/Usada/)).toBeVisible();
  await expect(page.getByText(/Revocada/)).toBeVisible();
  expect(await page.getByRole('button',{name:'Ver QR'}).count()).toBe(1);
  await page.getByRole('button',{name:'Ver QR'}).click();
  await page.getByLabel('Credencial original').fill('A'.repeat(43));
  await page.getByRole('button',{name:'Mostrar QR'}).click();
  const code=page.locator('#qr-output svg');
  await expect(code).toBeVisible();
  expect(await code.locator('rect').count()).toBeGreaterThan(400);
  expect(calls.find(x=>x.method==='POST')?.headers['x-csrf-token']).toBe('fake-csrf');
  expect(calls.find(x=>x.method==='POST')?.data?.ticket_id).toBe('abcdefabcdefabcdefabcdefabcdefab');
  expect(page.url()).not.toContain('BRVTAL:T1:');
  const download=page.waitForEvent('download');
  await page.getByRole('button',{name:'Descargar QR PNG'}).click();
  expect((await download).suggestedFilename()).toBe('entrada-brvtal.png');
});

test('mobile: invalid/revoked token remains hidden and pagination stays read-only', async ({page}) => {
  await page.setViewportSize({width:360,height:720});
  const calls=await fakeAccount(page,[paid],404);
  await page.goto(url);
  await page.getByRole('button',{name:'Ver QR'}).click();
  await page.getByLabel('Credencial original').fill('A'.repeat(43));
  await page.getByRole('button',{name:'Mostrar QR'}).click();
  await expect(page.getByText(/No se pudo autorizar esta entrada/)).toBeVisible();
  await expect(page.locator('#qr-output svg')).toHaveCount(0);
  await page.getByRole('button',{name:'Ver más pedidos'}).click();
  expect(calls.some(x=>x.method==='GET'&&x.url.includes('page=1'))).toBe(true);
});

test('API read failure is accessible, without misreporting success', async ({page}) => {
  await page.route(url, route=>route.fulfill({contentType:'text/html',body:html}));
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,authenticated:true,csrf:'test'})}));
  await page.route('**/api/buyer/account.php**',route=>route.fulfill({status:503,contentType:'application/json',body:'{}'}));
  await page.goto(url);
  await expect(page.getByRole('status').first()).toContainText('No pudimos cargar tus compras');
  await expect(page.getByRole('button',{name:'Ver más pedidos'})).toBeHidden();
});

// #1978: account-owned QR without manual token, with real responsive captures.
test('buyer can open and download a stored QR at 390 and 1440 px', async ({page},testInfo) => {
  for(const width of [390,1440]){
    await page.setViewportSize({width,height:900});
    const stored={...paid,items:[{...paid.items[0],qr_stored:true}]};
    const calls=await fakeAccount(page,[stored]);
    await page.goto(url);
    await expect(page.getByRole('button',{name:'Ver QR'})).toBeVisible();
    await page.screenshot({path:testInfo.outputPath('account-'+width+'-before.png')});
    await page.getByRole('button',{name:'Ver QR'}).click();
    await expect(page.locator('#qr-output svg')).toBeVisible();
    await expect(page.getByLabel('Credencial original')).toBeHidden();
    expect(calls.find(x=>x.method==='POST')?.data?.action).toBe('qr_stored');
    expect(calls.find(x=>x.method==='POST')?.headers['x-csrf-token']).toBe('fake-csrf');
    await page.screenshot({path:testInfo.outputPath('account-'+width+'-after.png')});
    const download=page.waitForEvent('download');
    await page.getByRole('button',{name:'Descargar QR PNG'}).click();
    expect((await download).suggestedFilename()).toBe('entrada-brvtal.png');
  }
});

test('stored QR owner mismatch yields 404-equivalent and no visible QR', async ({page}) => {
  const stored={...paid,items:[{...paid.items[0],qr_stored:true}]};
  await fakeAccount(page,[stored],404);
  await page.goto(url);
  await page.getByRole('button',{name:'Ver QR'}).click();
  await expect(page.getByText(/No se pudo autorizar esta entrada/)).toBeVisible();
  await expect(page.locator('#qr-output svg')).toHaveCount(0);
  await expect(page.getByLabel('Credencial original')).toBeVisible();
});

test('stale QR response cannot replace a newer selected ticket', async ({page}) => {
  const first='abcdefabcdefabcdefabcdefabcdefab', second='dddddddddddddddddddddddddddddddd';
  const withTwo={...paid,items:[
    {...paid.items[0],ticket_id:first,qr_stored:true},
    {...paid.items[0],ticket_id:second,qr_stored:true}
  ]};
  let releaseFirst;
  const delayed=new Promise(resolve=>{releaseFirst=resolve;});
  await page.route(url,route=>route.fulfill({contentType:'text/html',body:html}));
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({contentType:'application/json',
    body:JSON.stringify({ok:true,authenticated:true,csrf:'fake-csrf'})}));
  await page.route('**/api/buyer/account.php**',async route=>{
    if(route.request().method()==='GET')return route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,data:{orders:[withTwo],has_more:false,page:0}})});
    const id=route.request().postDataJSON()?.ticket_id;
    if(id===first)await delayed;
    return route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,qr:'BRVTAL:T1:'+id+':'+'A'.repeat(43)})});
  });
  await page.goto(url);
  const buttons=page.getByRole('button',{name:'Ver QR'});
  await expect(buttons).toHaveCount(2);
  await buttons.nth(0).click();
  await buttons.nth(1).click();
  await expect(page.locator('#qr-output svg')).toBeVisible();
  const freshSvg=await page.locator('#qr-output').innerHTML();
  releaseFirst();
  await page.waitForTimeout(100);
  expect(await page.locator('#qr-output').innerHTML()).toBe(freshSvg);
  await expect(page.locator('#qr-feedback')).toContainText('QR autorizado');
});

test('switching from pending stored QR to legacy ticket restores the manual submit', async ({page}) => {
  const storedId='abcdefabcdefabcdefabcdefabcdefab';
  const legacyId='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
  const two={...paid,items:[
    {...paid.items[0],ticket_id:storedId,qr_stored:true},
    {...paid.items[0],ticket_id:legacyId,qr_stored:false}
  ]};
  let releaseStored;
  const pending=new Promise(resolve=>{releaseStored=resolve;});
  await page.route(url,route=>route.fulfill({contentType:'text/html',body:html}));
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({contentType:'application/json',
    body:JSON.stringify({ok:true,authenticated:true,csrf:'fake-csrf'})}));
  const sent=[];
  await page.route('**/api/buyer/account.php**',async route=>{
    if(route.request().method()==='GET')return route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,data:{orders:[two],has_more:false,page:0}})});
    const body=route.request().postDataJSON();sent.push(body);
    if(body.ticket_id===storedId)await pending;
    return route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,qr:'BRVTAL:T1:'+body.ticket_id+':'+'A'.repeat(43)})});
  });
  await page.goto(url);
  const buttons=page.getByRole('button',{name:'Ver QR'});
  await expect(buttons).toHaveCount(2);
  await buttons.nth(0).click();
  await buttons.nth(1).click();
  const submit=page.getByRole('button',{name:'Mostrar QR'});
  await expect(submit).toBeEnabled();
  await page.getByLabel('Credencial original').fill('A'.repeat(43));
  await submit.click();
  await expect(page.locator('#qr-output svg')).toBeVisible();
  const expectedSvg=await page.locator('#qr-output').innerHTML();
  releaseStored();
  await page.waitForTimeout(100);
  expect(await page.locator('#qr-output').innerHTML()).toBe(expectedSvg);
  expect(sent.some(x=>x.ticket_id===legacyId&&x.action==='qr')).toBe(true);
  await expect(page.locator('#qr-feedback')).toContainText('QR autorizado');
});

// #2184: actual rendered screen and print media, synthetic credentials only.
for(const width of [390,1440]){
  test(`authenticated account PDF pass at ${width}px`,async ({page},testInfo)=>{
    await page.setViewportSize({width,height:900});
    for(const name of ['buyer-access.css','buyer-account.css']){
      await page.route('**/css/'+name+'*',route=>route.fulfill({contentType:'text/css',body:readFileSync(join(root,'css',name))}));
    }
    const eligible={...paid,items:[{...paid.items[0],qr_stored:true},...paid.items.slice(1)]};
    const cancelled={...base,public_id:'cancelled',status:'cancelled',items:[{...paid.items[0],ticket_id:'f'.repeat(32)}]};
    const calls=await fakeAccount(page,[eligible,cancelled]);
    await page.goto(url);
    const action=page.getByRole('button',{name:'Descargar pase (PDF)'});
    await expect(action).toHaveCount(1);
    await expect(page.locator('#pass-details')).toBeHidden();
    await testInfo.attach('account-pass-before-'+width,{body:await page.screenshot({fullPage:true}),contentType:'image/png'});
    await page.evaluate(()=>{window.__passPrints=0;window.print=()=>{window.__passPrints++;};});
    await action.click();
    const print=page.getByRole('button',{name:'Imprimir / guardar PDF'});
    await expect(print).toBeVisible();
    await expect(page.locator('#pass-details')).toContainText('Noche sintética');
    await expect(page.locator('#pass-details')).toContainText('12 de diciembre de 2026');
    await expect(page.locator('#pass-details')).toContainText('Club sintético');
    await expect(page.locator('#pass-details')).toContainText('General');
    await expect(page.locator('#pass-details')).toContainText('ABCDEFAB');
    await expect(page.locator('#qr-output svg')).toBeVisible();
    expect(calls.find(x=>x.method==='POST')?.data?.ticket_id).toBe(paid.items[0].ticket_id);
    await print.focus();await print.press('Enter');
    expect(await page.evaluate(()=>window.__passPrints)).toBe(1);
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.emulateMedia({media:'print'});
    await expect(page.locator('#pass-details')).toBeVisible();
    await expect(page.locator('#qr-output svg')).toBeVisible();
    await expect(page.locator('#orders')).toBeHidden();
    await expect(page.locator('#qr-form')).toBeHidden();
    await expect(print).toBeHidden();
    await testInfo.attach('account-pass-after-'+width,{body:await page.screenshot({fullPage:true}),contentType:'image/png'});
    await page.emulateMedia({media:'screen'});
    await page.getByRole('button',{name:'Aplicar filtros'}).click();
    await expect(page.locator('#pass-details')).toBeHidden();
    await expect(print).toBeHidden();
    expect(await page.evaluate(()=>document.body.classList.contains('account-pass-ready'))).toBe(false);
  });
}

test('failed legacy pass authorization never enables print',async ({page})=>{
  await fakeAccount(page,[paid],404);await page.goto(url);
  await page.getByRole('button',{name:'Descargar pase (PDF)'}).click();
  await page.getByLabel('Credencial original').fill('A'.repeat(43));
  await page.getByRole('button',{name:'Mostrar QR'}).click();
  await expect(page.locator('#qr-feedback')).toContainText('No se pudo autorizar');
  await expect(page.locator('#pass-details')).toBeHidden();
  await expect(page.locator('#print-pass')).toBeHidden();
});


// #2188: separate courtesy projection, actual base/candidate CSS and synthetic credentials.
const courtesyBase={origin:'courtesy',event_id:91,event_title:'Invitación sintética',
  event_date:'2026-12-12 21:00:00',venue:'Club sintético',name:'Acceso general',
  created_at_utc:'2026-11-01 21:00:00',refundable:false};
const courtesyRows=[
  {...courtesyBase,status:'issued',ticket_id:'dddddddddddddddddddddddddddddddd',qr_stored:true},
  {...courtesyBase,status:'revoked',ticket_id:'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',qr_stored:false},
  {...courtesyBase,status:'used',ticket_id:'ffffffffffffffffffffffffffffffff',qr_stored:false},
  {...courtesyBase,status:'expired',ticket_id:'11111111111111111111111111111111',qr_stored:false},
  {...courtesyBase,status:'issued',ticket_id:'22222222222222222222222222222222',qr_stored:false},
];
for(const width of [390,1440]){
  test(`#2188 separate courtesy and stored QR at ${width}px`,async ({page},testInfo)=>{
    await page.setViewportSize({width,height:900});
    const baseline=process.env.BRVTAL_COURTESY_VISUAL_BASE_DIR;
    let source=baseline||root,deny=false;
    const calls=[];
    await page.route(url,route=>route.fulfill({contentType:'text/html',
      body:readFileSync(join(source,'buyer/index.php'),'utf8')}));
    for(const file of ['buyer-account.css','buyer-access.css']){
      await page.route('**/css/'+file+'*',route=>route.fulfill({contentType:'text/css',
        body:readFileSync(join(source,'css',file),'utf8')}));
    }
    await page.route('**/api/buyer/auth.php',route=>route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,authenticated:true,csrf:'synthetic-csrf'})}));
    await page.route('**/api/buyer/refunds.php',route=>route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,data:[]})}));
    await page.route('**/api/buyer/account.php**',route=>{
      const request=route.request();
      if(request.method()==='POST'){
        calls.push(request.postDataJSON());
        return route.fulfill({status:deny?404:200,contentType:'application/json',
          body:JSON.stringify(deny?{ok:false}:{ok:true,qr:'BRVTAL:T1:'+courtesyRows[0].ticket_id+':'+'A'.repeat(43)})});
      }
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:{
        orders:[],has_more:false,courtesies:courtesyRows,courtesies_has_more:false,page:0}})});
    });
    const capture=async stage=>{
      await page.evaluate(async()=>{await document.fonts.ready;});
      await testInfo.attach(`2188-${stage}-${width}.png`,{
        body:await page.screenshot({fullPage:true,animations:'disabled'}),contentType:'image/png'});
    };
    if(baseline){
      await page.goto(url);
      await expect(page.getByRole('heading',{name:'Todavía no tienes compras'})).toBeVisible();
      await expect(page.locator('#refund-items')).toContainText('Sin solicitudes');
      await capture('before');
      source=root;
    }
    await page.goto(url);
    const section=page.getByRole('region',{name:'Tus cortesías'});
    await expect(section).toBeVisible();
    await expect(page.locator('#orders')).toContainText('No tienes compras');
    await expect(section.getByText('Cortesía',{exact:true})).toHaveCount(5);
    for(const state of ['Vigente','Usada','Anulada','Vencida'])await expect(section.getByText(state,{exact:true}).first()).toBeVisible();
    await expect(section.getByRole('button',{name:'Ver QR'})).toHaveCount(1);
    await expect(section.locator('article').filter({hasText:'Anulada'}).getByRole('button')).toHaveCount(0);
    await expect(section).not.toContainText(/Pago:|Reembolso|Solicitar devolución|COP/);
    await expect(page.locator('#event-select option[value="91"]')).toHaveText('Invitación sintética');
    await section.getByRole('button',{name:'Ver QR'}).click();
    await expect(page.locator('#qr-output svg')).toBeVisible();
    await expect(page.getByLabel('Credencial original')).toBeHidden();
    expect(calls).toEqual([{action:'qr_stored',ticket_id:courtesyRows[0].ticket_id}]);
    expect(await page.locator('body').innerText()).not.toContain('A'.repeat(43));
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
    if(baseline)await capture('after');
    deny=true;
    await section.getByRole('button',{name:'Ver QR'}).click();
    await expect(page.locator('#qr-feedback')).toContainText('No se pudo autorizar');
    await expect(page.locator('#qr-output svg')).toHaveCount(0);
    await expect(page.getByLabel('Credencial original')).toBeHidden();
  });
}

test('#2188 courtesy-only pagination, filtering and empty state',async ({page})=>{
  const queries=[];
  await page.route(url,route=>route.fulfill({contentType:'text/html',body:html}));
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({contentType:'application/json',
    body:JSON.stringify({ok:true,authenticated:true,csrf:'fake-csrf'})}));
  await page.route('**/api/buyer/refunds.php',route=>route.fulfill({contentType:'application/json',body:'{"data":[]}'}));
  await page.route('**/api/buyer/account.php**',route=>{
    const q=new URL(route.request().url()).searchParams;queries.push(q);
    const filtered=q.has('event_id'),next=q.get('page')==='1';
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:{
      orders:[],has_more:false,courtesies:filtered?[]:[courtesyRows[next?1:0]],
      courtesies_has_more:!filtered&&!next}})});
  });
  await page.goto(url);
  const section=page.getByRole('region',{name:'Tus cortesías'});
  await expect(section.getByText('Vigente')).toBeVisible();
  await page.getByRole('button',{name:'Ver más entradas'}).click();
  await expect(section.getByText('Anulada')).toBeVisible();
  expect(queries.some(q=>q.get('page')==='1')).toBe(true);
  await page.locator('#event-select').selectOption('91');
  await page.getByRole('button',{name:'Aplicar filtros'}).click();
  await expect(section).toContainText('No tienes cortesías en esta vista.');
  expect(queries.some(q=>q.get('event_id')==='91'&&q.get('page')==='0')).toBe(true);
  await expect(page.locator('#qr-output')).toBeHidden();
});


// #2052: same synthetic purchase, pre-fix markup and corrected projection.
// Preserve synthetic captures in the downloadable job log: the existing
// Chromium artifact exporter does not include these account attachments.
// Do not emit screenshots from other branches or authenticated production.
function logAccount2052Capture(stage, width, png) {
  if (process.env.GITHUB_ACTIONS !== 'true' || process.env.GITHUB_HEAD_REF !== 'work/issue-2052') return;
  if (png.readUInt32BE(16) !== width || png.length > 2 * 1024 * 1024) {
    throw new Error('Unexpected account evidence dimensions or size');
  }
  const sha = execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim();
  const hash = createHash('sha256').update(png).digest('hex');
  const chunks = png.toString('base64').match(/.{1,960}/g);
  console.log(`ACCOUNT2052-PNG ${sha} ${stage} ${width} ${png.readUInt32BE(20)} ${hash} ${chunks.length}`);
  chunks.forEach((chunk, i) => console.log(`ACCOUNT2052-DATA ${stage} ${width} ${i} ${chunk}`));
}
const account2052Baseline = '3f76c15678e0d6c31271406eff5ff1ba66d6c9b2';
async function routeAccount2052Styles(page, baseline = false) {
  const asset = path => baseline
    ? execFileSync('git', ['show', account2052Baseline + ':' + path])
    : readFileSync(join(root, path));
  await page.route(/\/css\/buyer-(?:access|account)\.css(?:\?.*)?$/, route =>
    route.fulfill({contentType:'text/css',body:asset(new URL(route.request().url()).pathname.slice(1))}));
  await page.route('**/assets/fonts/BrokenGlass.ttf', route =>
    route.fulfill({contentType:'font/ttf',body:asset('assets/fonts/BrokenGlass.ttf')}));
}
async function assertAccount2052Styles(page) {
  await expect(page.locator('body')).toHaveCSS('background-color','rgb(5, 5, 5)');
  await expect(page.locator('.account-layout')).toHaveCSS('display','grid');
  expect(await page.evaluate(async () => (await document.fonts.load('24px "Broken Glass"')).length)).toBeGreaterThan(0);
  await page.evaluate(() => document.fonts.ready);
}
for(const width of [390,1440]){
  test(`account quantities and channel evidence at ${width}px`,async ({page,browser},testInfo)=>{
    const partial={...paid,order_number:77,items:[
      paid.items[0],paid.items[2],{name:'VIP',quantity:1,ticket_id:null,status:'pending',qr_requires_original_token:false}
    ]};
    const offline={...base,order_number:78,status:'paid',payment_channel:'pos',payment_status:'registered_offline',items:[]};
    const pending={...base,order_number:79,status:'pending',payment_channel:'none',payment_status:'no_payment',
      items:[{name:'General',quantity:3,ticket_id:null,status:'pending',qr_requires_original_token:false}]};
    const uncertain={...base,order_number:80,status:'paid',payment_channel:'unknown',payment_status:'unavailable',items:[]};
    let beforePng;
    if(process.env.GITHUB_HEAD_REF==='work/issue-2052'){
      const before=await browser.newPage({viewport:{width,height:900},locale:'es-CO',timezoneId:'America/Bogota'});
      try{
        const baseline=execFileSync('git',['show',account2052Baseline + ':buyer/index.php'],{encoding:'utf8'});
        const old={...partial,payment_status:'declined',items:partial.items.map((item,i)=>({...item,quantity:i<2?2:1}))};
        await routeAccount2052Styles(before, true);
        await fakeAccount(before,[old,{...offline,payment_status:null},{...pending,payment_status:'pending'},{...uncertain,payment_status:null}],200,baseline);
        await before.goto(url);
        await assertAccount2052Styles(before);
        await expect(before.getByText('Cantidad: 2 · Entrada: Disponible')).toBeVisible();
        beforePng = await before.screenshot({fullPage:true,animations:'disabled'});
        await testInfo.attach('account-2052-before-'+width,{body:beforePng,contentType:'image/png'});
      }finally{await before.close();}
    }
    await page.setViewportSize({width,height:900});
    await routeAccount2052Styles(page);
    await fakeAccount(page,[partial,offline,pending,uncertain]);
    await page.goto(url);
    await assertAccount2052Styles(page);
    const orders=page.locator('#orders .account-order');
    await expect(orders).toHaveCount(4);
    await expect(orders.nth(0)).toContainText('Wompi verificado');
    await expect(orders.nth(0).locator('.ticket')).toHaveCount(3);
    await expect(orders.nth(0).getByText('Cantidad: 1 · Entrada: Disponible')).toBeVisible();
    await expect(orders.nth(0).getByText('Cantidad: 1 · Entrada: Revocada')).toBeVisible();
    await expect(orders.nth(0).getByText('Cantidad: 1 · Entrada: Sin emitir')).toBeVisible();
    await expect(orders.nth(1)).toContainText('Registrado en punto de venta');
    await expect(orders.nth(2)).toContainText('Sin pago confirmado');
    await expect(orders.nth(2)).toContainText('Cantidad: 3 · Entrada: Sin emitir');
    await expect(orders.nth(3)).toContainText('Evidencia no disponible');
    await expect(page.getByRole('button',{name:'Ver QR'})).toHaveCount(1);
    await expect(page.getByRole('button',{name:'Descargar pase (PDF)'})).toHaveCount(1);
    await page.getByRole('button',{name:'Ver QR'}).focus();
    await expect(page.getByRole('button',{name:'Ver QR'})).toBeFocused();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    const afterPng = await page.screenshot({fullPage:true,animations:'disabled'});
    await testInfo.attach('account-2052-after-'+width,{body:afterPng,contentType:'image/png'});
    if (beforePng) {
      logAccount2052Capture('before', width, beforePng);
      logAccount2052Capture('after', width, afterPng);
    }
  });
}

// #2133: screenshot evidence is emitted only from its own synthetic CI branch.
function logRecoveryCapture(stage,width,png){
  if(process.env.GITHUB_ACTIONS!=='true'||process.env.GITHUB_HEAD_REF!=='work/issue-2133')return;
  expect(png.readUInt32BE(16)).toBe(width);
  const sha=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
  const chunks=png.toString('base64').match(/.{1,960}/g);
  console.log(`ACCOUNT2133-PNG ${sha} ${stage} ${width} ${png.readUInt32BE(20)} ${createHash('sha256').update(png).digest('hex')} ${chunks.length}`);
  chunks.forEach((chunk,i)=>console.log(`ACCOUNT2133-DATA ${stage} ${width} ${i} ${chunk}`));
}
for(const width of [390,1440]){
  test(`authenticated recovery preferences at ${width}px`,async ({page,browser},testInfo)=>{
    if(process.env.GITHUB_HEAD_REF==='work/issue-2133'){
      const before=await browser.newPage({viewport:{width,height:900},locale:'es-CO',timezoneId:'America/Bogota'});
      try{
        const baseline=execFileSync('git',['show','6a6babf8f619b866b6c22a994e0929ba99eac109:buyer/index.php'],{encoding:'utf8'});
        await routeAccount2052Styles(before);
        await fakeAccount(before,[paid],200,baseline);
        await before.goto(url);
        await assertAccount2052Styles(before);
        await expect(before.locator('#orders .account-order')).toHaveCount(1);
        const png=await before.screenshot({fullPage:true,animations:'disabled'});
        await testInfo.attach('recovery-before-'+width,{body:png,contentType:'image/png'});
        logRecoveryCapture('before',width,png);
      }finally{await before.close();}
    }
    await page.setViewportSize({width,height:900});
    await routeAccount2052Styles(page);
    await fakeAccount(page,[paid]);
    let releaseLoad,fail=true,posts=[];
    const gate=new Promise(resolve=>{releaseLoad=resolve;});
    await page.route('**/api/buyer/account.php**',async route=>{
      const request=route.request(),query=new URL(request.url()).searchParams;
      if(request.method()==='POST'){
        posts.push({body:request.postDataJSON(),csrf:request.headers()['x-csrf-token']});
        return route.fulfill({status:fail?503:200,json:fail?{ok:false}:{ok:true,state:'revoked'}});
      }
      if(query.has('recovery_preferences')){
        await gate;
        return route.fulfill({json:{ok:true,data:[{event_id:12,event_title:'Noche sintética',state:'active'}]}});
      }
      return route.fulfill({json:{ok:true,data:{orders:[paid],has_more:false,recovery_preferences_available:true}}});
    });
    await page.goto(url);
    await expect(page.getByText('Cargando preferencias…')).toBeVisible();
    releaseLoad();
    await assertAccount2052Styles(page);
    const panel=page.locator('#recovery-preferences');
    const button=panel.getByRole('button',{name:'Retirar consentimiento de Noche sintética'});
    await expect(button).toBeVisible();
    await expect(panel.getByText('Consentimiento vigente')).toBeVisible();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    const png=await page.screenshot({fullPage:true,animations:'disabled'});
    await testInfo.attach('recovery-after-'+width,{body:png,contentType:'image/png'});
    logRecoveryCapture('after',width,png);
    await button.focus();await page.keyboard.press('Enter');
    await expect(panel.getByText('No pudimos confirmar la baja. Inténtalo de nuevo.')).toBeVisible();
    await expect(button).toBeEnabled();
    fail=false;await button.focus();await page.keyboard.press('Enter');
    await expect(panel.getByText('Consentimiento retirado',{exact:true})).toBeVisible();
    await expect(page.locator('#recovery-feedback')).toBeFocused();
    expect(posts).toEqual(Array(2).fill({body:{action:'recovery_optout',event_id:12},csrf:'fake-csrf'}));
    await expect(page.getByRole('button',{name:'Ver QR'})).toHaveCount(1);
  });
}
test('recovery preferences absent when account does not authorize them',async ({page})=>{
  const requests=await fakeAccount(page,[paid]);await page.goto(url);
  await expect(page.locator('#orders .account-order')).toHaveCount(1);
  await expect(page.locator('#recovery-preferences')).toBeHidden();
  expect(requests.some(r=>r.url.includes('recovery_preferences'))).toBe(false);
});

// #2418: authentic before/after captures of the same synthetic account.
const recoveryPolicyFixture = {version:'recovery-fixture-v1',
  text:'Prueba sintética: acepto recordatorios de recuperación de este evento.',ttl_days:30};
async function fakeRecoveryGrant(page,markup=html){
  await routeAccount2052Styles(page);
  const own={...paid,event_id:12},other={...base,event_id:21,event_title:'Otro evento propio',status:'pending',items:[]};
  await fakeAccount(page,[own,other],200,markup);
  await page.route('**/api/buyer/refunds.php',route=>route.fulfill({json:{ok:true,data:[]}}));
  const calls=[],policyReads=[];
  const state={available:true,synthetic:true,active:false,fence:null,fail:true,wrongEvent:false,missingFence:false};
  await page.route('**/api/buyer/account.php**',async route=>{
    const req=route.request(),query=new URL(req.url()).searchParams;
    if(req.method()==='POST'){
      const body=req.postDataJSON();
      calls.push({body,csrf:req.headers()['x-csrf-token']});
      if(body.action==='recovery_optout'){
        state.active=false;state.fence=7;
        return route.fulfill({json:{ok:true,state:'revoked'}});
      }
      if(state.fail){
        state.fence=5;
        return route.fulfill({status:409,json:{ok:false,error:'CONFLICT'}});
      }
      state.active=true;
      return route.fulfill({json:{ok:true,state:'active',generation:7}});
    }
    if(query.has('recovery_preferences')){
      return route.fulfill({json:{ok:true,data:[
        {event_id:12,event_title:own.event_title,state:state.active?'active':'revoked'},
        {event_id:33,event_title:'Preferencia propia',state:'revoked'},
      ]}});
    }
    if(query.has('recovery_policy')){
      const id=Number(query.get('event_id'));policyReads.push(id);
      const data={event_id:state.wrongEvent?999:id,purpose:'recovery_reminders',synthetic:state.synthetic,
        active:state.active,policy:recoveryPolicyFixture,after_generation:state.active?null:state.fence};
      if(state.missingFence)delete data.after_generation;
      return route.fulfill({json:{ok:true,data}});
    }
    return route.fulfill({json:{ok:true,data:{orders:[own,other],has_more:false,
      recovery_preferences_available:state.available}}});
  });
  return {calls,policyReads,state};
}
async function captureRecoveryGrant(page,testInfo,stage,width){
  await assertAccount2052Styles(page);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
  const png=await page.screenshot({path:testInfo.outputPath('2418-'+stage+'-'+width+'.png'),fullPage:true,animations:'disabled'});
  expect(png.readUInt32BE(16)).toBe(width);
  await testInfo.attach('2418-'+stage+'-'+width,{body:png,contentType:'image/png'});
  if(process.env.GITHUB_ACTIONS==='true'&&process.env.GITHUB_HEAD_REF==='work/issue-2418'){
    const sha=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
    const chunks=png.toString('base64').match(/.{1,960}/g);
    console.log('ACCOUNT2418-PNG '+[sha,stage,width,png.readUInt32BE(20),createHash('sha256').update(png).digest('hex'),chunks.length].join(' '));
    chunks.forEach((chunk,i)=>console.log('ACCOUNT2418-DATA '+[stage,width,i,chunk].join(' ')));
  }
}
for(const width of [390,1440]){
  test('2418 affirmative synthetic consent '+width+'px',async ({page,browser},testInfo)=>{
    if(process.env.GITHUB_HEAD_REF==='work/issue-2418'||process.env.BRVTAL_RECOVERY_UI_VISUAL==='1'){
      const before=await browser.newPage({viewport:{width,height:900},locale:'es-CO',timezoneId:'America/Bogota'});
      try{
        const baseline=execFileSync('git',['show','573f88509ce2474b618ea67204c8210c06b40d1f:buyer/index.php'],{encoding:'utf8'});
        await fakeRecoveryGrant(before,baseline);
        await before.goto(url);
        await expect(before.getByText('Consentimiento retirado',{exact:true})).toHaveCount(2);
        await expect(before.locator('#recovery-grant')).toHaveCount(0);
        await captureRecoveryGrant(before,testInfo,'before',width);
      }finally{await before.close();}
    }
    await page.setViewportSize({width,height:900});
    const {calls,policyReads,state}=await fakeRecoveryGrant(page);
    await page.goto(url);
    const panel=page.locator('#recovery-preferences'),select=panel.getByLabel('Evento para consultar consentimiento');
    const checkbox=panel.getByRole('checkbox'),button=panel.getByRole('button',{name:'Confirmar consentimiento'});
    await expect(select).toBeVisible();
    await expect(select.locator('option')).toHaveCount(4);
    await expect(select.locator('option[value="33"]')).toHaveText('Preferencia propia');
    await expect(select.locator('option[value="21"]')).toHaveText('Otro evento propio');
    expect(policyReads).toEqual([]);expect(calls).toEqual([]);
    await select.selectOption('12');
    await expect(panel.getByText(recoveryPolicyFixture.text,{exact:true})).toBeVisible();
    await expect(panel.getByText('Versión: '+recoveryPolicyFixture.version)).toBeVisible();
    await expect(checkbox).not.toBeChecked();await expect(button).toBeDisabled();
    expect(calls).toEqual([]);
    await captureRecoveryGrant(page,testInfo,'after',width);
    await checkbox.focus();await page.keyboard.press('Space');
    await button.focus();await page.keyboard.press('Enter');
    const error=panel.getByText('No pudimos confirmar el consentimiento. Consulta la política y acepta de nuevo.');
    await expect(error).toBeVisible();await expect(error).toBeFocused();
    await expect(panel.getByText('Consentimiento confirmado.',{exact:true})).toHaveCount(0);
    await expect(button).toBeHidden();
    expect(calls).toEqual([{body:{action:'recovery_grant',event_id:12,affirmative:true,
      purpose:'recovery_reminders',policy_version:recoveryPolicyFixture.version,after_generation:null},csrf:'fake-csrf'}]);
    await panel.getByRole('button',{name:'Consultar política de nuevo'}).click();
    await expect(checkbox).toBeVisible();await expect(checkbox).not.toBeChecked();
    await expect(button).toBeDisabled();
    state.fail=false;await checkbox.check();await button.click();
    await expect(panel.getByText('Consentimiento confirmado.',{exact:true})).toBeFocused();
    expect(calls[1]).toEqual({body:{...calls[0].body,after_generation:5},csrf:'fake-csrf'});
    await expect(button).toBeHidden();
    await select.selectOption('12');
    await expect(panel.getByText('Ya hay un consentimiento vigente para este evento.')).toBeVisible();
    await expect(button).toBeHidden();expect(calls).toHaveLength(2);
    await panel.getByRole('button',{name:'Retirar consentimiento de Noche sintética'}).click();
    await expect(panel.getByText('Consentimiento retirado',{exact:true})).toHaveCount(2);
    expect(calls[2]).toEqual({body:{action:'recovery_optout',event_id:12},csrf:'fake-csrf'});
    await expect(page.getByRole('button',{name:'Ver QR'})).toHaveCount(1);
  });
}
test('2418 non-synthetic, mismatched or incomplete policy never enables grant',async ({page})=>{
  const {calls,state}=await fakeRecoveryGrant(page);
  await page.goto(url);
  const panel=page.locator('#recovery-preferences'),select=panel.getByLabel('Evento para consultar consentimiento');
  const retry=panel.getByRole('button',{name:'Consultar política de nuevo'}),form=panel.locator('#recovery-grant');
  state.synthetic=false;await select.selectOption('12');
  await expect(retry).toBeVisible();await expect(form).toBeHidden();
  state.synthetic=true;state.wrongEvent=true;await retry.click();
  await expect(retry).toBeVisible();await expect(form).toBeHidden();
  state.wrongEvent=false;state.missingFence=true;await retry.click();
  await expect(retry).toBeVisible();await expect(form).toBeHidden();
  expect(calls).toEqual([]);
  state.available=false;await page.getByRole('button',{name:'Aplicar filtros'}).click();
  await expect(panel).toBeHidden();expect(calls).toEqual([]);
});
