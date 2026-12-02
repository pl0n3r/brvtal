import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync, existsSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
const script = readFileSync('js/public-ticket-checkout.js', 'utf8');
const css = readFileSync('css/public-ticket-checkout.css', 'utf8');
const path = 'https://www.brvtal.com.co/events/t13-fixture';
function render({ active = true, internal = true, external = true, limits = false } = {}, root = '.') {
  const fixture = JSON.stringify({ active, internal, external, limits });
  const php = [
    "require_once 'config/public_seo.php'; require_once 'config/public_page.php';",
    '$f=json_decode($argv[1],true);',
    "$e=['id'=>42,'route_type'=>'events','title'=>'Noche sintética','description'=>'Boletas',",
    "'status'=>$f['active']?'tickets_available':'cancelled'];",
    "$offers=$f['external']?[['title'=>'General','price'=>30000,'currency'=>'COP',",
    "'status'=>'active','url'=>'https://tickets.example.invalid/general']]:[];",
    "$page=['entity'=>$e,'facts'=>[],'links'=>[],'related'=>['TICKETS'=>$offers],",
    "'record'=>['state'=>'active','status'=>$f['active']?'TICKETS AVAILABLE':'CANCELLED','year'=>'2026'],",
    "'degraded'=>false,",
    "'checkout'=>$f['internal']?['offers'=>[['id'=>5,'title'=>'General',",
    "'price_cop'=>30000,'available'=>3],['id'=>6,'title'=>'VIP','price_cop'=>50000,'available'=>2]],",
    "'methods'=>['CARD','NEQUI']]:[]];",
    "if($f['limits']&&$f['internal']){$page['checkout']['max_per_buyer']=3;",
    "$page['checkout']['offers'][0]['min_per_order']=2;$page['checkout']['offers'][0]['max_per_order']=2;}",
    "$seo=['title'=>'Noche sintética','description'=>'Prueba','image'=>'',",
    "'canonical'=>'https://www.brvtal.com.co/events/t13-fixture','schema'=>[]];",
    'echo brvtal_public_entity_page($page,$seo);',
  ].join(' ');
  return execFileSync('php', ['-r', php, fixture], { encoding: 'utf8', cwd: root })
    .replace('</head>', '<style>' + (root === '.' ? css : readFileSync(resolve(root, 'css/public-ticket-checkout.css'), 'utf8')) + '</style></head>')
    // The real renderer already includes this defer script. Playwright injects
    // the same local source below; leaving both creates competing form listeners.
    .replace('<script src="/js/public-ticket-checkout.js" defer></script>', '');
}
async function open(page, fixture, { timeoutMs, root = '.' } = {}) {
  await page.route(path, route => route.fulfill({ contentType: 'text/html', body: render(fixture, root) }));
  await page.goto(path);
  if (timeoutMs) await page.evaluate(ms => { window.BRVTAL_CHECKOUT_TIMEOUT_MS = ms; }, timeoutMs);
  await page.addScriptTag({ content: root === '.' ? script : readFileSync(resolve(root, 'js/public-ticket-checkout.js'), 'utf8') });
}
const plus = (page, id) => page.locator(`[data-cart-type="${id}"] [data-cart-step="1"]`);
const minus = (page, id) => page.locator(`[data-cart-type="${id}"] [data-cart-step="-1"]`);
const payButton = page => page.locator('[data-cart-pay]');
test('#1929 390/1440: carrito de varios tipos con cupo del servidor, teclado y total', async ({ page }) => {
  for (const width of [390, 1440]) {
    await page.setViewportSize({ width, height: 820 });
    await open(page);
    const cart = page.locator('#brvtal-ticket-cart');
    await expect(cart).toBeVisible();
    await expect(page.locator('.event-buy-button').first()).toHaveAttribute('href','/events/t13-fixture#boletas');
    await expect(payButton(page)).toBeDisabled();
    await expect(page.locator('[data-cart-total]')).toHaveText('$0');
    await plus(page, 5).click();
    await plus(page, 5).click();
    await expect(page.locator('[data-cart-total]')).toHaveText('$60.000');
    await plus(page, 6).click();
    await expect(page.locator('[data-cart-lines] li')).toHaveText([/2 × General.*\$60\.000/, /1 × VIP.*\$50\.000/]);
    await expect(page.locator('[data-cart-total]')).toHaveText('$110.000');
    await expect(payButton(page)).toHaveText('Pagar $110.000');
    await expect(payButton(page)).toBeEnabled();
    await plus(page, 5).click();
    await expect(plus(page, 5)).toBeDisabled(); // 3 available General
    await minus(page, 5).click();
    await expect(plus(page, 5)).toBeEnabled();
    await page.getByRole('radio', { name: 'Nequi' }).focus();
    await expect(page.getByRole('radio', { name: 'Nequi' })).toBeFocused();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
  }
});
test('T13 preserva venta externa y no vende eventos cancelados', async ({ page }) => {
  await open(page, { internal: false, external: true });
  await expect(page.locator('#brvtal-ticket-checkout')).toHaveCount(0);
  await expect(page.locator('.event-buy-button').first()).toHaveAttribute('href',
    'https://tickets.example.invalid/general');
  await open(page, { active: false, internal: true });
  await expect(page.locator('#brvtal-ticket-checkout')).toHaveCount(0);
  await expect(page.locator('#boletas .event-ticket-card a')).toHaveCount(0);
  await expect(page.locator('#boletas')).toContainText('Venta cerrada');
});
test('T13 huésped, timeout, retry y redirect nunca confirman pago', async ({ page }) => {
  await open(page);
  let allowed = false;
  let requests = [];
  let statusOrders = [];
  await page.route('**/api/buyer/auth.php', route => route.fulfill({
    contentType:'application/json',
    body: JSON.stringify({ ok:true, csrf:'fixture', authenticated:allowed }),
  }));
  // The status URL adds ?order_id; intercept both the base path and query variant.
  await page.route('**/events/t13-fixture**', async route => {
    if (route.request().method()!=='POST') {
      if (route.request().headers()['x-brvtal-ticket-checkout']==='status') {
        statusOrders.push(new URL(route.request().url()).searchParams.get('order_id'));
        return route.fulfill({status:200,contentType:'application/json',
          body:JSON.stringify({ok:true,state:'failed'})});
      }
      return route.fallback();
    }
    requests.push(route.request().postDataJSON());
    if (requests.length===1) return route.abort('failed');
    expect(route.request().headers()['x-brvtal-ticket-checkout']).toBe('snapshot');
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:'unverified'})});
  });
  await plus(page, 5).click();
  const button=payButton(page);
  await button.click();
  // #1948: without a session the cart asks for the buyer's details instead of a login.
  await expect(page.locator('#ticket-checkout-status')).toHaveText('Escribe un correo válido: ahí te llegan las boletas.');
  expect(requests).toHaveLength(0);
  allowed=true;
  await button.click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('No fue posible');
  await expect(button).toBeDisabled();
  await page.getByRole('button', {name:'Consultar reserva'}).click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('No pudimos verificar');
  expect(requests).toHaveLength(2);
  expect(requests[0].idempotency_key).toBe(requests[1].idempotency_key);
  expect(requests[1].lines).toEqual([{ ticket_type_id: 5, quantity: 1 }]);
  expect(requests[1]).not.toHaveProperty('price');
  expect(requests[1]).not.toHaveProperty('status');
  await page.reload();
  await page.addScriptTag({content:script});
  await expect(page.locator('#ticket-checkout-status')).toContainText('No pudimos verificar');
  expect(requests[2]).toEqual(requests[1]);
  expect(statusOrders).toEqual([]);
  await expect(page.getByText('Pago confirmado por el servidor.')).toHaveCount(0);
});

test('T13 recupera pago cuando la última boleta agotó el inventario', async ({page}) => {
  await open(page,{internal:false,external:false});
  await expect(page.locator('#brvtal-ticket-checkout')).toHaveCount(0);
  await expect(page.locator('#checkout-boletas')).toBeHidden();
  await page.evaluate(() => sessionStorage.setItem('brvtal-checkout:'+location.pathname,
    JSON.stringify({order_id:'51'})));
  const orderIds=[];
  await page.route('**/events/t13-fixture**',route=>{
    if (route.request().headers()['x-brvtal-ticket-checkout']==='status') {
      orderIds.push(new URL(route.request().url()).searchParams.get('order_id'));
      return route.fulfill({status:200,contentType:'application/json',
        body:JSON.stringify({ok:true,state:'approved'})});
    }
    return route.fallback();
  });
  const request=page.waitForRequest(r=>r.headers()['x-brvtal-ticket-checkout']==='status'
    && new URL(r.url()).searchParams.get('order_id')==='51');
  await page.reload();
  await page.addScriptTag({content:script});
  await request;
  await expect(page.locator('#checkout-boletas')).toBeVisible();
  await expect(page.locator('#ticket-checkout-status'))
    .toHaveText('Pedido #51: Pago confirmado. Te enviamos las boletas con QR a tu correo.');
  expect(orderIds).toEqual(['51']);
  await expect(page.locator('#brvtal-ticket-checkout')).toHaveCount(0);
});
test('T13 reusa la misma intención tras timeout y recarga', async ({page}) => {
  await open(page);
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({
    contentType:'application/json',body:JSON.stringify({ok:true,authenticated:true,csrf:'fixture'}),
  }));
  const requests=[];
  await page.route('**/events/t13-fixture**',route=>{
    if (route.request().method()!=='POST') return route.fallback();
    requests.push(route.request().postDataJSON());
    if (requests.length===1) return route.abort('failed');
    expect(route.request().headers()['x-brvtal-ticket-checkout']).toBe('snapshot');
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:'unverified'})});
  });
  await plus(page, 5).click();
  await plus(page, 5).click();
  await plus(page, 6).click();
  await payButton(page).click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('No fue posible');
  const saved=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('brvtal-checkout:'+location.pathname)));
  expect(saved.intent).toBe(requests[0].idempotency_key);
  expect(saved.lines).toEqual([{ticket_type_id:5,quantity:2},{ticket_type_id:6,quantity:1}]);
  await page.reload();
  await page.addScriptTag({content:script});
  await expect(page.locator('#ticket-checkout-status')).toContainText('No pudimos verificar');
  await expect(payButton(page)).toBeDisabled();
  expect(requests).toHaveLength(2);
  expect(requests[1]).toEqual(requests[0]);
});
test('T13 evita doble envío mientras la primera solicitud sigue pendiente', async ({page}) => {
  await open(page);
  await page.route('**/api/buyer/auth.php',route=>route.fulfill({
    contentType:'application/json',body:JSON.stringify({ok:true,authenticated:true,csrf:'fixture'}),
  }));
  const requests=[];
  let release;
  const hold=new Promise(resolve=>{release=resolve;});
  await page.route('**/events/t13-fixture**',async route=>{
    if (route.request().method()!=='POST') return route.fallback();
    requests.push(route.request().postDataJSON());
    await hold;
    return route.fulfill({contentType:'application/json',
      body:JSON.stringify({ok:true,order_id:72,checkout:{environment:'mock'}})});
  });
  await plus(page, 6).click();
  const button=payButton(page);
  await button.click();
  // Synchronize the UI lock with the real held POST, not the earlier auth phase.
  await expect.poll(()=>requests.length).toBe(1);
  await expect(button).toBeDisabled();
  await expect(plus(page, 5)).toBeDisabled();
  await expect(minus(page, 6)).toBeDisabled();
  await page.evaluate(()=>document.querySelector('[data-cart-type="5"] [data-cart-step="1"]').click());
  await expect(button).toBeDisabled();
  release();
  await expect(page.locator('#ticket-checkout-status')).toContainText('pendiente');
  expect(requests).toHaveLength(1);
});

test('#1940 una reserva que no responde se corta, avisa y reintenta con la misma intención', async ({ page }) => {
  await open(page, undefined, { timeoutMs: 600 });
  await page.route('**/api/buyer/auth.php', route => route.fulfill({
    contentType: 'application/json', body: JSON.stringify({ ok: true, authenticated: true, csrf: 'fixture' }) }));
  const keys = [];
  let hang = true;
  await page.route('**/events/t13-fixture**', async route => {
    if (route.request().method() !== 'POST') return route.fallback();
    keys.push(route.request().postDataJSON().idempotency_key);
    if (hang) return; // never answer: the server is stuck
    expect(route.request().headers()['x-brvtal-ticket-checkout']).toBe('snapshot');
    return route.fulfill({ contentType: 'application/json',
      body: JSON.stringify({ ok: true, state: 'unverified' }) });
  });
  await page.locator('[data-cart-type="5"] [data-cart-step="1"]').click();
  const pay = page.locator('[data-cart-pay]');
  await pay.click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('tardó demasiado', { timeout: 5000 });
  await expect(pay).toBeDisabled();
  hang = false;
  await page.getByRole('button', {name:'Consultar reserva'}).click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('No pudimos verificar');
  expect(keys).toHaveLength(2);
  expect(keys[1]).toBe(keys[0]);
});


// #2181: all requests are synthetic; same renderer and local assets at both widths.
async function offlineCheckout(page, root = '.', marketing = false) {
  const source = resolve(root);
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin === new URL(path).origin && /^\/(?:assets|css|js)\//.test(url.pathname)) {
      const file = resolve(source, '.' + url.pathname);
      if (file.startsWith(source + '/') && existsSync(file)) {
        await route.fulfill({ path: file });
        return;
      }
    }
    await route.abort();
  });
  await page.route('**/api/buyer/auth.php', route => route.fulfill({ contentType: 'application/json',
    body: JSON.stringify({ ok: true, authenticated: true, csrf: 'fixture',
      ...(marketing ? { marketing_checkout_version: 'checkout-fixture-v1' } : {}) }) }));
  await open(page, { limits: true, external: false }, { root });
  await expect(page.locator('[data-cart-buyer]')).toBeHidden();
}

for (const width of [390, 1440]) {
  test('#2181 configured purchase limits and explicit server rejection ' + width, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await offlineCheckout(page);
    const cart = page.locator('#brvtal-ticket-cart');
    await expect(cart.locator('#cart-event-limit')).toContainText('Máximo 3 por persona en este evento');
    await expect(cart.locator('#cart-limit-5')).toHaveText('Mínimo 2 por compra · Máximo 2 por compra');
    await plus(page, 5).click();
    await expect(payButton(page)).toBeDisabled();
    await expect(cart.locator('[data-cart-limit-status]')).toBeVisible();
    await plus(page, 5).click();
    await expect(payButton(page)).toBeEnabled();
    await expect(plus(page, 5)).toBeDisabled(); // per-type max, not stock
    await plus(page, 6).click();
    await expect(plus(page, 6)).toBeDisabled(); // aggregate across types
    await expect(cart.locator('[data-cart-total]')).toHaveText('$110.000');
    await minus(page, 6).click();
    await expect(plus(page, 6)).toBeEnabled();
    await plus(page, 6).click();
    const reasons = ['above_buyer_max', 'above_type_max', 'below_min'];
    const messages = [/máximo por persona/, /máximo por compra/, /mínimo de compra/];
    const attempts = [];
    await page.route('**/events/t13-fixture**', async route => {
      if (route.request().method() !== 'POST') return route.fallback();
      expect(route.request().headers()['x-brvtal-ticket-checkout']).toBe('prepare');
      attempts.push(route.request().postDataJSON());
      const reason = reasons[attempts.length - 1];
      await route.fulfill({ status: reason ? 409 : 200, contentType: 'application/json',
        body: JSON.stringify(reason ? { ok: false, error: 'PURCHASE_LIMIT', reason }
          : { ok: true, order_id: 88, checkout: { environment: 'mock' } }) });
    });
    for (const message of messages) {
      await payButton(page).click();
      await expect(page.locator('#ticket-checkout-status')).toContainText(message);
      await expect(payButton(page)).toBeEnabled();
      await expect(page.locator('[data-cart-recovery]')).toHaveCount(0);
      expect(await page.evaluate(() => sessionStorage.getItem('brvtal-checkout:' + location.pathname))).toBeNull();
    }
    await minus(page, 6).click();
    await payButton(page).click();
    await expect(page.locator('#ticket-checkout-status')).toContainText('Reserva preparada');
    expect(new Set(attempts.map(x => x.idempotency_key)).size).toBe(4);
    expect(attempts.at(-1).lines).toEqual([{ ticket_type_id: 5, quantity: 2 }]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
  });
}

test('#2181 browser-generated before/after evidence', async ({ browser }) => {
  const baseline = process.env.BRVTAL_CHECKOUT_BASELINE;
  const target = process.env.BRVTAL_CHECKOUT_VISUAL_DIR;
  test.skip(!baseline || !target, 'exact baseline provided by the visual workflow');
  test.setTimeout(60000);
  mkdirSync(target, { recursive: true });
  for (const width of [390, 1440]) {
    for (const [stage, root] of [['before', baseline], ['after', '.']]) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, deviceScaleFactor: 1 });
      try {
        await offlineCheckout(page, root);
        await plus(page, 5).click();
        await plus(page, 5).click();
        await plus(page, 6).click();
        await expect(page.locator('[data-cart-total]')).toHaveText('$110.000');
        if (stage === 'after') {
          await expect(page.locator('#cart-event-limit')).toContainText('Máximo 3 por persona');
          await expect(plus(page, 5)).toBeDisabled();
          await expect(plus(page, 6)).toBeDisabled();
        }
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({ path: resolve(target, stage + '-' + width + '.png'), fullPage: true, animations: 'disabled' });
      } finally {
        await page.close();
      }
    }
  }
});

const marketingCheckbox = page => page.getByRole('checkbox', { name: /Quiero recibir novedades de BRVTAL/ });
for (const width of [390, 1440]) {
  for (const optIn of [false, true]) {
    test('#2207 optional versioned opt-in ' + width + ' checked=' + optIn, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await offlineCheckout(page, '.', true);
      const box = marketingCheckbox(page);
      await expect(box).toBeVisible();
      await expect(box).not.toBeChecked();
      await expect(box).not.toHaveAttribute('required', '');
      await expect(payButton(page)).toBeDisabled();
      await plus(page, 5).click();
      await plus(page, 5).click();
      await expect(payButton(page)).toBeEnabled();
      if (optIn) {
        await box.focus();
        await page.keyboard.press('Space');
        await expect(box).toBeChecked();
      }
      await payButton(page).scrollIntoViewIfNeeded();
      await expect(payButton(page)).toBeInViewport({ ratio: 0.9 });
      let submitted;
      await page.route('**/events/t13-fixture**', async route => {
        if (route.request().method() !== 'POST') return route.fallback();
        submitted = route.request().postDataJSON();
        await route.fulfill({ status: 200, contentType: 'application/json',
          body: JSON.stringify({ ok: true, order_id: 88, checkout: { environment: 'mock' } }) });
      });
      await payButton(page).click();
      await expect(page.locator('#ticket-checkout-status')).toContainText('Reserva preparada');
      expect(submitted.lines).toEqual([{ ticket_type_id: 5, quantity: 2 }]);
      expect(submitted.marketing_opt_in).toBe(optIn ? true : undefined);
      expect(submitted.marketing_consent_version).toBe(optIn ? 'checkout-fixture-v1' : undefined);
      const stored = await page.evaluate(() => sessionStorage.getItem('brvtal-checkout:' + location.pathname));
      expect(stored).not.toContain('marketing');
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
    });
  }
}

test('#2207 no fixture flag or changed session never authorizes marketing', async ({ page }) => {
  await offlineCheckout(page);
  await expect(marketingCheckbox(page)).toHaveCount(0);
  await offlineCheckout(page, '.', true);
  await marketingCheckbox(page).check();
  await plus(page, 5).click();
  await plus(page, 5).click();
  await page.route('**/api/buyer/auth.php', route => route.fulfill({ contentType: 'application/json',
    body: JSON.stringify({ ok: true, authenticated: true, csrf: 'different-session',
      marketing_checkout_version: 'checkout-fixture-v1' }) }));
  let submitted;
  await page.route('**/events/t13-fixture**', route => {
    if (route.request().method() !== 'POST') return route.fallback();
    submitted = route.request().postDataJSON();
    return route.fulfill({ status: 200, contentType: 'application/json',
      body: JSON.stringify({ ok: true, order_id: 89, checkout: { environment: 'mock' } }) });
  });
  await payButton(page).click();
  await expect(page.locator('#ticket-checkout-status')).toContainText('Reserva preparada');
  expect(submitted).not.toHaveProperty('marketing_opt_in');
  expect(submitted).not.toHaveProperty('marketing_consent_version');
});

test('#2207 browser-generated before/after evidence', async ({ browser }) => {
  const baseline = process.env.BRVTAL_CHECKOUT_BASELINE;
  const target = process.env.BRVTAL_CHECKOUT_VISUAL_DIR;
  test.skip(!baseline || !target, 'exact baseline provided by the visual workflow');
  test.setTimeout(60000);
  mkdirSync(target, { recursive: true });
  for (const width of [390, 1440]) {
    for (const [stage, root] of [['before', baseline], ['after', '.']]) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, deviceScaleFactor: 1 });
      try {
        await offlineCheckout(page, root, true);
        await plus(page, 5).click();
        await plus(page, 5).click();
        await expect(payButton(page)).toBeEnabled();
        if (stage === 'after') {
          await expect(marketingCheckbox(page)).toBeVisible();
          await expect(marketingCheckbox(page)).not.toBeChecked();
        } else await expect(marketingCheckbox(page)).toHaveCount(0);
        // The desktop checkout is deliberately scrollable; capture the actionable
        // portion of the panel, including the CTA, rather than its clipped edge.
        await payButton(page).scrollIntoViewIfNeeded();
        await expect(payButton(page)).toBeInViewport({ ratio: 0.9 });
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({ path: resolve(target, stage + '-' + width + '.png'), fullPage: true, animations: 'disabled' });
      } finally {
        await page.close();
      }
    }
  }
});
