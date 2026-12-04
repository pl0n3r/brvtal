import {test, expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
if (process.env.BRVTAL_DOOR_REAL_URL) test.use({trace:'off',screenshot:'off'});
const script = readFileSync('discadmin/ticketing-door.js','utf8');
const css = readFileSync('discadmin/ticketing-door.css','utf8');
const php = readFileSync('discadmin/ticketing-door.php','utf8');
const shell = readFileSync('discadmin/ticketing.js','utf8');
const jsqr = readFileSync('discadmin/vendor/jsQR.js');
const adminModules = readFileSync('discadmin/admin-modules.js','utf8');
const qrGenerator = readFileSync('js/vendor/qrcode-generator.js','utf8');
const fixture = '<!doctype html><html lang="es"><meta name="viewport" content="width=device-width,initial-scale=1">'
  + '<style>' + css + '</style><main class="door" data-door data-csrf="synthetic-csrf">'
  + '<form data-door-form><label>Evento<select data-door-event><option value="">Seleccione</option><option value="7">Evento A</option><option value="9">Evento B</option></select></label>'
  + '<label for="door-qr">Código QR de entrada</label><input id="door-qr" name="qr">'
  + '<button type="submit" data-door-submit>Validar entrada</button>'
  + '<button type="button" data-door-camera>Usar cámara</button><button type="button" data-door-stop hidden>Detener cámara</button>'
  + '<video data-door-video hidden></video><p data-door-camera-status></p></form>'
  + '<output role="status" data-door-result data-state="idle"></output>'
  + '<p data-door-summary></p><div data-door-audit></div></main>'
  + '<script type="module">import {mount} from "/discadmin/ticketing-door.js";'
  + 'mount(document.querySelector("[data-door]"));</script></html>';
async function setup(page, scan, source=script, decoder=route => route.fulfill({contentType:'text/javascript',body:jsqr}), html=fixture) {
  await page.route('**/discadmin/vendor/jsQR.js*', decoder);
  await page.route('**/discadmin/admin-modules.js', route => route.fulfill({contentType:'text/javascript',body:adminModules}));
  await page.route('**/discadmin/t16-fixture.html', route => route.fulfill({contentType:'text/html',body:html}));
  await page.route('**/discadmin/ticketing-door.js', route => route.fulfill({contentType:'text/javascript',body:source}));
  await page.route('**/discadmin/ticketing-door.php?*', route => route.fulfill({contentType:'application/json',
    body:JSON.stringify({ok:true,summary:{accepted:4,rejected:2},
      recent:[{at:'2026-11-21 UTC',operator:3,device:'abc12345',outcome:'rejected',reason:'already_used'}]})}));
  await page.route('**/api/ticketing/checkin.php', scan);
  await page.goto('https://www.brvtal.com.co/discadmin/t16-fixture.html');
  await page.locator('[data-door-event]').selectOption('7');
  await expect(page.locator('[data-door-summary]')).toContainText('Ingresos confirmados: 4');
}
test('T16 móvil: solo respuesta exacta del servidor permite ingreso; duplicado, revocado, otro evento y red caída deniegan', async ({page}) => {
  await page.setViewportSize({width:390,height:844});
  const responses = [
    {status:200,body:{ok:true,reason:'accepted'}},
    {status:409,body:{ok:false,reason:'already_used'}},
    {status:409,body:{ok:false,reason:'entry_revoked'}},
    {status:409,body:{ok:false,reason:'wrong_event'}},
    {error:true}
  ];
  const requests = [];
  await setup(page,route => {
    requests.push(JSON.parse(route.request().postData()));
    const next = responses.shift();
    if (next.error) return route.abort('failed');
    return route.fulfill({status:next.status,contentType:'application/json',body:JSON.stringify(next.body)});
  });
  for (let i=0;i<5;i++) {
    await page.locator('#door-qr').fill('BRVTAL:T1:synthetic-token-' + i);
    await page.getByRole('button',{name:'Validar entrada'}).click();
    await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state',i===0?'allow':'deny');
  }
  expect(requests).toHaveLength(5);
  expect(requests.every(x=>x.event_id===7 && x.device_id.startsWith('door-'))).toBe(true);
  expect(requests.every(x=>Object.keys(x).sort().join(',')==='device_id,event_id,qr,request_id' && /^[a-f0-9]{32}$/.test(x.request_id))).toBe(true);
  expect(new Set(requests.map(x=>x.request_id)).size).toBe(5);
  await expect(page.locator('#door-qr')).toBeEmpty();
  await expect(page.locator('[data-door-audit]')).not.toContainText('email');
});
test('T16 móvil: modo prueba separado y sin recibo persistente', async ({page}) => {
  await page.setViewportSize({width:390,height:844});
  const requests=[];
  const html=fixture.replace('<label for="door-qr">','<label class="door-test-toggle"><input type="checkbox" role="switch" data-door-test> Modo prueba</label><label for="door-qr">');
  await setup(page,route=>{
    const body=route.request().postDataJSON();requests.push(body);
    return route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(body.action==='test'
      ? {ok:false,test:true,reason:'test_valid'}:{ok:true,reason:'accepted'})});
  },script,undefined,html);
  const toggle=page.getByRole('switch',{name:'Modo prueba'});
  await expect(toggle).not.toBeChecked();
  await toggle.check();
  await page.locator('#door-qr').fill('synthetic-test');
  await page.getByRole('button',{name:'Probar QR'}).click();
  await expect(page.locator('[data-door-result]')).toContainText('QR válido en prueba');
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','test');
  await expect(page.locator('[data-door-result]')).not.toContainText('ENTRADA VÁLIDA');
  expect(Object.keys(requests[0]).sort().join(',')).toBe('action,device_id,event_id,qr');
  expect(requests[0].action).toBe('test');
  expect(await page.evaluate(()=>sessionStorage.getItem('brvtal-door-attempt'))).toBeNull();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await toggle.uncheck();
  await page.locator('#door-qr').fill('synthetic-real');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','allow');
  expect(requests[1].action).toBeUndefined();
});
test('T16 permiso de cámara denegado: fallback manual y ninguna entrada falsa', async ({page}) => {
  await setup(page,route => route.fulfill({status:409,contentType:'application/json',
    body:JSON.stringify({ok:false,reason:'malformed_qr'})}));
  await page.evaluate(() => {
    window.BarcodeDetector = class {};
    Object.defineProperty(navigator,'mediaDevices',{
      configurable:true,value:{getUserMedia:async()=>{throw new Error('denied');}}
    });
  });
  await expect(page.locator('[data-door-camera]')).toBeVisible();
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-camera-status]')).toContainText('Permiso de cámara denegado');
  await expect(page.locator('[data-door-result]')).not.toHaveAttribute('data-state','allow');
  await page.locator('#door-qr').fill('invalid');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','deny');
});
test('T16 cámara simulada: un QR leído inicia una única validación server-side', async ({page}) => {
  let hits=0;
  await setup(page,route => { hits++; return route.fulfill({status:200,contentType:'application/json',
    body:JSON.stringify({ok:true,reason:'accepted'})}); });
  await page.evaluate(() => {
    window.BarcodeDetector = class { async detect(){ return [{rawValue:'BRVTAL:T1:synthetic-camera'}]; } };
    Object.defineProperty(navigator,'mediaDevices',{
      configurable:true,value:{getUserMedia:async()=>new MediaStream()}
    });
    HTMLMediaElement.prototype.play = async function(){};
  });
  await expect(page.locator('[data-door-camera]')).toBeVisible();
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','allow');
  expect(hits).toBe(1);
  await expect(page.locator('[data-door-video]')).toBeHidden();
});
async function realQrCamera(page, text) {
  await page.addScriptTag({content: qrGenerator});
  await page.evaluate(value => {
    const holder = document.createElement('div');
    holder.hidden = true;
    document.body.append(holder);
    new QRCode(holder, {text: value, width: 240, height: 240, correctLevel: QRCode.CorrectLevel.M});
    const source = holder.querySelector('canvas');
    const frame = document.createElement('canvas');
    frame.width = 480; frame.height = 360;
    const context = frame.getContext('2d');
    const paint = () => {
      context.fillStyle = '#fff';
      context.fillRect(0, 0, frame.width, frame.height);
      context.drawImage(source, 120, 60);
    };
    paint();
    window.__qrPaint = setInterval(paint, 50);
    window.__cameraStops = 0;
    Object.defineProperty(navigator, 'mediaDevices', {configurable: true, value: {
      getUserMedia: async () => {
        const stream = frame.captureStream(20);
        const tracks = stream.getTracks();
        stream.getTracks = () => tracks.map(track => ({stop: () => { window.__cameraStops++; track.stop(); }}));
        return stream;
      }
    }});
  }, text);
}
test('#2428 sin BarcodeDetector (Safari iPhone) la cámara lee un QR real con el respaldo local', async ({page}) => {
  const bodies = [];
  await setup(page, route => { bodies.push(route.request().postDataJSON()); return route.fulfill({status:200,
    contentType:'application/json', body:JSON.stringify({ok:true,reason:'accepted'})}); });
  await page.evaluate(() => { delete window.BarcodeDetector; });
  await realQrCamera(page, 'BRVTAL:T1:synthetic-iphone');
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','allow');
  expect(bodies).toHaveLength(1);
  expect(JSON.stringify(bodies[0])).toContain('BRVTAL:T1:synthetic-iphone');
  await expect(page.locator('[data-door-video]')).toBeHidden();
  expect(await page.evaluate(() => window.__cameraStops)).toBeGreaterThan(0);
  await expect(page.locator('[data-door-camera-status]')).not.toContainText('no compatible');
});
test('#2428 BarcodeDetector sin qr_code cae al respaldo local', async ({page}) => {
  let hits = 0;
  await setup(page, route => { hits++; return route.fulfill({status:200,contentType:'application/json',
    body:JSON.stringify({ok:true,reason:'accepted'})}); });
  await page.evaluate(() => {
    window.BarcodeDetector = class {
      static async getSupportedFormats() { return ['ean_13']; }
      constructor() { window.__nativeDetector = true; }
      async detect() { throw new Error('unsupported'); }
    };
  });
  await realQrCamera(page, 'BRVTAL:T1:synthetic-format');
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','allow');
  expect(hits).toBe(1);
  expect(await page.evaluate(() => window.__nativeDetector === true)).toBe(false);
});
test('#2428 si el decodificador local no carga, se ofrece la entrada manual sin abrir la cámara', async ({page}) => {
  let hits = 0;
  await setup(page, route => { hits++; return route.abort('failed'); }, script, route => route.fulfill({status:404,body:''}));
  await page.evaluate(() => {
    delete window.BarcodeDetector;
    window.__cameraAcquires = 0;
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{
      getUserMedia: async () => { window.__cameraAcquires++; return new MediaStream(); }
    }});
  });
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-camera-status]')).toContainText('Cámara no compatible');
  await expect(page.locator('#door-qr')).toBeFocused();
  await expect(page.locator('[data-door-camera]')).toBeVisible();
  await expect(page.locator('[data-door-stop]')).toBeHidden();
  expect(await page.evaluate(() => window.__cameraAcquires)).toBe(0);
  expect(hits).toBe(0);
});
const jsqrRoute = route => route.fulfill({contentType:'text/javascript',body:jsqr});
function windowFixture(opens) {
  return fixture
    .replace('<option value="7">', '<option value="7" data-door-opens="' + opens + '">')
    .replace('<label for="door-qr">', '<p data-door-window hidden></p><label for="door-qr">')
    .replace('<script type="module">', '<script src="/discadmin/admin-modules.js"></script><script type="module">');
}
const closedScan = route => route.fulfill({status:409,contentType:'application/json',
  body:JSON.stringify({ok:false,reason:'event_closed'})});
test('#2433 antes de abrir, Puerta dice cuándo abre y no muestra el aviso global de error', async ({page}) => {
  await setup(page, closedScan, script, jsqrRoute, windowFixture('2099-12-04T21:00:00-05:00'));
  await expect(page.locator('[data-door-window]')).toBeVisible();
  await expect(page.locator('[data-door-window]')).toHaveText('La puerta abre el viernes 4 de diciembre a las 9:00 p. m. y cierra 24 horas después.');
  await page.locator('#door-qr').fill('BRVTAL:T1:synthetic-early');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','deny');
  await expect(page.locator('[data-door-result]')).toHaveText(
    'La puerta de este evento todavía no abre: abre el viernes 4 de diciembre a las 9:00 p. m. Acceso denegado.');
  await page.waitForTimeout(300);
  await expect(page.getByText(/http 409/i)).toHaveCount(0);
  // Control: the global wrapper is active and still reports other failed mutations.
  await page.route('**/api/other-mutation.php', route => route.fulfill({status:409,body:''}));
  await page.evaluate(() => fetch('/api/other-mutation.php',{method:'POST'}));
  await expect(page.getByText(/http 409/i)).toHaveCount(1);
});
test('#2433 después de la ventana sigue diciendo evento cerrado', async ({page}) => {
  await setup(page, closedScan, script, jsqrRoute, windowFixture('2020-01-03T21:00:00-05:00'));
  await page.locator('#door-qr').fill('BRVTAL:T1:synthetic-late');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('[data-door-result]')).toHaveText('Evento cerrado. Acceso denegado.');
});
test('#2433 registro de asistencia con hora de Bogotá y motivos en español', async ({page}) => {
  await setup(page, closedScan, script, jsqrRoute, windowFixture('2026-12-04T21:00:00-05:00'));
  await page.route('**/discadmin/ticketing-door.php?*', route => route.fulfill({contentType:'application/json',
    body:JSON.stringify({ok:true,summary:{accepted:0,rejected:2},recent:[
      {at:'2026-12-03 06:36:27.337488 UTC',operator:1,device:'796bcfce',outcome:'rejected',reason:'event_closed'},
      {at:'2026-12-05 03:10:00 UTC',operator:1,device:'796bcfce',outcome:'rejected',reason:'already_used'}]})}));
  await page.locator('[data-door-event]').selectOption('9');
  await page.locator('[data-door-event]').selectOption('7');
  const audit = page.locator('[data-door-audit]');
  await expect(audit).toContainText('3 de dic, 1:36:27 a. m. · Operador 1 · Dispositivo 796bcfce · Rechazado: antes de abrir la puerta');
  await expect(audit).toContainText('4 de dic, 10:10:00 p. m. · Operador 1 · Dispositivo 796bcfce · Rechazado: entrada ya usada');
  await expect(audit).not.toContainText('UTC');
  await expect(audit).not.toContainText('event_closed');
});
test('#2433 al detener la cámara ya no dice que está activa', async ({page}) => {
  await setup(page, route => route.abort('failed'));
  await page.evaluate(() => {
    window.BarcodeDetector = class { detect() { return new Promise(() => {}); } };
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{getUserMedia:async()=>new MediaStream()}});
    HTMLMediaElement.prototype.play = async function(){};
  });
  await page.locator('[data-door-camera]').click();
  await expect(page.locator('[data-door-camera-status]')).toContainText('Cámara activa');
  await page.locator('[data-door-stop]').click();
  await expect(page.locator('[data-door-camera-status]')).toHaveText('También puedes ingresar el código manualmente.');
});
test('T16 rutas PHP exigen staff door y no exponen finanzas ni compradores', async () => {
  expect(php).toContain('brvtal_admin_require();');
  expect(php).toContain("$staffRole=(string)($role->fetchColumn()?:'');");
  expect(php).toContain("!brvtalTicketingCan($staffRole, 'door')");
  expect(php).toContain("$canTest=brvtalTicketingCan($staffRole,'settings');");
  // #2022: the door opens for every canonical selling state, not only 'published'.
  expect(php).toContain("brvtal_public_event_statuses()['active']");
  expect(php).not.toContain("status='published'");
  expect(php).not.toMatch(/SELECT.+email/i);
  expect(php).toContain("Cache-Control: no-store, private");
  expect(shell).toContain('Abrir lector móvil de puerta');
  expect(shell).toContain("'X-BRVTAL-ADMIN-FRAGMENT': '1'");
  expect(shell).toContain('document.importNode(door, true)');
  expect(php).toContain('HTTP_X_BRVTAL_ADMIN_FRAGMENT');
  expect(php).not.toContain('<!doctype html>');
});

test('T16 cambio de evento 7 → 9 → 7 durante POST nunca concede entrada', async ({page}) => {
  let release;
  const responseGate = new Promise(resolve => { release = resolve; });
  await setup(page, async route => {
    await responseGate;
    await route.fulfill({status:200,contentType:'application/json',
      body:JSON.stringify({ok:true,reason:'accepted'})});
  });
  await page.locator('#door-qr').fill('BRVTAL:T1:synthetic-delayed');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','pending');
  await page.locator('[data-door-event]').selectOption('9');
  await page.locator('[data-door-event]').selectOption('7');
  release();
  await expect(page.locator('[data-door-result]')).toHaveAttribute('data-state','deny');
  await expect(page.locator('[data-door-result]')).not.toContainText('ENTRADA VÁLIDA');
  await expect(page.locator('[data-door-receipt]')).toBeHidden();
});
test('T16 detección retrasada tras detener cámara no consume QR', async ({page}) => {
  let calls=0;
  await setup(page, route => { calls++; return route.fulfill({
    status:200,contentType:'application/json',body:JSON.stringify({ok:true,reason:'accepted'})
  }); });
  await page.evaluate(() => {
    window.BarcodeDetector = class {
      detect() { return new Promise(resolve => { window.__resolveDetectedQR = resolve; }); }
    };
    Object.defineProperty(navigator,'mediaDevices',{
      configurable:true,value:{getUserMedia:async()=>new MediaStream()}
    });
    HTMLMediaElement.prototype.play = async function(){};
  });
  await page.locator('[data-door-camera]').click();
  await page.waitForFunction(() => typeof window.__resolveDetectedQR === 'function');
  await page.locator('[data-door-stop]').click();
  await page.evaluate(() => window.__resolveDetectedQR([{rawValue:'BRVTAL:T1:synthetic-stopped'}]));
  await page.waitForTimeout(100);
  expect(calls).toBe(0);
  await expect(page.locator('[data-door-result]')).not.toHaveAttribute('data-state','allow');
  await expect(page.locator('[data-door-video]')).toBeHidden();
});
test('T16 evita adquisiciones concurrentes y apaga stream tardío tras detener cámara', async ({page}) => {
  await setup(page, route => route.abort('failed'));
  await page.evaluate(() => {
    window.BarcodeDetector = class {};
    window.__cameraAcquires = 0;
    window.__cameraStops = 0;
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{
      getUserMedia:() => {
        window.__cameraAcquires++;
        return new Promise(resolve => { window.__resolveAcquiredStream = resolve; });
      }
    }});
    HTMLMediaElement.prototype.play = async function(){};
  });
  await page.locator('[data-door-camera]').evaluate(button => { button.click(); button.click(); });
  await page.waitForFunction(() => typeof window.__resolveAcquiredStream === 'function');
  expect(await page.evaluate(() => window.__cameraAcquires)).toBe(1);
  await page.locator('[data-door-stop]').click();
  await page.evaluate(() => {
    const stream = new MediaStream();
    stream.getTracks = () => [{stop:() => {window.__cameraStops++;}}];
    window.__resolveAcquiredStream(stream);
  });
  await expect.poll(() => page.evaluate(() => window.__cameraStops)).toBe(1);
  await expect(page.locator('[data-door-video]')).toBeHidden();
});
test('T16 lector funciona dentro del único workspace DISCADMIN, sin segunda página', async ({page}) => {
  // The navigation/fragment lifecycle is independently exercised by discadmin-ticketing-shell.spec.mjs.
  // Mount the actual T16 module within the existing shell and validate server confirmation in place.
  const doorMarkup = fixture.slice(fixture.indexOf('<main class="door"'),fixture.indexOf('</main>') + 7);
  const fixtureShell = '<!doctype html><html lang="es"><body><div id="app"><div class="shell">'
    + '<aside class="side">Navegación</aside><main class="main"><div id="admin-module-host">'
    + '<section data-admin-module="ticketing"><div role="tabpanel" data-ticketing-panel>'
    + doorMarkup + '</div></section></div></main></div></div>'
    + '<script type="module">import {mount} from "/discadmin/ticketing-door.js";'
    + 'mount(document.querySelector("#app [data-door]"));</script></body></html>';
  await page.route('**/discadmin/t16-shell-fixture.html',route=>route.fulfill({
    contentType:'text/html',body:fixtureShell
  }));
  await page.route('**/discadmin/ticketing-door.js',route=>route.fulfill({
    contentType:'text/javascript',body:script
  }));
  await page.route('**/discadmin/ticketing-door.php?*',route=>route.fulfill({
    contentType:'application/json',body:JSON.stringify({ok:true,summary:{accepted:0,rejected:0},recent:[]})
  }));
  await page.route('**/api/ticketing/checkin.php',route=>route.fulfill({
    status:200,contentType:'application/json',body:JSON.stringify({ok:true,reason:'accepted'})
  }));
  await page.goto('https://www.brvtal.com.co/discadmin/t16-shell-fixture.html');
  await expect(page.locator('#app .shell aside.side')).toHaveCount(1);
  await expect(page.locator('#app .shell main.main [data-door]')).toBeVisible();
  await page.locator('[data-door-event]').selectOption('7');
  await page.locator('#door-qr').fill('BRVTAL:T1:synthetic-shell-token');
  await page.getByRole('button',{name:'Validar entrada'}).click();
  await expect(page.locator('#app .shell [data-door-result]')).toHaveAttribute('data-state','allow');
  await expect(page.locator('html')).toHaveCount(1);
});
function baselineDoorSource() {
  const sha='a0d17e831a3fd301d075665da7867a02e02c737a', file=sha+':discadmin/ticketing-door.js';
  try {execFileSync('git',['cat-file','-e',file]);} catch {execFileSync('git',['fetch','--no-tags','--depth=1','origin',sha],{timeout:20000});}
  return execFileSync('git',['show',file],{encoding:'utf8'});
}
for (const width of [390,1440]) {
  test('T16 recuperación explícita sin verde histórico a '+width+'px', async ({page},testInfo) => {
    await page.setViewportSize({width,height:900});
    let scan, lookups=0;
    const result=page.locator('[data-door-result]');
    if (testInfo.project.name==='chromium') {
      await setup(page,route=>route.abort('failed'),baselineDoorSource());
      await page.locator('#door-qr').fill('synthetic-before');
      await page.getByRole('button',{name:'Validar entrada'}).click();
      await expect(result).toContainText('Estado desconocido');
      await testInfo.attach('door-before-'+width,{body:await page.screenshot(),contentType:'image/png'});
      await page.unrouteAll({behavior:'wait'});
    }
    await setup(page,async route=>{
      const body=route.request().postDataJSON();
      if (body.action!=='receipt') {
        scan=body;
        return route.abort('failed');
      }
      expect(body).toEqual({action:'receipt',event_id:7,device_id:scan.device_id,request_id:scan.request_id});
      lookups++;
      const response=lookups===1 ? {status:404,body:{ok:false,error:'RECEIPT_NOT_FOUND'}}
        : lookups===2 ? {status:403,body:{ok:false,error:'FORBIDDEN'}}
        : {status:200,body:{ok:false,receipt:{outcome:'accepted',reason:'accepted'}}};
      return route.fulfill({status:response.status,contentType:'application/json',body:JSON.stringify(response.body)});
    });
    await page.locator('#door-qr').fill('synthetic-not-persisted');
    await page.getByRole('button',{name:'Validar entrada'}).click();
    await expect(result).toContainText('Estado desconocido');
    await expect(page.locator('#door-qr')).toBeEmpty();
    expect(await page.evaluate(()=>JSON.stringify(sessionStorage))).not.toContain('synthetic-not-persisted');
    await expect(page.locator('[data-door-receipt]')).toBeFocused();
    await page.reload();
    await page.locator('[data-door-event]').selectOption('9');
    const receipt=page.getByRole('button',{name:'Consultar intento anterior'});
    await expect(receipt).toBeVisible();
    await expect(page.locator('#door-qr')).toBeDisabled();
    await receipt.focus();
    await receipt.press('Enter');
    await expect(result).toContainText('No se encontró un recibo confirmado');
    await receipt.click();
    await expect(result).toContainText('Sin permiso');
    await testInfo.attach('door-receipt-denied-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await receipt.click();
    await expect(result).toContainText('ingreso registrado anteriormente');
    await expect(result).toHaveAttribute('data-state','deny');
    await expect(page.locator('#door-qr')).toBeEnabled();
    expect(await page.evaluate(()=>sessionStorage.getItem('brvtal-door-attempt'))).toBeNull();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await testInfo.attach('door-receipt-historical-'+width,{body:await page.screenshot(),contentType:'image/png'});
  });
}
  test('T16 real HTTP pérdida después del commit y antes del envío',async ({page})=>{
    const origin=process.env.BRVTAL_DOOR_REAL_URL;
    test.skip(!origin,'disposable T15 real-stack only');
    expect(origin).toMatch(/^http:\/\/127\.0\.0\.1:\d+$/);
    const qr=process.env.BRVTAL_DOOR_TEST_QR;
    const result=page.locator('[data-door-result]');
    await page.goto(origin+'/fixture');
    await page.locator('[data-door-event]').selectOption('1');
    let sent;
    await page.route('**/api/ticketing/checkin.php',async route=>{
      const body=route.request().postDataJSON();
      if (body.action==='receipt') return route.continue();
      sent=body.request_id;
      const actual=await route.fetch();
      expect(actual.status()).toBe(200);
      expect(await actual.json()).toEqual({ok:true,reason:'accepted'});
      await route.abort('failed');
    });
    await page.locator('#door-qr').fill(qr);
    await page.getByRole('button',{name:'Validar entrada'}).click();
    await expect(result).toContainText('Estado desconocido');
    await page.reload();
    await page.locator('[data-door-event]').selectOption('2');
    const receipt=page.getByRole('button',{name:'Consultar intento anterior'});
    await receipt.click();
    await expect(result).toContainText('ingreso registrado anteriormente');
    await expect(result).toHaveAttribute('data-state','deny');
    await page.unroute('**/api/ticketing/checkin.php');
    await page.locator('[data-door-event]').selectOption('1');
    await page.locator('#door-qr').fill(qr);
    await page.getByRole('button',{name:'Validar entrada'}).click();
    await expect(result).toContainText('Entrada ya utilizada');
    await page.route('**/api/ticketing/checkin.php',route=>{
      const body=route.request().postDataJSON();
      if (body.action==='receipt') return route.continue();
      expect(body.request_id).not.toBe(sent);
      return route.abort('failed');
    });
    await page.locator('#door-qr').fill('synthetic-before-transport');
    await page.getByRole('button',{name:'Validar entrada'}).click();
    await expect(result).toContainText('Estado desconocido');
    await receipt.click();
    await expect(result).toContainText('No se encontró un recibo confirmado');
    await expect(page.locator('#door-qr')).toBeDisabled();
    await expect(result).not.toHaveAttribute('data-state','allow');
  });

// Render the actual checked-out PHP fragment with synthetic event options and the
// guard's two outcomes; never recreate the before/after markup in the spec.
function attendeeDocument(source, style, enabled) {
  let markup = source.slice(source.indexOf('<section class="door"'), source.lastIndexOf('</section>') + 10);
  markup = markup.replace("<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>", 'synthetic-csrf')
    .replace(/<\?php foreach \(\$events as \$event\): \?>[\s\S]*?<\?php endforeach; \?>/,
      '<option value="7">Evento A</option><option value="9">Evento B</option>')
    .replace(/<\?php if \(\$canTest\): \?>([\s\S]*?)<\?php endif; \?>/, (_, content) => content)
    .replace(/<\?php if \(\$attendeesFixture\): \?>([\s\S]*?)<\?php endif; \?>/, (_, content) => enabled ? content : '');
  expect(markup).not.toContain('<?');
  return '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    + '<style>body{margin:8px;background:#07090b}' + style + '</style>' + markup
    + '<script type="module">import {mount} from "/discadmin/ticketing-door.js";mount(document.querySelector("[data-door]"));</script></html>';
}
function attendeePage(route, rows, next = null) {
  return route.fulfill({json:{ok:true, read_only:true,data:{rows,has_more:next !== null,next_cursor:next}}});
}
const attendeeFixture = (id, n, status = 'issued', kind = 'purchase') =>
  ({folio:'E'+id+'-'+n,ticket_type_id:2,status,kind,email:'private@example.test',qr:'SYNTHETIC_PRIVATE_QR'});
for (const width of [390,1440]) {
  test('#2421 consulta histórica, guard, filtros y paginación a '+width+'px', async ({page}) => {
    await page.setViewportSize({width,height:900});
    await page.context().addCookies([{name:'BRVTAL_ADMIN',value:'synthetic',url:'https://www.brvtal.com.co'}]);
    await page.addInitScript(() => {
      const real = window.fetch;
      window.attendeeFetchOptions = [];
      window.fetch = (url, init) => {
        if (String(url).includes('/api/ticketing/admin-attendees.php?')) {
          window.attendeeFetchOptions.push({credentials:init.credentials,cache:init.cache,method:init.method});
        }
        return real(url,init);
      };
    });
    const requests = [];
    let error = 0, writes = 0;
    await page.route('**/api/ticketing/admin-attendees.php?*', async route => {
      const q = Object.fromEntries(new URL(route.request().url()).searchParams);
      requests.push({q,method:route.request().method()});
      if (error) return route.fulfill({status:error,json:{ok:false}});
      if (q.cursor === 'E7-40') return attendeePage(route, [], 'E7-39');
      if (q.cursor === 'E7-39') return attendeePage(route,[attendeeFixture(7,38,'used','courtesy')]);
      if (q.folio) return attendeePage(route,[attendeeFixture(7,42,'unknown','unknown')]);
      if (q.status) return attendeePage(route,[{...attendeeFixture(7,22,'unexpected','unexpected'),ticket_type_id:null}]);
      return attendeePage(route,[attendeeFixture(q.event_id,42),attendeeFixture(q.event_id,41,'revoked','courtesy')],'E'+q.event_id+'-40');
    });
    const scan = route => { writes++; return route.fulfill({status:500,json:{ok:false}}); };
    const base = process.env.BRVTAL_DOOR_VISUAL_BASE_DIR, evidence = process.env.BRVTAL_DOOR_VISUAL_EVIDENCE;
    if (base && evidence) {
      const beforePhp=readFileSync(base+'/discadmin/ticketing-door.php','utf8');
      const beforeJs=readFileSync(base+'/discadmin/ticketing-door.js','utf8');
      const beforeCss=readFileSync(base+'/discadmin/ticketing-door.css','utf8');
      await setup(page,scan,beforeJs,jsqrRoute,attendeeDocument(beforePhp,beforeCss,false));
      await page.screenshot({path:evidence+'/door-2421-before-'+width+'.png',fullPage:true});
    }
    expect(php).toContain("brvtalAttendeesFixture($config['db']['name'] ?? null)");
    expect(php).toContain("brvtalAttendeesFixture($pdo->query('SELECT DATABASE()')->fetchColumn())");
    await setup(page,scan,script,jsqrRoute,attendeeDocument(php,css,false));
    await expect(page.locator('[data-door-attendees]')).toHaveCount(0);
    expect(requests).toHaveLength(0);
    await setup(page,scan,script,jsqrRoute,attendeeDocument(php,css,true));
    const panel=page.locator('[data-door-attendees]'), rows=panel.locator('li'), feedback=panel.locator('[data-attendees-status]');
    await expect(rows).toHaveCount(2);
    await expect(rows.first()).toContainText('E7-42');
    await expect(rows.first()).toContainText('Tipo ID: 2 · Origen: Compra · Estado: Emitida');
    await expect(rows.last()).toContainText('Cortesía · Estado: Revocada');
    await expect(panel).toContainText('no autoriza el ingreso');
    expect(await panel.locator('#door-attendee-folio').evaluate(el=>getComputedStyle(el,'::placeholder').color)).toBe('rgb(198, 201, 204)');
    await expect(panel).not.toContainText('private@example.test');
    await expect(panel).not.toContainText('SYNTHETIC_PRIVATE_QR');
    expect(requests[0].q).toEqual({event_id:'7',limit:'20'});
    expect((await page.context().cookies('https://www.brvtal.com.co')).some(c=>c.name==='BRVTAL_ADMIN'&&c.value==='synthetic')).toBe(true);
    expect(await page.evaluate(()=>window.attendeeFetchOptions[0])).toEqual({credentials:'same-origin',cache:'no-store',method:'GET'});
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
    if (base && evidence) await page.screenshot({path:evidence+'/door-2421-after-'+width+'.png',fullPage:true});
    const next=panel.getByRole('button',{name:'Siguiente página'});
    await next.focus(); await next.press('Enter');
    await expect(feedback).toContainText('Sin coincidencias en esta página');
    await expect(rows).toHaveCount(0); await expect(next).toBeEnabled();
    expect(requests.at(-1).q.cursor).toBe('E7-40');
    await next.click(); await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Cortesía · Estado: Usada'); await expect(next).toBeDisabled();
    const filter=panel.getByLabel('Estado',{exact:true});
    await filter.selectOption('unknown'); await expect(rows).toHaveCount(0);
    await panel.getByRole('button',{name:'Consultar',exact:true}).click();
    await expect(rows.first()).toContainText('Tipo ID: No disponible · Origen: Desconocido · Estado: Desconocido');
    expect(requests.at(-1).q).toEqual({event_id:'7',limit:'20',status:'unknown'});
    const folio=panel.getByLabel('Folio de soporte (opcional)');
    await folio.fill('E7-42'); await folio.press('Enter');
    await expect(rows.first()).toContainText('E7-42');
    expect(requests.at(-1).q).toEqual({event_id:'7',limit:'20',folio:'E7-42',status:'unknown'});
    for (const [code,message] of [[403,'Sin permiso'],[429,'Límite de consultas'],[503,'No se pudo consultar']]) {
      error=code;
      await panel.getByRole('button',{name:'Consultar',exact:true}).click();
      await expect(feedback).toContainText(message); await expect(rows).toHaveCount(0);
      await expect(next).toBeDisabled();
    }
    error=0; await page.locator('[data-door-event]').selectOption('9');
    await expect(rows.first()).toContainText('E9-42');
    expect(requests.at(-1).q).toEqual({event_id:'9',limit:'20'});
    expect(requests.every(r=>r.method==='GET')).toBe(true);
    expect(writes).toBe(0);
    expect(await page.evaluate(()=>JSON.stringify({...sessionStorage,...localStorage}))).not.toContain('E7-42');
    await expect(page.locator('[data-door-result]')).not.toHaveAttribute('data-state','allow');
  });
}
test('#2421 descarta respuesta de evento anterior incluso si la red ignora abort', async ({page}) => {
  await page.addInitScript(() => {
    const real = window.fetch;
    window.fetch = (url, init) => String(url).includes('/api/ticketing/admin-attendees.php')
      ? real(url,{...init,signal:undefined}) : real(url,init);
  });
  let release, started;
  const hold = new Promise(resolve=>{release=resolve;});
  const requested = new Promise(resolve=>{started=resolve;});
  await page.route('**/api/ticketing/admin-attendees.php?*', async route => {
    const id=new URL(route.request().url()).searchParams.get('event_id');
    if (id==='9') {started(); await hold;}
    return attendeePage(route,[attendeeFixture(id,99)]);
  });
  await setup(page,route=>route.fulfill({status:500,json:{ok:false}}),script,jsqrRoute,attendeeDocument(php,css,true));
  const rows=page.locator('[data-attendees-list] li');
  await expect(rows.first()).toContainText('E7-99');
  const event=page.locator('[data-door-event]');
  try {
    await event.selectOption('9'); await requested;
    await expect(rows).toHaveCount(0);
    await event.selectOption('7'); await expect(rows.first()).toContainText('E7-99');
    const returned=page.waitForResponse(r=>r.url().includes('admin-attendees.php?event_id=9'));
    release(); await returned;
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    await expect(rows.first()).toContainText('E7-99');
    await expect(rows).toHaveCount(1);
  } finally {release();}
});
