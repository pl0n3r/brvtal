import {test,expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';

const source=readFileSync('discadmin/ticketing-courtesy.js','utf8');
const css=readFileSync('discadmin/ticketing.css','utf8');
const legacyCatalog={ok:true,events:[{id:1,title:'Genesis',ticket_types:[{id:11,name:'General'}]}]};
const catalog=[{event_id:1,event_title:'Genesis',ticket_type_id:11,ticket_type_name:'General'}];
const invite=(id=5,status='issued',mail_state='queued')=>({id,event_id:1,event_title:'Genesis',ticket_type_id:11,ticket_type_name:'General',category:'artist',created_at_utc:'2026-11-27 00:00:00',status,invite_status:status,resend_requests:0,incident:false,mail_state,recipient_email:`invitado${id}@example.test`});
const issued=(id=5,replayed=false)=>({ok:true,data:{invite_id:id,replayed,queued:true,sent:false,qr:null}});
const action=(id=5,status='queued')=>({ok:true,data:{invite_id:id,status,queued:status==='queued',sent:false}});

async function start(page,responder,{rows=[invite()],legacy=false,readResponder=null,beforeEmptyFix=false,sourceOverride=null}={}) {
  await page.route('**/discadmin/t25-fixture.html',route=>route.fulfill({
    contentType:'text/html',body:'<!doctype html><html lang="es"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="margin:16px;background:#050505;color:#f4f5f6;font:14px system-ui"><main class="ticketing"><div id="panel" data-ticketing-panel><section data-ticketing-records data-ticketing-csrf="synthetic-csrf"></section></div></main></body></html>'
  }));
  await page.route('**/discadmin/ticketing-courtesy.js',route=>route.fulfill({
    contentType:'text/javascript',body:sourceOverride??(legacy?execFileSync('git',['show','d4970015449c59661369f4a8b17f5bcf1b4a8ba0:discadmin/ticketing-courtesy.js'],{encoding:'utf8'}):beforeEmptyFix?execFileSync('git',['show','b6b6965d34a2daa8456a190aada756db71cba0af:discadmin/ticketing-courtesy.js'],{encoding:'utf8'}):source)
  }));
  await page.route('**/api/ticketing/admin-courtesy.php',responder);
  await page.route('**/api/ticketing/admin-promos.php?catalog=1',route=>route.fulfill({
    contentType:'application/json',body:JSON.stringify(legacyCatalog)}));
  await page.route('**/api/ticketing/admin-courtesy-list.php*',route=>{
    if(readResponder)return readResponder(route);
    const ref=new URL(route.request().url()).searchParams.get('invite_id');
    const matches=ref?rows.filter(r=>String(r.id)===ref):rows;
    return reply(route,{ok:true,data:{rows:matches,catalog,totals:{issued:rows.length},has_more:false,next_cursor:null}});
  });
  page.removeAllListeners('dialog');page.on('dialog',dialog=>dialog.accept());
  await page.goto('https://www.brvtal.com.co/discadmin/t25-fixture.html');
  await page.addStyleTag({content:css});
  await page.evaluate(async()=>{
    (await import('/discadmin/ticketing-courtesy.js')).mount(document.querySelector('#panel'),()=>true,'synthetic-csrf');
  });
}
async function fill(page,email='guest01@example.test') {
  await page.getByLabel('Evento',{exact:true}).selectOption('1');
  await page.getByLabel('Boleta',{exact:true}).selectOption('11');
  await page.getByLabel('Correo del invitado').fill(email);
  await page.getByLabel('Motivo interno').fill('Cortesía sintética');
}
const reply=(route,data,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(data)});

test('Cortesías: emisión sin ingresos, QR únicamente por correo, CSRF',async({page})=>{
  await page.setViewportSize({width:390,height:844});
  const requests=[];
  await start(page,route=>{requests.push(route.request());return reply(route,issued());});
  await fill(page);
  await page.getByRole('button',{name:'Emitir cortesía'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('correo con el QR quedó en cola');
  await expect(page.getByLabel('Número de cortesía')).toHaveValue('5');
  await expect(page.locator('[data-courtesy-qr]')).toHaveCount(0);
  await expect(page.locator('[data-ticketing-courtesy]')).not.toContainText('BRVTAL:T1:');
  expect(requests).toHaveLength(1);
  const req=requests[0];
  expect(req.headers()['x-csrf-token']).toBe('synthetic-csrf');
  expect(req.postDataJSON().action).toBe('issue');
  expect(req.postDataJSON().recipient).toBe('guest01@example.test');
  expect(req.postDataJSON().idempotency_key).toMatch(/^[\w-]{20,64}$/);
});

test('Cortesías: revocar y reenviar realmente gestionan el QR',async({page})=>{
  const actions=[];
  await start(page,route=>{
    const op=route.request().postDataJSON().action;actions.push(op);
    return reply(route,op==='issue'?issued():op==='revoke'?action(5,'revoked'):action(5,'queued'));
  });
  await fill(page);
  await page.getByRole('button',{name:'Emitir cortesía'}).click();
  await page.getByRole('button',{name:'Reenviar correo con QR'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('El enlace anterior ya no es válido');
  await page.getByRole('button',{name:'Revocar'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('Cortesía revocada y cupo liberado');
  expect(actions).toEqual(['issue','resend','revoke']);
});

test('Cortesías: acceso denegado y referencia inválida fallan cerrado',async({page})=>{
  let count=0;
  await start(page,route=>{count++;return reply(route,{ok:false,error:'FORBIDDEN'},403);});
  await page.getByLabel('Número de cortesía').fill('8');
  await page.getByRole('button',{name:'Consultar invitaciones'}).click();
  await expect(page.getByText('No hay invitaciones para estos filtros.')).toBeVisible();
  expect(count).toBe(0);
  await page.getByLabel('Número de cortesía').fill('5');
  await page.getByRole('button',{name:'Consultar invitaciones'}).click();
  await page.getByRole('button',{name:'Revocar'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('No autorizada');
  expect(count).toBe(1);
});

test('Cortesías: replay de red reutiliza clave sin duplicar',async({page})=>{
  const requests=[];
  await start(page,route=>{
    requests.push(route.request().postDataJSON());
    if(requests.length===1)return route.abort('failed');
    return reply(route,issued(17,true));
  });
  await fill(page);
  const submit=page.getByRole('button',{name:'Emitir cortesía'});
  await submit.click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('Sin confirmación');
  await submit.click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('no se creó otra entrada');
  expect(requests).toHaveLength(2);
  expect(requests[1].idempotency_key).toBe(requests[0].idempotency_key);
  await page.getByLabel('Correo del invitado').fill('guest02@example.test');
  await submit.click();
  await expect.poll(()=>requests.length).toBe(3);
  expect(requests[2].idempotency_key).not.toBe(requests[1].idempotency_key);
});

test('Cortesías: montaje idempotente, controles accesibles',async({page})=>{
  await start(page,route=>reply(route,issued()));
  await page.evaluate(async()=>{
    (await import('/discadmin/ticketing-courtesy.js')).mount(document.querySelector('#panel'),()=>true,'synthetic-csrf');
  });
  await expect(page.locator('[data-ticketing-courtesy]')).toHaveCount(1);
  await expect(page.getByLabel('Correo del invitado')).toHaveAttribute('type','email');
  await expect(page.getByLabel('Evento',{exact:true})).toHaveJSProperty('tagName','SELECT');
  await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeEnabled();
  await page.getByRole('button',{name:'Emitir cortesía'}).focus();
  const focus=await page.getByRole('button',{name:'Emitir cortesía'}).evaluate(el=>document.activeElement===el);
  expect(focus).toBe(true);
});

test('Cortesías: contrato API sin proveedor directo ni secreto en UI',()=>{
  const endpoint=readFileSync('api/ticketing/admin-courtesy.php','utf8');
  const checkin=readFileSync('config/ticketing_checkin.php','utf8');
  const backend=readFileSync('config/ticketing_courtesy.php','utf8');
  expect(endpoint).toContain('brvtal_admin_require_csrf()');
  expect(checkin).toContain('brvtalCourtesyEnabled');
  expect(checkin).toContain("o.status='draft' AND o.total_cop=0");
  expect(backend).toContain('brvtalBuyerMailSeal');
  expect(backend).toContain('brvtal_ticket_mail_enqueue');
  expect(backend).not.toContain('COURTESY_DISABLED');
  expect(source).not.toContain('data.data.qr');
  expect(endpoint).not.toContain('curl_exec(');
});

test('Cortesías: detalle, evidencia de correo y estados incompatibles',async({page})=>{
  const requests=[];
  await start(page,route=>{requests.push(route.request());return reply(route,action());},
    {rows:[invite(5),invite(4,'used','accepted'),invite(3,'revoked','delivered')]});
  await expect(page.locator('[data-courtesy-invite="5"]')).toContainText('En cola');
  await expect(page.locator('[data-courtesy-invite="4"]')).toContainText('Aceptado por proveedor');
  await expect(page.locator('[data-courtesy-invite="3"]')).toContainText('Entregado');
  await expect(page.locator('[data-courtesy-invite="4"] button')).toHaveCount(1);
  await page.locator('[data-courtesy-invite="4"]').getByRole('button',{name:'Ver detalle'}).click();
  await expect(page.locator('[aria-live="polite"]')).toContainText('Cortesía #4');
  expect(requests).toHaveLength(0);
});
for(const width of [390,1440])test(`Cortesías: muestra el correo del invitado a ${width}px`,async({page})=>{
  await page.setViewportSize({width,height:900});
  const long={...invite(7,'issued','accepted'),recipient_email:`${'invitado.muy.largo'.repeat(5)}@example.test`};
  await start(page,route=>reply(route,action()),{rows:[long]});
  const row=page.locator('[data-courtesy-invite="7"]');
  await expect(row.locator('td[data-label="Invitado"]')).toHaveText(long.recipient_email);
  await expect(row.locator('td[data-label="Envío"]')).toHaveText('Aceptado por proveedor');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await row.getByRole('button',{name:'Ver detalle'}).click();
  await expect(page.locator('[aria-live="polite"]')).toContainText(long.recipient_email);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});
test('Cortesías: no escribe si la revalidación cambia el estado',async({page})=>{
  let writes=0;
  await start(page,route=>{writes++;return reply(route,action());},{readResponder:route=>{
    const reference=new URL(route.request().url()).searchParams.has('invite_id');
    return reply(route,{ok:true,data:{rows:[invite(5,reference?'used':'issued')],catalog,totals:{issued:1},has_more:false,next_cursor:null}});
  }});
  await page.getByRole('button',{name:'Revocar'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('La invitación cambió');
  expect(writes).toBe(0);
});
test('Cortesías: filtros y cursor estable sin duplicar el listado',async({page})=>{
  const queries=[];
  await start(page,route=>reply(route,issued()),{readResponder:route=>{
    const p=new URL(route.request().url()).searchParams;queries.push(Object.fromEntries(p));
    return reply(route,{ok:true,data:{rows:[invite(p.has('cursor')?4:5)],catalog,totals:{issued:2},
      has_more:!p.has('cursor'),next_cursor:p.has('cursor')?null:5}});
  }});
  await page.getByLabel('Filtrar evento').selectOption('1');
  await page.getByLabel('Filtrar estado').selectOption('issued');
  await page.getByRole('button',{name:'Consultar invitaciones'}).click();
  await expect(page.locator('[data-courtesy-invite="5"]')).toBeVisible();
  await page.getByRole('button',{name:'Cargar más'}).click();
  await expect(page.locator('[data-courtesy-invite]')).toHaveCount(2);
  expect(queries.at(-1)).toEqual({event_id:'1',status:'issued',cursor:'5'});
  await expect(page.getByRole('button',{name:'Cargar más'})).toBeHidden();
});
test('Cortesías: doble submit en vuelo solo envía una solicitud',async({page})=>{
  let writes=0,release;
  const gate=new Promise(resolve=>{release=resolve;});
  await start(page,async route=>{writes++;await gate;return reply(route,issued());});
  await fill(page);
  await page.getByRole('button',{name:'Emitir cortesía'}).click();
  await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeDisabled();
  await page.locator('[data-ticketing-courtesy] form').first().evaluate(form=>form.dispatchEvent(new Event('submit',{cancelable:true})));
  await expect.poll(()=>writes).toBe(1);release();
  await expect(page.locator('[data-courtesy-status]')).toContainText('quedó en cola');
  expect(writes).toBe(1);
});
for(const width of [390,1440]) {
  test('Cortesías capturas antes y después a '+width+'px',async({page},info)=>{
    await page.setViewportSize({width,height:900});
    await start(page,route=>reply(route,issued()),{legacy:true});
    await page.getByLabel('Evento',{exact:true}).selectOption('1');
    await expect(page.getByLabel('Boleta',{exact:true}).locator('option')).toHaveCount(2);
    await capture('antes');
    await start(page,route=>reply(route,issued()));
    await expect(page.locator('[data-courtesy-invite="5"]')).toBeVisible();
    await page.getByLabel('Evento',{exact:true}).selectOption('1');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await capture('despues');
    async function capture(stage){
      const png=await page.screenshot({fullPage:true});
      await info.attach('cortesias-'+stage+'-'+width+'.png',{body:png,contentType:'image/png'});
      // Exact synthetic render evidence for the assigned PR, without another workflow claim.
      if(process.env.GITHUB_HEAD_REF==='work/issue-2085'){
        const bytes=png.toString('base64').match(/.{1,1200}/g)||[];
        bytes.forEach((chunk,index)=>console.log('VISUAL-2085-'+stage+'-'+width+':'+index+':'+chunk));
      }
    }
  });
}

const emptyRead=route=>reply(route,{ok:true,data:{rows:[],catalog:[],totals:{},has_more:false,next_cursor:null}});
for(const width of [390,1440]){
  test('Cortesías #2382: catálogo vacío y navegación por teclado a Eventos a '+width+'px',async({page},info)=>{
    await page.setViewportSize({width,height:900});
    let writes=0;
    const responder=route=>{writes++;return reply(route,issued());};
    await start(page,responder,{beforeEmptyFix:true,readResponder:emptyRead});
    await expect(page.getByText('No hay invitaciones para estos filtros.')).toBeVisible();
    await capture('antes');
    await start(page,responder,{readResponder:emptyRead});
    const form=page.locator('[data-ticketing-courtesy] form').first();
    const empty=form.locator('[data-courtesy-guidance]');
    await expect(empty).toHaveText('Ningún evento tiene cupo de cortesías. Asígnalo en Eventos, dentro de las boletas del evento.');
    await expect(page.getByLabel('Evento',{exact:true})).toBeDisabled();
    await expect(page.getByLabel('Boleta',{exact:true})).toBeDisabled();
    await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeDisabled();
    await form.evaluate(el=>el.dispatchEvent(new Event('submit',{cancelable:true})));
    expect(writes).toBe(0);
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await capture('despues');
    // The existing shell exposes window.go(section); record its exact invocation without production access.
    await page.evaluate(()=>{
      window.__courtesyNav=[];
      window.go=async section=>{
        window.__courtesyNav.push(section);
        document.querySelector('#panel').textContent='Eventos';
      };
    });
    const destination=form.getByRole('button',{name:'Ir a Eventos'});
    await page.keyboard.press('Tab');
    await expect(destination).toBeFocused();
    const url=page.url();
    await page.keyboard.press('Enter');
    await expect(page.locator('#panel')).toHaveText('Eventos');
    expect(await page.evaluate(()=>window.__courtesyNav)).toEqual(['events']);
    expect(page.url()).toBe(url);
    expect(writes).toBe(0);
    async function capture(stage){
      const png=await page.screenshot({fullPage:true});
      await info.attach('2382-'+stage+'-'+width+'.png',{body:png,contentType:'image/png'});
      // Only synthetic fixture evidence, emitted for this PR's visual review.
      if(process.env.GITHUB_HEAD_REF==='work/issue-2382'){
        const chunks=png.toString('base64').match(/.{1,1200}/g)||[];
        chunks.forEach((chunk,index)=>console.log('VISUAL-2382-'+stage+'-'+width+':'+index+':'+chunk));
      }
    }
  });
}
test('Cortesías #2382: error 503 distinto del vacío y recuperación del catálogo',async({page})=>{
  let response='empty';
  await start(page,route=>reply(route,issued()),{readResponder:route=>{
    if(response==='error')return reply(route,{ok:false,error:'UNAVAILABLE'},503);
    if(response==='empty')return emptyRead(route);
    return reply(route,{ok:true,data:{rows:[],catalog,totals:{},has_more:false,next_cursor:null}});
  }});
  const form=page.locator('[data-ticketing-courtesy] form').first();
  await expect(form.locator('[data-courtesy-guidance]')).toContainText('Ningún evento');
  response='error';
  await page.getByRole('button',{name:'Consultar invitaciones'}).click();
  await expect(form.locator('[data-courtesy-guidance]')).toContainText('No se pudo cargar el catálogo');
  await expect(form.locator('[data-courtesy-guidance]')).not.toContainText('Ningún evento');
  await expect(form.getByRole('button',{name:'Ir a Eventos'})).toBeHidden();
  await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeDisabled();
  response='valid';
  await page.getByRole('button',{name:'Consultar invitaciones'}).click();
  await expect(page.getByLabel('Evento',{exact:true})).toHaveValue('1');
  await expect(page.getByLabel('Boleta',{exact:true}).locator('option')).toHaveCount(2);
  await expect(form.locator('[data-courtesy-guidance]')).toBeHidden();
  await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeEnabled();
});
test('Cortesías #2382: el servidor confirma que la boleta no tiene cupo',async({page})=>{
  await start(page,route=>reply(route,{ok:false,error:'COURTESY_CAPACITY'},409));
  await fill(page);
  await page.getByRole('button',{name:'Emitir cortesía'}).click();
  await expect(page.locator('[data-courtesy-status]')).toContainText('Sin cupo de cortesías disponible para esta boleta');
});

const allocation=(event_id,ticket_type_id,ticket_type_name,capacity,consumed,remaining,state)=>({
  event_id,event_title:event_id===1?'Genesis':'Session fixture',ticket_type_id,ticket_type_name,
  courtesy_capacity:capacity,courtesy_consumed:consumed,courtesy_remaining:remaining,courtesy_capacity_state:state
});
const allocationCatalog=[
  allocation(1,11,'General',8,3,5,'known'),
  allocation(1,12,'Prensa',2,4,-2,'overconsumed'),
  allocation(1,13,'Artista',null,0,null,'unknown'),
  allocation(1,14,'Inválida',10,4,9,'known'),
  allocation(1,15,'Sin estado',4,1,3,'unexpected'),
  {...catalog[0],ticket_type_id:16,ticket_type_name:'Legacy'},
  allocation(2,21,'General',0,0,0,'known')
];
const allocationReply=(route,rows=allocationCatalog)=>reply(route,{ok:true,data:{
  rows:[invite()],catalog:rows,totals:{issued:1},has_more:false,next_cursor:null
}});
const capacityView=page=>page.locator('[data-courtesy-capacity]');
const eventSelect=page=>page.getByLabel('Evento',{exact:true});
const typeSelect=page=>page.getByLabel('Boleta',{exact:true});

for(const width of [390,1440]){
  test('Cortesías #2476: proyección de asignación antes/después '+width+'px',async({page},info)=>{
    await page.setViewportSize({width,height:900});
    const baseline=execFileSync('git',['show','cefacc1f56d2f4143dcaf2870465f7c371806ee5:discadmin/ticketing-courtesy.js'],{encoding:'utf8'});
    const readResponder=route=>allocationReply(route);
    await start(page,route=>reply(route,issued()),{sourceOverride:baseline,readResponder});
    await eventSelect(page).selectOption('1');await typeSelect(page).selectOption('11');
    await expect(page.locator('[data-courtesy-invite="5"]')).toBeVisible();
    await expect(capacityView(page)).toHaveCount(0);
    await capture('before');
    await start(page,route=>reply(route,issued()),{readResponder});
    await eventSelect(page).selectOption('1');
    await typeSelect(page).focus();
    await page.keyboard.press('ArrowDown');await page.keyboard.press('Enter');
    await expect(typeSelect(page)).toHaveValue('11');
    await expect(typeSelect(page)).toHaveAttribute('aria-describedby','tk-courtesy-capacity');
    await expect(capacityView(page)).toHaveText(/Asignado: 8 · Consumido: 3 · Restante de asignación: 5/);
    await expect(capacityView(page)).not.toContainText('example.test');
    // Dismiss the native picker before capturing the settled layout, not its popup.
    await page.keyboard.press('Escape');
    await typeSelect(page).selectOption('11');
    await page.getByRole('heading',{name:'Cortesías · solo personal autorizado'}).click();
    await expect(capacityView(page)).toBeVisible();
    await expect(typeSelect(page)).toHaveValue('11');
    await capture('after');
    async function capture(stage){
      expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      const png=await page.screenshot({fullPage:true});
      await info.attach('2476-'+stage+'-'+width+'.png',{body:png,contentType:'image/png'});
      if(process.env.GITHUB_HEAD_REF==='work/issue-2476'){
        const chunks=png.toString('base64').match(/.{1,1200}/g)||[];
        chunks.forEach((chunk,index)=>console.log('VISUAL-2476-'+stage+'-'+width+':'+index+':'+chunk));
      }
    }
  });
}

test('Cortesías #2476: cero, negativo, desconocido, discrepancia y catálogo legacy',async({page})=>{
  await start(page,route=>reply(route,issued()),{readResponder:route=>allocationReply(route)});
  const view=capacityView(page);
  await eventSelect(page).selectOption('1');
  await typeSelect(page).selectOption('12');
  await expect(view).toContainText('Restante de asignación: -2');
  await expect(view).toContainText('Advertencia: consumo superior');
  await typeSelect(page).selectOption('13');
  await expect(view).toContainText('Asignado: Desconocido · Consumido: 0 · Restante de asignación: Desconocido');
  await expect(view).toContainText('Asignación no verificable');
  for(const id of ['14','15']){
    await typeSelect(page).selectOption(id);
    await expect(view).toContainText('Asignado: Desconocido · Consumido: Desconocido · Restante de asignación: Desconocido');
    await expect(view).toContainText('datos de asignación inconsistentes');
  }
  await typeSelect(page).selectOption('16');
  await expect(view).toContainText('Catálogo sin evidencia de cupos');
  await eventSelect(page).selectOption('2');
  await expect(typeSelect(page)).toHaveValue('');
  await expect(view).toHaveText('Elige una boleta para consultar su cupo de cortesías.');
  await typeSelect(page).selectOption('21');
  await expect(view).toContainText('Asignado: 0 · Consumido: 0 · Restante de asignación: 0');
  await expect(page.getByRole('button',{name:'Emitir cortesía'})).toBeEnabled();
});

// Instrument only the synthetic module served by start(): the signal is emitted
// after load() settles, including its continuation and any DOM updates.
function raceSource(withoutGuard=false){
  const listener='void load();});';
  const guard='if(!alive()||token!==request)return;';
  expect(source.split(listener)).toHaveLength(2);
  expect(source.split(guard)).toHaveLength(3);
  const instrumented=source.replace(listener,`const requestedStatus=filters.elements.namedItem('status').value;
    void load().then(()=>{(window.__courtesyCompleted??=[]).push(requestedStatus);});});`);
  // Mutation control: remove only the success-path request-token guard in memory.
  return withoutGuard?instrumented.replace(guard,'if(!alive())return;'):instrumented;
}

async function staleScenario(page,withoutGuard=false){
  let releaseOld,releaseWrite;
  const oldGate=new Promise(resolve=>{releaseOld=resolve;});
  const writeGate=new Promise(resolve=>{releaseWrite=resolve;});
  let oldStarted=false,postBody=null,mode='initial',revoked=false;
  const freshRows=()=>allocationCatalog.map(row=>row.ticket_type_id===12
    ?allocation(1,12,'Prensa',7,revoked?1:2,revoked?6:5,'known'):row);
  await start(page,async route=>{
    postBody=route.request().postDataJSON();await writeGate;revoked=true;
    return reply(route,action(5,'revoked'));
  },{sourceOverride:raceSource(withoutGuard),readResponder:async route=>{
    const params=new URL(route.request().url()).searchParams;
    if(params.get('status')==='issued'&&mode==='race'){
      oldStarted=true;await oldGate;return allocationReply(route);
    }
    if(mode==='error')return reply(route,{ok:false,error:'FORBIDDEN'},403);
    return allocationReply(route,mode==='initial'?allocationCatalog:freshRows());
  }});
  const view=capacityView(page),search=page.getByRole('button',{name:'Consultar invitaciones'});
  await eventSelect(page).selectOption('1');await typeSelect(page).selectOption('11');
  await expect(view).toContainText('Asignado: 8');
  mode='race';await page.getByLabel('Filtrar estado').selectOption('issued');await search.click();
  await expect.poll(()=>oldStarted).toBe(true);
  await expect(view).toHaveText('Consultando cupo de cortesías…');
  await typeSelect(page).selectOption('12');
  await page.getByLabel('Filtrar estado').selectOption('used');await search.click();
  await expect(view).toContainText('Asignado: 7 · Consumido: 2 · Restante de asignación: 5');
  const completed=()=>page.evaluate(()=>window.__courtesyCompleted??[]);
  await expect.poll(completed).toEqual(['used']);
  releaseOld();
  await expect.poll(completed).toEqual(['used','issued']);
  const fresh='Asignado: 7 · Consumido: 2 · Restante de asignación: 5';
  if(withoutGuard){
    // The same post-barrier assertion would fail without the production guard.
    await expect(view).toContainText('Asignado: 2 · Consumido: 4 · Restante de asignación: -2');
    await expect(view).not.toContainText(fresh);
    return;
  }
  await expect(view).toContainText(fresh);
  mode='error';await search.click();
  await expect(view).toContainText('no disponible');
  await expect(view).not.toContainText('Asignado: 7');
  mode='fresh';await search.click();
  await expect(view).toContainText('Asignado: 7 · Consumido: 2 · Restante de asignación: 5');
  await page.getByRole('button',{name:'Revocar'}).click();
  await expect.poll(()=>postBody).toEqual({action:'revoke',invite_id:5});
  await expect(view).toHaveText('Consultando cupo de cortesías…');
  releaseWrite();
  await expect(page.locator('[data-courtesy-status]')).toContainText('Cortesía revocada');
  await expect(view).toContainText('Asignado: 7 · Consumido: 1 · Restante de asignación: 6');
}

test('Cortesías #2476: respuesta obsoleta, error y relectura tras revocación',async({page})=>{
  await staleScenario(page);
});
test('Cortesías #2491: control negativo sin guard detecta la respuesta obsoleta',async({page})=>{
  await staleScenario(page,true);
});
