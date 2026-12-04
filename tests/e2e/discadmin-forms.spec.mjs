import { test, expect } from '@playwright/test';
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const base = process.env.BRVTAL_FORMS_VISUAL_BASE || '';
const managementBase = process.env.BRVTAL_FORMS_MANAGEMENT_BASE || '';
const rsvpBase = process.env.BRVTAL_RSVP_INBOX_BASE || '';
const rootUrl = 'http://127.0.0.1:4173/discadmin/';
const id = '00000000000000000000000000000001';
const id2 = '00000000000000000000000000000002';
const attack = '<img src=x onerror="window.formsXss=true">';
const formRow = {form_key:'contact',latest_version:2,total:2,new_count:1};
const item = {entry_id:id,form_key:'contact',version_number:1,state:'received',created_at_utc:'2026-11-20 14:00:00'};
const read = (path,old=false) => old
  ? execFileSync('git',['show',(managementBase||base||rsvpBase)+':'+path],{encoding:'utf8',maxBuffer:4*1024*1024})
  : readFileSync(path,'utf8');

async function setup(page,{old=false,mode='ok',direct=false,manage=false,rsvp=false,eventId=null}={}) {
  const core = read('discadmin/index-core.php',old);
  const skin = core.match(/<style>([\s\S]*?)<\/style>/)[1];
  const runtime = core.match(/<script>\s*const API=([\s\S]*?)<\/script>/)[0]
    .replace(/<\?=[\s\S]*?\?>/g,'fixture').replace("let csrf='';let state=","window.csrf='';window.state=");
  const css = ['admin-modules','admin-appearance','admin-shell','admin-information-architecture','admin-design-system',...(rsvp?['content-core','admin-form-dialogs']:[])]
    .map(name=>read('discadmin/'+name+'.css',old)).join('\n');
  const calls = []; const control = {mode,calls,manage,revision:0,workflow:'new',notes:[],error:null};
  const eventRows = [42,43].map(id=>({id,title:'Noche '+id,slug:'noche-'+id,status:'draft',
    event_date:'2026-12-30 21:00:00',city:'Pereira',description:'Evento sintético'}));
  const editorScripts = rsvp ? '<script>window.BRVTALEventInsights={load:async()=>({}),reset(){},mount(){}};</script>'+
    ['content-core','content-core-nav','event-workflow','admin-unsaved-changes','hero-slider'].map(name=>'<script src="/discadmin/'+name+'.js"></script>').join('') : '';
  await page.route('**/*',async route=>{
    const url = new URL(route.request().url());
    if (url.origin !== new URL(rootUrl).origin) return route.abort();
    if (url.pathname === '/discadmin/') return route.fulfill({contentType:'text/html',body:
      '<!doctype html><html lang="es" data-discadmin-appearance="dark"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+skin+css+'</style><div id="app"></div><div id="modal"></div>'+runtime+
      '<script src="/discadmin/admin-modules.js"></script><script src="/discadmin/admin-shell.js"></script>'+editorScripts+'<script src="/discadmin/admin-information-architecture.js"></script><script>window.csrf="fixture-csrf";state.authed=true;state.section="pages";render();</script></html>'});
    if (url.pathname === '/discadmin/forms.php' && (!old || managementBase || rsvpBase)) return route.fulfill({contentType:'text/html',
      body:read('discadmin/forms.php',old).split('?>').at(-1)});
    if (rsvp && url.pathname==='/discadmin/content-core.php') return route.fulfill({contentType:'text/html',
      body:read('discadmin/content-core.php',old).split('?>').slice(1).join('?>')});
    if (rsvp && url.pathname==='/api/event-workflow.php') return route.fulfill({json:{ok:true,data:url.searchParams.has('operation')?null:{timetable:[]}}});
    if (rsvp && url.pathname==='/api/admin-form-definitions.php') return route.fulfill({json:{ok:true,data:{items:[],next_cursor:null}}});
    if (rsvp && url.pathname.endsWith('/auth')) return route.fulfill({json:{authenticated:true,csrf:'fixture-csrf'}});
    if (rsvp && url.pathname.endsWith('/events')) return route.fulfill({json:{ok:true,data:eventRows}});
    if (url.pathname === '/api/admin-forms.php') {
      const params = Object.fromEntries(url.searchParams);
      const method=route.request().method(), body=method==='POST'?route.request().postDataJSON():null;
      calls.push({method,params,body,csrf:route.request().headers()['x-csrf-token']});
      if (method==='POST') {
        if (!control.manage) return route.fulfill({status:503,json:{ok:false}});
        if (control.error) return route.fulfill({status:control.error==='EXPORT_LIMIT_EXCEEDED'?422:409,json:{ok:false,error:control.error}});
        if (body.action==='export') return route.fulfill({contentType:'text/csv; charset=utf-8',
          headers:{'Content-Disposition':'attachment; filename="forms-responses.csv"'},body:'entry_id,value\r\nfixture,synthetic\r\n'});
        control.revision++;
        if (body.action==='transition') control.workflow=body.state;
        else control.notes.push({note_text:body.note,actor_admin_id:1,created_at_utc:item.created_at_utc});
        return route.fulfill({json:{ok:true,data:{revision:control.revision,management_state:control.workflow}}});
      }
      if (control.mode==='denied') return route.fulfill({status:403,json:{ok:false}});
      if (control.mode==='network') return route.abort();
      if (control.mode==='error') return route.fulfill({status:503,json:{ok:false}});
      const data = params.view==='catalog' ? {items:control.mode==='empty'?[]:[formRow]} :
        params.view==='list' ? {items:[params.cursor?{...item,entry_id:id2,state:'redacted'}:item],total:2,
          has_more:!params.cursor,next_cursor:params.cursor?null:id} :
          {...item,entry_id:params.entry_id,state:params.entry_id===id2?'redacted':'received',
            notice_version:'privacy-fixture-v1',purpose_key:'contact_capture',retention_until_utc:'2027-11-20 14:00:00',
            fields:[{label:'Mensaje histórico',value:attack}],notifications:[{action_key:'contact_notify',state:'enqueued',created_at_utc:item.created_at_utc}]};
      if (params.event_id) {
        if (params.view!=='list' || params.form_key || !['42','43'].includes(params.event_id)) return route.fulfill({status:422,json:{ok:false}});
        if (control.mode==='empty' || params.event_id==='43') Object.assign(data,{items:[],total:0,has_more:false,next_cursor:null});
        else data.items=data.items.map(row=>({...row,form_key:row.entry_id===id2?'historical_b':'historical_a'}));
      }
      if (rsvp && params.view==='detail') data.form_key=params.form_key;
      data.management_enabled=control.manage;
      if (params.view==='detail') Object.assign(data,{revision:params.entry_id===id2?null:control.revision,
        management_state:params.entry_id===id2?null:control.workflow,notes:params.entry_id===id2?[]:control.notes});
      if (params.view==='list') data.items=data.items.map(row=>({...row,management_state:row.state==='redacted'?null:control.workflow}));
      return route.fulfill({json:{ok:true,data}});
    }
    if (url.pathname==='/discadmin/ticketing.php') return route.fulfill({contentType:'text/html',body:'<section data-admin-module="ticketing"></section>'});
    if (url.pathname.startsWith('/api/')) return route.fulfill({json:{ok:true,data:[]}});
    if (/^\/discadmin\/[a-z0-9-]+\.js$/.test(url.pathname)) {
      try {return route.fulfill({contentType:'application/javascript',body:read(url.pathname.slice(1),old)});}
      catch {return route.fulfill({status:404,body:''});}
    }
    return route.fulfill({status:404,body:''});
  });
  await page.goto(rootUrl+(direct?'?module=forms'+(eventId===null?'':'&event_id='+eventId):''));
  await expect(page.locator('.nav[data-ia-tree="v3"]')).toBeAttached();
  return control;
}

async function siteMenu(page) {
  if (await page.locator('.admin-menu-toggle').isVisible()) await page.locator('.admin-menu-toggle').click();
  const toggle=page.locator('[data-ia-toggle="website"]');
  if (await toggle.getAttribute('aria-expanded')!=='true') await toggle.click();
}

for (const width of [390,1440]) {
  test('2068 Formularios: montaje, navegación, filtros y seguridad '+width,async({page},testInfo)=>{
    await page.setViewportSize({width,height:900});
    if (base) {
      const before=await page.context().newPage(); await before.setViewportSize({width,height:900});
      await setup(before,{old:true}); await siteMenu(before);
      await expect(before.locator('[data-ia-key="forms"]')).toHaveCount(0);
      mkdirSync('artifacts/forms-2068',{recursive:true});
      await before.screenshot({path:'artifacts/forms-2068/before-'+width+'.png',animations:'disabled'});
      await before.close();
    }
    const control=await setup(page); await siteMenu(page);
    await expect(page.locator('.nav > :not([hidden])')).toHaveCount(8);
    const nav=page.getByRole('button',{name:'FORMULARIOS',exact:true});
    await nav.focus(); await page.keyboard.press('Enter');
    const workspace=page.locator('[data-admin-module="forms"]');
    await expect(workspace.getByText('Respuestas: 2 · Nuevas: 1 · Versión 2')).toBeVisible();
    await expect(page).toHaveURL(/module=forms/);
    await workspace.getByRole('button',{name:'Ver respuestas de contact'}).click();
    await workspace.getByLabel('Estado').selectOption('received');
    await workspace.getByLabel('Desde').fill('2026-11-20');
    await workspace.getByRole('button',{name:'Consultar'}).click();
    await expect.poll(()=>control.calls.at(-1).params).toMatchObject({state:'received',from:'2026-11-20'});
    await workspace.getByRole('button',{name:'Ver respuesta '+id}).click();
    await expect(workspace.getByText(attack,{exact:true})).toBeVisible();
    await expect(workspace.getByText('privacy-fixture-v1',{exact:true})).toBeVisible();
    await expect(workspace.getByText('contact_capture',{exact:true})).toBeVisible();
    await expect(workspace.getByText('En cola (no acredita envío)',{exact:false})).toBeVisible();
    expect(await page.evaluate(()=>window.formsXss)).toBeUndefined();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    expect(page.url()).not.toContain(id);
    if(base) await page.screenshot({path:'artifacts/forms-2068/after-'+width+'.png',animations:'disabled'});
    await workspace.getByRole('button',{name:'Volver a respuestas'}).click();
    await workspace.getByRole('button',{name:'Siguiente'}).click();
    await workspace.getByRole('button',{name:'Ver respuesta '+id2}).click();
    await expect(workspace.getByText('Contenido anonimizado.')).toBeVisible();
    await expect(workspace.getByText(attack,{exact:true})).toHaveCount(0);
    await page.goBack(); await expect(page.locator('[data-admin-module="forms"]')).toHaveCount(0);
    await page.goForward(); await expect(workspace.getByText('Formularios disponibles')).toBeVisible();
    control.mode='network'; await workspace.getByRole('button',{name:'Ver respuestas de contact'}).click();
    await expect(workspace.getByRole('status')).toContainText('No fue posible');
    control.mode='error'; await workspace.getByRole('button',{name:'Reintentar'}).click();
    await expect(workspace.getByRole('status')).toContainText('No fue posible');
    control.mode='denied'; await workspace.getByRole('button',{name:'Reintentar'}).click();
    await expect(workspace.getByRole('status')).toContainText('No tienes permiso');
    expect(control.calls.every(call=>call.method==='GET')).toBe(true);
  });
}
test('2068 enlace directo: denegado y vacío sin datos',async({page})=>{
  await setup(page,{mode:'denied',direct:true});
  await expect(page.locator('[data-forms-status]')).toContainText('No tienes permiso');
  const other=await page.context().newPage(); await setup(other,{mode:'empty',direct:true});
  await expect(other.getByText('No hay resultados.')).toBeVisible(); await other.close();
});

async function openDetail(page) {
  const workspace=page.locator('[data-admin-module="forms"]');
  await workspace.getByRole('button',{name:'Ver respuestas de contact'}).click();
  await workspace.getByRole('button',{name:'Ver respuesta '+id}).click();
  await expect(workspace.getByRole('heading',{name:'Detalle de respuesta'})).toBeVisible();
  return workspace;
}
for (const width of [390,1440]) {
  test('2073 gestión y CSV '+width,async({page})=>{
    await page.setViewportSize({width,height:900});
    if (managementBase) {
      mkdirSync('artifacts/forms-2073',{recursive:true});
      const before=await page.context().newPage(); await before.setViewportSize({width,height:900});
      await setup(before,{old:true,direct:true,manage:true});
      await openDetail(before);
      await before.screenshot({path:'artifacts/forms-2073/before-'+width+'.png',animations:'disabled',fullPage:true});
      await before.screenshot({path:'artifacts/forms-2073/before-'+width+'.jpg',type:'jpeg',quality:65,animations:'disabled',fullPage:true});
      await before.close();
    }
    const control=await setup(page,{direct:true,manage:true});
    const workspace=await openDetail(page);
    await expect(workspace.getByRole('button',{name:'Cambiar a En gestión'})).toBeVisible();
    await expect(workspace.getByRole('button',{name:'Cambiar a Resuelta'})).toHaveCount(0);
    await workspace.getByRole('button',{name:'Cambiar a En gestión'}).click();
    await expect(workspace.getByRole('status')).toContainText('Estado actualizado');
    expect(control.calls.filter(c=>c.method==='POST').at(-1)).toMatchObject({csrf:'fixture-csrf',params:{},
      body:{action:'transition',state:'in_progress',expected_revision:0,form_key:'contact',entry_id:id}});
    await workspace.getByLabel('Añadir nota interna').fill(attack);
    await workspace.getByRole('button',{name:'Guardar nota'}).click();
    await expect(workspace.getByRole('status')).toContainText('Nota guardada');
    await expect(workspace.getByText(attack,{exact:true})).toHaveCount(2);
    expect(await page.evaluate(()=>window.formsXss)).toBeUndefined();
    expect(control.calls.filter(c=>c.method==='POST').at(-1).body).toMatchObject({action:'note',expected_revision:1,note:attack});
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    if (managementBase) {
      // Observe actual transient notifications until they disappear; don't click moving indices.
      await expect(page.locator('.brvtal-feedback')).toHaveCount(0,{timeout:10000});
      await page.evaluate(()=>window.scrollTo(0,0));
      await page.screenshot({path:'artifacts/forms-2073/after-'+width+'.png',animations:'disabled',fullPage:true});
      await page.screenshot({path:'artifacts/forms-2073/after-'+width+'.jpg',type:'jpeg',quality:65,animations:'disabled',fullPage:true});
    }
    control.error='STALE_REVISION';
    await workspace.getByRole('button',{name:'Cambiar a Resuelta'}).click();
    await expect(workspace.getByRole('status')).toContainText('La respuesta cambió');
    control.error=null;
    await workspace.getByRole('button',{name:'Volver a respuestas'}).click();
    await workspace.getByLabel('Gestión').selectOption('in_progress');
    await workspace.getByLabel('Desde').fill('2026-11-20');
    await workspace.getByRole('button',{name:'Consultar'}).click();
    await expect.poll(()=>control.calls.at(-1).params).toMatchObject({management_state:'in_progress',from:'2026-11-20'});
    await workspace.getByRole('button',{name:'Siguiente'}).click();
    await workspace.getByRole('button',{name:'Ver respuesta '+id2}).click();
    await expect(workspace.getByText('Contenido anonimizado.')).toBeVisible();
    await expect(workspace.getByRole('button',{name:'Guardar nota'})).toHaveCount(0);
    await workspace.getByRole('button',{name:'Volver a respuestas'}).click();
    const download=page.waitForEvent('download');
    await workspace.getByRole('button',{name:'Exportar CSV de los filtros'}).click();
    expect((await download).suggestedFilename()).toBe('forms-responses.csv');
    expect(control.calls.filter(c=>c.method==='POST').at(-1)).toMatchObject({csrf:'fixture-csrf',params:{},
      body:{action:'export',form_key:'contact',management_state:'in_progress',from:'2026-11-20'}});
    expect(Object.keys(control.calls.filter(c=>c.method==='POST').at(-1).body).sort()).toEqual(['action','form_key','from','management_state']);
    control.error='EXPORT_LIMIT_EXCEEDED';
    await workspace.getByRole('button',{name:'Exportar CSV de los filtros'}).click();
    await expect(workspace.getByRole('status')).toContainText('Acota los filtros');
    control.error=null; control.manage=false;
    await workspace.getByRole('button',{name:'Exportar CSV de los filtros'}).click();
    await expect(workspace.getByRole('status')).toContainText('gestión no está disponible');
    await expect(workspace.getByRole('button',{name:'Exportar CSV de los filtros'})).toHaveCount(0);
  });
}

async function openRsvpEditor(page,event=42){
  await page.evaluate(async id=>{
    await window.go('events');
    await window.BRVTALContentCore.openEvent(id);
    await window.BRVTALContentCore.whenEventReady();
    window.BRVTALContentCore.jumpStep(4);
  },event);
  const panel=page.locator('[data-event-rsvp]');
  await panel.locator('summary').click();
  await expect(panel.locator('[data-rsvp-status]')).toContainText('No hay formularios');
  return panel;
}
async function rsvpCapture(page,stage,width){
  if (!rsvpBase && !process.env.BRVTAL_RSVP_REPAIR_VISUAL) return;
  mkdirSync('artifacts/forms-2467',{recursive:true});
  await expect(page.locator('.brvtal-feedback')).toHaveCount(0,{timeout:10000});
  await page.evaluate(()=>document.fonts.ready);
  await page.screenshot({path:'artifacts/forms-2467/'+stage+'-'+width+'.png',animations:'disabled',fullPage:true});
}
for(const width of [390,1440]){
  test('2467 confirmados por evento '+width,async({page})=>{
    await page.setViewportSize({width,height:900});
    if(rsvpBase){
      const before=await page.context().newPage();await before.setViewportSize({width,height:900});
      await setup(before,{old:true,rsvp:true,manage:true});
      const panel=await openRsvpEditor(before);
      await expect(panel.getByRole('button',{name:'Ver confirmados'})).toHaveCount(0);
      await panel.getByRole('button',{name:'Desvincular formulario'}).scrollIntoViewIfNeeded();
      await rsvpCapture(before,'before',width);await before.close();
    }
    const control=await setup(page,{rsvp:true,manage:true});
    const panel=await openRsvpEditor(page);
    const link=panel.getByRole('button',{name:'Ver confirmados'});
    await expect(link).toBeEnabled();await link.scrollIntoViewIfNeeded();
    await rsvpCapture(page,'after',width);
    await page.evaluate(()=>{
      const modal=document.querySelector('#eventModal'), title=modal.querySelector('#e_title');
      window.BRVTALUnsavedChanges.begin(modal);
      title.value+=' cambio';
      title.dispatchEvent(new Event('input',{bubbles:true}));
    });
    page.once('dialog',dialog=>dialog.dismiss());await link.click();
    await expect(panel).toBeVisible();expect(control.calls).toHaveLength(0);
    page.once('dialog',dialog=>dialog.accept());
    await link.focus();await page.keyboard.press('Enter');
    const ws=page.locator('[data-admin-module="forms"]');
    await expect(ws.getByRole('heading',{name:'Confirmados del evento #42'})).toBeVisible();
    await expect(page).toHaveURL(/module=forms&event_id=42/);
    await expect(ws.getByText('2 respuestas · Página 1',{exact:false})).toBeVisible();
    await expect(ws.getByText('Formulario historical_a',{exact:false})).toBeVisible();
    expect(control.calls.at(-1).params).toEqual({view:'list',event_id:'42',limit:'20'});
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await rsvpCapture(page,'list',width);
    await ws.getByLabel('Gestión').selectOption('new');await ws.getByLabel('Desde').fill('2026-11-20');
    await ws.getByRole('button',{name:'Consultar'}).click();
    await expect.poll(()=>control.calls.at(-1).params).toMatchObject({event_id:'42',management_state:'new',from:'2026-11-20'});
    await ws.getByRole('button',{name:'Ver respuesta '+id}).click();
    await expect(ws.getByRole('heading',{name:'Detalle de respuesta'})).toBeVisible();
    expect(control.calls.at(-1).params).toEqual({view:'detail',form_key:'historical_a',entry_id:id});
    await ws.getByRole('button',{name:'Cambiar a En gestión'}).click();
    await expect(ws.getByRole('status')).toContainText('Estado actualizado');
    expect(control.calls.filter(c=>c.method==='POST').at(-1).body).toMatchObject({form_key:'historical_a',entry_id:id});
    await ws.getByRole('button',{name:'Volver a respuestas'}).click();
    await ws.getByRole('button',{name:'Siguiente'}).click();
    await expect(ws.getByText('2 respuestas · Página 2',{exact:false})).toBeVisible();
    expect(control.calls.at(-1).params).toMatchObject({event_id:'42',cursor:id,management_state:'new'});
    await ws.getByRole('button',{name:'Ver respuesta '+id2}).click();
    await expect(ws.getByText('Contenido anonimizado.')).toBeVisible();
    expect(control.calls.at(-1).params.form_key).toBe('historical_b');
    await ws.getByRole('button',{name:'Volver a respuestas'}).click();
    await expect(ws.getByText('2 respuestas · Página 2',{exact:false})).toBeVisible();
    const download=page.waitForEvent('download');
    await ws.getByRole('button',{name:'Exportar CSV de los filtros'}).click();await download;
    expect(control.calls.filter(c=>c.method==='POST').at(-1).body).toEqual({action:'export',event_id:'42',management_state:'new',from:'2026-11-20'});
    control.mode='empty';await ws.getByRole('button',{name:'Consultar'}).click();
    await expect(ws.getByText('No hay resultados.')).toBeVisible();await rsvpCapture(page,'empty',width);
    control.mode='error';await ws.getByRole('button',{name:'Consultar'}).click();
    await expect(ws.getByRole('status')).toContainText('No fue posible');await rsvpCapture(page,'error',width);
    control.mode='denied';await ws.getByRole('button',{name:'Reintentar'}).click();
    await expect(ws.getByRole('status')).toContainText('No tienes permiso');
    control.mode='ok';await ws.getByRole('button',{name:'Volver a formularios'}).click();
    await expect(ws.getByRole('heading',{name:'Formularios disponibles'})).toBeVisible();
    expect(page.url()).not.toContain('event_id');
    await page.goBack();await expect(ws.getByRole('heading',{name:'Confirmados del evento #42'})).toBeVisible();
    expect(control.calls.at(-1).params.event_id).toBe('42');
    await page.goForward();await expect(ws.getByRole('heading',{name:'Formularios disponibles'})).toBeVisible();
    expect(page.url()).not.toContain(id);
  });
}
test('2467 scope inválido y guard de gestión',async({page})=>{
  const control=await setup(page,{rsvp:true,direct:true,eventId:'0'});
  await expect(page.locator('[data-forms-status]')).toContainText('no es válido');
  expect(control.calls).toHaveLength(0);
  await page.locator('[data-admin-module="forms"]').getByRole('button',{name:'Volver a formularios'}).click();
  await expect(page.getByText('Formularios disponibles')).toBeVisible();
  await page.evaluate(()=>window.go('forms',{eventId:'43'}));
  const ws=page.locator('[data-admin-module="forms"]');
  await expect(ws.getByRole('heading',{name:'Confirmados del evento #43'})).toBeVisible();
  await expect(ws.getByText('0 respuestas · Página 1',{exact:false})).toBeVisible();
  await expect(ws.getByRole('button',{name:'Exportar CSV de los filtros'})).toHaveCount(0);
  expect(control.calls.at(-1).params.event_id).toBe('43');
  await page.evaluate(()=>window.go('pages'));
  expect(page.url()).not.toContain('event_id');
  await page.goBack();await expect(ws.getByRole('heading',{name:'Confirmados del evento #43'})).toBeVisible();
});
