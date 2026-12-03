import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
const read = path => readFileSync(path, 'utf8');
const html = read('discadmin/content-core.php').split('?>').slice(1).join('?>');
const styles = ['admin-design-system','admin-shell','content-core','admin-modules','admin-form-dialogs'].map(x=>read('discadmin/'+x+'.css')).join('\n');
const origin = 'http://127.0.0.1:4173', url = origin+'/discadmin/?module=events';
const events = [42,43].map(id=>({id,title:'Noche '+id,slug:'noche-'+id,status:'draft',event_date:'2026-12-30 21:00:00',city:'Pereira',description:'Evento sintético'}));
const preview = (overrides={}) => ({state:'draft',cause:'cancelled',revision:2,audience_state:'known',
  counts:{candidate_recipients:3,review_recipients:0,orders_without_identity:1,orders_examined:4,groups:{issued:3,blocked_review:0}},
  template_key:'event_cancelled',template_version_id:9,pinned_template_version_id:9,common:{subject:'Aviso de cancelación',text:'El evento cambió. Consulta tu cuenta.'},
  can_prepare:true,can_confirm:true,audience_hmac:'a'.repeat(64),send_authorized:false,...overrides});
async function mount(page,{width=1440,role='owner',data=preview(),deep=false}={}){
  const writes=[], reads=[], eventWrites=[], state={data,role,conflict:false,fail:false,delay:null,postGate:null};
  await page.setViewportSize({width,height:900});
  await page.route(origin+'/discadmin/?*',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{margin:0;background:#050505;color:white}'+styles+'</style></head><body>'+html+'</body></html>'}));
  await page.route('**/discadmin/*.js*',route=>{
    const path = new URL(route.request().url()).pathname.slice(1);
    try{return route.fulfill({contentType:'application/javascript; charset=utf-8',body:read(path)})}catch{return route.abort()}
  });
  await page.route('**/api/**',async route=>{
    const request=route.request(),u=new URL(request.url()),method=request.method();
    const json=(payload,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(payload)});
    if(u.pathname.endsWith('/admin-event-notices.php')){
      if(state.role!=='owner')return json({ok:false,error:'FORBIDDEN'},403);
      if(state.fail)return json({ok:false,error:'NOTICE_UNAVAILABLE'},state.fail===423?423:503);
      if(method==='POST'){
        const body=request.postDataJSON();writes.push({body,csrf:request.headers()['x-csrf-token']});
        if(state.postGate)await state.postGate;
        if(state.conflict){state.data=preview({can_confirm:false,audience_hmac:undefined,template_version_id:10});return json({ok:false,error:'NOTICE_CONFLICT'},409)}
        state.data=body.action==='confirm'?preview({state:'confirmed',revision:body.revision,can_confirm:false,can_prepare:false,audience_hmac:undefined,common:null}):preview({revision:body.revision+1});
        return json({ok:true,data:state.data});
      }
      if(u.searchParams.get('operation')==='progress')return json({ok:true,read_only:true,data:{revision:state.data.revision,recipient_count:3,attempt_count:1,counts:{pending:2,accepted:1,delivered:0},recipients:[{recipient:1,local:'accepted',provider:'accepted',state:'accepted',attempts:1},...[2,3].map(recipient=>({recipient,local:'none',provider:'none',state:'pending',attempts:0}))]}});
      const id=Number(u.searchParams.get('event_id'));reads.push(id);
      if(state.delay&&id===42)await state.delay;
      return json({ok:true,read_only:true,data:id===43?preview({state:'absent',revision:0,audience_state:'unknown',counts:null,can_prepare:false,can_confirm:false,audience_hmac:undefined,common:null}):state.data});
    }
    if(u.pathname.endsWith('/auth'))return json({authenticated:true,csrf:'csrf-test'});
    if(u.pathname.endsWith('/events')&&method==='GET')return json({ok:true,data:events});
    if(u.pathname.endsWith('/artists')||u.pathname.endsWith('/ticket_types')||u.pathname.endsWith('/lineup'))return json({ok:true,data:[]});
    if(u.pathname.endsWith('/event-workflow.php')&&method==='GET')return json({ok:true,data:{timetable:[]}});
    if(u.pathname.endsWith('/event-workflow.php')&&method==='POST'){eventWrites.push(request.postDataJSON());return json({ok:true,data:{event:{...request.postDataJSON().event,id:42}}})}
    return json({ok:false},404);
  });
  await page.goto(url+(deep?'&event_id=42&view=notices':''));
  await page.evaluate(()=>{window.BRVTALEventInsights={load:async()=>({}),reset(){},mount(){}};window.BRVTALAdminAuthBoundary={auth:async()=>({authenticated:true,csrf:'csrf-test'}),csrfToken:async()=> 'csrf-test'}});
  for(const script of ['admin-unsaved-changes','content-core','event-workflow'])await page.addScriptTag({url:origin+'/discadmin/'+script+'.js?v=2096'});
  await page.evaluate(()=>window.BRVTALContentCore.mount(document.querySelector('[data-admin-module="content-core"]')));
  await expect(page.locator('#eventsTable')).toContainText('Noche 42');
  await expect(page.locator('.event-advanced > summary')).toHaveCount(1);
  return {writes,reads,state,eventWrites};
}
async function open(page,id=42){
  await page.evaluate(async id=>{await window.BRVTALContentCore.openEvent(id);window.BRVTALContentCore.jumpStep(4);window.BRVTALUnsavedChanges.begin(document.querySelector('#eventModal'))},id);
}
const panel=page=>page.locator('[data-event-notices]');
const status=page=>panel(page).locator('[data-notice-status]');
const button=(page,name)=>panel(page).getByRole('button',{name,exact:true});
async function expand(page,id=42){
  await open(page,id);
  await panel(page).locator('summary').first().focus();
  await page.keyboard.press('Enter');
  await expect(status(page)).not.toContainText('Cargando expediente');
}
for(const width of [390,1440]){
  test('comunicados: borrador, confirmación y seguimiento sin duplicar envío a '+width,async({page},testInfo)=>{
    const {writes,reads,state,eventWrites}=await mount(page,{width});
    await expand(page);
    await expect(panel(page)).toContainText('Cancelación');
    await expect(panel(page)).toContainText('Aviso de cancelación');
    await expect(button(page,'Confirmar revisión')).toBeEnabled();
    await expect(panel(page).getByRole('link',{name:'Historial de envíos'})).toHaveAttribute('href','/discadmin/?module=ticketing&tab=mail');
    await panel(page).locator('summary').first().evaluate(el=>el.scrollIntoView({block:'start'}));
    await page.screenshot({path:testInfo.outputPath('comunicados-'+width+'.png')});
    await testInfo.attach('comunicados-'+width+'.png',{path:testInfo.outputPath('comunicados-'+width+'.png'),contentType:'image/png'});
    await page.locator('#e_description').fill('Edición no guardada');
    await button(page,'Confirmar revisión').click();
    await expect(status(page)).toContainText('Guarda los cambios');
    expect(writes).toHaveLength(0);
    await page.locator('#e_description').fill('Evento sintético');
    page.once('dialog',async dialog=>{expect(dialog.message()).toContain('3 destinatarios');await dialog.dismiss()});
    await button(page,'Confirmar revisión').click();expect(writes).toHaveLength(0);
    state.conflict=true;
    page.once('dialog',dialog=>dialog.accept());
    await button(page,'Confirmar revisión').click();
    await expect(status(page)).toContainText('cambió');
    await expect(button(page,'Confirmar revisión')).toHaveCount(0);
    await button(page,'Actualizar expediente').click();
    await expect(panel(page)).toContainText('La revisión no está vigente');
    state.conflict=false;
    let releasePost;state.postGate=new Promise(resolve=>{releasePost=resolve});
    await button(page,'Preparar borrador').click();
    await expect(button(page,'Preparar borrador')).toBeDisabled();
    await button(page,'Preparar borrador').evaluate(el=>el.click());
    releasePost();state.postGate=null;
    await expect(button(page,'Confirmar revisión')).toBeEnabled();
    page.once('dialog',dialog=>dialog.accept());
    await button(page,'Confirmar revisión').click();
    await expect(panel(page)).toContainText('Seguimiento de la revisión 3');
    await expect(panel(page)).toContainText('Estado local');
    await expect(panel(page)).toContainText('Estado del proveedor');
    await expect(panel(page)).toContainText('Aceptados por proveedor');
    await expect(button(page,'Confirmar revisión')).toHaveCount(0);
    expect(writes).toEqual([
      {body:{action:'confirm',event_id:42,revision:2,audience_hmac:'a'.repeat(64)},csrf:'csrf-test'},
      {body:{action:'draft',event_id:42,revision:2},csrf:'csrf-test'},
      {body:{action:'confirm',event_id:42,revision:3,audience_hmac:'a'.repeat(64)},csrf:'csrf-test'}
    ]);
    const before=reads.length;
    await button(page,'Actualizar expediente').click();
    await expect(panel(page)).toContainText('Seguimiento de la revisión 3');
    expect(reads.length).toBeGreaterThan(before);expect(writes).toHaveLength(3);
    await expect(panel(page)).toBeVisible();
    expect(await panel(page).evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
    await panel(page).locator('summary').first().evaluate(el=>el.scrollIntoView({block:'start'}));
    await page.screenshot({path:testInfo.outputPath('comunicados-confirmado-'+width+'.png')});
    await testInfo.attach('comunicados-confirmado-'+width+'.png',{path:testInfo.outputPath('comunicados-confirmado-'+width+'.png'),contentType:'image/png'});
    expect(await page.evaluate(()=>window.BRVTALContentCore.saveEvent())).toBe(true);
    expect(eventWrites).toHaveLength(1);expect(eventWrites[0].event.id).toBe(42);
    expect(writes).toHaveLength(3);
  });
}
test('evento nuevo no consulta; cambio de evento invalida respuesta anterior, distingue cero de desconocido',async({page})=>{
  const {reads,writes,state}=await mount(page,{data:preview({counts:{candidate_recipients:0,review_recipients:0,orders_without_identity:0,orders_examined:0,groups:{issued:0}},can_confirm:false})});
  await open(page,null);await panel(page).locator('summary').first().click();
  await expect(status(page)).toContainText('Guarda el evento');expect(reads).toHaveLength(0);
  await expand(page);await expect(panel(page).getByText('Destinatarios candidatos',{exact:true}).locator('..')).toContainText('0');
  let release;state.delay=new Promise(resolve=>{release=resolve});
  await button(page,'Actualizar expediente').click();
  await expect(status(page)).toContainText('Cargando');
  await expand(page,43);await expect(panel(page)).toContainText('Expediente de Noche 43');
  release();await expect(panel(page).getByText('Destinatarios candidatos',{exact:true}).locator('..')).toContainText('No disponible');
  await expect(button(page,'Confirmar revisión')).toHaveCount(0);
  expect(writes).toHaveLength(0);
});
for(const role of ['admin','door']){
  test('permiso servidor: '+role+' no recibe acciones ni enlaces',async({page})=>{
    const {writes}=await mount(page,{role});await expand(page);
    await expect(status(page)).toContainText('No tienes permiso');
    await expect(panel(page).getByRole('link')).toHaveCount(0);
    await expect(button(page,'Preparar borrador')).toHaveCount(0);
    await expect(button(page,'Confirmar revisión')).toHaveCount(0);expect(writes).toHaveLength(0);
  });
}
test('deep link a expediente persistido, error recuperable y cierre con guardas',async({page})=>{
  const {writes,state}=await mount(page,{deep:true});
  await expect(panel(page)).toBeVisible();await expect(button(page,'Confirmar revisión')).toBeEnabled();
  state.fail=423;await button(page,'Actualizar expediente').click();
  await expect(status(page)).toContainText('deshabilitados');await expect(button(page,'Confirmar revisión')).toHaveCount(0);
  state.fail=true;await button(page,'Actualizar expediente').click();
  await expect(status(page)).toContainText('No se pudo consultar');
  await expect(button(page,'Confirmar revisión')).toHaveCount(0);
  state.fail=false;await button(page,'Actualizar expediente').click();
  await expect(button(page,'Confirmar revisión')).toBeEnabled();
  await page.locator('#e_description').fill('Sin guardar');
  page.once('dialog',dialog=>dialog.dismiss());
  expect(await page.evaluate(()=>window.BRVTALContentCore.closeEvent())).toBe(false);
  await expect(panel(page)).toBeVisible();
  page.once('dialog',dialog=>dialog.accept());
  expect(await page.evaluate(()=>window.BRVTALContentCore.closeEvent())).toBe(true);
  await expect(panel(page)).toBeHidden();expect(writes).toHaveLength(0);
});
