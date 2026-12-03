const fallbackFrameMs = 120;
const fallbackMaxSide = 640;
let jsqrLoading = null;
function loadJsqr() {
  if (typeof window.jsQR === 'function') return Promise.resolve(window.jsQR);
  if (!jsqrLoading) {
    jsqrLoading = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = new URL('vendor/jsQR.js' + new URL(import.meta.url).search, import.meta.url).href;
      script.async = true;
      script.onload = () => typeof window.jsQR === 'function' ? resolve(window.jsQR) : reject(new Error('qr_decoder'));
      script.onerror = () => reject(new Error('qr_decoder'));
      document.head.append(script);
    }).catch(error => { jsqrLoading = null; throw error; });
  }
  return jsqrLoading;
}
async function nativeQrDetector() {
  if (typeof window.BarcodeDetector !== 'function') return null;
  try {
    const formats = typeof BarcodeDetector.getSupportedFormats === 'function'
      ? await BarcodeDetector.getSupportedFormats() : null;
    if (Array.isArray(formats) && !formats.includes('qr_code')) return null;
    return new BarcodeDetector({formats: ['qr_code']});
  } catch { return null; }
}
async function createQrReader(video) {
  const detector = await nativeQrDetector();
  if (detector) {
    return async () => {
      const codes = await detector.detect(video);
      return codes.length && typeof codes[0].rawValue === 'string' ? codes[0].rawValue : null;
    };
  }
  const decode = await loadJsqr();
  const canvas = document.createElement('canvas');
  const context = canvas.getContext('2d', {willReadFrequently: true});
  if (!context) throw new Error('qr_decoder');
  let lastFrame = -Infinity;
  return async () => {
    const now = performance.now();
    const width = video.videoWidth, height = video.videoHeight;
    if (now - lastFrame < fallbackFrameMs || !width || !height) return null;
    lastFrame = now;
    const scale = Math.min(1, fallbackMaxSide / Math.max(width, height));
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    context.drawImage(video, 0, 0, canvas.width, canvas.height);
    const frame = context.getImageData(0, 0, canvas.width, canvas.height);
    const code = decode(frame.data, frame.width, frame.height, {inversionAttempts: 'dontInvert'});
    return code && typeof code.data === 'string' && code.data !== '' ? code.data : null;
  };
}
const doorTimeZone = 'America/Bogota';
const openingDay = new Intl.DateTimeFormat('es-CO', {timeZone: doorTimeZone,
  weekday: 'long', day: 'numeric', month: 'long'});
const openingTime = new Intl.DateTimeFormat('es-CO', {timeZone: doorTimeZone, hour: 'numeric', minute: '2-digit'});
const opening = instant => openingDay.format(instant).replace(',', '') + ' a las ' + openingTime.format(instant);
const auditFormat = new Intl.DateTimeFormat('es-CO', {timeZone: doorTimeZone,
  day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', second: '2-digit'});
const auditReasons = {
  already_used: 'entrada ya usada',
  entry_revoked: 'entrada anulada o reembolsada',
  credential_revoked: 'código anterior o revocado',
  wrong_event: 'entrada de otro evento',
  malformed_qr: 'código QR inválido',
  unknown_credential: 'código no reconocido',
  event_closed: 'evento cerrado',
  payment_unverified: 'pago sin verificar'
};
function auditInstant(raw) {
  const match = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.\d+)? UTC$/.exec(String(raw));
  if (!match) return null;
  const [, y, mo, d, h, mi, se] = match.map(Number);
  return new Date(Date.UTC(y, mo - 1, d, h, mi, se));
}
export function mount(root) {
  if (!root || root.dataset.doorMounted === 'true') return () => {};
  root.dataset.doorMounted = 'true';
  const event = root.querySelector('[data-door-event]');
  const form = root.querySelector('[data-door-form]');
  const qr = root.querySelector('[name="qr"]');
  const result = root.querySelector('[data-door-result]');
  const summary = root.querySelector('[data-door-summary]');
  const audit = root.querySelector('[data-door-audit]');
  const cameraButton = root.querySelector('[data-door-camera]');
  const stopButton = root.querySelector('[data-door-stop]');
  const cameraStatus = root.querySelector('[data-door-camera-status]');
  const video = root.querySelector('[data-door-video]');
  const windowNote = root.querySelector('[data-door-window]');
  const idleCameraText = cameraStatus.textContent.trim() || 'También puedes ingresar el código manualmente.';
  const deviceKey = 'brvtal-door-device';
  const attemptKey = 'brvtal-door-attempt';
  const submitButton = root.querySelector('[data-door-submit]');
  const receiptButton = document.createElement('button');
  receiptButton.type = 'button';
  receiptButton.dataset.doorReceipt = '';
  receiptButton.textContent = 'Consultar intento anterior';
  receiptButton.hidden = true;
  cameraButton.after(receiptButton);
  let attempt = null, storageFault = false;
  let device = '';
  try {
    device = sessionStorage.getItem(deviceKey) || '';
    if (!/^door-[a-f0-9-]{36}$/.test(device)) {
      device = 'door-' + crypto.randomUUID();
      sessionStorage.setItem(deviceKey, device);
    }
  } catch { storageFault = true; }
  let stream = null, frameId = 0, pending = false, generation = 0;
  let eventRevision = 0, cameraRevision = 0, cameraStarting = false, closed = false;
  const messages = {
    already_used: 'Entrada ya utilizada. No permitir acceso.',
    entry_revoked: 'Entrada anulada o reembolsada. Acceso denegado.',
    credential_revoked: 'Código anterior o revocado. Acceso denegado.',
    wrong_event: 'Entrada de otro evento. Acceso denegado.',
    malformed_qr: 'Código QR inválido. Acceso denegado.',
    unknown_credential: 'Código no reconocido. Acceso denegado.',
    event_closed: 'Evento cerrado. Acceso denegado.',
    payment_unverified: 'Pago sin verificar. Acceso denegado.'
  };
  function doorOpens() {
    const raw = event.selectedOptions[0]?.dataset.doorOpens || '';
    const opens = raw ? new Date(raw) : null;
    return opens && !Number.isNaN(opens.getTime()) ? opens : null;
  }
  function updateWindow() {
    if (!windowNote) return;
    const opens = doorOpens();
    windowNote.hidden = !opens;
    windowNote.textContent = opens ? 'La puerta abre el ' + opening(opens)
      + ' y cierra 24 horas después.' : '';
  }
  function rejection(reason) {
    const opens = doorOpens();
    if (reason === 'event_closed' && opens && Date.now() < opens.getTime()) {
      return 'La puerta de este evento todavía no abre: abre el ' + opening(opens)
        + ' Acceso denegado.';
    }
    return messages[reason];
  }
  function auditReason(item, at) {
    const opens = doorOpens();
    if (item.reason === 'event_closed' && opens && at && at < opens) return 'antes de abrir la puerta';
    return auditReasons[item.reason] || 'motivo no reconocido';
  }
  function feedback(state, text) {
    result.dataset.state = state;
    result.textContent = text;
  }
  function syncControls() {
    const blocked = pending || attempt !== null || storageFault;
    qr.disabled = blocked;
    submitButton.disabled = blocked;
    cameraButton.disabled = blocked;
    submitButton.hidden = attempt !== null;
    cameraButton.hidden = attempt !== null || stream !== null || cameraStarting;
    receiptButton.hidden = attempt === null;
    receiptButton.disabled = pending || storageFault;
  }
  function unknown(message = 'Estado desconocido: NO permitir acceso.') {
    feedback('deny', message + (attempt ? ' Evento del intento: ' + attempt.event_id
      + '. Consulta el recibo; si no se resuelve, informa al responsable de puerta.' : ''));
  }
  function restoreAttempt() {
    try {
      const stored = sessionStorage.getItem(attemptKey);
      if (stored !== null) {
        const saved = JSON.parse(stored);
        if (!saved || Object.keys(saved).sort((a,b) => a.localeCompare(b)).join(',') !== 'device_id,event_id,request_id'
            || !Number.isSafeInteger(saved.event_id) || saved.event_id < 1
            || !/^door-[a-f0-9-]{36}$/.test(saved.device_id)
            || !/^[a-f0-9]{32}$/.test(saved.request_id) || /^0{32}$/.test(saved.request_id)) {
          throw new Error('invalid attempt');
        }
        attempt = saved;
        if ([...event.options].some(option => option.value === String(saved.event_id))) {
          event.value = String(saved.event_id);
        }
        unknown();
      }
    } catch { storageFault = true; }
    if (storageFault) unknown('No se puede recuperar el estado local. NO permitir acceso. Informa al responsable de puerta.');
    syncControls();
  }
  function saveAttempt(eventId) {
    const requestId = Array.from(crypto.getRandomValues(new Uint8Array(16)),
      byte => byte.toString(16).padStart(2, '0')).join('');
    if (/^0{32}$/.test(requestId) || sessionStorage.getItem(attemptKey) !== null) throw new Error('attempt');
    const current = {event_id: Number(eventId), device_id: device, request_id: requestId};
    sessionStorage.setItem(attemptKey, JSON.stringify(current));
    attempt = current;
    return current;
  }
  function clearAttempt(current) {
    // A stale response from an unmounted scanner must never clear a newer intent.
    const stored = JSON.parse(sessionStorage.getItem(attemptKey));
    if (!stored || stored.request_id !== current.request_id || stored.device_id !== current.device_id
        || stored.event_id !== current.event_id) throw new Error('attempt changed');
    sessionStorage.removeItem(attemptKey);
    attempt = null;
  }
  async function post(body) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch('/api/ticketing/checkin.php', {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': root.dataset.csrf},
        body: JSON.stringify(body)
      });
      return {status: response.status, data: await response.json()};
    } finally { clearTimeout(timer); }
  }
  function finishRequest() {
    pending = false;
    if (closed) return;
    syncControls();
    void refresh();
    if (attempt && !receiptButton.disabled) receiptButton.focus();
    else if (!qr.disabled) (event.value ? qr : event).focus();
  }
  function stopCamera() {
    cameraRevision++;
    cameraStarting = false;
    cancelAnimationFrame(frameId);
    if (stream) stream.getTracks().forEach(track => track.stop());
    stream = null;
    video.pause();
    video.srcObject = null;
    video.hidden = true;
    cameraStatus.textContent = idleCameraText;
    stopButton.hidden = true;
    cameraButton.hidden = false;
  }
  async function refresh() {
    if (closed) return;
    const id = event.value;
    const request = ++generation;
    audit.replaceChildren();
    if (!id) {
      summary.textContent = 'Elige un evento para consultar la asistencia.';
      return;
    }
    summary.textContent = 'Consultando asistencia…';
    try {
      const response = await fetch('/discadmin/ticketing-door.php?summary=1&event_id=' + encodeURIComponent(id), {
        credentials: 'same-origin', cache: 'no-store'
      });
      if (!response.ok) throw new Error('summary');
      const data = await response.json();
      if (closed || !data.ok || request !== generation || event.value !== id) return;
      summary.textContent = 'Ingresos confirmados: ' + Number(data.summary.accepted || 0)
        + ' · Rechazos: ' + Number(data.summary.rejected || 0);
      for (const item of data.recent || []) {
        const p = document.createElement('p');
        const at = auditInstant(item.at);
        p.textContent = (at ? auditFormat.format(at) : 'Hora no disponible') + ' · Operador ' + Number(item.operator)
          + ' · Dispositivo ' + String(item.device) + ' · '
          + (item.outcome === 'accepted' ? 'Ingreso confirmado' : 'Rechazado: ' + auditReason(item, at));
        audit.appendChild(p);
      }
    } catch {
      if (!closed && request === generation) summary.textContent = 'Asistencia no disponible. No asumir conteos actuales.';
    }
  }
  function confirmedScan(status, data) {
    return (status === 200 && data?.ok === true && data.reason === 'accepted')
      || (status === 409 && data?.ok === false && Object.hasOwn(messages, data.reason));
  }
  function confirmedReceipt(status, data) {
    const h = data?.receipt;
    return status === 200 && data?.ok === false && h
      && ((h.outcome === 'accepted' && h.reason === 'accepted') || (h.outcome === 'rejected' && Object.hasOwn(messages, h.reason)));
  }
  async function submit(token) {
    if (pending || closed || attempt || storageFault) return;
    if (!Number.isSafeInteger(Number(event.value)) || Number(event.value) < 1 || !token || token.length > 256) {
      feedback('deny', 'Selecciona un evento y un código QR válido.');
      return;
    }
    pending = true;
    const selectedEvent = event.value;
    const selectedRevision = eventRevision;
    stopCamera();
    qr.value = '';
    try {
      const current = saveAttempt(selectedEvent);
      syncControls();
      feedback('pending', 'Validando con el servidor. Aún no se permite el acceso.');
      const {status, data} = await post({...current, qr: token});
      if (closed) return;
      if (!confirmedScan(status, data)) {
        unknown(status === 403 ? 'Sin permiso para confirmar el intento. NO permitir acceso.'
          : 'Estado desconocido: NO permitir acceso.');
        return;
      }
      clearAttempt(current);
      if (eventRevision !== selectedRevision || event.value !== selectedEvent) {
        feedback('deny', 'Respuesta de un intento anterior (evento ' + current.event_id
          + '). NO permitir acceso.');
      } else if (data.ok) {
        feedback('allow', 'ENTRADA VÁLIDA · Acceso confirmado por el servidor.');
      } else {
        feedback('deny', rejection(data.reason));
      }
    } catch {
      if (!closed) {
        if (!attempt) storageFault = true;
        unknown('Error de red, servidor o almacenamiento. Estado desconocido: NO permitir acceso.');
      }
    } finally { finishRequest(); }
  }
  async function lookupReceipt() {
    if (pending || closed || storageFault || !attempt) return;
    pending = true;
    const current = attempt;
    syncControls();
    feedback('pending', 'Consultando recibo histórico. NO permitir acceso.');
    try {
      const {status, data} = await post({...current, action: 'receipt'});
      if (closed) return;
      const history = data?.receipt;
      if (confirmedReceipt(status, data)) {
        clearAttempt(current);
        feedback('deny', 'Recibo histórico · Evento ' + current.event_id + ': '
          + (history.outcome === 'accepted' ? 'ingreso registrado anteriormente. NO permitir un nuevo acceso.'
            : messages[history.reason]));
      } else {
        const errors = {403: 'Sin permiso para consultar el recibo. NO permitir acceso.',
          404: 'No se encontró un recibo confirmado. Estado desconocido: NO permitir acceso.'};
        unknown(errors[status] || 'No se pudo confirmar el recibo. Estado desconocido: NO permitir acceso.');
      }
    } catch {
      if (!closed) unknown();
    } finally { finishRequest(); }
  }
  receiptButton.addEventListener('click', () => { void lookupReceipt(); });
  form.addEventListener('submit', e => {
    e.preventDefault();
    void submit(qr.value.trim());
  });
  event.addEventListener('change', () => {
    if (closed) return;
    updateWindow();
    eventRevision++;
    stopCamera();
    if (attempt || storageFault) unknown();
    else feedback('idle', 'Esperando confirmación del servidor.');
    syncControls();
    void refresh();
  });
  cameraButton.addEventListener('click', async () => {
    if (closed || cameraStarting || stream || pending || attempt || storageFault) return;
    if (!event.value) { feedback('deny', 'Selecciona primero un evento.'); return; }
    if (!navigator.mediaDevices?.getUserMedia) {
      cameraStatus.textContent = 'Cámara no compatible. Usa la entrada manual.';
      qr.focus(); return;
    }
    const session = ++cameraRevision;
    cameraStarting = true;
    cameraButton.hidden = true;
    stopButton.hidden = false;
    let acquired = null;
    let read = null;
    try {
      cameraStatus.textContent = 'Preparando la cámara…';
      read = await createQrReader(video);
    } catch {
      if (!closed && session === cameraRevision) {
        stopCamera();
        cameraStatus.textContent = 'Cámara no compatible. Usa la entrada manual.';
        qr.focus();
      }
      return;
    }
    if (closed || session !== cameraRevision) return;
    try {
      acquired = await navigator.mediaDevices.getUserMedia({audio: false, video: {facingMode: {ideal: 'environment'}}});
      if (closed || session !== cameraRevision) return;
      stream = acquired;
      acquired = null;
      video.srcObject = stream;
      video.hidden = false;
      await video.play();
      if (closed || session !== cameraRevision || !stream) return;
      cameraStarting = false;
      cameraStatus.textContent = 'Cámara activa. Apunta al QR o detén para escribirlo.';
      const scan = async () => {
        if (closed || session !== cameraRevision || !stream || pending) return;
        try {
          const value = await read();
          if (closed || session !== cameraRevision || !stream || pending) return;
          if (value !== null) {
            stopCamera();
            await submit(value);
            return;
          }
        } catch {
          if (!closed && session === cameraRevision) {
            cameraStatus.textContent = 'No se pudo leer. Puedes usar el código manual.';
          }
        }
        if (!closed && session === cameraRevision && stream && !pending) frameId = requestAnimationFrame(scan);
      };
      frameId = requestAnimationFrame(scan);
    } catch {
      if (!closed && session === cameraRevision) {
        stopCamera();
        cameraStatus.textContent = 'Permiso de cámara denegado o cámara no disponible. Usa la entrada manual.';
        qr.focus();
      }
    } finally {
      if (acquired) acquired.getTracks().forEach(track => track.stop());
      if (session === cameraRevision) cameraStarting = false;
    }
  });
  stopButton.addEventListener('click', stopCamera);
  function onPageHide() {
    eventRevision++;
    stopCamera();
    if (attempt) unknown();
    else feedback('idle', 'Esperando confirmación del servidor.');
    syncControls();
  }
  window.addEventListener('pagehide', onPageHide);
  updateWindow();
  restoreAttempt();
  if (attempt) void refresh();
  return () => {
    if (closed) return;
    closed = true;
    eventRevision++;
    generation++;
    stopCamera();
    window.removeEventListener('pagehide', onPageHide);
    receiptButton.remove();
    delete root.dataset.doorMounted;
  };
}
