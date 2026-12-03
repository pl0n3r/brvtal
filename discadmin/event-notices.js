const ENDPOINT='/api/ticketing/admin-event-notices.php';
const states={absent:'Sin borrador',draft:'Borrador',confirmed:'Confirmado',cancelled:'Borrador cancelado',unknown:'No disponible'};
const causes={cancelled:'Cancelación',postponed:'Aplazamiento'};
const groups={issued:'Boletas emitidas',used:'Boletas usadas',courtesy:'Cortesías',approved_without_issuance:'Pago aprobado sin emisión',
  pending_review:'Pendientes',terminal_review:'Pedidos terminales',blocked_review:'Bloqueados',ambiguous_review:'Ambiguos',
  mixed_review:'Evidencia mixta',unverified_review:'No verificados'};
const delivery={pending:'Pendientes',suppressed:'Suprimidos',error:'Error',queued:'En cola',retry:'Reintento',sending:'Procesando',
  uncertain:'Inciertos',failed:'Fallidos',accepted:'Aceptados por proveedor',deferred:'Diferidos',delivered:'Entregados',bounced:'Rebotados',unknown:'Desconocidos'};
const count=value=>Number.isSafeInteger(value)&&value>=0?String(value):'No disponible';
const node=(tag,text,cls)=>{
  const n=document.createElement(tag);
  if(text!==undefined)n.textContent=String(text);
  if(cls)n.className=cls;
  return n;
};
function facts(title,entries){
  const section=node('section',undefined,'section');
  section.append(node('strong',title));
  const grid=node('dl',undefined,'form');
  grid.style.cssText='font-variant-numeric:tabular-nums;grid-template-columns:repeat(auto-fit,minmax(min(100%,96px),1fr));margin-bottom:0';
  for(const [label,value] of entries){
    const item=node('div');
    item.append(node('dt',label),node('dd',value));
    item.firstChild.style.cssText='color:#b5bdc4;line-height:1.4';
    item.lastChild.style.cssText='margin:4px 0 0;font-size:14px;font-weight:700;line-height:1.4';
    grid.append(item);
  }
  section.append(grid);
  return section;
}
function tally(rows,key,total){
  if(!Array.isArray(rows)||rows.length!==total)return 'No disponible';
  const allowed=new Set(['none',...Object.keys(delivery)]);
  if(rows.some(row=>!allowed.has(row?.[key])))return 'No disponible';
  const counts=rows.reduce((all,row)=>all.set(row[key],(all.get(row[key])||0)+1),new Map());
  return [...counts].map(([state,total])=>(state==='none'?(key==='local'?'Sin outbox':'Sin recibo'):state==='accepted'&&key==='local'?'Aceptado localmente':delivery[state])+': '+total).join(' · ')||'0 destinatarios';
}
export function mount(panel,{event,csrf,modal}){
  const $=selector=>panel.querySelector(selector);
  const status=$('[data-notice-status]'),content=$('[data-notice-content]'),actions=$('[data-notice-actions]');
  const refresh=$('[data-notice-refresh]'),prepare=$('[data-notice-prepare]'),confirm=$('[data-notice-confirm]'),links=$('[data-notice-links]');
  const life=new AbortController();
  let request=null,data=null,busy=false;
  const eventId=Number(event.id);
  const current=()=>!life.signal.aborted&&panel.isConnected&&panel.open&&modal.classList.contains('open');
  const show=(element,visible)=>{element.hidden=!visible;element.style.display=visible?'':'none'};
  const revisionValid=()=>Number.isInteger(data?.revision)&&data.revision>=0&&data.revision<4294967295;
  const audienceValid=()=>Object.hasOwn(causes,data?.cause)&&data.audience_state==='known'&&Number.isSafeInteger(data.counts?.candidate_recipients)&&data.counts.candidate_recipients>=0;
  const mayPrepare=()=>revisionValid()&&data.revision<4294967294&&data?.can_prepare===true&&['absent','draft','cancelled'].includes(data.state)&&
    (data.state==='absent'?data.revision===0:data.revision>0)&&audienceValid()&&Number.isSafeInteger(data.template_version_id)&&data.template_version_id>0;
  const mayConfirm=()=>revisionValid()&&data.revision>0&&data.state==='draft'&&data.can_confirm===true&&audienceValid()&&
    /^[a-f0-9]{64}$/.test(data.audience_hmac||'')&&typeof data.common?.subject==='string'&&typeof data.common?.text==='string'&&
    Number.isSafeInteger(data.template_version_id)&&data.template_version_id>0&&data.template_version_id===data.pinned_template_version_id;
  function buttons(){
    show(prepare,mayPrepare());show(confirm,mayConfirm());
    refresh.disabled=busy;prepare.disabled=busy||!csrf||!mayPrepare();confirm.disabled=busy||!csrf||!mayConfirm();
    panel.setAttribute('aria-busy',String(busy));
  }
  function render(){
    content.replaceChildren();
    if(!data)return;
    content.append(facts('Expediente de '+event.title,[['Decisión vigente',causes[data.cause]||'No disponible'],
      ['Revisión',count(data.revision)],['Estado',states[data.state]||states.unknown],
      ['Plantilla publicada',count(data.template_version_id)],['Plantilla fijada',count(data.pinned_template_version_id)]]));
    const counts=data.audience_state==='known'?data.counts:null;
    content.append(facts('Audiencia actual',[['Destinatarios candidatos',count(counts?.candidate_recipients)],
      ['Destinatarios en revisión',count(counts?.review_recipients)],['Pedidos sin identidad',count(counts?.orders_without_identity)],
      ['Pedidos examinados',count(counts?.orders_examined)]]));
    const details=node('details');
    details.className='event-insights-details';
    details.append(node('summary','Desglose de audiencia'),facts('Grupos (pueden coincidir)',Object.entries(groups).map(([key,label])=>[label,count(counts?.groups?.[key])])));
    content.append(details);
    if(typeof data.common?.subject==='string'&&typeof data.common?.text==='string'){
      const copy=node('section',undefined,'section');
      copy.append(node('strong','Vista previa actual de la plantilla'),node('p',data.common.subject),node('p',data.common.text));
      copy.lastChild.style.whiteSpace='pre-wrap';
      content.append(copy);
    }
    if(data.state==='draft'&&!mayConfirm())content.append(node('p','La revisión no está vigente para confirmar. Actualiza el expediente y prepara otro borrador si está permitido.'));
    if(data.state==='confirmed')content.append(node('p','La revisión está confirmada. Aceptación del proveedor no significa entrega.'));
  }
  async function json(query='',command=null){
    const response=await fetch(ENDPOINT+query,{method:command?'POST':'GET',cache:'no-store',credentials:'same-origin',
      signal:request.signal,headers:command?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{Accept:'application/json'},
      ...(command?{body:JSON.stringify(command)}:{})});
    const payload=await response.json().catch(()=>null);
    if(!response.ok||payload?.ok!==true||!payload.data||(!command&&payload.read_only!==true)){
      throw new Error(String(response.status));
    }
    return payload.data;
  }
  const query=operation=>'?operation='+operation+'&event_id='+eventId;
  async function load(focus=false){
    if(!current())return;
    request?.abort();request=new AbortController();const operation=request;
    data=null;busy=true;content.replaceChildren();show(links,false);buttons();
    status.textContent='Cargando expediente…';
    try{
      const next=await json(query('editor'));
      if(!current()||request!==operation)return;
      if(next.send_authorized!==false||!Object.hasOwn(states,next.state))throw new Error('503');
      data=next;render();show(links,true);
      status.textContent='Solo preparación sintética. No se envían correos desde el editor.';
      if(data.state==='confirmed'){
        try{
          const progress=await json(query('progress')+'&revision='+data.revision);
          if(!current()||request!==operation)return;
          if(progress.revision!==data.revision)throw new Error('409');
          content.append(facts('Seguimiento de la revisión '+data.revision,[
            ['Destinatarios',count(progress.recipient_count)],['Intentos',count(progress.attempt_count)],
            ['Estado local',tally(progress.recipients,'local',progress.recipient_count)],['Estado del proveedor',tally(progress.recipients,'provider',progress.recipient_count)],
            ['Aceptados por proveedor',count(progress.counts?.accepted)],['Entregados',count(progress.counts?.delivered)]]));
          const breakdown=node('details',undefined,'event-insights-details');
          breakdown.append(node('summary','Desglose de estados'),facts('Estados exclusivos por destinatario',Object.entries(delivery).map(([key,label])=>[label,count(progress.counts?.[key])])));
          content.append(breakdown);
        }catch{
          if(current()&&request===operation)content.append(node('p','Seguimiento no disponible. Actualiza el expediente.'));
        }
      }
    }catch(error){
      if(current()&&request===operation){
        data=null;content.replaceChildren();show(links,false);
        status.textContent=error.message==='403'?'No tienes permiso para consultar comunicados.':
          error.message==='423'?'Comunicados deshabilitados.':'No se pudo consultar el expediente. Actualiza para volver a intentar.';
      }
    }finally{
      if(current()&&request===operation){busy=false;buttons();if(focus)refresh.focus()}
    }
  }
  function cleanEditor(){
    return !modal.inert&&window.BRVTALUnsavedChanges?.isDirty?.(modal)===false&&
      !modal.querySelector('#cc-saveBtn:disabled,#cc-top-saveBtn:disabled');
  }
  async function mutate(action){
    if(!current()||busy||!csrf||(action==='draft'?!mayPrepare():!mayConfirm()))return;
    if(!cleanEditor()){status.textContent='Guarda los cambios del evento antes de preparar o confirmar.';return}
    const command={action,event_id:eventId,revision:data.revision};
    if(action==='confirm'){
      if(!window.confirm('Confirmar revisión '+data.revision+' de '+event.title+' · '+causes[data.cause]+
        ' · '+count(data.counts.candidate_recipients)+' destinatarios · plantilla '+data.template_version_id+
        '. Esta acción registra la autorización en el entorno sintético; no envía correos desde el editor.'))return;
      command.audience_hmac=data.audience_hmac;
    }
    if(!current()||busy||!cleanEditor())return;
    busy=true;buttons();status.textContent='Registrando revisión…';
    request?.abort();request=new AbortController();const operation=request;
    try{
      await json('',command);
      if(current()&&request===operation)await load(true);
    }catch(error){
      if(current()&&request===operation){
        data=null;busy=false;render();show(links,false);buttons();refresh.focus();
        status.textContent=error.message==='409'?'La audiencia, plantilla o revisión cambió. Actualiza y vuelve a revisar.':
          error.message==='403'?'No tienes permiso para esta acción.':'No se pudo confirmar el resultado. Actualiza antes de repetir la acción.';
      }
    }
  }
  const on=(element,handler)=>element.addEventListener('click',handler,{signal:life.signal});
  on(refresh,()=>void load(true));on(prepare,()=>void mutate('draft'));on(confirm,()=>void mutate('confirm'));
  function dispose(){life.abort();request?.abort();observer.disconnect();data=null;show(actions,false);show(links,false)}
  const observer=new MutationObserver(()=>{if(!current())dispose()});
  observer.observe(document.body,{childList:true,subtree:true});
  observer.observe(modal,{attributes:true,attributeFilter:['class']});
  show(actions,true);void load();
  return {dispose};
}
