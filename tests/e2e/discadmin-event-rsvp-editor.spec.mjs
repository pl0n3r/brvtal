import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
const read = path => readFileSync(path, 'utf8');
const html = read('discadmin/content-core.php').split('?>').slice(1).join('?>');
const styles = ['admin-design-system','admin-shell','content-core','admin-modules','admin-form-dialogs'].map(x=>read('discadmin/'+x+'.css')).join('\n');
const origin = 'http://127.0.0.1:4173', url = origin+'/discadmin/?module=events';
const id = 'a'.repeat(32), other = 'b'.repeat(32);
const events = [42,43].map(id=>({id,title:'Noche '+id,slug:'noche-'+id,status:'draft',event_date:'2026-12-30 21:00:00',city:'Pereira',description:'Evento sintético'}));
const published = {public_id:id,form_key:'rsvp',slug:'rsvp-noche',state:'active',published_version_number:2};
async function mount(page,width=1440){
  const writes=[], composite=[], reads=[], state={rows:[published,{...published,public_id:other,form_key:'contact'},
    {...published,public_id:other,state:'draft'}], links:{}, error:null, delay:null, conflict:false};
  await page.setViewportSize({width,height:900});
  await page.route(origin+'/discadmin/?*',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{margin:0;background:#050505;color:white}'+styles+'</style></head><body>'+html+'</body></html>'}));
  await page.route('**/discadmin/*.js*',route=>{
    const path = new URL(route.request().url()).pathname.slice(1);
    try{return route.fulfill({contentType:'application/javascript; charset=utf-8',body:read(path)})}catch{return route.abort()}
  });
  await page.route('**/api/**',async route=>{
    const request=route.request(),u=new URL(request.url()),method=request.method();
    const json=(payload,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(payload)});
    if(u.pathname.endsWith('/event-workflow.php')&&u.searchParams.get('operation')==='rsvp'){
      if(state.error)return json({ok:false,error:state.error[1]},state.error[0]);
      if(method==='POST'){
        const body=request.postDataJSON();writes.push({body,csrf:request.headers()['x-csrf-token']});
        if(state.conflict)return json({ok:false,error:'FORM_RSVP_FULL'},409);
        state.links[body.event_id]=body.action==='unlink'?null:{public_id:body.public_id,capacity:body.capacity};
        return json({ok:true});
      }
      const event=Number(u.searchParams.get('id'));reads.push(event);
      if(state.delay&&event===42)await state.delay;
      return json({ok:true,data:state.links[event]??null}).catch(()=>{});
    }
    if(u.pathname.endsWith('/admin-form-definitions.php'))return json({ok:true,data:{items:state.rows,next_cursor:null}});
    if(u.pathname.endsWith('/auth'))return json({authenticated:true,csrf:'csrf-test'});
    if(u.pathname.endsWith('/events')&&method==='GET')return json({ok:true,data:events});
    if(u.pathname.endsWith('/artists')||u.pathname.endsWith('/ticket_types')||u.pathname.endsWith('/lineup'))return json({ok:true,data:[]});
    if(u.pathname.endsWith('/event-workflow.php')&&method==='GET')return json({ok:true,data:{timetable:[]}});
    if(u.pathname.endsWith('/event-workflow.php')&&method==='POST'){composite.push(request.postDataJSON());return json({ok:true,data:{event:{...request.postDataJSON().event,id:42}}})}
    return json({ok:false},404);
  });
  await page.goto(url);
  await page.evaluate(()=>{window.BRVTALEventInsights={load:async()=>({}),reset(){},mount(){}};window.BRVTALAdminAuthBoundary={auth:async()=>({authenticated:true,csrf:'csrf-test'}),csrfToken:async()=> 'csrf-test'}});
  for(const script of ['admin-unsaved-changes','content-core','event-workflow'])await page.addScriptTag({url:origin+'/discadmin/'+script+'.js?v=2466'});
  await page.evaluate(()=>window.BRVTALContentCore.mount(document.querySelector('[data-admin-module="content-core"]')));
  await expect(page.locator('#eventsTable')).toContainText('Noche 42');
  return {writes,reads,state,composite};
}
const panel=page=>page.locator('[data-event-rsvp]');
const status=page=>panel(page).locator('[data-rsvp-status]');
const button=(page,name)=>panel(page).getByRole('button',{name,exact:true});
async function open(page,id=42){
  await page.evaluate(async id=>{await window.BRVTALContentCore.openEvent(id);window.BRVTALContentCore.jumpStep(4);window.BRVTALUnsavedChanges.begin(document.querySelector('#eventModal'))},id);
}
async function expand(page,id=42){
  await open(page,id);await panel(page).locator('summary').click();
}
async function capture(page,testInfo,name){
  const path=testInfo.outputPath(name+'.png');await page.screenshot({path});
  await testInfo.attach(name,{path,contentType:'image/png'});
}
for(const width of [390,1440]){
  test('RSVP: configurar y desvincular separadamente '+width,async({page},testInfo)=>{
    const {writes,state,composite}=await mount(page,width);
    await open(page);
    await panel(page).locator('summary').scrollIntoViewIfNeeded();
    await capture(page,testInfo,'rsvp-antes-'+width);
    await panel(page).locator('summary').focus();await page.keyboard.press('Enter');
    await expect(status(page)).toContainText('Selecciona un formulario');
    await expect(panel(page).locator('option')).toHaveCount(2);
    await expect(button(page,'Guardar RSVP')).toBeDisabled();
    await panel(page).getByLabel('Formulario publicado').selectOption(id);
    await panel(page).getByLabel('Cupo opcional').fill('0');
    await expect(button(page,'Guardar RSVP')).toBeDisabled();
    await panel(page).getByLabel('Cupo opcional').fill('25');
    await button(page,'Guardar RSVP').click();
    await expect(panel(page)).toContainText('Cupo: 25');
    expect(writes).toEqual([{body:{action:'configure',event_id:42,public_id:id,version:2,capacity:25},csrf:'csrf-test'}]);
    await panel(page).locator('summary').scrollIntoViewIfNeeded();
    await capture(page,testInfo,'rsvp-despues-'+width);
    expect(await panel(page).evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
    await panel(page).getByLabel('Formulario publicado').selectOption(id);
    state.conflict=true;await button(page,'Guardar RSVP').click();
    await expect(status(page)).toContainText('Cupo insuficiente');
    await expect(button(page,'Guardar RSVP')).toBeDisabled();
    state.conflict=false;await button(page,'Actualizar RSVP').click();
    await expect(button(page,'Desvincular formulario')).toBeEnabled();
    page.once('dialog',dialog=>dialog.dismiss());await button(page,'Desvincular formulario').click();
    expect(writes).toHaveLength(2);
    page.once('dialog',dialog=>dialog.accept());await button(page,'Desvincular formulario').click();
    await expect(panel(page)).toContainText('Sin formulario vinculado');
    expect(writes[2]).toEqual({body:{action:'unlink',event_id:42,public_id:id,version:null,capacity:null},csrf:'csrf-test'});
    expect(composite).toHaveLength(0);
    expect(await page.evaluate(()=>window.BRVTALContentCore.saveEvent())).toBe(true);
    expect(composite).toHaveLength(1);expect(writes).toHaveLength(3);
  });
}
test('RSVP: vacío, permisos, guard, error, nuevo y respuesta obsoleta',async({page})=>{
  const {reads,writes,state}=await mount(page);
  await expand(page,null);await expect(status(page)).toContainText('Guarda el evento');expect(reads).toHaveLength(0);
  state.rows=[];await expand(page);await expect(status(page)).toContainText('No hay formularios');
  for(const [code,error,message] of [[403,'FORBIDDEN','No tienes permiso'],[403,'FORM_CAPTURE_UNAVAILABLE','deshabilitada'],[503,'UNAVAILABLE','No se pudo']]){
    state.error=[code,error];await button(page,'Actualizar RSVP').click();
    await expect(status(page)).toContainText(message);await expect(button(page,'Guardar RSVP')).toBeDisabled();
  }
  state.error=null;state.rows=[published];state.links[42]={public_id:id,capacity:8};
  let release;state.delay=new Promise(resolve=>{release=resolve});
  await button(page,'Actualizar RSVP').click();await expect(status(page)).toContainText('Cargando');
  await expand(page,43);await expect(panel(page)).toContainText('Sin formulario vinculado');
  release();await expect(panel(page)).not.toContainText('Cupo: 8');
  expect(writes).toHaveLength(0);
});
