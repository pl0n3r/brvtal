/* Read-only buyer detail. The fixture-only API is the authority for every field. */
export async function openBuyer({detail, buyerId, scope, current, back, openOrder, displayState, bogotaDate, money}) {
  const node = (tag, text, cls) => {
    const el = document.createElement(tag);
    if (text !== undefined) el.textContent = text;
    if (cls) el.className = cls;
    return el;
  };
  const button = (text, action) => {
    const el = node('button', text, 'tk-button');
    el.type = 'button'; el.addEventListener('click', action);
    return el;
  };
  const page = node('article', undefined, 'tk-order-page');
  page.dataset.ticketingBuyerPage = '';
  const title = node('h3', 'Ficha del comprador');
  title.tabIndex = -1;
  const status = node('p', 'Consultando ficha…');
  status.setAttribute('role', 'status');
  const close = button('Volver a compradores', back);
  const header = node('header', undefined, 'tk-order-head');
  header.append(title, close);
  const content = node('div', undefined, 'tk-order-page');
  page.append(header, status, content);
  detail.replaceChildren(page); title.focus();
  const positive = value => Number.isSafeInteger(Number(value)) && Number(value) > 0;
  const facts = pairs => {
    const list = node('dl', undefined, 'tk-order-facts');
    for (const [label,value] of pairs) {
      const item = node('div');
      item.append(node('dt', label), node('dd', value == null || value === '' ? 'No disponible' : String(value)));
      list.append(item);
    }
    return list;
  };
  const scopeLabel = [scope.event_id ? 'Evento #' + scope.event_id : 'Todos los eventos',
    scope.from ? 'Desde ' + scope.from : 'Sin fecha inicial',
    scope.to ? 'Hasta ' + scope.to : 'Sin fecha final'].join(' · ');
  const totals = (label, values) => {
    const section = node('section', undefined, 'tk-order-journey');
    section.append(node('h4', label), facts([
      ['Pedidos', values.orders],
      ['Cobrado verificado', values.verified_collected_cop == null ? null : money(values.verified_collected_cop)],
      ['Devoluciones', values.refund_cop == null ? null : money(values.refund_cop)],
      ['Neto después de devoluciones', values.net_after_refunds_cop == null ? null : money(values.net_after_refunds_cop)],
      ['Pedidos sin verificar', values.unverified_orders],
      ['Discrepancias', values.discrepancy_count],
      ['Evidencia no disponible', values.unavailable_count]
    ]));
    return section;
  };
  let next = null, loading = false, orderList, more;
  const seen = new Set();
  function appendOrders(orders) {
    for (const order of orders.rows || []) {
      if (!positive(order.id) || seen.has(Number(order.id))) continue;
      seen.add(Number(order.id));
      const item = node('div'); item.setAttribute('role', 'listitem');
      const link = button('Ver pedido #' + order.id, () => {
        if (!current()) return;
        openOrder(order.id, () => {
          if (!current()) return;
          detail.replaceChildren(page); link.focus();
        });
      });
      item.append(link, facts([
        ['Evento', positive(order.event_id) ? '#' + order.event_id : null],
        ['Estado', displayState(order.status)],
        ['Total', order.total_cop == null ? null : money(order.total_cop)],
        ['Fecha (Bogotá)', bogotaDate(order.created_at_utc)]
      ]));
      for (const [key,label] of [['entries','Boletas'],['refunds','Devoluciones'],['mail','Correos']]) {
        if (!Object.hasOwn(order.relations || {}, key)) continue;
        const ref = order.relations[key];
        const ids = ref?.ids?.filter(positive).map(id => '#' + id) || [];
        item.append(node('p', label + ': ' + (ref === null ? 'No disponible' :
          (ids.join(', ') || 'Sin registros') + (ref?.has_more ? ' · Más registros en el pedido' : ''))));
      }
      orderList.append(item);
    }
    next = positive(orders.next_cursor) && (next === null || Number(orders.next_cursor) < next)
      ? Number(orders.next_cursor) : null;
    more.hidden = next === null;
    more.disabled = false;
  }
  async function request(cursor = null) {
    if (loading || !current()) return;
    loading = true;
    if (more) more.disabled = true;
    status.textContent = cursor === null ? 'Consultando ficha…' : 'Consultando más pedidos…';
    try {
      const p = new URLSearchParams({buyer_id:String(buyerId)});
      for (const key of ['event_id','from','to']) if (scope[key]) p.set(key, scope[key]);
      if (cursor !== null) p.set('cursor', String(cursor));
      const res = await fetch('/api/ticketing/admin-buyers.php?' + p, {credentials:'same-origin',cache:'no-store'});
      if (!current()) return;
      if (res.status === 403) throw Error('FORBIDDEN');
      if (res.status === 404) throw Error('NOT_FOUND');
      if (!res.ok) throw Error('UNAVAILABLE');
      const payload = await res.json();
      const data = payload.data;
      if (!current()) return;
      if (!payload.ok || payload.read_only !== true || Number(data?.buyer?.id) !== Number(buyerId)) throw Error('UNAVAILABLE');
      if (cursor === null) {
        const identity = [['Correo', data.buyer.email], ['Estado', displayState(data.buyer.status)]];
        if (data.buyer.status === 'active' && typeof data.buyer.name === 'string' && data.buyer.name.trim())
          identity.unshift(['Nombre', data.buyer.name]);
        header.append(facts(identity));
        if (data.lifetime) content.append(totals('Totales de vida completa · sin filtros', data.lifetime));
        content.append(node('p', 'Filtro de pedidos: ' + scopeLabel + '. El estado y la búsqueda de la lista no restringen la ficha.'));
        if (data.cohort) content.append(totals('Totales del evento y periodo seleccionados', data.cohort));
        if (data.orders) {
          const section = node('section', undefined, 'tk-order-journey');
          section.append(node('h4','Pedidos del comprador'));
          orderList = node('div'); orderList.setAttribute('role', 'list');
          orderList.className = 'tk-order-page';
          more = button('Cargar más pedidos', () => void request(next));
          section.append(orderList, more); content.append(section);
          if (!data.orders.rows?.length) section.append(node('p','No hay pedidos para este evento y periodo.'));
        }
      }
      if (data.orders && orderList) appendOrders(data.orders);
      status.textContent = 'Consulta privada de solo lectura.';
    } catch (error) {
      if (!current()) return;
      status.textContent = error.message === 'FORBIDDEN' ? 'Sin permiso para consultar esta ficha.' :
        error.message === 'NOT_FOUND' ? 'No se encontró el comprador.' : 'No se pudo consultar la ficha. Reintenta.';
      if (error.message === 'FORBIDDEN' || error.message === 'NOT_FOUND') {
        content.replaceChildren(); header.replaceChildren(title, close); next = null;
      } else if (more) more.disabled = false;
    } finally { loading = false; }
  }
  await request();
}
