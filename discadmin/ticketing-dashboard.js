/* #2084: read-only event overview; the API owns every metric. */
const endpoint = '/api/ticketing/admin-dashboard.php';
const count = new Intl.NumberFormat('es-CO');
const money = new Intl.NumberFormat('es-CO', {style:'currency', currency:'COP', maximumFractionDigits:0});
const metric = (value, format = count) => Number.isSafeInteger(value) ? format.format(value) : 'No disponible';
const periodFields = [
  ['paid_orders','Pedidos pagados'], ['gross_cop','Ingresos brutos verificados',money],
  ['approved_cop','Wompi acreditado',money], ['pos_cop','Caja POS',money],
  ['refund_cop','Devoluciones confirmadas',money], ['refund_in_period_cop','Devoluciones dentro del corte',money],
  ['net_after_refunds_cop','Neto tras devoluciones',money], ['pending_orders','Pedidos pendientes'],
  ['issued_units','Boletas emitidas'], ['unverified_orders','Pedidos sin verificar'],
  ['payment_discrepancies','Discrepancias de pago'], ['payment_evidence_unavailable','Evidencia de pago no disponible']
];
const alertFields = [
  ['approved_without_full_issuance','Pago aprobado sin emisión completa'],
  ['issue_failed','Emisión fallida'], ['mail_pending','Correo pendiente'],
  ['mail_accepted','Correo aceptado'], ['mail_delivered','Correo entregado'],
  ['mail_uncertain','Correo incierto'], ['mail_failed','Envío fallido'], ['delivery_failed','Entrega fallida']
];
function el(tag, text, css) {
  const node = document.createElement(tag);
  if (text !== undefined) node.textContent = text;
  if (css) node.className = css;
  return node;
}
function table(data, fields, title) {
  const t = el('table', undefined, 'tk-table');
  t.setAttribute('aria-label', title);
  const body = t.createTBody();
  for (const [key,label,format] of fields) {
    const row = body.insertRow(), th = el('th', label);
    th.scope = 'row'; th.style.whiteSpace = 'normal';
    const td = el('td', metric(data[key], format));
    row.append(th, td);
  }
  return t;
}
export function mount(panel, isCurrent, canOpen, navigate) {
  const lifetime = new AbortController();
  let request, revision = 0;
  const root = el('section');
  root.dataset.ticketingDashboard = '';
  const heading = el('h2','Resumen');
  const form = el('form',undefined,'tk-form');
  for (const [key,label,type] of [['event_id','Evento (ID)','number'],['from','Desde (Bogotá)','date'],['to','Hasta (Bogotá)','date']]) {
    const field = el('label',label,'tk-field'), input = el('input');
    input.type = type; input.name = key;
    if (key === 'event_id') { input.min = '1'; input.step = '1'; input.placeholder = 'Todos'; }
    field.append(input); form.append(field);
  }
  const submit = el('button','Consultar','tk-button is-primary');
  submit.type = 'submit'; form.append(submit);
  const status = el('p', '', 'tk-summary');
  status.setAttribute('role','status');
  const results = el('div');
  results.dataset.dashboardResults = '';
  root.append(heading,el('p','Consulta por fecha de creación del pedido, en hora de Bogotá. La ocupación actual incluye todas las fechas y canales.','tk-summary'),form,status,results);
  panel.replaceChildren(root);
  const active = () => !lifetime.signal.aborted && root.isConnected && isCurrent();
  const observer = new MutationObserver(() => { if (!active()) stop(); });
  observer.observe(document.body,{childList:true,subtree:true});
  function stop() {
    observer.disconnect(); lifetime.abort(); request?.abort();
    root.replaceChildren();
  }
  let applied = {};
  results.addEventListener('click', event => {
    const button = event.target.closest('[data-dashboard-tab]');
    if (!button || !results.contains(button) || !active() || !canOpen(button.dataset.dashboardTab)) return;
    const tab = button.dataset.dashboardTab;
    navigate(tab, tab === 'entries' ? {} : {...applied,event_id:button.dataset.dashboardEvent});
  },{signal:lifetime.signal});
  function render(rows, filters) {
    applied = filters;
    for (const row of rows) {
      const section = el('section',undefined,'tk-step');
      section.append(el('h3','Evento '+row.event_id),el('h4','Pedidos del periodo'),
        table(row.period,periodFields,'Pedidos del periodo'),el('h4','Alertas y correo del periodo'),
        table(row.alerts,alertFields,'Alertas y correo del periodo'),el('h4','Ocupación actual · todas las fechas'),
        table(row.current,[['capacity','Cupos'],['accepted_accesses','Accesos aceptados']],'Ocupación actual'));
      const actions = el('div',undefined,'tk-actions');
      for (const [tab,label] of [['orders','Ver pedidos'],['entries','Ver boletas (sin filtro)'],['finance','Ver finanzas']]) {
        if (!canOpen(tab)) continue;
        const button = el('button',label,'tk-button');
        button.type = 'button';
        button.dataset.dashboardTab = tab;
        button.dataset.dashboardEvent = String(row.event_id);
        actions.append(button);
      }
      section.append(actions); results.append(section);
    }
  }
  async function refresh() {
    request?.abort();
    const seq = ++revision;
    results.replaceChildren(); results.removeAttribute('aria-busy');
    const filters = Object.fromEntries([...new FormData(form)].filter(([,v])=>v !== ''));
    if (filters.from && filters.to && filters.from > filters.to) {
      status.textContent = 'La fecha Desde debe ser anterior o igual a Hasta.';
      return;
    }
    const controller = new AbortController(); request = controller;
    status.textContent = 'Consultando resumen…';
    results.setAttribute('aria-busy','true');
    try {
      const response = await fetch(endpoint+'?'+new URLSearchParams(filters), {
        credentials:'same-origin',cache:'no-store',signal:controller.signal
      });
      if (!active() || seq !== revision) return;
      if (response.status === 403 || response.status === 401) {
        status.textContent = 'Sin permiso para consultar métricas comerciales.'; return;
      }
      if (response.status === 422) {
        status.textContent = 'Acota el periodo o selecciona un evento válido y vuelve a consultar.'; return;
      }
      if (!response.ok) throw new Error('UNAVAILABLE');
      const payload = await response.json();
      if (!active() || seq !== revision) return;
      const report = payload.dashboard;
      if (payload.ok !== true || report?.timezone !== 'America/Bogota' || report.period_basis !== 'order_created'
          || report.current_basis !== 'all_channels_all_dates' || !Array.isArray(report.rows)
          || report.rows.some(row=>!Number.isSafeInteger(row?.event_id) || row.event_id < 1 ||
            ![row.period,row.alerts,row.current].every(value=>value && typeof value === 'object' && !Array.isArray(value)))) {
        throw new Error('INVALID_REPORT');
      }
      status.textContent = report.rows.length ? 'Resumen consultado. Cero indica un valor acreditado; no disponible indica falta de evidencia.' : 'No hay eventos para estos filtros.';
      render(report.rows,filters);
    } catch {
      if (active() && seq === revision) status.textContent = 'No fue posible consultar Resumen. Vuelve a consultar.';
    } finally {
      if (active() && seq === revision) results.removeAttribute('aria-busy');
    }
  }
  form.addEventListener('submit',event=>{event.preventDefault();void refresh();},{signal:lifetime.signal});
  void refresh();
  return stop;
}
