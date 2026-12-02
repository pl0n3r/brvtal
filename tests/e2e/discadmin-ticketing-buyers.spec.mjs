import {test,expect} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
const read = path => readFileSync(path,'utf8');
const baseline = 'e423fec7b37a40f610f5b24148dc52140072a0f5';
const source = read('discadmin/ticketing-orders.js');
const styles = ['discadmin/admin-appearance.css','discadmin/admin-design-system.css','discadmin/ticketing.css']
  .map(read).join('\n') + '\nbody{margin:16px;background:var(--admin-bg);color:var(--admin-text)}'
  + '.ticketing{--text:var(--admin-text);--bg:var(--admin-bg);--line:var(--admin-border);--muted:var(--admin-muted-strong)}';
const fragment = kind => read('discadmin/ticketing-orders.php').split('<section data-ticketing-records')[1]
  .replace(/<\?= htmlspecialchars\(brvtal_admin_csrf_token\(\), ENT_QUOTES, 'UTF-8'\) \?>/,'synthetic-csrf')
  .replace(/<\?= \$kind === 'buyers' \? 'Compradores' : 'Pedidos' \?>/,kind==='buyers'?'Compradores':'Pedidos')
  .replace(/<\?= htmlspecialchars\(\$kind, ENT_QUOTES, 'UTF-8'\) \?>/,kind)
  .replace(/<\?php[\s\S]*?\?>/g,'');
const buyers = [{id:1,email:'uno@example.test',status:'active',order_count:2,paid_total_cop:90000},
  {id:2,email:'dos@example.test',status:'guest',order_count:1,paid_total_cop:0}];
const order = {id:91,event_id:6,status:'paid',total_cop:50000,created_at_utc:'2026-11-19 10:00:00',
  relations:{entries:{ids:[15],has_more:false,qr:'QR-NOT-FOR-UI'},refunds:{ids:[],has_more:false}}};
const json = (route,data) => route.fulfill({json:{ok:true,read_only:true,data}});
const fixtureData = (id,cursor) => ({
  buyer:{...buyers[id-1],name:id===1?'Comprador sintético':'NO MOSTRAR INVITADO'},
  lifetime:{orders:2,verified_collected_cop:90000,refund_cop:10000,net_after_refunds_cop:80000,unverified_orders:0,discrepancy_count:0,unavailable_count:0},
  cohort:{orders:1,verified_collected_cop:50000,refund_cop:0,net_after_refunds_cop:null,unverified_orders:1,discrepancy_count:0,unavailable_count:0},
  orders:{rows:cursor?[{...order,id:90,relations:{}}]:[order],next_cursor:cursor?null:91}
});
async function setup(page,{script=source, detail, orderDetail}={}) {
  // All network traffic is intercepted; never contact production or load real PII.
  await page.route('**/*',route=>route.abort());
  await page.route('**/discadmin/buyer-fixture.html*',route=>route.fulfill({contentType:'text/html',
    body:'<!doctype html><html lang="es" data-discadmin-appearance="dark"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+styles+'</style><div id="admin-module-host"></div><script>window.state={authed:true,section:"ticketing"}</script><script src="/discadmin/ticketing.js?v=synthetic"></script></html>'}));
  await page.route('**/discadmin/ticketing.js*',route=>route.fulfill({contentType:'text/javascript',body:read('discadmin/ticketing.js')}));
  await page.route('**/discadmin/ticketing-orders.js*',route=>route.fulfill({contentType:'text/javascript',body:script}));
  await page.route('**/discadmin/ticketing-buyers.js*',route=>route.fulfill({contentType:'text/javascript',body:read('discadmin/ticketing-buyers.js')}));
  await page.route('**/discadmin/ticketing.php',route=>route.fulfill({contentType:'text/html',body:
    '<section class="ticketing" data-admin-module="ticketing" data-ticketing-role="superadmin"><div role="tablist" class="ticketing-tabs"><button role="tab" id="tab-buyers" data-ticketing-tab="buyers" aria-selected="true">Compradores</button><button role="tab" id="tab-orders" data-ticketing-tab="orders" aria-selected="false">Pedidos</button></div><div role="tabpanel" data-ticketing-panel></div></section>'}));
  await page.route('**/discadmin/ticketing-orders.php*',route=>route.fulfill({contentType:'text/html',
    body:'<section data-ticketing-records'+fragment(new URL(route.request().url()).searchParams.get('kind'))}));
  await page.route('**/api/ticketing/admin-orders.php?*',route=>{
    const p=new URL(route.request().url()).searchParams;
    if(p.has('order_id')) return orderDetail ? orderDetail(route) : json(route,{rows:[{...order,email:buyers[0].email}],detail:{order,items:[],payments:[],mail:[],notes:[]}});
    return json(route,{rows:p.get('kind')==='buyers'?buyers:[order],has_more:false,next_cursor:null});
  });
  await page.route('**/api/ticketing/admin-buyers.php?*',route=>{
    const p=new URL(route.request().url()).searchParams;
    return detail ? detail(route,p) : json(route,fixtureData(Number(p.get('buyer_id')),p.get('cursor')));
  });
  await page.goto('https://fixture.invalid/discadmin/buyer-fixture.html?module=ticketing&tab=buyers');
  await page.evaluate(()=>window.BRVTALTicketing.mount());
  await expect(page.locator('table tbody tr')).toHaveCount(2);
}
test('#2086 buyer scope, lifetime, references, pagination, canonical order and focus',async({page},info)=>{
  const requests=[];
  await setup(page,{detail:(route,p)=>{requests.push(Object.fromEntries(p));return json(route,fixtureData(Number(p.get('buyer_id')),p.get('cursor')));}});
  await page.locator('[name=event_id]').fill('6');
  await page.locator('[name=from]').fill('2026-11-19');
  await page.locator('[name=to]').fill('2026-11-20');
  await page.getByRole('button',{name:'Consultar'}).click();
  await expect(page.getByRole('status')).toContainText('Resultados');
  // Unsubmitted changes must not silently redefine the applied cohort.
  await page.locator('[name=event_id]').fill('9');
  await page.getByRole('button',{name:'Ficha #1'}).click();
  const ficha=page.locator('[data-ticketing-buyer-page]');
  await expect(ficha).toContainText('Comprador sintético');
  await expect(ficha).toContainText('Totales de vida completa · sin filtros');
  await expect(ficha).toContainText('Totales del evento y periodo seleccionados');
  await expect(ficha).toContainText('Evento #6');
  await expect(ficha).toContainText('Boletas: #15');
  await expect(ficha).not.toContainText('Correos:');
  await expect(ficha).not.toContainText('QR-NOT-FOR-UI');
  await expect(ficha).not.toContainText('NO MOSTRAR');
  expect(requests[0]).toEqual({buyer_id:'1',event_id:'6',from:'2026-11-19',to:'2026-11-20'});
  await ficha.getByRole('button',{name:'Cargar más pedidos'}).click();
  await expect(ficha.getByRole('button',{name:'Ver pedido #90'})).toBeVisible();
  expect(requests[1]).toMatchObject({buyer_id:'1',event_id:'6',cursor:'91'});
  await ficha.getByRole('button',{name:'Ver pedido #91'}).click();
  await expect(page.locator('[data-ticketing-order-page]')).toBeVisible();
  await expect(page.getByRole('button',{name:/Reenviar|Agregar nota|Reintentar emisión/})).toHaveCount(0);
  await page.getByRole('button',{name:'Volver a ficha'}).click();
  await expect(ficha.getByRole('button',{name:'Ver pedido #91'})).toBeFocused();
  await ficha.getByRole('button',{name:'Volver a compradores'}).click();
  await expect(page.getByRole('button',{name:'Ficha #1'})).toBeFocused();
  await expect(page.locator('[name=event_id]')).toHaveValue('9');
  await page.getByRole('button',{name:'Ficha #2'}).click();
  await expect(ficha).toContainText('Invitado');
  await expect(ficha).not.toContainText('NO MOSTRAR INVITADO');
  expect(page.url()).not.toContain('buyer_id');
  expect(await page.evaluate(()=>localStorage.length)).toBe(0);
  await info.attach('synthetic-scope',{body:JSON.stringify(requests),contentType:'application/json'});
});
test('#2086 denied, stale row and mount, empty and recovery',async({page})=>{
  let release;
  const delayed = new Promise(resolve=>{release=resolve;});
  let mode='delayed';
  await setup(page,{detail:async(route,p)=>{
    if(mode==='delayed' && p.get('buyer_id')==='1') {await delayed; return json(route,fixtureData(1,null));}
    if(mode==='denied') return route.fulfill({status:403,json:{ok:false,error:'FORBIDDEN'}});
    if(mode==='error') return route.fulfill({status:503,json:{ok:false}});
    return json(route,{buyer:{id:2,email:'dos@example.test',status:'guest'},orders:{rows:[],next_cursor:null}});
  }});
  await page.getByRole('button',{name:'Ficha #1'}).click();
  await expect(page.locator('[data-ticketing-buyer-page]')).toContainText('Consultando ficha');
  await page.getByRole('button',{name:'Ficha #2'}).click();
  const ficha=page.locator('[data-ticketing-buyer-page]');
  await expect(ficha).toContainText('No hay pedidos');
  release();
  await expect(ficha).not.toContainText('uno@example.test');
  await page.getByRole('tab',{name:'Pedidos'}).click();
  await expect(page.getByRole('button',{name:'Detalle #91'})).toBeVisible();
  await expect(ficha).toHaveCount(0);
  await page.getByRole('tab',{name:'Compradores'}).click();
  mode='denied'; await page.getByRole('button',{name:'Ficha #2'}).click();
  await expect(ficha).toContainText('Sin permiso');
  await expect(ficha).not.toContainText('dos@example.test');
  mode='error'; await page.getByRole('button',{name:'Ficha #2'}).click();
  await expect(ficha).toContainText('No se pudo consultar');
  await expect(ficha.getByRole('button',{name:'Volver a compradores'})).toBeVisible();
});
test('#2086 Chromium before/after 390/1440 (synthetic, exact baseline)',async({page},info)=>{
  const old=execFileSync('git',['show',baseline+':discadmin/ticketing-orders.js'],{encoding:'utf8'});
  for(const width of [390,1440]){
    await page.setViewportSize({width,height:900});
    for(const [stage,script] of [['antes',old],['despues',source]]){
      await page.unrouteAll({behavior:'wait'});
      await setup(page,{script});
      if(stage==='despues'){
        await page.getByRole('button',{name:'Ficha #1'}).click();
        await expect(page.locator('[data-ticketing-buyer-page]')).toContainText('Consulta privada de solo lectura');
      }
      const png=await page.screenshot({fullPage:true,animations:'disabled'});
      await info.attach('2086-'+stage+'-'+width+'.png',{body:png,contentType:'image/png'});
      if(process.env.GITHUB_HEAD_REF==='work/issue-2086')
        (png.toString('base64').match(/.{1,1200}/g)||[]).forEach((part,i)=>console.log('VISUAL-2086-'+stage+'-'+width+':'+i+':'+part));
      expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
  }
});
