<?php require_once __DIR__ . '/../config/buyer_auth.php'; $checkoutScopePurchases = brvtalBuyerCheckoutAccountScope(); ?>
<!doctype html>
<html lang="es-CO">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="theme-color" content="#050505">
<meta name="robots" content="noindex,follow">
<title>Mis compras · BRVTAL</title>
<link rel="stylesheet" href="/css/buyer-access.css?v=1">
<link rel="stylesheet" href="/css/buyer-account.css?v=2188">
</head>
<body class="buyer-access buyer-account">
<a class="account-skip" href="#contenido">Ir al contenido</a>
<header class="access-topbar account-topbar">
  <a class="access-brand" href="/" aria-label="BRVTAL · Volver al inicio">BRVTAL<span>RAVE TILL GRAVE</span></a>
  <span class="access-topnote">TU MÚSICA. TUS ENTRADAS.</span>
  <nav class="account-nav" aria-label="Navegación de cuenta">
    <a href="/mi-cuenta" aria-current="page">Mis compras</a>
    <a href="#refund-list">Devoluciones</a>
    <button type="button" id="logout">Cerrar sesión</button>
  </nav>
</header>
<main class="account-main" id="contenido">
  <div class="account-wrap">
    <section class="account-hero" aria-labelledby="account-title">
      <h1 id="account-title">Mis <em>compras</em></h1>
      <p>Las noches que llevas contigo. Consulta tus entradas, cortesías, pedidos y devoluciones en un mismo lugar.</p>
    </section>
    <div class="account-layout">
      <aside class="account-sidebar">
        <section class="account-panel" aria-label="Filtrar compras">
          <div class="account-section-head"><h2>Encuentra tu compra</h2></div>
          <form id="filters" class="account-filter-form" aria-label="Filtrar compras">
            <label class="account-field" for="event-select">Evento
              <select id="event-select" name="event_id"><option value="">Todos los eventos</option></select>
            </label>
            <label class="account-field" for="filter-from">Desde
              <input id="filter-from" name="from" type="date"></label>
            <label class="account-field" for="filter-to">Hasta
              <input id="filter-to" name="to" type="date"></label>
            <div class="account-filter-actions">
              <button class="account-primary" type="submit">Aplicar filtros</button>
              <button class="account-secondary" type="button" id="clear-filters">Limpiar filtros</button>
            </div>
          </form>
          <p class="account-help">¿No encuentras tu entrada? Revisa el correo de confirmación de tu compra.</p>
        </section>
      </aside>
      <div class="account-content">
        <section class="account-panel" aria-labelledby="purchases-title">
          <div class="account-section-head"><h2 id="purchases-title">Tus pedidos</h2></div>
          <p id="feedback" class="account-feedback" role="status" aria-live="polite" aria-atomic="true"></p>
          <div id="orders" class="account-orders" aria-label="Pedidos"><p class="account-loading">Cargando compras…</p></div>
          <section id="courtesies" class="account-courtesies" aria-labelledby="courtesies-title" hidden>
            <div class="account-section-head"><h2 id="courtesies-title">Tus cortesías</h2></div>
            <div id="courtesy-items" class="account-orders"></div>
          </section>
          <button id="more" class="account-secondary" hidden type="button">Ver más pedidos</button>
        </section>
        <section id="recovery-preferences" class="account-panel" aria-labelledby="recovery-title" hidden>
          <div class="account-section-head"><h2 id="recovery-title">Preferencias de recuperación</h2></div>
          <p>Retira el consentimiento para recordatorios de compras pendientes por evento. Los mensajes ya enviados no se pueden retirar; tus entradas y correos de compra no cambian.</p>
          <p id="recovery-feedback" class="account-feedback" role="status" aria-live="polite" tabindex="-1"></p>
          <div id="recovery-items" class="account-orders"></div>
          <div id="recovery-capture" hidden>
            <label class="account-field" for="recovery-event">Evento para consultar consentimiento
              <select id="recovery-event"><option value="">Selecciona un evento</option></select>
            </label>
            <p id="recovery-policy-feedback" class="account-feedback" role="status" tabindex="-1"></p>
            <button id="recovery-policy-retry" type="button" class="account-secondary" hidden>Consultar política de nuevo</button>
            <form id="recovery-grant" class="account-refund-form" hidden>
              <h3>Consentimiento de recuperación · Prueba sintética</h3>
              <p id="recovery-policy-text"></p>
              <small id="recovery-policy-version"></small>
              <p>Es opcional y no cambia tu compra ni tus entradas.</p>
              <label style="min-height:44px;align-items:center"><input id="recovery-affirmative" type="checkbox" aria-describedby="recovery-policy-text recovery-policy-version"> Acepto los recordatorios de este evento</label>
              <button id="recovery-confirm" type="submit" disabled>Confirmar consentimiento</button>
            </form>
          </div>
        </section>
        <section id="refund-list" class="account-panel account-refunds" aria-labelledby="refund-title">
          <div class="account-section-head"><h2 id="refund-title">Devoluciones</h2></div>
          <div id="refund-items" aria-live="polite"><p>Cargando solicitudes…</p></div>
        </section>
        <section id="qr" class="account-panel account-qr" hidden aria-label="Entrada QR">
          <h2 id="qr-title">Entrada protegida</h2>
          <p>Abre el código desde tu cuenta. Para entradas anteriores, usa la credencial original enviada por correo.</p>
          <form id="qr-form">
            <label class="account-field" for="token">Credencial original
              <input id="token" type="password" required autocomplete="off" spellcheck="false" minlength="43" maxlength="43"></label>
            <button type="submit">Mostrar QR</button>
          </form>
          <div id="pass-details" class="account-pass-details" hidden></div>
          <div id="qr-output" role="img" aria-label="Código QR de entrada" hidden></div>
          <div id="pass-actions" hidden>
            <button id="print-pass" type="button">Imprimir / guardar PDF</button>
            <p>Elige Guardar como PDF en la ventana de impresión. Guarda este pase en privado.</p>
          </div>
          <button id="download" type="button" hidden>Descargar QR PNG</button>
          <p id="qr-feedback" role="status" aria-live="polite"></p>
        </section>
      </div>
    </div>
  </div>
</main>
<footer class="access-footer account-footer"><span>BRVTAL / RAVE TILL GRAVE</span><a href="/">← Volver al inicio</a></footer>
<script type="application/json" id="checkout-scoped-purchases"><?= json_encode($checkoutScopePurchases, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script>
(() => {
  'use strict';
  const $ = id => document.getElementById(id), api='/api/buyer/account.php';
  const filters=$('filters'),orders=$('orders'),feedback=$('feedback'),more=$('more'),qr=$('qr');
  const eventSelect=$('event-select'),eventNames=new Map();
  const courtesies=$('courtesies'),courtesyItems=$('courtesy-items');
  const scopedPurchases = (() => {
    try {
      const data = JSON.parse(document.getElementById('checkout-scoped-purchases')?.textContent || '[]');
      return Array.isArray(data) ? data : [];
    } catch (_) { return []; }
  })();

  const money=(value)=>new Intl.NumberFormat('es-CO',{style:'currency',currency:'COP',maximumFractionDigits:0}).format(Number(value)||0);
  function purchaseDate(value){
    if(typeof value!=='string'||!value.trim())return 'Fecha por confirmar';
    const text=value.includes('T')?value:value.replace(' ','T');
    const date=new Date(/(Z|[+-]\d{2}:\d{2})$/.test(text)?text:text+'Z');
    return Number.isNaN(date.getTime())?'Fecha por confirmar':
      new Intl.DateTimeFormat('es-CO',{timeZone:'America/Bogota',dateStyle:'long',timeStyle:'short'}).format(date);
  }
  function rememberEvents(list){
    const selected=eventSelect.value;
    for(const order of list){
      const id=Number(order.event_id),title=String(order.event_title||'').trim();
      if(Number.isSafeInteger(id)&&id>0&&title)eventNames.set(id,title);
    }
    eventSelect.replaceChildren(new Option('Todos los eventos',''));
    [...eventNames].sort((a,b)=>a[1].localeCompare(b[1],'es')).forEach(([id,title])=>
      eventSelect.add(new Option(title,String(id))));
    if([...eventSelect.options].some(option=>option.value===selected))eventSelect.value=selected;
  }
  function emptyState(filtered){
    const box=el('div');box.className='account-empty';
    const title=el('h2',filtered?'No encontramos compras con esos filtros':'Todavía no tienes compras');title.setAttribute('aria-live','polite');
    box.append(title,el('p',filtered?'Prueba con otro evento o cambia las fechas para encontrar tu pedido.':
      'Cuando consigas tu primera entrada, podrás verla aquí.'));
    const link=el('a','Ver la cartelera');link.href='/';link.className='account-action';
    box.append(link);return box;
  }
  let csrf='',page=0,ticket='',payload='',qrRequest=0,passContext=null,storedOnly=false,accountRequest=0;
  const el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=String(text);return n;};
  // The server scopes these orders to a paid checkout plus its original cookie.
  // Do not call unrestricted account or refunds APIs in this anonymous mode.
  function showScopedPurchases() {
    document.querySelector('.account-sidebar').hidden = true;
    // A hidden sidebar must not leave its 290px grid track behind on desktop.
    const layout = document.querySelector('.account-layout');
    layout.style.gridTemplateColumns = 'minmax(0,1fr)';
    const content = document.querySelector('.account-content');
    content.style.width = '100%';
    content.style.maxWidth = '50rem';
    content.style.margin = '0 auto';
    $('refund-list').hidden = true;
    courtesies.hidden = true;
    // Guest access cannot request account-wide refunds: remove the dead nav target.
    document.querySelector('.account-nav a[href="#refund-list"]')?.remove();
    const description = document.querySelector('.account-hero > p');
    if (description) description.textContent = 'Consulta las compras pagadas en este navegador.';
    qr.hidden = true;
    more.hidden = true;
    $('logout').hidden = true;
    const link = el('a', 'Iniciar sesión para otras compras');
    link.href = '/mi-cuenta/acceso';
    document.querySelector('.account-nav').append(link);
    orders.replaceChildren();
    for (const info of scopedPurchases) {
      if (!info || !/^[a-f0-9]{32}$/.test(info.token || '')
          || !Array.isArray(info.items)) continue;
      const box = el('article');
      box.className = 'account-order';
      box.append(el('h2', info.event_title || 'Evento'),
        el('p', 'Pedido #' + Number(info.order_number) + ' · Pago confirmado'),
        el('p', 'Total: ' + money(info.total_cop)));
      for (const item of info.items) {
        const entry = el('div');
        entry.className = 'ticket';
        entry.append(el('strong', item.name || 'Boleta'),
          el('p', 'Cantidad: ' + Number(item.quantity || 0)));
        box.append(entry);
      }
      const detail = el('a', 'Abrir esta compra');
      detail.href = '/compra/' + info.token;
      detail.className = 'account-action';
      box.append(detail);
      orders.append(box);
    }
    feedback.textContent = 'Estas compras están disponibles solo en este navegador. '
      + 'Las credenciales QR llegan al correo de la compra. '
      + 'Inicia sesión para consultar otros pedidos.';
    feedback.dataset.tone = 'neutral';
  }

  const statuses={draft:'Borrador',pending:'Pago pendiente',paid:'Pagado',approved:'Aprobado',failed:'Rechazado',declined:'Rechazado',error:'Error',created:'Iniciado',cancelled:'Cancelado',expired:'Expirado',refunded:'Reembolsado',issued:'Disponible',used:'Usada',revoked:'Revocada'};

  function paymentLabel(order){
    if(order.payment_channel==='wompi'&&order.payment_status==='verified')return 'Wompi verificado';
    if(order.payment_channel==='pos'&&order.payment_status==='registered_offline')return 'Registrado en punto de venta';
    if(order.payment_status==='no_payment')return 'Sin pago confirmado';
    if(order.payment_status==='discrepancy')return 'Estado por confirmar';
    return 'Evidencia no disponible';
  }
  let recoveryAvailable=false,recoveryRead=0,policyRead=0,grantPolicy=null,grantBusy=false,withdrawBusy=false;
  const recoveryOrders=new Map(),recoverySelect=$('recovery-event'),grantForm=$('recovery-grant');
  const policyFeedback=$('recovery-policy-feedback'),policyRetry=$('recovery-policy-retry');
  const affirmative=$('recovery-affirmative'),confirmGrant=$('recovery-confirm');
  function resetRecoveryPolicy(){
    ++policyRead;grantPolicy=null;grantForm.hidden=true;affirmative.checked=false;confirmGrant.disabled=true;
    $('recovery-policy-text').textContent='';$('recovery-policy-version').textContent='';
    policyRetry.hidden=true;policyFeedback.textContent='';policyFeedback.dataset.tone='neutral';
  }
  function syncRecoveryEvents(preferences){
    resetRecoveryPolicy();
    const events=new Map(recoveryOrders);
    for(const item of preferences){
      if(Number.isSafeInteger(item.event_id)&&item.event_id>0&&typeof item.event_title==='string'&&item.event_title.trim())
        events.set(item.event_id,item.event_title);
    }
    recoverySelect.replaceChildren(new Option('Selecciona un evento',''));
    for(const [id,title] of [...events].sort((a,b)=>a[1].localeCompare(b[1],'es')||a[0]-b[0]))
      recoverySelect.add(new Option(title,String(id)));
    $('recovery-capture').hidden=!recoveryAvailable||!events.size;
  }
  function validRecoveryPolicy(data,id){
    return data?.event_id===id&&data.purpose==='recovery_reminders'&&data.synthetic===true
      &&typeof data.active==='boolean'&&typeof data.policy?.text==='string'&&data.policy.text.trim()
      &&typeof data.policy.version==='string'&&data.policy.version.trim()
      &&(data.after_generation===null||(!data.active&&Number.isSafeInteger(data.after_generation)&&data.after_generation>0));
  }
  async function readRecoveryPolicy(){
    resetRecoveryPolicy();
    const id=Number(recoverySelect.value),request=policyRead;
    if(!recoveryAvailable||$('recovery-capture').hidden||grantBusy||withdrawBusy||!id)return;
    policyFeedback.textContent='Consultando política…';
    try{
      const response=await fetch(api+'?'+new URLSearchParams({recovery_policy:'1',event_id:String(id)}),
        {credentials:'same-origin',cache:'no-store'});
      const result=await response.json();
      if(request!==policyRead)return;
      if(!response.ok||result.ok!==true||!validRecoveryPolicy(result.data,id))throw Error('POLICY');
      if(result.data.active){policyFeedback.textContent='Ya hay un consentimiento vigente para este evento.';return;}
      grantPolicy=result.data;
      $('recovery-policy-text').textContent=grantPolicy.policy.text;
      $('recovery-policy-version').textContent='Versión: '+grantPolicy.policy.version;
      policyFeedback.textContent='';grantForm.hidden=false;
    }catch(_){
      if(request!==policyRead)return;
      policyFeedback.textContent='Política no disponible. Consulta de nuevo antes de aceptar.';
      policyFeedback.dataset.tone='error';policyRetry.hidden=false;
    }
  }
  recoverySelect.addEventListener('change',readRecoveryPolicy);
  policyRetry.addEventListener('click',async()=>{await readRecoveryPolicy();(grantForm.hidden?policyFeedback:affirmative).focus();});
  affirmative.addEventListener('change',()=>{confirmGrant.disabled=!affirmative.checked||!grantPolicy||grantBusy;});
  grantForm.addEventListener('submit',async event=>{
    event.preventDefault();
    if(grantBusy||withdrawBusy||!recoveryAvailable||!grantPolicy||!affirmative.checked||grantForm.hidden||!csrf)return;
    const policy=grantPolicy,request=policyRead;
    if(String(policy.event_id)!==recoverySelect.value)return;
    grantBusy=true;recoverySelect.disabled=true;affirmative.disabled=true;confirmGrant.disabled=true;
    policyFeedback.textContent='Confirmando consentimiento…';
    try{
      const response=await fetch(api,{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:'recovery_grant',event_id:policy.event_id,affirmative:true,
          purpose:policy.purpose,policy_version:policy.policy.version,after_generation:policy.after_generation})});
      const result=await response.json();
      if(request!==policyRead)return;
      if(!response.ok||result.ok!==true||result.state!=='active'||!Number.isSafeInteger(result.generation)
          ||result.generation<=(policy.after_generation??0))throw Error('GRANT');
      await loadRecoveryPreferences();
      if(recoveryAvailable&&!$('recovery-preferences').hidden){
        const status=$('recovery-feedback');status.textContent='Consentimiento confirmado.';
        status.dataset.tone='neutral';status.focus();
      }
    }catch(_){
      if(request!==policyRead)return;
      resetRecoveryPolicy();
      policyFeedback.textContent='No pudimos confirmar el consentimiento. Consulta la política y acepta de nuevo.';
      policyFeedback.dataset.tone='error';policyRetry.hidden=false;policyFeedback.focus();
    }finally{grantBusy=false;recoverySelect.disabled=false;affirmative.disabled=false;}
  });
  async function loadRecoveryPreferences(){
    const section=$('recovery-preferences'),target=$('recovery-items'),status=$('recovery-feedback');
    const request=++recoveryRead;
    resetRecoveryPolicy();$('recovery-capture').hidden=true;
    section.hidden=false;target.replaceChildren();status.textContent='Cargando preferencias…';status.dataset.tone='neutral';
    try{
      const response=await fetch(api+'?recovery_preferences=1',{credentials:'same-origin',cache:'no-store'});
      if(request!==recoveryRead)return;
      if(response.status===401||response.status===404){section.hidden=true;return;}
      const result=await response.json();
      if(request!==recoveryRead)return;
      if(!response.ok||!result.ok||!Array.isArray(result.data))throw Error('API');
      syncRecoveryEvents(result.data);
      status.textContent='';
      if(!result.data.length){status.textContent='No tienes consentimientos de recuperación registrados.';return;}
      for(const preference of result.data){
        const id=preference.event_id;
        if(!Number.isSafeInteger(id)||id<1||!['active','revoked','unavailable'].includes(preference.state))throw Error('API');
        const row=el('article');row.className='account-order';
        const state=el('p',preference.state==='revoked'?'Consentimiento retirado':preference.state==='active'?'Consentimiento vigente':'Consentimiento no vigente');
        row.append(el('h3',preference.event_title),state);
        if(preference.state!=='revoked'){
          const button=el('button','Retirar consentimiento');button.type='button';
          button.setAttribute('aria-label','Retirar consentimiento de '+preference.event_title);
          button.addEventListener('click',async()=>{
            if(button.disabled||grantBusy||withdrawBusy)return;
            resetRecoveryPolicy();recoverySelect.value='';
            withdrawBusy=true;recoverySelect.disabled=true;button.disabled=true;status.textContent='Retirando consentimiento…';status.dataset.tone='neutral';
            try{
              const r=await fetch(api,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'recovery_optout',event_id:id})});
              const data=await r.json();
              if(!r.ok||!data.ok||data.state!=='revoked')throw Error('API');
              if(request!==recoveryRead)return;
              if(recoverySelect.value===String(id)){resetRecoveryPolicy();recoverySelect.value='';}
              state.textContent='Consentimiento retirado';status.textContent='Baja confirmada para '+preference.event_title+'.';
              status.focus();button.remove();
            }catch(_){if(request===recoveryRead){status.textContent='No pudimos confirmar la baja. Inténtalo de nuevo.';status.dataset.tone='error';button.disabled=false;}}
            finally{withdrawBusy=false;recoverySelect.disabled=false;}
          });
          row.append(button);
        }
        target.append(row);
      }
    }catch(_){
      if(request!==recoveryRead)return;
      $('recovery-capture').hidden=true;resetRecoveryPolicy();
      target.replaceChildren();status.textContent='No pudimos cargar tus preferencias.';status.dataset.tone='error';
      const retry=el('button','Reintentar');retry.type='button';retry.className='account-secondary';
      retry.addEventListener('click',loadRecoveryPreferences);target.append(retry);
    }
  }
  const refundsApi='/api/buyer/refunds.php';
  const refundStates={requested:'Solicitada',approved:'Aprobada',processing:'En proceso',manual_pending:'Pendiente manual',
    refunded:'Reembolsada',rejected:'Rechazada',failed:'Fallida'};
  async function loadRefunds(){
    const target=$('refund-items');
    try{
      const response=await fetch(refundsApi,{credentials:'same-origin',cache:'no-store'});
      if(!response.ok)throw Error('UNAVAILABLE');
      const payload=await response.json();
      if(!Array.isArray(payload.data))throw Error('UNAVAILABLE');
      target.replaceChildren();
      if(!payload.data.length)target.append(el('p','Sin solicitudes de devolución.'));
      for(const r of payload.data){
        const text='Devolución · '+(refundStates[r.status]||'Estado por confirmar')+' · '+money(r.amount_cop);
        target.append(el('p',text));
      }
    }catch(_){target.textContent='Las devoluciones no están disponibles en este entorno.';}
  }
  function refundForm(order){
    const eligible=(order.items||[]).filter(item=>item.status==='issued'&&item.ticket_id);
    if(order.status!=='paid'||!['cancelled','postponed'].includes(order.refund_cause)
      ||!eligible.length||!/^[a-f0-9]{32}$/.test(order.public_id||''))return null;
    const form=el('form');form.className='account-refund-form';form.setAttribute('aria-label','Solicitar devolución');
    const caption=el('h3','Solicitar devolución');form.append(caption);
    eligible.forEach((item,i)=>{
      const label=el('label');const checkbox=el('input');checkbox.type='checkbox';checkbox.name='refund_entry';
      checkbox.value=item.ticket_id;
      label.append(checkbox,document.createTextNode(' '+(item.name||'Entrada')+' #'+(i+1)));form.append(label);
    });
    const reasonLabel=el('label','Motivo de la devolución');
    const reason=el('textarea');reason.name='reason';reason.required=true;reason.minLength=4;reason.maxLength=220;
    reasonLabel.append(reason);form.append(reasonLabel);
    const button=el('button','Enviar solicitud');button.type='submit';
    button.style.minHeight='44px';
    const status=el('p');status.setAttribute('role','status');form.append(button,status);
    form.addEventListener('input',()=>delete form.dataset.idempotencyKey);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      const selected=Array.from(form.querySelectorAll('input[name="refund_entry"]:checked'),input=>input.value);
      if(!selected.length){status.textContent='Selecciona al menos una entrada disponible.';return;}
      if(!csrf){status.textContent='Sesión no disponible.';return;}
      button.disabled=true;status.textContent='Enviando solicitud…';
      form.dataset.idempotencyKey||=crypto.randomUUID();
      try{
        const response=await fetch(refundsApi,{method:'POST',credentials:'same-origin',cache:'no-store',
          headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
          body:JSON.stringify({order_id:order.public_id,entry_ids:selected,reason:reason.value,
            idempotency_key:form.dataset.idempotencyKey})});
        if(!response.ok)throw Error('UNAVAILABLE');
        status.textContent='Solicitud registrada; pendiente de confirmación.';
        await loadRefunds();
      }catch(_){status.textContent='No se confirmó la solicitud. Puedes reintentar sin duplicarla.';}
      finally{button.disabled=false;}
    });
    return form;
  }
  function clearPass(){
    document.body.classList.remove('account-pass-ready');
    $('pass-details').hidden=true;$('pass-details').replaceChildren();$('pass-actions').hidden=true;
  }
  function renderPass(){
    if(!passContext)return;
    const details=$('pass-details'),context=passContext;
    const date=typeof context.date==='string'&&/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(context.date)
      ? purchaseDate(context.date.replace(' ','T')+'-05:00') : 'Fecha por confirmar';
    const brand=el('p','BRVTAL · RAVE TILL GRAVE');brand.className='account-pass-brand';
    details.replaceChildren(brand,el('h3',context.title||'Evento'),el('p',date),
      el('p',context.venue||'Lugar por confirmar'),el('p',context.name),
      el('p','Boleta '+ticket.slice(0,8).toUpperCase()),el('p','Código de un solo uso. No compartas este pase.'));
    details.hidden=false;$('pass-actions').hidden=false;document.body.classList.add('account-pass-ready');
  }
  function resetQr(){clearPass();passContext=null;storedOnly=false;qrRequest++;$('qr-form').querySelector('button').disabled=false;ticket='';payload='';qr.hidden=true;$('qr-form').hidden=false;$('token').value='';$('qr-output').replaceChildren();$('qr-output').hidden=true;$('download').hidden=true;$('qr-feedback').textContent='';}
  function showQr(id, stored=false, context=null, onlyStored=false){resetQr();ticket=id;passContext=context;storedOnly=onlyStored;qr.hidden=false;if(stored){$('qr-form').hidden=true;qr.setAttribute('tabindex','-1');qr.focus();loadQr(true);}else $('token').focus();}
  function card(order){
    const box=el('article'),title=el('h2',order.event_title||'Evento');box.className='account-order';box.append(title,
      el('p',(order.order_number?'Pedido #'+order.order_number+' · ':'')+(statuses[order.status]||order.status)+' · Pago: '+paymentLabel(order)),
      el('small','Comprado el '+purchaseDate(order.created_at_utc)+' · '+money(order.total_cop)));
    for(const item of order.items||[]){
      const line=el('div');line.className='ticket';line.append(el('strong',item.name),el('p','Cantidad: '+item.quantity+' · Entrada: '+(item.ticket_id?(statuses[item.status]||'Estado por confirmar'):'Sin emitir')));
      if(order.status==='paid'&&item.status==='issued'&&item.credential_active!==false&&item.qr_requires_original_token&&item.ticket_id){
        const button=el('button','Ver QR');button.type='button';button.addEventListener('click',()=>showQr(item.ticket_id,item.qr_stored===true));
        const print=el('button','Descargar pase (PDF)');print.type='button';print.className='account-secondary';
        print.addEventListener('click',()=>showQr(item.ticket_id,item.qr_stored===true,
          {title:order.event_title,date:order.event_date,venue:order.venue,name:item.name}));
        const actions=el('div');actions.className='account-ticket-actions';actions.append(button,print);line.append(actions);
      }box.append(line);
    }
    if(order.status==='paid'){
      const rule=el('p','Las boletas no tienen devolución, salvo cancelación o aplazamiento del evento. ');
      const terms=el('a','Ver términos y condiciones');terms.href='/terms';
      rule.append(terms);box.append(rule);
    }
    const refund=refundForm(order);if(refund)box.append(refund);
    return box;
  }
  const courtesyStatuses=new Map([['issued','Vigente'],['used','Usada'],['revoked','Anulada'],['expired','Vencida']]);
  function courtesyCard(entry){
    const box=el('article');box.className='account-order account-courtesy';
    const title=el('h3',entry.event_title||'Evento');
    const detail=el('div');detail.className='ticket';
    const meta=el('p');meta.className='account-courtesy-meta';
    const kind=el('strong','Cortesía');kind.className='account-courtesy-kind';
    const state=el('span',courtesyStatuses.get(entry.status)||'Estado por confirmar');
    meta.append(kind,state);
    detail.append(meta,el('strong',entry.name||'Entrada'));
    if(entry.status==='issued'&&entry.qr_stored===true&&/^[a-f0-9]{32}$/.test(entry.ticket_id||'')){
      const button=el('button','Ver QR');button.type='button';
      button.addEventListener('click',()=>showQr(entry.ticket_id,true,null,true));
      detail.append(button);
    }
    box.append(title,el('small','Recibida el '+purchaseDate(entry.created_at_utc)),detail);
    return box;
  }
  async function load(append=false){
    const request=++accountRequest,nextPage=append?page+1:0;
    more.disabled=true;feedback.textContent='Cargando compras…';feedback.dataset.tone='neutral';
    if(!append){orders.replaceChildren();courtesyItems.replaceChildren();courtesies.hidden=true;resetQr();more.hidden=true;}
    const query=new URLSearchParams({page:String(nextPage)});for(const name of ['event_id','from','to']){
      const value=String(filters.elements.namedItem(name).value||'');if(value)query.set(name,value);
    }
    try{const r=await fetch(api+'?'+query,{credentials:'same-origin',cache:'no-store'});
      if(request!==accountRequest)return;
      if(r.status===401){location.href='/buyer/login.php';return;}
      if(!r.ok)throw Error('API');const result=(await r.json()).data;if(request!==accountRequest)return;
      if(!result||!Array.isArray(result.orders))throw Error('API');
      recoveryAvailable=result.recovery_preferences_available===true;
      for(const order of result.orders){
        if(Number.isSafeInteger(order.event_id)&&order.event_id>0&&typeof order.event_title==='string'&&order.event_title.trim())
          recoveryOrders.set(order.event_id,order.event_title);
      }
      if(recoveryAvailable)void loadRecoveryPreferences();
      else{++recoveryRead;resetRecoveryPolicy();$('recovery-capture').hidden=true;$('recovery-preferences').hidden=true;recoveryOrders.clear();}
      const invitations=Array.isArray(result.courtesies)?result.courtesies.filter(entry=>entry?.origin==='courtesy'):[];
      rememberEvents([...result.orders,...invitations]);
      if(!result.orders.length&&!append){
        orders.append(invitations.length?el('p','No tienes compras en esta vista.'):
          emptyState(Boolean(query.get('event_id')||query.get('from')||query.get('to'))));
      }
      for(const order of result.orders)orders.append(card(order));
      if(invitations.length||result.courtesies_has_more){
        courtesies.hidden=false;
        for(const entry of invitations)courtesyItems.append(courtesyCard(entry));
      }
      if(Array.isArray(result.courtesies)&&!append&&!invitations.length&&!result.courtesies_has_more){
        courtesies.hidden=false;courtesyItems.append(el('p','No tienes cortesías en esta vista.'));
      }
      if(append&&invitations.length&&courtesyItems.firstElementChild?.tagName==='P')courtesyItems.firstElementChild.remove();
      page=nextPage;
      more.hidden=!(result.has_more||result.courtesies_has_more);
      more.textContent=result.courtesies_has_more?'Ver más entradas':'Ver más pedidos';
      feedback.textContent=result.orders.length||invitations.length?(invitations.length?'Entradas cargadas.':'Compras cargadas.'):(append?'Llegaste al final de tus pedidos.':'');
    }catch(_){if(request===accountRequest){
      feedback.textContent='No pudimos cargar tus compras y cortesías. Revisa tu conexión y vuelve a aplicar los filtros.';
      feedback.dataset.tone='error';if(!append)more.hidden=true;
    }}finally{if(request===accountRequest)more.disabled=false;}
  }
  filters.addEventListener('submit',e=>{
    e.preventDefault();
    const from=filters.elements.namedItem('from').value,to=filters.elements.namedItem('to').value;
    if(from&&to&&from>to){feedback.textContent='La fecha inicial no puede ser posterior a la fecha final.';feedback.dataset.tone='error';return;}
    page=0;load();
  });
  $('clear-filters').addEventListener('click',()=>{filters.reset();page=0;load();});
  $('logout').addEventListener('click',async()=>{
    const button=$('logout');if(button.disabled)return;button.disabled=true;
    try{
      if(!csrf)throw Error('AUTH');
      const response=await fetch('/api/buyer/auth.php',{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'logout'})});
      const data=await response.json();
      if(!response.ok||data.ok!==true)throw Error('AUTH');
      location.assign('/mi-cuenta/acceso');
    }catch(_){feedback.textContent='No pudimos cerrar sesión. Inténtalo de nuevo.';feedback.dataset.tone='error';}
    finally{button.disabled=false;}
  });
  more.addEventListener('click',()=>{if(!more.disabled)load(true);});
  // Fixed QR version 5-L, byte mode, mask 0. Offline encoding: never send credentials to a third party.
  function qrSvg(value){
    const bytes=Array.from(new TextEncoder().encode(value));if(bytes.length>106)throw Error('QR_LENGTH');
    const bits=[];const add=(n,len)=>{for(let i=len-1;i>=0;i--)bits.push((n>>>i)&1);};
    add(4,4);add(bytes.length,8);bytes.forEach(n=>add(n,8));for(let i=0;i<4&&bits.length<864;i++)bits.push(0);
    while(bits.length%8)bits.push(0);let data=[];for(let i=0;i<bits.length;i+=8)data.push(parseInt(bits.slice(i,i+8).join(''),2));
    while(data.length<108)data.push(data.length%2===0?0xec:0x11);
    const mul=(x,y)=>{let z=0;for(let i=7;i>=0;i--){z=((z<<1)^((z>>>7)*0x11d))&255;z^=((y>>>i)&1)*x;}return z;};
    const div=Array(26).fill(0);div[25]=1;let root=1;for(let i=0;i<26;i++){for(let j=0;j<26;j++){div[j]=mul(div[j],root);if(j<25)div[j]^=div[j+1];}root=mul(root,2);}
    const rem=Array(26).fill(0);for(const byte of data){let factor=byte^rem.shift();rem.push(0);for(let j=0;j<26;j++)rem[j]^=mul(div[j],factor);}
    const code=data.concat(rem),size=37,m=Array.from({length:size},()=>Array(size).fill(false)),locked=m.map(row=>row.slice());
    const put=(x,y,v)=>{if(x>=0&&y>=0&&x<size&&y<size){m[y][x]=!!v;locked[y][x]=true;}};
    for(const [fx,fy] of [[0,0],[30,0],[0,30]])for(let y=-1;y<=7;y++)for(let x=-1;x<=7;x++){
      const v=x>=0&&x<=6&&y>=0&&y<=6&&(x===0||x===6||y===0||y===6||(x>=2&&x<=4&&y>=2&&y<=4));put(fx+x,fy+y,v);
    }
    for(let i=8;i<size-8;i++){put(6,i,i%2===0);put(i,6,i%2===0);}
    for(let y=-2;y<=2;y++)for(let x=-2;x<=2;x++)put(30+x,30+y,Math.max(Math.abs(x),Math.abs(y))!==1);
    let format=8;for(let i=0;i<10;i++)format=(format<<1)^(((format>>>9)&1)*0x537);format=((8<<10)|format)^0x5412;
    const f=i=>(format>>>i)&1;
    for(let i=0;i<=5;i++)put(8,i,f(i));put(8,7,f(6));put(8,8,f(7));put(7,8,f(8));
    for(let i=9;i<15;i++)put(14-i,8,f(i));for(let i=0;i<8;i++)put(size-1-i,8,f(i));
    for(let i=8;i<15;i++)put(8,size-15+i,f(i));put(8,size-8,true);
    let k=0;for(let right=size-1;right>=1;right-=2){if(right===6)right=5;for(let vert=0;vert<size;vert++){
      const y=((right+1)&2)===0?size-1-vert:vert;for(let j=0;j<2;j++){const x=right-j;if(!locked[y][x]){
        const bit=k<code.length*8?(code[k>>>3]>>>(7-(k&7)))&1:0;m[y][x]=!!(bit^((x+y)%2===0?1:0));k++;
      }}
    }}
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 45 45');
    svg.setAttribute('aria-label','QR local de la entrada');const back=document.createElementNS(svg.namespaceURI,'rect');
    back.setAttribute('width','45');back.setAttribute('height','45');back.setAttribute('fill','#fff');svg.append(back);
    for(let y=0;y<size;y++)for(let x=0;x<size;x++)if(m[y][x]){const r=document.createElementNS(svg.namespaceURI,'rect');
      r.setAttribute('x',String(x+4));r.setAttribute('y',String(y+4));r.setAttribute('width','1');r.setAttribute('height','1');r.setAttribute('fill','#000');svg.append(r);}
    return svg;
  }
  async function loadQr(stored=false){
    const request=qrRequest;
    const button=$('qr-form').querySelector('button');button.disabled=true;
    $('qr-feedback').textContent='Verificando entrada…';clearPass();payload='';$('qr-output').replaceChildren();$('qr-output').hidden=true;$('download').hidden=true;
    try{
      if(!csrf)throw Error('UNAVAILABLE');
      const body=stored?{action:'qr_stored',ticket_id:ticket}:{action:'qr',ticket_id:ticket,token:$('token').value};
      const r=await fetch(api,{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});
      if(!r.ok)throw Error('UNAVAILABLE');
      const data=await r.json();if(typeof data.qr!=='string'||!/^BRVTAL:T1:[a-f0-9]{32}:[A-Za-z0-9_-]{43}$/.test(data.qr)||data.qr.split(':')[2]!==body.ticket_id)throw Error('UNAVAILABLE');
      if(request!==qrRequest)return;
      const svg=qrSvg(data.qr);$('qr-output').replaceChildren(svg);$('qr-output').hidden=false;$('download').hidden=false;payload=data.qr;
      $('qr-feedback').textContent='QR autorizado. No compartas esta entrada.';$('token').value='';renderPass();
    }catch(_){
      if(request!==qrRequest)return;
      $('qr-feedback').textContent='No se pudo autorizar esta entrada. Revisa la credencial y su vigencia.';
      if(stored&&!storedOnly){$('qr-form').hidden=false;}
    }finally{if(request===qrRequest)button.disabled=false;}
  }
  $('qr-form').addEventListener('submit',e=>{e.preventDefault();if(!storedOnly)loadQr(false);});
  $('print-pass').addEventListener('click',()=>{
    if(passContext&&payload&&document.body.classList.contains('account-pass-ready')&&!$('pass-actions').hidden)window.print();
  });
  $('download').addEventListener('click',async()=>{
    if(!payload)return;
    const svg=$('qr-output').querySelector('svg');if(!svg)return;
    const svgUrl=URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(svg)],{type:'image/svg+xml'}));
    try{
      const image=new Image();image.src=svgUrl;await image.decode();
      const canvas=document.createElement('canvas');canvas.width=900;canvas.height=900;
      const ctx=canvas.getContext('2d');if(!ctx)throw Error('PNG_UNAVAILABLE');
      ctx.imageSmoothingEnabled=false;ctx.drawImage(image,0,0,900,900);
      const png=await new Promise(resolve=>canvas.toBlob(resolve,'image/png'));
      if(!png)throw Error('PNG_UNAVAILABLE');
      const url=URL.createObjectURL(png),a=el('a');a.href=url;a.download='entrada-brvtal.png';document.body.append(a);a.click();a.remove();
      setTimeout(()=>URL.revokeObjectURL(url),0);
    }catch(_){$('qr-feedback').textContent='No pudimos descargar el QR. Inténtalo de nuevo.';}
    finally{URL.revokeObjectURL(svgUrl);}
  });
  (async()=>{try{const r=await fetch('/api/buyer/auth.php',{credentials:'same-origin',cache:'no-store'});const d=await r.json();
    if(!r.ok||!d.authenticated){if(scopedPurchases.length){showScopedPurchases();return;}location.href='/buyer/login.php';return;}csrf=String(d.csrf||'');if(!csrf)throw Error('AUTH');await load();await loadRefunds();
  }catch(_){if(scopedPurchases.length){showScopedPurchases();return;}feedback.textContent='No está disponible tu cuenta. Reintenta más tarde.';orders.replaceChildren();}})();
})();
</script></body></html>
