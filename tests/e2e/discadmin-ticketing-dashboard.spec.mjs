import {test,expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
const read = path => readFileSync(path,'utf8');
const routePath = '**/api/ticketing/admin-dashboard.php*';
const fixture = rows => ({ok:true,dashboard:{timezone:'America/Bogota',period_basis:'order_created',current_basis:'all_channels_all_dates',rows}});
const row = (id=9,gross=0) => ({event_id:id,period:{gross_cop:gross,paid_orders:0,approved_cop:null,issued_units:0},
  alerts:{approved_without_full_issuance:0,mail_delivered:null},current:{capacity:90,accepted_accesses:4}});
const tabs = [['dashboard','Resumen','sale'],['orders','Pedidos','sale'],['entries','Boletas','sale'],['finance','Finanzas','money'],['door','Puerta','live']];
async function setup(page,role='admin') {
  await page.route('**/*',route=>route.abort());
  await page.route('**/discadmin/dashboard-2084-fixture.html',route=>route.fulfill({contentType:'text/html',body:
    '<!doctype html><html lang="es"><meta name="viewport" content="width=device-width,initial-scale=1">'
    +'<body style="background:#050505;color:#f4f5f6;font:14px system-ui;padding:16px"><main id="admin-module-host"></main></body></html>'}));
  for (const name of ['ticketing-dashboard','ticketing-orders','ticketing-finance']) {
    await page.route('**/discadmin/'+name+'.js*',route=>route.fulfill({contentType:'text/javascript',body:read('discadmin/'+name+'.js')}));
  }
  const visible = role==='door' ? tabs.filter(t=>['dashboard','door'].includes(t[0])) : tabs;
  const fragment = '<section class="ticketing" data-admin-module="ticketing" data-ticketing-role="'+role+'">'
    +'<div role="tablist" class="ticketing-tabs">'+visible.map(([id,label,group])=>'<button role="tab" id="tab-'+id+'" data-ticketing-tab="'+id+'" data-ticketing-tab-group="'+group+'" aria-selected="'+(id==='dashboard')+'">'+label+'</button>').join('')
    +'</div><div role="tabpanel" data-ticketing-panel><h2>Resumen</h2><p class="ticketing-empty">Aquí verás ventas, ingresos y lo que necesita atención de cada evento.</p></div></section>';
  await page.route('**/discadmin/ticketing.php',route=>route.fulfill({contentType:'text/html',body:fragment}));
  await page.goto('/discadmin/dashboard-2084-fixture.html');
  await page.addStyleTag({content:read('discadmin/ticketing.css')});
  await page.addScriptTag({content:read('discadmin/ticketing.js')});
  await page.evaluate(html=>{
    window.state={authed:true,section:'ticketing'};
    document.getElementById('admin-module-host').innerHTML=html;
  },fragment);
}
async function mount(page) { await page.evaluate(()=>window.BRVTALTicketing.mount()); }
async function consult(page) { await page.getByRole('button',{name:'Consultar',exact:true}).click(); }
async function capture(page,info,name) {
  const path=info.outputPath(name+'.png');
  await page.locator('[data-admin-module="ticketing"]').screenshot({path,animations:'disabled'});
  await info.attach(name,{path,contentType:'image/png'});
}
for (const width of [390,1440]) {
  test('2084 responsive evidence, keyboard, zero/unknown, loading/error/403 '+width,async({page},info)=>{
    await page.setViewportSize({width,height:900});
    await setup(page);
    await capture(page,info,'before-'+width);
    let mode='loading',release;
    const pending=new Promise(resolve=>{release=resolve;});
    await page.route(routePath,async route=>{
      if(mode==='loading') await pending;
      if(mode==='denied'||mode==='error') return route.fulfill({status:mode==='denied'?403:503,json:{ok:false}});
      return route.fulfill({json:fixture(mode==='empty'?[]:[row()])});
    });
    await mount(page);
    const root=page.locator('[data-ticketing-dashboard]');
    await expect(root.getByRole('status')).toHaveText('Consultando resumen…');
    mode='ok';release();
    await expect(root.getByRole('heading',{name:'Evento 9'})).toBeVisible();
    await expect(root.getByRole('row',{name:'Pedidos pagados 0'})).toBeVisible();
    await expect(root.getByRole('row',{name:'Wompi acreditado No disponible'})).toBeVisible();
    await expect(root.getByRole('table',{name:'Ocupación actual'}).getByRole('row',{name:'Accesos aceptados 4'})).toBeVisible();
    await root.getByLabel('Evento (ID)').focus();
    await expect(root.getByLabel('Evento (ID)')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(root.getByLabel('Desde (Bogotá)')).toBeFocused();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await capture(page,info,'after-'+width);
    for (const [next,message] of [['empty','No hay eventos para estos filtros.'],['denied','Sin permiso para consultar métricas comerciales.'],['error','No fue posible consultar Resumen. Vuelve a consultar.']]) {
      mode=next;await consult(page);
      await expect(root.getByRole('status')).toHaveText(message);
      await expect(root.getByRole('table')).toHaveCount(0);
    }
  });
}
test('2084 late responses cannot replace new filters or a re-entered tab',async({page})=>{
  await setup(page);
  let release,started;
  const slow=new Promise(resolve=>{release=resolve;});
  const received=new Promise(resolve=>{started=resolve;});
  await page.route(routePath,async route=>{
    const id=new URL(route.request().url()).searchParams.get('event_id');
    if(id==='1') {started();await slow;}
    await route.fulfill({json:fixture([row(Number(id)||9)])}).catch(()=>{});
  });
  await mount(page);
  await expect(page.getByRole('heading',{name:'Evento 9'})).toBeVisible();
  await page.getByLabel('Evento (ID)').fill('1');await consult(page);await received;
  await page.getByLabel('Evento (ID)').fill('2');await consult(page);
  await expect(page.getByRole('heading',{name:'Evento 2'})).toBeVisible();
  await page.evaluate(()=>window.BRVTALTicketing.selectTab('door'));
  await expect(page.getByRole('button',{name:'Abrir lector móvil de puerta'})).toBeVisible();
  await page.evaluate(()=>window.BRVTALTicketing.selectTab('dashboard'));
  await expect(page.getByRole('heading',{name:'Evento 9'})).toBeVisible();
  release();
  await expect(page.getByRole('heading',{name:'Evento 1'})).toHaveCount(0);
});
test('2084 puerta conserva lector y no consulta datos comerciales',async({page})=>{
  await setup(page,'door');
  let calls=0;await page.route(routePath,route=>{calls++;return route.fulfill({json:fixture([row()])});});
  await mount(page);
  await expect(page.getByText('Sin permiso para consultar métricas comerciales.')).toBeVisible();
  await expect(page.locator('[data-ticketing-dashboard]')).toHaveCount(0);
  await page.evaluate(()=>window.BRVTALTicketing.selectTab('door'));
  await expect(page.getByRole('button',{name:'Abrir lector móvil de puerta'})).toBeVisible();
  expect(calls).toBe(0);
});
test('2084 contextual navigation passes compatible filters before first request',async({page})=>{
  await setup(page);
  await page.route(routePath,route=>route.fulfill({json:fixture([row()])}));
  await page.route('**/discadmin/ticketing-orders.php*',route=>route.fulfill({contentType:'text/html',body:
    '<section data-ticketing-records><form data-ticketing-records-form><input name="kind" value="orders"><select name="status"></select><input name="event_id"><input name="from"><input name="to"></form><p data-ticketing-records-status></p><div data-ticketing-records-results></div><button data-ticketing-records-more></button><div data-ticketing-records-detail></div></section>'}));
  await page.route('**/api/ticketing/admin-orders.php*',route=>route.fulfill({json:{ok:true,data:{rows:[],has_more:false,next_cursor:null}}}));
  const php=read('discadmin/ticketing-finance.php');
  const fragment=php.slice(php.indexOf('<section data-finance-module'))
    .replace(/<script type="application\/json" data-finance-catalog>[\s\S]*?<\/script>/,'<script type="application/json" data-finance-catalog>{"ok":true,"events":[{"id":9,"title":"Evento de prueba"}]}</script>')
    .replace(/data-ledger-csrf="[^"]*"/,'data-ledger-csrf="fixture"');
  await page.route('**/discadmin/ticketing-finance.php',route=>route.fulfill({contentType:'text/html',body:fragment}));
  await page.route('**/api/ticketing/admin-finances.php*',route=>route.fulfill({json:{ok:true,rows:[]}}));
  await mount(page);
  for (const [button,path,tab] of [['Ver pedidos','admin-orders.php','Pedidos'],['Ver finanzas','admin-finances.php','Finanzas']]) {
    await page.getByLabel('Desde (Bogotá)').fill('2026-11-01');
    await page.getByLabel('Hasta (Bogotá)').fill('2026-11-28');
    await consult(page);
    await expect(page.getByRole('heading',{name:'Evento 9'})).toBeVisible();
    const requested=page.waitForRequest(req=>req.url().includes('/api/ticketing/'+path+'?'));
    await page.getByRole('button',{name:button,exact:true}).click();
    const params=new URL((await requested).url()).searchParams;
    expect([params.get('event_id'),params.get('from'),params.get('to')]).toEqual(['9','2026-11-01','2026-11-28']);
    await expect(page.getByRole('tab',{name:tab})).toBeFocused();
    await page.evaluate(()=>window.BRVTALTicketing.selectTab('dashboard'));
    await expect(page.getByRole('heading',{name:'Evento 9'})).toBeVisible();
  }
});
