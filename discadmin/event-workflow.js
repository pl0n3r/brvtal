(() => {
  'use strict';

  const core = window.BRVTALContentCore;
  if (!core || typeof core.mount !== 'function') return;

  const originalMount = core.mount.bind(core);

  function notice(root, text, ok = true) {
    const node = root.querySelector('#eventNotice');
    if (!node) return;
    node.textContent = text;
    node.className = 'notice show ' + (ok ? 'ok' : 'err');
    if (ok) setTimeout(() => node.classList.remove('show'), 5000);
  }

  function field(root, id) {
    return root.querySelector('#' + id);
  }

  function value(root, id) {
    return String(field(root, id)?.value ?? '');
  }

  function normalizedAccent(root) {
    const raw = value(root, 'e_accent').trim();
    if (!raw) return '';
    const shared = window.BRVTALAdminColorField?.normalize?.(raw);
    if (shared) return shared;
    const candidate = /^[0-9a-f]{6}$/i.test(raw) ? '#' + raw : raw;
    if (!/^#[0-9a-f]{6}$/i.test(candidate)) throw new Error('INVALID_ACCENT');
    return candidate.toLowerCase();
  }

  function errorMessage(code) {
    const messages = {
      TITLE_REQUIRED:'Event name is required.',
      INVALID_VISIBILITY:'Selecciona una visibilidad válida.',
      EVENT_VISIBILITY_NOT_PERSISTED:'No se confirmó la visibilidad. Recarga el evento antes de compartir su enlace.',
      EVENT_DATE_REQUIRED:'Date and time are required before leaving draft.',
      EVENT_CITY_REQUIRED:'City is required before leaving draft.',
      TICKET_NAME_REQUIRED:'Every ticket type needs a name.',
      INVALID_PRICE:'Ticket price must be a valid non-negative number.',
      INVALID_CURRENCY:'Ticket currency must use a 3-letter code such as COP or USD.',
      INVALID_EXTERNAL_URL:'Ticket purchase URL must use http(s).',
      INVALID_TICKET_URL:'Event ticket URL must use http(s).',
      INVALID_ACCENT:'Event Accent must be a 6-digit HEX color.',
      INVALID_AVAILABILITY_WINDOW:'Ticket availability end must not be before its start.',
      LINEUP_ARTIST_NOT_FOUND:'One selected artist no longer exists. Reload the Event and try again.',
      DUPLICATE_SLUG:'That Event slug is already in use.',
      EVENT_NOT_FOUND:'This Event no longer exists. Reload Events.',
      ACTIVITY_SCHEMA_MISSING:'Admin Activity storage is unavailable, so the Event was not changed.',
      TIMETABLE_SLOT_IDENTITY_REQUIRED:'Every timetable slot needs an Artist or external label.',
      INVALID_TIMETABLE_TIMEZONE:'Timetable timezone must be a valid IANA timezone.',
      INVALID_TIMETABLE_WINDOW:'Timetable end must be after its start.',
      INVALID_TIMETABLE_STATUS:'Timetable status must be draft or approved.',
      TIMETABLE_OVERLAP:'Timetable slots cannot overlap.',
      TIMETABLE_ARTIST_NOT_FOUND:'One timetable Artist no longer exists. Reload the Event and try again.',
      TIMETABLE_NOT_READY:'Wait for timetable to load before saving this Event.',
      EVENT_PUBLISH_AT_MUST_BE_FUTURE:'La fecha programada debe ser futura.'
    };
    return messages[code] || String(code || 'EVENT_WORKFLOW_FAILED').replace(/_/g, ' ').toLowerCase().replace(/^\w/, c => c.toUpperCase());
  }

  async function csrfToken() {
    if (window.BRVTALAdminAuthBoundary?.csrfToken) {
      return window.BRVTALAdminAuthBoundary.csrfToken();
    }
    try { if (typeof csrf !== 'undefined' && csrf) return csrf; } catch (_) {}
    throw new Error('AUTH_REQUIRED');
  }

  async function existingLineup(eventId) {
    if (!eventId) return [];
    const response = await fetch('/api/index.php/events/' + encodeURIComponent(eventId) + '/lineup', {
      credentials:'same-origin', cache:'no-store'
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok || payload.ok === false) throw new Error(payload.error || 'LINEUP_LOAD_FAILED');
    return Array.isArray(payload.data) ? payload.data : [];
  }

  function eventPayload(root, eventId) {
    const rawDate = value(root, 'e_event_date');
    const event = {
      id:eventId || null,
      title:value(root, 'e_title').trim(),
      slug:value(root, 'e_slug').trim() || value(root, 'e_title').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,''),
      description:value(root, 'e_description'),
      cover_image:value(root, 'e_cover_image'),
      accent:normalizedAccent(root),
      featured:Number(value(root, 'e_featured')) || 0,
      event_date:rawDate ? rawDate.replace('T', ' ') : null,
      city:value(root, 'e_city').trim(),
      venue:value(root, 'e_venue').trim(),
      venue_address:value(root, 'e_venue_address').trim(),
      archive_year:value(root, 'e_archive_year') ? Number(value(root, 'e_archive_year')) : null,
      status:(root.querySelector('#e_status')?.value==='scheduled'?'published':
        root.querySelector('#e_status')?.value==='published'&&root.querySelector('#e_status')?.dataset.changed!=='1'&&
        !['draft','cancelled','published'].includes(root.querySelector('#e_status')?.dataset.originalStatus||'published')?root.querySelector('#e_status').dataset.originalStatus:
        value(root, 'e_status')||'draft'),
      publish_at:value(root, 'e_status')==='scheduled'?value(root,'e_publish_at').replace('T',' '):null,
      ticket_instructions:value(root, 'e_ticket_instructions'),
      ticket_qr:value(root, 'e_ticket_qr'),
      ticket_url:value(root, 'e_ticket_url')
    };
    const visibility=field(root,'e_visibility');
    const existing=core.getCurrentEvent?.();
    // Preserve legacy saves when visibility is absent; explicit selection is never discarded.
    if(visibility&&(visibility.value==='unlisted'||visibility.dataset.changed==='1'||existing?.visibility==='public'||existing?.visibility==='unlisted')){
      if(!['public','unlisted'].includes(visibility.value))throw new Error('INVALID_VISIBILITY');
      event.visibility=visibility.value;
    }
    // The atomic endpoint accepts SEO metadata only when the editor includes
    // it explicitly; otherwise a valid title/description edit would silently
    // save an empty SEO title. Never overwrite stored SEO when the UI is absent.
    const seoTitle=field(root,'e_seo_title');
    const seoDescription=field(root,'e_seo_description');
    if(seoTitle&&seoDescription){
      event.seo_title=String(seoTitle.value||'');
      event.seo_description=String(seoDescription.value||'');
    }
    if(value(root,'e_status')==='scheduled'){
      const publishAt=value(root,'e_publish_at');
      // Offset-free publish_at is interpreted in America/Bogota by PHP.
      // Browser-local Date.parse can reject valid times in a different zone.
      // Leave the future-time comparison to the authoritative server.
      if(!publishAt)
        throw new Error('EVENT_PUBLISH_AT_MUST_BE_FUTURE');
    }
    if (!event.title) throw new Error('TITLE_REQUIRED');
    if (event.status !== 'draft' && !event.event_date) throw new Error('EVENT_DATE_REQUIRED');
    if (event.status !== 'draft' && !event.city) throw new Error('EVENT_CITY_REQUIRED');
    return event;
  }

  function ticketPayloads(root) {
    return [...root.querySelectorAll('#tickets .ticket-row')].map((row, index) => {
      const read = key => String(row.querySelector('[data-k="' + key + '"]')?.value ?? '');
      const name = read('name').trim();
      if (!name) throw new Error('TICKET_NAME_REQUIRED');
      const price = read('price');
      if (price !== '' && (!Number.isFinite(Number(price)) || Number(price) < 0)) throw new Error('INVALID_PRICE');
      const currency = (read('currency').trim() || 'COP').toUpperCase();
      if (!/^[A-Z]{3}$/.test(currency)) throw new Error('INVALID_CURRENCY');
      const externalUrl = read('external_url').trim();
      if (externalUrl) {
        let parsed;
        try { parsed = new URL(externalUrl); } catch (_) { throw new Error('INVALID_EXTERNAL_URL'); }
        if (!['http:','https:'].includes(parsed.protocol) || externalUrl.length > 700) throw new Error('INVALID_EXTERNAL_URL');
      }
      const availableFrom = read('available_from');
      const availableUntil = read('available_until');
      if (availableFrom && availableUntil && availableUntil < availableFrom) throw new Error('INVALID_AVAILABILITY_WINDOW');
      const payload = {
        name,
        description:read('description'),
        price:price === '' ? null : price,
        currency,
        status:read('status') || 'active',
        external_url:externalUrl || null,
        payment_instructions:read('payment_instructions'),
        qr_image:read('qr_image').trim(),
        available_from:availableFrom || null,
        available_until:availableUntil || null,
        sort_order:index
      };
      const id = Number(row.dataset.id || 0);
      if (id > 0) payload.id = id;
      return payload;
    });
  }

  function lineupPayload(root, before) {
    const previous = new Map((before || []).map(item => [Number(item.artist_id), item]));
    let nextOrder = (before || []).reduce((max, item) => Math.max(max, Number(item.lineup_order) || 0), -1) + 1;
    const selected = [...root.querySelectorAll('#eventArtists [data-artist]:checked')].map(el => {
      const artistId = Number(el.dataset.artist || 0);
      const existing = previous.get(artistId);
      return {
        artist_id:artistId,
        lineup_order:existing ? Number(existing.lineup_order) || 0 : nextOrder++,
        role:String(existing?.role || '')
      };
    }).filter(item => item.artist_id > 0);
    selected.sort((a,b) => a.lineup_order - b.lineup_order || a.artist_id - b.artist_id);
    return selected;
  }

  function parseHour(input) {
    const raw=String(input||'').trim();
    const matched=raw.match(/^(\d{1,2}):(\d{2})\s*(am|pm)$/i);
    if(matched){
      const h=Number(matched[1]),m=Number(matched[2]);
      if(h<1||h>12||m>59)throw new Error('INVALID_TIMETABLE_WINDOW');
      return (h%12+(matched[3].toLowerCase()==='pm'?12:0))*60+m;
    }
    const legacy=raw.match(/^([01]?\d|2[0-3]):([0-5]\d)$/);
    if(legacy)return Number(legacy[1])*60+Number(legacy[2]);
    throw new Error('INVALID_TIMETABLE_WINDOW');
  }
  function localDay(eventDate,offset) {
    const day=String(eventDate||'').slice(0,10);
    if(!/^\d{4}-\d{2}-\d{2}$/.test(day))throw new Error('EVENT_DATE_REQUIRED');
    const d=new Date(day+'T12:00:00Z');
    if(!Number.isFinite(d.valueOf()))throw new Error('EVENT_DATE_REQUIRED');
    d.setUTCDate(d.getUTCDate()+offset);
    return d.toISOString().slice(0,10);
  }
  function timetableEventAnchor(eventDate, timezone) {
    const raw=String(eventDate||'');
    if(!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(raw))
      throw new Error('EVENT_DATE_REQUIRED');
    // Event local time is America/Bogota (UTC-05, without DST).
    // Existing rows may use another IANA zone; compute their day and
    // midnight rollover against the same instant in the row's timezone.
    const instant=new Date(raw.slice(0,16)+':00-05:00');
    if(!Number.isFinite(instant.valueOf()))throw new Error('EVENT_DATE_REQUIRED');
    const parts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{
      timeZone:timezone,year:'numeric',month:'2-digit',day:'2-digit',
      hour:'2-digit',minute:'2-digit',hourCycle:'h23'
    }).formatToParts(instant).filter(part=>part.type!=='literal').map(part=>[part.type,part.value]));
    return {day:parts.year+'-'+parts.month+'-'+parts.day,minute:Number(parts.hour)*60+Number(parts.minute)};
  }
  function timetablePayloads(root) {
    const holder=root.querySelector('#eventTimetable');
    if(!holder)return null;
    const eventDate=value(root,'e_event_date');
    return [...holder.querySelectorAll('.timetable-row')].map((row,index)=>{
      const read=key=>String(row.querySelector('[data-k="'+key+'"]')?.value??'').trim();
      const artistId=Number(read('artist_id')||0),label=read('label');
      if(artistId<1&&!label)throw new Error('TIMETABLE_SLOT_IDENTITY_REQUIRED');
      const startMinutes=parseHour(read('starts_at')),endMinutes=parseHour(read('ends_at'));
      const timezone=row.dataset.timezone||'America/Bogota';
      const anchor=timetableEventAnchor(eventDate,timezone);
      const startOffset=startMinutes<anchor.minute?1:0;
      const endOffset=startOffset+(endMinutes<=startMinutes?1:0);
      const stamp=(minutes,offset)=>localDay(anchor.day,offset)+'T'+String(Math.floor(minutes/60)).padStart(2,'0')+':'+String(minutes%60).padStart(2,'0');
      const status=row.dataset.status||'approved';
      // Keep historical timestamp precision only while its event date and
      // rollover context match the new dates reconstructed from this snapshot.
      const startDay=localDay(anchor.day,startOffset);
      const endDay=localDay(anchor.day,endOffset);
      const startUnchanged=!!row.dataset.originalStarts
        && read('starts_at')===row.dataset.originalStartHour
        && row.dataset.originalStarts.slice(0,10)===startDay;
      const endUnchanged=!!row.dataset.originalEnds
        && read('ends_at')===row.dataset.originalEndHour
        && row.dataset.originalEnds.slice(0,10)===endDay;
      const item={
        artist_id:artistId>0?artistId:null,
        label:artistId>0?null:label,
        starts_at:startUnchanged?row.dataset.originalStarts:stamp(startMinutes,startOffset),
        ends_at:endUnchanged?row.dataset.originalEnds:stamp(endMinutes,endOffset),
        timezone,
        status,
        sort_order:index
      };
      const id=Number(row.dataset.id||0);if(id>0)item.id=id;
      return item;
    });
  }

  function draftPayloadForEvent(eventData,tickets,lineup,timetable) {
    const payload = {
      title:eventData.title,
      slug:eventData.slug,
      description:eventData.description,
      cover_image:eventData.cover_image,
      accent:eventData.accent,
      featured:eventData.featured,
      event_date:eventData.event_date,
      city:eventData.city,
      venue:eventData.venue,
      venue_address:eventData.venue_address,
      archive_year:eventData.archive_year,
      status:eventData.status,
      ticket_instructions:eventData.ticket_instructions,
      ticket_qr:eventData.ticket_qr,
      ticket_url:eventData.ticket_url,
      tickets,
      lineup:lineup.map(item => ({artist_id:Number(item.artist_id)}))
    };
    if (eventData.visibility!==undefined) payload.visibility=eventData.visibility;
    if (Array.isArray(timetable)) payload.timetable = timetable;
    return payload;
  }

  async function submitEventWorkflow(eventData,tickets,lineup,timetable) {
    const token = await csrfToken();
    const response = await fetch('/api/event-workflow.php', {
      method:'POST',
      credentials:'same-origin',
      cache:'no-store',
      headers:{'Content-Type':'application/json','X-CSRF-Token':token},
      body:JSON.stringify({
        event:eventData,
        ticket_types:tickets,
        lineup,
        ...(Array.isArray(timetable) ? {timetable} : {})
      })
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || result.ok === false) {
      throw new Error(result.error || ('HTTP_' + response.status));
    }
    const eventId = Number(result.data?.event?.id || 0);
    if (!eventId) throw new Error('EVENT_ID_MISSING');
    if(eventData.visibility!==undefined&&result.data?.event?.visibility!==eventData.visibility)
      throw new Error('EVENT_VISIBILITY_NOT_PERSISTED');
    return {eventId,result};
  }

  function eventSaveFailureMessage(error) {
    const code = error?.message || 'EVENT_WORKFLOW_FAILED';
    const loadingMessages = {
      TICKETS_NOT_READY:'Wait for ticket types to load before saving this Event.',
      LINEUP_NOT_READY:'Wait for event participation to load before saving this Event.'
    };
    return loadingMessages[code] || errorMessage(code);
  }

  function restoreSaveButtons(buttons,labels) {
    buttons.forEach((button,index) => {
      if (!button.isConnected) return;
      button.disabled = false;
      button.textContent = labels[index] || 'SAVE';
    });
  }


  function mountRsvp(root) {
    const panel = root.querySelector('[data-event-rsvp]');
    if (!panel) return;
    const $ = selector => panel.querySelector(selector);
    const modal = root.querySelector('#eventModal'), status = $('[data-rsvp-status]');
    const currentLabel = $('[data-rsvp-current]'), fields = $('[data-rsvp-fields]');
    const select = $('#rsvp_form'), capacity = $('#rsvp_capacity'), refresh = $('[data-rsvp-refresh]');
    const save = $('[data-rsvp-save]'), unlink = $('[data-rsvp-unlink]');
    const confirmed = document.createElement('button');
    confirmed.type = 'button'; confirmed.textContent = 'Ver confirmados';
    unlink.parentElement.append(confirmed);
    const endpoint = '/api/event-workflow.php?operation=rsvp';
    const validId = value => /^[a-f0-9]{32}$/.test(value || '');
    const positive = value => /^[1-9][0-9]{0,9}$/.test(String(value)) && Number(value) <= 4294967295;
    let request, linked = null, ready = false, busy = false;
    const eventId = () => Number(core.getCurrentEvent?.()?.id || 0);
    const current = (id, controller) => request === controller && !controller.signal.aborted &&
      panel.isConnected && panel.open && modal.classList.contains('open') && eventId() === id;
    const show = (element, visible) => { element.hidden = !visible; element.style.display = visible ? '' : 'none'; };
    function buttons() {
      const editable = ready && !busy && panel.open && !modal.inert;
      select.disabled = !editable; capacity.disabled = !editable;
      refresh.disabled = busy || !eventId();
      save.disabled = !editable || !validId(select.value) || !positive(select.selectedOptions[0]?.dataset.version) ||
        (linked !== null && linked.public_id !== select.value) || (capacity.value !== '' && !positive(capacity.value)) ||
        capacity.validity.badInput;
      unlink.disabled = !editable || linked === null;
      confirmed.disabled = !positive(eventId()) || busy || !panel.open || modal.inert;
      panel.setAttribute('aria-busy', String(busy));
    }
    function clear() {
      linked = null; ready = false; busy = false;
      select.replaceChildren(new Option('Seleccionar formulario', '')); capacity.value = '';
      currentLabel.textContent = ''; show(currentLabel, false); show(fields, false); buttons();
    }
    function reset() {
      request?.abort(); request = null; clear();
      status.textContent = 'Guarda el evento para configurar RSVP.';
    }
    async function json(url, controller, options = {}) {
      const response = await fetch(url, {credentials:'same-origin',cache:'no-store',signal:controller.signal,...options});
      const payload = await response.json().catch(() => null);
      if (!response.ok || payload?.ok !== true) {
        const error = new Error(payload?.error || 'UNAVAILABLE'); error.status = response.status; throw error;
      }
      return payload.data;
    }
    async function catalog(controller) {
      const rows = [], seen = new Set();
      let cursor = null;
      do {
        const data = await json('/api/admin-form-definitions.php' + (cursor ? '?after=' + encodeURIComponent(cursor) : ''), controller);
        if (!Array.isArray(data?.items) || (data.next_cursor !== null && typeof data.next_cursor !== 'string')) throw new Error('UNAVAILABLE');
        rows.push(...data.items.filter(row => row?.state === 'active' && row.form_key !== 'contact' &&
          validId(row.public_id) && positive(row.published_version_number) && typeof row.slug === 'string'));
        cursor = data.next_cursor;
        if (cursor && (seen.has(cursor) || seen.size >= 100)) throw new Error('UNAVAILABLE');
        seen.add(cursor);
      } while (cursor);
      return rows;
    }
    function failure(error) {
      if (error.message === 'FORM_CAPTURE_UNAVAILABLE' || error.message === 'FORMS_DEFINITIONS_DISABLED') return 'RSVP no disponible: configuración deshabilitada.';
      if (error.status === 401 || error.status === 403) return 'No tienes permiso para configurar RSVP.';
      if (error.message === 'FORM_RSVP_FULL') return 'Cupo insuficiente para las confirmaciones existentes. Actualiza antes de reintentar.';
      if (error.status === 409) return 'El formulario o vínculo cambió o no permite esta operación. Actualiza RSVP.';
      return 'No se pudo consultar o confirmar RSVP. Actualiza antes de reintentar.';
    }
    async function load() {
      reset();
      const id = eventId();
      if (!id || !panel.open || !modal.classList.contains('open')) return;
      const controller = request = new AbortController();
      busy = true; buttons(); status.textContent = 'Cargando RSVP…';
      try {
        const configuration = await json(endpoint + '&id=' + id, controller);
        if (configuration !== null && (!validId(configuration?.public_id) ||
          (configuration.capacity !== null && !positive(configuration.capacity)))) throw new Error('UNAVAILABLE');
        const rows = await catalog(controller);
        if (!current(id, controller)) return;
        linked = configuration;
        for (const row of rows) {
          const option = new Option(row.slug + ' · v' + row.published_version_number, row.public_id);
          option.dataset.version = String(row.published_version_number);
          select.append(option);
        }
        if (linked) {
          const option = [...select.options].find(item => item.value === linked.public_id);
          currentLabel.textContent = 'Vínculo actual: ' + (option?.textContent || linked.public_id) +
            ' · Cupo: ' + (linked.capacity ?? 'Sin límite') + '. Para cambiar de formulario, desvincula primero.';
        } else currentLabel.textContent = 'Sin formulario vinculado.';
        show(currentLabel, true); show(fields, rows.length > 0); ready = true;
        status.textContent = rows.length ? 'Selecciona un formulario y guarda RSVP explícitamente.' : 'No hay formularios publicados disponibles.';
      } catch (error) {
        if (current(id, controller)) status.textContent = failure(error);
      } finally {
        if (current(id, controller)) { busy = false; buttons(); }
      }
    }
    async function mutate(action) {
      buttons();
      if ((action === 'configure' ? save : unlink).disabled) return;
      const id = eventId(), controller = request;
      if (!controller || !current(id, controller)) return;
      const command = {action,event_id:id,public_id:action === 'unlink' ? linked.public_id : select.value,
        version:action === 'unlink' ? null : Number(select.selectedOptions[0].dataset.version),
        capacity:action === 'unlink' || capacity.value === '' ? null : Number(capacity.value)};
      if (action === 'unlink' && !window.confirm('¿Desvincular el formulario RSVP de este evento?')) return;
      if (!current(id, controller) || modal.inert) return;
      busy = true; buttons(); status.textContent = 'Guardando RSVP…';
      try {
        const token = await csrfToken();
        if (!token || !current(id, controller) || modal.inert) throw new Error('UNAVAILABLE');
        await json(endpoint, controller, {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify(command)});
        if (current(id, controller)) await load();
      } catch (error) {
        if (current(id, controller)) { clear(); status.textContent = failure(error); }
      }
    }
    panel.addEventListener('brvtal:rsvp-reset', reset);
    panel.addEventListener('toggle', () => panel.open ? void load() : reset());
    refresh.addEventListener('click', () => void load());
    select.addEventListener('change', buttons); capacity.addEventListener('input', buttons);
    save.addEventListener('click', () => void mutate('configure'));
    unlink.addEventListener('click', () => void mutate('unlink'));
    confirmed.addEventListener('click', async () => {
      if (confirmed.disabled || !modal.classList.contains('open') || !positive(eventId())) return;
      try {
        await window.BRVTALContentCoreNavigation.openEventConfirmations(eventId());
      } catch (_) {
        if (panel.isConnected) status.textContent = 'No se pudo abrir la lista de confirmados.';
      }
    });
    reset();
  }

  function install(root) {
    if (!root || core.saveEvent?.__brvtalAtomicWorkflow) return;

    mountRsvp(root);
    let activeEventId = null;
    const originalOpenEvent = core.openEvent;
    core.openEvent = function(id = null) {
      activeEventId = Number(id || 0) || null;
      const result = originalOpenEvent.apply(this, arguments);
      Promise.resolve(result).then(() => window.BRVTALLegacyDrafts?.bind?.(
        'events',
        activeEventId,
        core.getCurrentEvent?.() || {id:activeEventId}
      )).catch(() => {});
      return result;
    };

    function requireLoadedEventRelations() {
      if (!activeEventId) return;
      const ticketsState = root.querySelector('#tickets')?.dataset.loadState;
      const lineupState = root.querySelector('#eventArtists')?.dataset.loadState;
      const timetableState = root.querySelector('#eventTimetable')?.dataset.loadState;
      if (ticketsState && ticketsState !== 'ready') throw new Error('TICKETS_NOT_READY');
      if (lineupState && lineupState !== 'ready') throw new Error('LINEUP_NOT_READY');
      if (timetableState && timetableState !== 'ready') throw new Error('TIMETABLE_NOT_READY');
    }

    async function finishEventSave(eventId,submittedDraft,eventData,tickets,lineup,timetable,result) {
      activeEventId = eventId;
      const draftState = await window.BRVTALLegacyDrafts?.serverSaved?.({
        type:'events',
        id:eventId,
        payload:submittedDraft || draftPayloadForEvent(eventData,tickets,lineup,timetable),
        result:{id:eventId,data:result.data?.event || {id:eventId}}
      });
      const refreshed = await core.loadEvents();
      if (!draftState?.keepOpen && refreshed) core.openEvent(eventId);
      if (!refreshed) {
        notice(root,'Event saved; Events list could not refresh. Current editor remains open.',false);
        return;
      }
      let successMessage = Array.isArray(timetable)
        ? 'Event, tickets, roster and timetable saved together.'
        : 'Event, tickets and roster saved together.';
      if (draftState?.keepOpen) {
        successMessage = 'Server save completed; newer edits remain in the local draft.';
      }
      notice(root, successMessage);
    }

    const atomicSave = async function() {
      const buttons = [field(root,'cc-saveBtn'), field(root,'cc-top-saveBtn')].filter(Boolean);
      const labels = buttons.map(button => button.textContent);
      buttons.forEach(button => { button.disabled = true; button.textContent = 'SAVING…'; });

      const submittedDraft = window.BRVTALLegacyDrafts?.snapshot?.('events');
      try {
        requireLoadedEventRelations();
        const eventData = eventPayload(root,activeEventId);
        const tickets = ticketPayloads(root);
        // Capture date-dependent timetable before asynchronous lineup I/O.
        const timetable = timetablePayloads(root);
        const beforeLineup = await existingLineup(activeEventId);
        const lineup = lineupPayload(root,beforeLineup);
        const {eventId,result} = await submitEventWorkflow(eventData,tickets,lineup,timetable);
        await finishEventSave(eventId,submittedDraft,eventData,tickets,lineup,timetable,result);
        return true;
      } catch (error) {
        await window.BRVTALLegacyDrafts?.saveFailed?.({
          type:'events',
          id:activeEventId,
          payload:submittedDraft || {}
        });
        notice(root,eventSaveFailureMessage(error),false);
        return false;
      } finally {
        restoreSaveButtons(buttons,labels);
      }
    };
    atomicSave.__brvtalAtomicWorkflow = true;
    core.saveEvent = atomicSave;
  }

  core.mount = function(root) {
    const result = originalMount(root);
    install(root);
    return result;
  };
})();
