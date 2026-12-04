<?php
declare(strict_types=1);

/** Explicit HTML negotiation; absent/wildcard Accept preserves the JSON contract. */
function brvtalRecoveryUnsubscribeWantsHtml(string $accept): bool
{
    $html = 0.0;
    $json = 0.0;
    foreach (explode(',', strtolower($accept)) as $range) {
        $parts = array_map(trim(...), explode(';', $range));
        $type = array_shift($parts);
        $quality = 1.0;
        foreach ($parts as $part) {
            if (str_starts_with($part, 'q=')) {
                $quality = preg_match('/^q=(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D', $part) === 1
                    ? (float)substr($part, 2) : 0.0;
            }
        }
        if ($type === 'text/html') {
            $html = max($html, $quality);
        }
        if ($type === 'application/json') {
            $json = max($json, $quality);
        }
    }
    return $html > 0 && $html >= $json;
}

/** Synthetic, anonymous confirmation. No dynamic user data enters markup. */
function brvtalRecoveryUnsubscribeView(): void
{
    $nonce = bin2hex(random_bytes(24));
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; "
        . "form-action 'none'; connect-src 'self'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'");
    ?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex,nofollow">
<title>Confirmar baja | BRVTAL</title>
<style nonce="<?= $nonce ?>">
:root{color-scheme:dark;background:#050505;color:#f4f1e8;font:16px/1.55 system-ui,sans-serif}
*{box-sizing:border-box}
body{margin:0;min-height:100svh;display:grid;place-items:center;padding:24px}
main{width:min(100%,28rem);padding:clamp(20px,5vw,36px);background:#0c0c0c;
  border:1px solid #514e49;border-top:3px solid #e12e34}
.brand{font-size:1.1rem;letter-spacing:.06em;font-weight:800;margin:0 0 24px}
h1{font-size:1.5rem;line-height:1.25;margin:0 0 12px;text-wrap:balance}
p{margin:0 0 16px;text-wrap:pretty}
.description{color:#d0ccc4}
button{display:block;width:100%;min-height:48px;padding:12px 16px;font:inherit;font-weight:700;
  color:#f4f1e8;background:#a51e28;border:1px solid #ed6973;cursor:pointer;border-radius:4px}
button:hover:not(:disabled){background:#84202a}
button:focus-visible{outline:3px solid #f4f1e8;outline-offset:4px}
button:disabled{background:#292727;border-color:#514e49;color:#d0ccc4;cursor:default}
#status{display:block;margin:16px 0 0;min-height:3.1em;overflow-wrap:anywhere}
</style>
</head>
<body>
<main>
<p class="brand">BRVTAL</p>
<h1>Dejar de recibir recordatorios</h1>
<p class="description">Confirma la baja de los recordatorios de compra relacionados con este enlace.
  No afecta tus entradas ni tu cuenta.</p>
<button id="confirm" type="button" disabled>Confirmar baja</button>
<output id="status" aria-live="polite" aria-atomic="true">Abre el enlace original para continuar.</output>
<noscript><p>Para confirmar la baja se requiere JavaScript. No se ha registrado ningún cambio.</p></noscript>
</main>
<script nonce="<?= $nonce ?>">
(() => {
  'use strict';
  const button = document.getElementById('confirm');
  const status = document.getElementById('status');
  let token = location.hash.slice(1);
  try {
    history.replaceState(null, '', location.pathname);
  } catch {
    token = '';
  }
  if (!/^ru1\.[A-Za-z0-9_-]{104}$/.test(token)) {
    token = '';
    return;
  }
  button.disabled = false;
  status.textContent = 'No se realizará ningún cambio hasta que confirmes.';
  addEventListener('pagehide', () => {
    token = '';
    button.disabled = true;
    status.textContent = 'Abre el enlace original para continuar.';
  });
  button.addEventListener('click', async () => {
    if (!token || button.disabled) return;
    button.disabled = true;
    status.textContent = 'Confirmando la baja…';
    const body = JSON.stringify({action:'unsubscribe', affirmative:true, token});
    token = '';
    try {
      const response = await fetch(location.pathname, {
        method:'POST', credentials:'omit', cache:'no-store', redirect:'error',
        referrerPolicy:'no-referrer', headers:{'Content-Type':'application/json','Accept':'application/json'},
        body
      });
      const result = await response.json();
      status.textContent = response.ok && result?.state === 'revoked'
        ? 'Baja confirmada. No necesitas iniciar sesión.'
        : 'No se pudo confirmar la baja. Abre el enlace original para volver a intentarlo.';
    } catch {
      status.textContent = 'No se pudo confirmar la baja. Abre el enlace original para volver a intentarlo.';
    }
  });
})();
</script>
</body>
</html>
<?php
}
