import { test, expect } from '@playwright/test';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { runInNewContext } from 'node:vm';

const root = process.cwd();
const playwrightVersion = createRequire(import.meta.url)('@playwright/test/package.json').version;
const cssFiles = [
  'css/style.css',
  'css/input-accessibility.css',
  'css/public-controls.css',
  'css/public-media.css',
  'css/public-memories.css',
  'css/public-roster.css',
  'css/public-sets-library.css',
  'css/public-transmissions.css',
  'css/public-concept05-tokens.css',
  'css/public-concept05-home.css',
  'css/public-concept05-hero.css',
  'css/public-concept05-experience.css',
  'css/public-concept05-nights-artists.css',
  'css/public-concept05-sound-memories.css',
  'css/public-concept05-journal-connected.css',
  'css/public-concept05-shell.css',
];
const css = cssFiles.map(file => readFileSync(join(root, file), 'utf8')).join('\n');
const motion = readFileSync(join(root, 'js/public-concept05-motion.js'), 'utf8');

const fixture = `<!doctype html>
<html class="c5-visual-test">
<head>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <style>
    *{box-sizing:border-box}
    html,body{margin:0;width:100%;background:#050505;color:#e8e6df}
    img{display:block;max-width:100%}
    ${css}
  </style>
</head>
<body data-concept="05">
  <header class="nav" data-fidelity-block>
    <a class="brand" href="#top"><span>BRVTAL</span><small>RAVE TILL GRAVE</small></a>
    <nav class="c5-header-nav" aria-label="Navegación principal">
      <a href="#events">NOCHES</a><a href="#artists">ARTISTAS</a><a href="#sets">SONIDO</a>
      <a href="/releases">DISCOS</a><a href="#transmissions">JOURNAL</a><a href="#connected">CONECTADO</a>
    </nav>
    <span class="c5-header-origin mono">PEREIRA / COLOMBIA</span>
    <a class="c5-header-ticket" href="#genesis">ENTRADAS <span>↗</span></a>
    <div class="nav-right">
      <button class="menu magnetic" type="button">MENU +</button>
    </div>
  </header>

  <main id="top">
    <section class="hero scene home-phase-a-hero" data-fidelity-block>
      <div class="hero-grid"></div><div class="hero-scan"></div><div class="hero-glitch-lines"></div>
      <div class="hero-copy">
        <div class="eyebrow mono">CULTURA ELECTRÓNICA UNDERGROUND / PEREIRA / COLOMBIA</div>
        <h1 class="hero-title" data-text="BRVTAL">BRVTAL</h1>
        <div class="hero-sub"><span>RAVE TILL GRAVE</span><span>DESDE 2026</span></div>
        <div class="hero-declaration">
          <span class="mono">EVENTOS / SONIDO / ARTISTAS / ARCHIVO</span>
          <strong>UNA CULTURA EN MOVIMIENTO.</strong>
          <p>Independent electronic culture from Pereira, Colombia.</p>
          <a class="c5-hero-explore" href="#genesis">EXPLORA BRVTAL <span>↘</span></a>
        </div>
      </div>
      <figure class="c5-hero-documentary" hidden><figcaption><span>DOCUMENT</span><span>ARCHIVO BRVTAL</span></figcaption></figure>
      <div class="hero-logo-wrap"></div>
      <div class="hero-bottom mono"><span>DESLIZA PARA ENTRAR</span><span>RUIDO / SEÑAL / MÚSICA</span></div>
    </section>

    <section class="genesis scene c5-experience-authored c5-numbered" id="genesis" data-fidelity-block>
      <div class="genesis-bg c5-experience-artwork is-media-missing"><span class="c5-experience-artwork-label mono">BRVTAL / PRÓXIMA EXPERIENCIA</span></div>
      <div class="genesis-noise"></div><div class="genesis-scanline"></div>
      <div class="genesis-copy">
        <div class="eyebrow mono">PRÓXIMA EXPERIENCIA / BRVTAL</div>
        <h2 data-fidelity-title>PSYCHOTIC INDUSTRIAL CEREMONY WITH A VERY LONG NAME</h2>
        <p class="genesis-tag">ÚLTIMAS ENTRADAS.</p>
        <div class="genesis-data mono">
          <span data-label="DATE">14.08.2026</span><span data-label="TIME">21:00</span>
          <span data-label="LOCATION">PEREIRA / LA PERLA / INDUSTRIAL FLOOR</span>
        </div>
        <div class="c5-experience-ticket-signal">
          <div class="c5-experience-ticket"><span class="mono">PREVENTA</span><strong>20.000 COP</strong></div>
          <div class="c5-experience-ticket"><span class="mono">DOOR</span><strong>25.000 COP</strong></div>
        </div>
        <p class="c5-experience-note">One night. Nine sounds. No decorative data pretending to be editorial truth.</p>
        <div class="experience-lineup"><span class="mono">LINEUP</span><p>HAKKI / CRIXXES'T / THEMIIME / DNL5 / SANTY KORE / PL0N3R</p></div>
        <div class="experience-actions"><a class="enter" href="/events/genesis">ENTRAR <span>↗</span></a><a class="ticket-cta" href="#tickets">ENTRADAS ↗</a></div>
      </div>
      <div class="genesis-eyes"></div><div class="genesis-orbit"></div>
    </section>

    <section class="events scene c5-numbered" id="events" data-fidelity-block>
      <div class="section-head"><span class="mono">NOCHES BRVTAL / 02</span><h2>NOCHES</h2><span class="mono">ARRASTRA / DESLIZA →</span></div>
      <div class="events-track">
        <article class="event-card c5-night-card" data-c5-lifecycle="active">
          <div class="event-img is-media-missing"></div>
          <div class="event-info"><span class="mono">14.08.2026 / PEREIRA</span><h3 data-fidelity-title>VERY LONG NIGHT TITLE THAT MUST WRAP WITHOUT ESCAPING THE CARD</h3><p>WAREHOUSE / PEREIRA</p><span class="event-status">ACTIVE</span><div class="c5-night-actions"><a class="event-record mono" href="/events/night">VER REGISTRO ↗</a></div></div>
        </article>
        <article class="event-card c5-night-card"><div class="event-img is-media-missing"></div><div class="event-info"><span class="mono">07.08.2026 / PEREIRA</span><h3>SESSION 05</h3><p>BRVTAL</p><span class="event-status">ARCHIVO</span></div></article>
        <article class="event-card c5-night-card"><div class="event-img is-media-missing"></div><div class="event-info"><span class="mono">01.08.2026 / PEREIRA</span><h3>AFTERIMAGE</h3><p>BRVTAL</p><span class="event-status">ARCHIVO</span></div></article>
        <article class="event-card c5-night-card"><div class="event-img is-media-missing"></div><div class="event-info"><span class="mono">01.07.2026 / PEREIRA</span><h3>NO SIGNAL</h3><p>BRVTAL</p><span class="event-status">ARCHIVO</span></div></article>
      </div>
      <a class="c5-section-route" href="/events">VER TODAS LAS NOCHES →</a>
    </section>

    <section class="artists scene c5-numbered" id="artists" data-fidelity-block>
      <div class="section-head"><span class="mono">ARTISTAS BRVTAL / 03</span><h2>ARTISTAS</h2><span class="mono">NÚCLEO / VETERANOS / COLABORADORES</span></div>
      <div class="artist-list">
        <section class="roster-group roster-group--active"><div class="roster-group-head mono"><span>CORE / ACTIVE</span><b>02</b></div>
          <a class="artist c5-artist-card" href="/artists/pl0n3r"><span class="c5-artist-index">01</span><strong>PL0N3R</strong><i>BRVTAL / ACTIVE</i></a>
          <a class="artist c5-artist-card" href="/artists/long-name"><span class="c5-artist-index">02</span><strong data-fidelity-title>VERY LONG ARTIST NAME THAT MUST WRAP WITHOUT OVERFLOW</strong><i>ARTIST / COLLABORATOR</i></a>
        </section>
      </div>
      <a class="c5-section-route" href="/artists">VER ARTISTAS →</a>
    </section>

    <section class="sets scene c5-numbered" id="sets" data-fidelity-block>
      <div class="section-head"><span class="mono">SONIDO BRVTAL / 04</span><h2>SONIDO</h2><span class="mono">SETS / LISTEN / ARCHIVE</span></div>
      <div class="sets-intro"><p class="mono">EL SONIDO NO ES FONDO.</p><h3>ES LA<br><em>EXPERIENCIA.</em></h3></div>
      <div class="set-list">
        <article class="set-library-item c5-sound-record c5-sound-feature">
          <span class="set-num mono">01</span><div class="set-library-cover is-media-missing"></div>
          <div class="set-main"><a class="set-record-link" href="/sets/signal"><h4 data-fidelity-title>INDUSTRIAL CLOSING TRANSMISSION WITH A LONG TITLE</h4></a><div class="set-library-relations"><a href="/artists/pl0n3r">PL0N3R</a> / <a href="/events/genesis">GENESIS</a></div><div class="c5-sound-signal"></div></div>
          <a class="set-listen-action" href="https://example.test/sound">LISTEN ↗</a>
        </article>
      </div>
    </section>

    <section class="media scene c5-numbered" id="media" data-fidelity-block>
      <div class="media-title"><span class="mono">MEMORIAS BRVTAL / 05</span><h2>MEMORIAS</h2><div class="media-title-note"><strong>LA NOCHE PERMANECE.</strong><p>Un registro seleccionado.</p></div></div>
      <div class="public-media-tools"><label><span class="mono">BUSCAR</span><input type="search" value=""></label><div class="public-media-types"><button type="button">TODO</button><button type="button">IMÁGENES</button><button type="button">VÍDEO</button></div></div>
      <div class="media-grid public-media-grid">
        <button class="m c5-memory-cell public-media-open" type="button"><span class="c5-memory-annotation">01 / WAREHOUSE PRESSURE</span></button>
        <button class="m c5-memory-cell public-media-open" type="button"><span class="c5-memory-annotation">02 / RED AFTERIMAGE</span></button>
        <button class="m c5-memory-cell public-media-open" type="button"><span class="c5-memory-annotation">03 / ROOM TONE</span></button>
      </div>
    </section>

    <section class="scene transmissions c5-numbered" id="transmissions" data-fidelity-block>
      <div class="section-head"><span class="mono">BRVTAL JOURNAL / 06</span><h2>JOURNAL</h2><span class="mono">ARCHIVO DE SEÑALES</span></div>
      <div class="transmissions-intro"><h3>NOTAS DE<br>CAMPO.</h3><p>Dispatches from BRVTAL culture and the rooms that keep the signal alive.</p></div>
      <div class="transmissions-list">
        <article class="transmission-card transmission-feature"><div class="transmission-cover is-media-missing"></div><div class="transmission-copy"><a class="transmission-link" href="/blog/night"><h3 data-fidelity-title>THE NIGHT DOES NOT END WHEN THE LIGHTS TURN ON</h3></a><p>Editorial field note.</p></div><a class="transmission-open" href="/blog/night">READ ↗</a></article>
        <article class="transmission-card transmission-indexed"><span class="mono">02</span><div class="transmission-copy"><a class="transmission-link" href="/blog/signal"><h3>FIELD SIGNAL</h3></a></div><span class="transmission-meta mono">2026</span></article>
      </div>
      <a class="transmissions-route mono" href="/blog">OPEN JOURNAL →</a>
    </section>

    <section class="connected scene c5-numbered" id="connected" data-fidelity-block>
      <div class="c5-connected-graph">
        <div class="c5-connected-kicker mono">SISTEMA RELACIONAL PÚBLICO / SOLO VÍNCULOS VERIFICADOS</div>
        <ul class="c5-connected-nodes">
          <li><a href="#events"><span class="mono">EVENTOS</span><strong>08</strong></a></li>
          <li><a href="#artists"><span class="mono">ARTISTAS</span><strong>06</strong></a></li>
          <li><a href="#sets"><span class="mono">SONIDO</span><strong>05</strong></a></li>
          <li><a href="/releases"><span class="mono">DISCOS</span><strong>03</strong></a></li>
          <li><a href="#media"><span class="mono">MEMORIAS</span><strong>21</strong></a></li>
        </ul>
        <div class="c5-connected-ledger"></div><p class="c5-connected-edges mono">EVENTS ↔ ARTISTS ↔ SOUND ↔ MEMORIES</p><p class="c5-connected-tagline">TODO CONECTADO.</p>
      </div>
    </section>
  </main>

  <footer class="c5-footer" data-fidelity-block>
    <div class="c5-footer-grid">
      <div class="c5-footer-brand"><span class="mono">PEREIRA / COLOMBIA</span><h2 data-fidelity-title>BRVTAL</h2><p>CULTURA ELECTRÓNICA UNDERGROUND / RAVE TILL GRAVE</p></div>
      <nav class="c5-footer-nav"><a href="#events">NOCHES</a><a href="#artists">ARTISTAS</a><a href="#sets">SONIDO</a><a href="/releases">DISCOS</a><a href="#transmissions">JOURNAL</a><a href="#connected">CONECTADO</a></nav>
      <div class="c5-footer-contact"><span class="mono">CONTACT</span><a href="mailto:contact@example.test">CONTACT ↗</a></div>
      <div class="c5-footer-socials"><a href="https://example.test">INSTAGRAM ↗</a><a href="https://example.test">SOUNDCLOUD ↗</a></div>
      <div class="c5-footer-legal"><span>© 2026 BRVTAL</span><a href="/privacy-policy">PRIVACY</a><span>CO / 05</span></div>
    </div>
  </footer>

  <nav class="c5-bottom-nav" aria-label="Navegación móvil principal">
    <a href="#events"><span class="c5-bottom-icon" data-icon="nights"></span>NOCHES</a>
    <a href="#artists"><span class="c5-bottom-icon" data-icon="artists"></span>ARTISTAS</a>
    <a href="#sets"><span class="c5-bottom-icon" data-icon="sound"></span>SONIDO</a>
    <a href="/releases"><span class="c5-bottom-icon" data-icon="records"></span>DISCOS</a>
    <a href="#transmissions"><span class="c5-bottom-icon" data-icon="journal"></span>JOURNAL</a>
  </nav>
</body>
</html>`;

const matrix = [
  { width:390, height:844 },
  { width:430, height:900 },
  { width:768, height:1024 },
  { width:1024, height:900 },
  { width:1280, height:900 },
  { width:1440, height:900 },
  { width:1728, height:1000 },
  { width:1920, height:1080 },
];

/** Mount the deterministic integrated Concept 05 fixture at one target viewport. */
async function mount(page, viewport) {
  await page.setViewportSize(viewport);
  await page.setContent(fixture, { waitUntil:'domcontentloaded' });
}

for (const viewport of matrix) {
  test(`Concept 05 integrated composition stays contained at ${viewport.width}px`, async ({ page }) => {
    await mount(page, viewport);

    const geometry = await page.evaluate(() => {
      const visible = el => {
        const style = getComputedStyle(el);
        const rect = el.getBoundingClientRect();
        return style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
      };
      const blocks = [...document.querySelectorAll('[data-fidelity-block]')].filter(visible).map(el => {
        const rect = el.getBoundingClientRect();
        return { tag:el.tagName, className:el.className, left:rect.left, right:rect.right, width:rect.width };
      });
      const titles = [...document.querySelectorAll('[data-fidelity-title]')].filter(visible).map(el => {
        const rect = el.getBoundingClientRect();
        const owner = el.closest('.genesis-copy,.event-card,.c5-artist-card,.set-main,.transmission-copy,.c5-footer-brand') || el.parentElement;
        const ownerRect = owner.getBoundingClientRect();
        return {
          text:el.textContent.trim(),
          left:rect.left,
          right:rect.right,
          width:rect.width,
          ownerLeft:ownerRect.left,
          ownerRight:ownerRect.right,
        };
      });
      const headerChildren = [...document.querySelector('.nav').children].filter(visible).map(el => {
        const rect = el.getBoundingClientRect();
        return { className:el.className, left:rect.left, right:rect.right };
      }).sort((a,b) => a.left - b.left);
      const bottom = document.querySelector('.c5-bottom-nav');
      const bottomStyle = getComputedStyle(bottom);
      return {
        viewport:document.documentElement.clientWidth,
        scrollWidth:document.documentElement.scrollWidth,
        blocks,
        titles,
        headerChildren,
        bottomDisplay:bottomStyle.display,
        bottomHeights:[...bottom.querySelectorAll('a')].map(el => el.getBoundingClientRect().height),
      };
    });

    expect(geometry.scrollWidth).toBeLessThanOrEqual(geometry.viewport + 1);
    for (const block of geometry.blocks) {
      expect(block.left, `${block.className} starts outside viewport`).toBeGreaterThanOrEqual(-1);
      expect(block.right, `${block.className} escapes viewport`).toBeLessThanOrEqual(viewport.width + 1);
      expect(block.width).toBeGreaterThan(0);
    }
    for (const title of geometry.titles) {
      expect(title.width, `title collapsed: ${title.text}`).toBeGreaterThan(0);
      expect(title.left, `title starts outside its owner: ${title.text}`).toBeGreaterThanOrEqual(title.ownerLeft - 1);
      expect(title.right, `title escapes its owner: ${title.text}`).toBeLessThanOrEqual(title.ownerRight + 1);
    }
    for (let index = 1; index < geometry.headerChildren.length; index += 1) {
      expect(
        geometry.headerChildren[index].left,
        `header collision between ${geometry.headerChildren[index - 1].className} and ${geometry.headerChildren[index].className}`
      ).toBeGreaterThanOrEqual(geometry.headerChildren[index - 1].right - 1);
    }

    if (viewport.width <= 900) {
      expect(geometry.bottomDisplay).toBe('flex');
      geometry.bottomHeights.forEach(height => expect(height).toBeGreaterThanOrEqual(44));
    } else {
      expect(geometry.bottomDisplay).toBe('none');
    }
  });
}


for (const viewport of [
  { width:390, height:844 },
  { width:1024, height:900 },
  { width:1440, height:900 },
]) {
  test(`Concept 05 CONNECTED tagline renders every line inside its graph at ${viewport.width}px`, async ({ page }) => {
    await mount(page, viewport);
    const bounds = await page.evaluate(() => {
      const tagline = document.querySelector('#connected .c5-connected-tagline');
      const graph = document.querySelector('#connected .c5-connected-graph');
      const range = document.createRange();
      range.selectNodeContents(tagline);
      const owner = graph.getBoundingClientRect();
      const ink = [...range.getClientRects()].map(rect => ({
        left:rect.left, right:rect.right, top:rect.top, bottom:rect.bottom,
      }));
      return {
        owner:{ left:owner.left, right:owner.right, top:owner.top, bottom:owner.bottom },
        paddingBottom:Number.parseFloat(getComputedStyle(graph).paddingBottom),
        ink,
      };
    });
    if (viewport.width <= 900) {
      expect(bounds.paddingBottom, 'CONNECTED mobile graph must preserve bottom ink clearance').toBeGreaterThanOrEqual(20);
    }
    expect(bounds.ink.length).toBeGreaterThan(0);
    for (const line of bounds.ink) {
      expect(line.left, 'CONNECTED text starts outside graph').toBeGreaterThanOrEqual(bounds.owner.left - 1);
      expect(line.right, 'CONNECTED text clips at graph right edge').toBeLessThanOrEqual(bounds.owner.right + 1);
      expect(line.top, 'CONNECTED text starts above graph').toBeGreaterThanOrEqual(bounds.owner.top - 1);
      expect(line.bottom, 'CONNECTED text clips at graph bottom edge').toBeLessThanOrEqual(bounds.owner.bottom + 1);
    }
  });
}


// Verify *painted* glyph ink in addition to Range text-fragment bounds.
// A clipped/unclipped raster difference reveals ink hidden by overflow:hidden,
// even when document.scrollWidth and Range.getClientRects() both pass.
async function connectedPaintDiff(page) {
  await page.locator('#connected .c5-connected-tagline').scrollIntoViewIfNeeded();
  await page.evaluate(() => {
    const graph = document.querySelector('#connected .c5-connected-graph');
    for (const child of graph.children) {
      child.style.visibility = child.classList.contains('c5-connected-tagline') ? 'visible' : 'hidden';
    }
  });
  const clip = await page.evaluate(() => {
    const graph = document.querySelector('#connected .c5-connected-graph').getBoundingClientRect();
    const section = document.querySelector('#connected').getBoundingClientRect();
    const text = document.querySelector('#connected .c5-connected-tagline').getBoundingClientRect();
    const x = Math.ceil(graph.right);
    const y = Math.max(0, Math.floor(text.top));
    return {
      x,
      y,
      width: Math.max(0, Math.min(20, Math.floor(Math.min(section.right, window.innerWidth)) - x)),
      height: Math.max(0, Math.ceil(Math.min(window.innerHeight, text.bottom)) - y),
    };
  });
  expect(clip.width, 'insufficient right-side raster sampling area').toBeGreaterThanOrEqual(4);
  expect(clip.height, 'tagline must be visible for screenshot sampling').toBeGreaterThan(0);
  const clipped = await page.screenshot({ clip, animations:'disabled' });
  await page.evaluate(() => {
    document.querySelector('#connected .c5-connected-graph').style.overflow = 'visible';
  });
  const revealed = await page.screenshot({ clip, animations:'disabled' });
  await page.evaluate(() => {
    document.querySelector('#connected .c5-connected-graph').style.removeProperty('overflow');
  });
  return page.evaluate(async ({ clipped, revealed }) => {
    const raster = async base64 => {
      const image = new Image();
      image.src = 'data:image/png;base64,' + base64;
      await image.decode();
      const canvas = document.createElement('canvas');
      canvas.width = image.naturalWidth;
      canvas.height = image.naturalHeight;
      const context = canvas.getContext('2d', { willReadFrequently:true });
      context.drawImage(image, 0, 0);
      return context.getImageData(0, 0, canvas.width, canvas.height).data;
    };
    const a = await raster(clipped);
    const b = await raster(revealed);
    let changed = 0;
    for (let i = 0; i < a.length; i += 4) {
      if (Math.abs(a[i] - b[i]) + Math.abs(a[i + 1] - b[i + 1]) + Math.abs(a[i + 2] - b[i + 2]) > 40) {
        changed += 1;
      }
    }
    return changed;
  }, { clipped:clipped.toString('base64'), revealed:revealed.toString('base64') });
}

for (const viewport of [
  { width:390, height:844 },
  { width:1024, height:900 },
  { width:1440, height:900 },
]) {
  test(`Concept 05 CONNECTED painted-ink boundary differential at ${viewport.width}px`, async ({ page }) => {
    await mount(page, viewport);
    expect(await connectedPaintDiff(page), 'normal tagline loses painted glyphs at graph edge').toBe(0);
    if (viewport.width === 1440) {
      // Positive control: the comparison must detect a real intentionally clipped line.
      await page.evaluate(() => {
        const tagline = document.querySelector('#connected .c5-connected-tagline');
        tagline.textContent = 'TODOCONECTADO'.repeat(12);
        tagline.style.whiteSpace = 'nowrap';
        tagline.style.overflowWrap = 'normal';
      });
      expect(await connectedPaintDiff(page), 'raster comparison fails to detect forced clipping').toBeGreaterThan(3);
    }
  });
}

test('Concept 05 canonical 390 and 1440 preserve distinct authored compositions', async ({ page }) => {
  await mount(page, { width:390, height:844 });
  const mobile = await page.evaluate(() => {
    const experienceStyle = getComputedStyle(document.querySelector('.c5-experience-authored'));
    return {
      heroTitle:Number.parseFloat(getComputedStyle(document.querySelector('.hero-title')).fontSize),
      experienceDisplay:experienceStyle.display,
      experienceDirection:experienceStyle.flexDirection,
      footerColumns:getComputedStyle(document.querySelector('.c5-footer-grid')).gridTemplateColumns.split(' ').length,
      headerNav:getComputedStyle(document.querySelector('.c5-header-nav')).display,
      experienceTitleWidth:document.querySelector('#genesis h2').getBoundingClientRect().width,
    };
  });

  expect(mobile.heroTitle).toBeGreaterThanOrEqual(86);
  expect(mobile.heroTitle).toBeLessThanOrEqual(126);
  expect(mobile.experienceDisplay).toBe('flex');
  expect(mobile.experienceDirection).toBe('column');
  expect(mobile.footerColumns).toBe(1);
  expect(mobile.headerNav).toBe('none');
  expect(mobile.experienceTitleWidth).toBeLessThanOrEqual(390 - 24);

  await page.setViewportSize({ width:1440, height:900 });
  const desktop = await page.evaluate(() => ({
    heroTitle:Number.parseFloat(getComputedStyle(document.querySelector('.hero-title')).fontSize),
    experienceColumns:getComputedStyle(document.querySelector('.c5-experience-authored')).gridTemplateColumns.split(' ').length,
    footerColumns:getComputedStyle(document.querySelector('.c5-footer-grid')).gridTemplateColumns.split(' ').length,
    headerNav:getComputedStyle(document.querySelector('.c5-header-nav')).display,
    heroBackground:getComputedStyle(document.querySelector('.home-phase-a-hero')).backgroundImage,
  }));

  expect(desktop.heroTitle).toBeGreaterThan(200);
  expect(desktop.experienceColumns).toBe(2);
  expect(desktop.footerColumns).toBe(12);
  expect(desktop.headerNav).toBe('flex');
  expect(desktop.heroBackground).toContain('linear-gradient');
});

test('Concept 05 Spanish-only actions remain touch-safe and keyboard focus remains visible', async ({ page }) => {
  await mount(page, { width:430, height:900 });
  await expect(page.locator('.language-selector')).toHaveCount(0);
  await expect(page.locator('.nav-right button')).toHaveCount(1);

  const heights = await page.locator(
    '.nav-right button,.experience-actions a,.c5-section-route,.transmissions-route,.c5-bottom-nav a'
  ).evaluateAll(elements => elements.filter(el => getComputedStyle(el).display !== 'none').map(el => ({
    label:el.textContent.trim(),
    height:el.getBoundingClientRect().height,
  })));
  for (const target of heights) {
    expect(target.height, `touch target too small: ${target.label}`).toBeGreaterThanOrEqual(44);
  }

  await page.keyboard.press('Tab');
  const focus = await page.evaluate(() => {
    const el = document.activeElement;
    const style = getComputedStyle(el);
    return {
      tag:el.tagName,
      outlineStyle:style.outlineStyle,
      outlineWidth:style.outlineWidth,
      width:el.getBoundingClientRect().width,
      height:el.getBoundingClientRect().height,
    };
  });
  expect(focus.tag).toBe('A');
  expect(focus.outlineStyle).toBe('solid');
  expect(Number.parseFloat(focus.outlineWidth)).toBeGreaterThanOrEqual(2);
  expect(focus.width).toBeGreaterThan(0);
  expect(focus.height).toBeGreaterThan(0);
});

test('Concept 05 integrated reduced-motion mode suppresses GSAP without removing content', async ({ page }) => {
  await page.emulateMedia({ reducedMotion:'reduce' });
  await mount(page, { width:1440, height:900 });
  expect(await page.evaluate(() => matchMedia('(prefers-reduced-motion: reduce)').matches)).toBe(true);
  await page.evaluate(() => {
    document.documentElement.classList.remove('c5-visual-test');
    document.documentElement.removeAttribute('data-theme-motion');
    window.__c5MotionCalls = 0;
    window.ScrollTrigger = {};
    window.gsap = {
      registerPlugin:() => { window.__c5MotionCalls += 1; },
      from:() => { window.__c5MotionCalls += 1; },
      timeline:() => {
        window.__c5MotionCalls += 1;
        return { fromTo:() => {} };
      },
    };
  });
  await page.addScriptTag({ content:motion });
  await page.evaluate(() => window.BRVTAL_CONCEPT05_MOTION_INIT());

  expect(await page.evaluate(() => window.__c5MotionCalls)).toBe(0);
  await expect(page.locator('#genesis h2')).toBeVisible();
  await expect(page.locator('#events .event-card').first()).toBeVisible();
  await expect(page.locator('#transmissions .transmission-card').first()).toBeVisible();

  const transitions = await page.evaluate(() => ({
    ticket:getComputedStyle(document.querySelector('.c5-header-ticket span')).transitionDuration,
    bottom:getComputedStyle(document.querySelector('.c5-bottom-nav')).transitionDuration,
  }));
  expect(transitions.ticket).toMatch(/^0s/);
  expect(transitions.bottom).toMatch(/^0s/);
});

test('Concept 05 motion foundation skips nonessential GSAP on coarse pointers', async ({ page }) => {
  await page.emulateMedia({ reducedMotion:'no-preference' });
  await mount(page, { width:430, height:900 });
  await page.evaluate(() => {
    document.documentElement.classList.remove('c5-visual-test');
    document.documentElement.removeAttribute('data-theme-motion');
    const nativeMatchMedia = window.matchMedia.bind(window);
    window.matchMedia = query => query === '(pointer: coarse)'
      ? {
          matches:true,
          media:query,
          onchange:null,
          addListener:()=>{},
          removeListener:()=>{},
          addEventListener:()=>{},
          removeEventListener:()=>{},
          dispatchEvent:()=>false,
        }
      : nativeMatchMedia(query);
    window.__c5MotionCalls = 0;
    window.ScrollTrigger = {};
    window.gsap = {
      registerPlugin:() => { window.__c5MotionCalls += 1; },
      from:() => { window.__c5MotionCalls += 1; },
      timeline:() => {
        window.__c5MotionCalls += 1;
        return { fromTo:() => {} };
      },
    };
  });
  expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches)).toBe(true);
  await page.addScriptTag({ content:motion });
  await page.evaluate(() => window.BRVTAL_CONCEPT05_MOTION_INIT());
  expect(await page.evaluate(() => window.__c5MotionCalls)).toBe(0);
});

test('Concept 05 motion foundation still animates fine pointers when motion is allowed', async ({ page }) => {
  await page.emulateMedia({ reducedMotion:'no-preference' });
  await mount(page, { width:1440, height:900 });
  await page.evaluate(() => {
    document.documentElement.classList.remove('c5-visual-test');
    document.documentElement.removeAttribute('data-theme-motion');
    window.__c5MotionCalls = 0;
    window.ScrollTrigger = {};
    window.gsap = {
      registerPlugin:() => { window.__c5MotionCalls += 1; },
      from:() => { window.__c5MotionCalls += 1; },
      timeline:() => {
        window.__c5MotionCalls += 1;
        return {
          fromTo:() => { window.__c5MotionCalls += 1; },
        };
      },
    };
  });
  expect(await page.evaluate(() => matchMedia('(prefers-reduced-motion: reduce)').matches)).toBe(false);
  expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches)).toBe(false);
  await page.addScriptTag({ content:motion });
  expect(await page.evaluate(() => window.__c5MotionCalls)).toBeGreaterThan(0);
});



/* AC-01: only gaps BETWEEN authored sections. Intentional artwork whitespace
 * inside a section still requires manual, real-CMS visual review. */
function largestBlankBandBetweenSections(rects) {
  if (!Array.isArray(rects) || rects.length < 2) throw new Error('C05_GAP_REGIONS_MISSING');
  const boxes = rects.map(({top,bottom}) => {
    if (!Number.isFinite(top) || !Number.isFinite(bottom) || bottom <= top)
      throw new Error('C05_GAP_RECT_INVALID');
    return {top,bottom};
  }).sort((a,b) => a.top-b.top);
  let lastEnd=boxes[0].bottom, largest=0;
  for (const rect of boxes.slice(1)) {
    largest=Math.max(largest,Math.max(0,rect.top-lastEnd));
    lastEnd=Math.max(lastEnd,rect.bottom);
  }
  return largest;
}

/**
 * #976: a full-page capture must not depend on ScrollTrigger firing for
 * every below-the-fold section. Simulate the paused initial GSAP state.
 * Screenshots are CI artifacts, not an automated owner-reference approval.
 */
for (const viewport of [{ width:390, height:844 }, { width:1440, height:900 }]) {
  test(`Concept 05 full-page pre-scroll content remains visible at ${viewport.width}px`, async ({ page }, info) => {
    await page.emulateMedia({ reducedMotion:'no-preference' });
    await mount(page, viewport);
    await page.evaluate(() => {
      document.documentElement.classList.remove('c5-visual-test');
      const module = document.createElement('div');
      module.className = 'c5-module';
      module.textContent = 'VISIBLE EVEN WITHOUT SCROLLTRIGGER';
      document.querySelector('#events').appendChild(module);
      window.__c5PreScrollTweens = [];
      window.ScrollTrigger = {};
      window.gsap = {
        registerPlugin:() => {},
        from:(element, opts) => {
          window.__c5PreScrollTweens.push(Object.keys(opts));
          // Model GSAP's from-state before any ScrollTrigger callback fires.
          if ('opacity' in opts) element.style.opacity = String(opts.opacity);
          if ('clipPath' in opts) element.style.clipPath = opts.clipPath;
        },
        timeline:() => ({ fromTo:() => {} }),
      };
    });
    await page.addScriptTag({ content:motion });
    const beforeScroll = await page.evaluate(() => {
      const selectors = ['#genesis','#events','#artists','#sets','#media','#transmissions','#connected','.c5-module'];
      return {
        scrollY:window.scrollY,
        tweens:window.__c5PreScrollTweens,
        regions:selectors.map(selector => {
          const el=document.querySelector(selector);
          const css=getComputedStyle(el), rect=el.getBoundingClientRect();
          return {
            selector, display:css.display, visibility:css.visibility,
            opacity:Number(css.opacity), clip:css.clipPath,
            height:rect.height,
          };
        }),
      };
    });
    expect(beforeScroll.scrollY).toBe(0);
    expect(beforeScroll.tweens.length).toBeGreaterThanOrEqual(8);
    for (const keys of beforeScroll.tweens) {
      expect(keys, 'deferred GSAP tween must not hide content').not.toContain('opacity');
      expect(keys, 'deferred GSAP tween must not clip a section').not.toContain('clipPath');
    }
    for (const region of beforeScroll.regions) {
      expect(region.display, region.selector).not.toBe('none');
      expect(region.visibility, region.selector).toBe('visible');
      expect(region.opacity, region.selector).toBeGreaterThan(0.99);
      expect(region.clip, region.selector).not.toContain('100%');
      expect(region.height, region.selector).toBeGreaterThan(0);
    }
    const sectionBoxes = await page.evaluate(() =>
      ['.home-phase-a-hero','#genesis','#events','#artists','#sets','#media','#transmissions','#connected']
        .map(selector => {
          const r=document.querySelector(selector).getBoundingClientRect();
          return {top:r.top,bottom:r.bottom};
        }));
    const maxBlankBandPx = Math.floor(viewport.height * 0.85);
    expect(largestBlankBandBetweenSections(sectionBoxes),
      'unintentional inter-section gap exceeds 85% of viewport height'
    ).toBeLessThanOrEqual(maxBlankBandPx);
    const injectedGap = [{top:0,bottom:250},
      {top:251 + maxBlankBandPx,bottom:500 + maxBlankBandPx}];
    expect(largestBlankBandBetweenSections(injectedGap)).toBeGreaterThan(maxBlankBandPx);
    const png = await page.screenshot({ fullPage:true, animations:'disabled', caret:'hide' });
    await info.attach(`concept05-no-gaps-${viewport.width}-fullpage`, {
      body:png, contentType:'image/png',
    });
  });
}


for (const viewport of [{ width:390, height:844 }, { width:1440, height:900 }]) {
  test(`Concept 05 reduced-motion leaves all sections readable at ${viewport.width}px`, async ({page}) => {
    await page.emulateMedia({reducedMotion:'reduce'});
    await mount(page,viewport);
    await page.evaluate(() => {
      document.documentElement.classList.remove('c5-visual-test');
      document.documentElement.removeAttribute('data-theme-motion');
      window.__c5ReducedMotionCalls=0;
      window.ScrollTrigger={};
      window.gsap={
        registerPlugin:()=>{window.__c5ReducedMotionCalls++;},
        from:()=>{window.__c5ReducedMotionCalls++;},
        timeline:()=>{window.__c5ReducedMotionCalls++;return {fromTo:()=>{}};},
      };
    });
    await page.addScriptTag({content:motion});
    await page.evaluate(()=>window.BRVTAL_CONCEPT05_MOTION_INIT());
    expect(await page.evaluate(()=>window.__c5ReducedMotionCalls)).toBe(0);
    const regions=await page.evaluate(() =>
      ['#genesis','#events','#artists','#sets','#media','#transmissions','#connected']
        .map(selector=>{
          const el=document.querySelector(selector),style=getComputedStyle(el);
          return {selector,opacity:Number(style.opacity),visibility:style.visibility,
            height:el.getBoundingClientRect().height};
        }));
    for (const region of regions) {
      expect(region.opacity,region.selector).toBeGreaterThan(0.99);
      expect(region.visibility,region.selector).toBe('visible');
      expect(region.height,region.selector).toBeGreaterThan(0);
    }
  });
}


test('legacy GSAP reveal options keep Concept 05 visible and older themes unchanged', async ({ page }) => {
  // Exercise the actual legacy tween declarations, not an independent mock.
  const source = readFileSync(join(root,'js/app.js'),'utf8');
  const start = source.indexOf('  if (!reduce && motionReady) {');
  const end = source.indexOf('\n  // Scene indicator',start);
  expect(start).toBeGreaterThanOrEqual(0);
  expect(end).toBeGreaterThan(start);
  const code = source.slice(start,end);

  const probe = isConcept05 => {
    const states = [];
    const gsap = {
      from:(selector,opts) => states.push({
        selector:String(selector), hidden:opts.opacity === 0, scrolled:Boolean(opts.scrollTrigger),
        yPercent:opts.yPercent ?? null,
        y:opts.y ?? null,
      }),
      fromTo:(selector,opts,target) => states.push({
        selector:'manifesto-line', hidden:opts.opacity === 0, scrolled:Boolean(target.scrollTrigger),
      }),
      to:() => {},
    };
    runInNewContext(code, {
      gsap, isConcept05, reduce:false, motionReady:true, coarsePointer:false,
      qs:() => null, qsa:() => [{}],
    }, {timeout:1000});
    return states;
  };
  const authored = probe(true), classic = probe(false);
  expect(authored.length).toBeGreaterThanOrEqual(9);
  expect(authored.length).toBe(classic.length);
  expect(authored.every(tween => !tween.hidden)).toBe(true);
  expect(classic.every(tween => tween.hidden)).toBe(true);
  expect(authored.filter(tween => tween.scrolled).length).toBeGreaterThanOrEqual(4);
  const heroStart=authored.find(tween => tween.selector === '.hero-title')?.yPercent;
  const classicStart=classic.find(tween => tween.selector === '.hero-title')?.yPercent;
  expect(heroStart).toBe(0);
  expect(classicStart).toBe(90);
  // Apply the real from-state translation before scroll: the heading must
  // stay in its overflow-clipped hero at both owner-reference viewports.
  for (const viewport of [{width:390,height:844},{width:1440,height:900}]) {
    await mount(page,viewport);
    const visible=await page.evaluate(percent => {
      const heading=document.querySelector('.hero-title');
      const hero=document.querySelector('.home-phase-a-hero');
      const clip=hero.getBoundingClientRect(), original=heading.getBoundingClientRect();
      const intersection=rect => Math.max(0,Math.min(rect.bottom,clip.bottom)
        -Math.max(rect.top,clip.top));
      const before=intersection(original);
      heading.style.transform='translateY('+(original.height*percent/100)+'px)';
      return {before,after:intersection(heading.getBoundingClientRect())};
    },heroStart);
    expect(visible.before,'hero title must initially intersect clip').toBeGreaterThan(0);
    expect(visible.after,'initial GSAP transform cannot reduce visible title')
      .toBeGreaterThanOrEqual(visible.before-1);
    // Exercise actual authored deferred Y offsets, not just opacity, plus
    // an off-region mutation proving this geometrical guard is sensitive.
    const deferred=await page.evaluate(offsets=>{
      const overlap=(el,host)=>{
        const a=el.getBoundingClientRect(),b=host.getBoundingClientRect();
        return Math.max(0,Math.min(a.right,b.right)-Math.max(a.left,b.left))
          *Math.max(0,Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top));
      };
      return [['.artist','#artists',offsets.artist],['.media-grid .m','#media',offsets.memory]]
        .map(([target,owner,y])=>{
          const el=document.querySelector(target),host=document.querySelector(owner);
          // Animating transform returns an intermediate rectangle immediately
          // after mutation. Disable transitions only in this test probe so
          // the actual GSAP from-state and negative control are deterministic.
          el.style.setProperty('transition','none','important');
          el.style.setProperty('transform','none','important');
          const baseline=el.getBoundingClientRect();
          const before=overlap(el,host);
          el.style.setProperty('transform','translateY('+y+'px)','important');
          const start=overlap(el,host);
          // A 400vh shift need not escape a tall region, and the stylesheet
          // may override ordinary inline transforms with !important.
          const bottom=host.getBoundingClientRect().bottom;
          const outside=Math.ceil(Math.max(1,bottom-baseline.top+baseline.height+100));
          el.style.setProperty('transform','translateY('+outside+'px)','important');
          return {before,start,adversarial:overlap(el,host)};
        });
    },{artist:authored.find(t=>t.selector==='.artist')?.y,
       memory:authored.find(t=>t.selector==='.media-grid .m')?.y});
    for (const row of deferred) {
      expect(row.before,'section item initially intersects its parent').toBeGreaterThan(0);
      expect(row.start,'deferred section content leaves its region').toBeGreaterThan(0);
      expect(row.adversarial,'off-region mutation must be detected').toBe(0);
    }
  }
});

const canonicalVisualRegions = [
  '.home-phase-a-hero',
  '#genesis',
  '#events',
  '#artists',
  '#sets',
  '#media',
  '#transmissions',
  '#connected',
  '.c5-footer',
];

/*
 * These are fingerprints of the synthetic long-copy/media-empty stress
 * fixture, NOT proof of visual parity with owner Concept 05 v2 or real CMS.
 * Refreshed manually after review of the exact-HEAD synthetic CI screenshots
 * for issue #1362; evidence and source SHA in docs/reference/ below.
 * Never refresh values automatically or conflate this with owner approval.
 * Keep structural and palette assertions fail-closed for future drift.
 * Never auto-update these values in CI.
 * See docs/reference/concept05-v2-qa-baseline-2026-10-10.md.
 */
// #1441: Reviewed real Chromium 390/1440 captures (artifact 13289666320)
// against the preceding fixture (artifact 13288393668). Pixel changes are
// confined to the sticky nav: 0.171% at 390px and 0.166% at 1440px.
// Existing media, content and layout remain visually unchanged.
// Refresh only this Spanish-only synthetic baseline, not #1415 historical hashes.
const canonicalScreenshotBaselines = {
  390: {
    // Refreshed for #1415 after the owner reviewed the A/B captures (hero stacked
    // in normal flow on mobile; roster groups span the artist list). Synthetic-only:
    // does NOT attest CMS visual approval.
    structure: '5bb83396f6dc08a147922a9e32527ee7901343e4d6b3b4e079a622ac38df5c66',
    color: '353f6d7f73df49561f72522b7a215756128711d261c17a02ee70b6573fe8b9c2',
  },
  1440: {
    // Refreshed after A/B of HEAD 0bbb644's actual Chromium screenshots
    // against owner-v2 (#1361, PR #1391, artifact 13046482598). Synthetic-only:
    // retains fail-closed checks and does NOT attest CMS visual approval.
    // Refreshed again for #1415 after the owner reviewed the A/B captures.
    structure: 'da684983d0788c585435fa0261aafe4d7547e4e7d1a2d2e879d31a362d20fe76',
    color: '8cec8a73fa3dc6f0260d0898a272c5480a772f29cfe548ccc72b0ae93336b612',
  },
};


// #1417: Allow only the exact versioned Git blob triples below. A mixed,
// modified or unknown CSS tree cannot borrow either approved screenshot fixture.
const screenshotCssPaths = ["css/public-concept05-hero.css","css/public-concept05-nights-artists.css","css/public-concept05-sound-memories.css"];
const screenshotCssBlobs = {
  main: ["af236f13954278c66ca9f0a36624fe8b08b95180","4911cbe7042707f026b2172b2e72b16d9f7364d8","436a0155bad56c87561623828bab31bcdfb4d0ed"],
  issue1415: ["2e7e5b8665f300fc9cfbbb5236fe35acd5c27ded","b5fb1d60eaa7501733b31f9cd4c7e94cc6bcb402","fc91461fab7604666885eb9023d14c7301ae3988"],
  issue1448: ["2e7e5b8665f300fc9cfbbb5236fe35acd5c27ded","00b074cd162851dc9955a24cd30678812bcc26a7","3bdd8a707f6be4bba345d4e064dae5d8679d8d8e"],
};
// Agent-inspected A/B under owner's #965 authorization, synthetic Chromium fixture,
// #1415 @ d20f9f8, run 41709818566 / artifact 13267882889.
// Neither screenshot nor SHA represents owner approval of production CMS visuals.
const issue1415ScreenshotBaselines = {
  390: {
    structure: '5bb83396f6dc08a147922a9e32527ee7901343e4d6b3b4e079a622ac38df5c66',
    color: '353f6d7f73df49561f72522b7a215756128711d261c17a02ee70b6573fe8b9c2',
  },
  1440: {
    structure: 'da684983d0788c585435fa0261aafe4d7547e4e7d1a2d2e879d31a362d20fe76',
    color: '8cec8a73fa3dc6f0260d0898a272c5480a772f29cfe548ccc72b0ae93336b612',
  },
};
// #1441: Spanish-only public nav (no ES/EN selector) is a distinct visual
// fixture even though the Concept 05 CSS triple is unchanged. Real Chromium
// screenshots inspected at 390/1440 in artifact 13289666320 (commit 8ef3f05).
// Differences vs artifact 13288393668: sticky header only, 0.171%/0.166%
// of full-frame pixels; no content or palette changes elsewhere. Existing
// historical baselines remain available for older nav variants.
const spanishOnlyScreenshotBaselines = {
  390: {
    structure: '95abfc6d067ff057fe24b7c62aea50243a912964a7336bca4f96af09cfd30cca',
    color: '353f6d7f73df49561f72522b7a215756128711d261c17a02ee70b6573fe8b9c2',
  },
  1440: {
    structure: '97da71dd0b95d8803b932d42def427df40f7f441e0695b6f82ac231a42a456c2',
    color: 'edf6dfdcbdf3f23d857654fa2552db727364ce05469fdfe18832dbbe5138340f',
  },
};
// #1442: fixed Concept 05 Spanish authored copy; synthetic Chromium captures
// at 390/1440 from exact HEAD e962f2f00525d4fd8c215051c9c03e1c2901554f,
// BRVTAL CI run 41907386405, artifact 13361181540. Owner authorized refresh
// without waiting (#965 comment 6094235414). These are *synthetic fixture*
// fingerprints, NOT evidence of real CMS/production visual approval. Preserve
// previous baselines for historical variants and keep equality fail-closed.
const issue1442ScreenshotBaselines = {
  390: {
    structure:'3090eef74c0bab1efee6424540ad981b210b23c10409407f3afc68d8c2a228b9',
    color:'f892e21e0942e619db725c65d4ad5f9685683e23370049bbf33610af1121a140',
  },
  1440: {
    structure:'53dc3f992bc8b732399d0d15906d0b975f15898d8519437c7ea38e9bd3968232',
    color:'6fca2a67864cf3c4ee17e6c214695e55e0dddb34415a14498e0ef6a29d9da8a3',
  },
};
// #2385: explicit synthetic A/B review in issue comment 7351832451,
// Linux Chromium run 46528802429 / job 142236967358 (PR #2379).
// Only the reviewed CSS/copy combination is calibrated for 1.65.1.
// Retain historical 1.63.0 values; this is not production visual approval.
const playwright1651ScreenshotBaselines = {
  390: {
    structure:'dff68ef8c03db20876cf48e0a11d56b361a95a2703c888d1e29be860790c16b9',
    color:'ee258e750452f9c2e2a5b9464ef154897012eeb41d01befb084c57f62cd14a5a',
  },
  1440: {
    structure:'16cb98cf3873698f8d44d589329e0f9503cc4cda6aab89ef089ff05fc5236e26',
    color:'67496129bcb0d06dddec4c15d9c2c8d3cde1f813933a109655c545bd2128c78b',
  },
};
// #1448: owner-authorized contrast refresh (#965 comment 6094235414).
// All four CSS blobs match those of the historic screenshot calibration
// Chromium run 41789025086, artifact 13302607095, at 390/1440.
// Retain strict exact-HEAD checks: visual drift must fail in current CI.
const issue1448ScreenshotBaselines = {
  390: {structure:'95abfc6d067ff057fe24b7c62aea50243a912964a7336bca4f96af09cfd30cca',
        color:'353f6d7f73df49561f72522b7a215756128711d261c17a02ee70b6573fe8b9c2'},
  1440: {structure:'97da71dd0b95d8803b932d42def427df40f7f441e0695b6f82ac231a42a456c2',
         color:'edf6dfdcbdf3f23d857654fa2552db727364ce05469fdfe18832dbbe5138340f'},
};
const spanishOnlyPublicNav = !readFileSync(
  join(root, 'partials/home/nav.html'), 'utf8'
).includes('id="languageSelector"');
const spanishAuthoredHomeCopy = readFileSync(
  join(root, 'partials/home/hero.html'), 'utf8'
).includes('DESLIZA PARA ENTRAR');


const currentScreenshotCssBlobs = screenshotCssPaths.map(file => {
  const bytes = readFileSync(join(root, file));
  // SHA of the Git blob, including the canonical header, not raw file SHA.
  return createHash('sha1').update(`blob ${bytes.length}\0`).update(bytes).digest('hex');
});
function baselineForCssBlobs(blobs, spanishOnly, spanishCopy, version) {
  if (blobs.length !== screenshotCssPaths.length) {
    throw new Error('Unknown Concept 05 CSS blobs: incomplete triple');
  }
  const matchesMain = screenshotCssBlobs.main.every((sha, i) => sha === blobs[i]);
  const matchesIssue1415 = screenshotCssBlobs.issue1415.every((sha, i) => sha === blobs[i]);
  const matchesIssue1448 = screenshotCssBlobs.issue1448.every((sha, i) => sha === blobs[i]);
  if (!matchesMain && !matchesIssue1415 && !matchesIssue1448) {
    throw new Error(`Unknown Concept 05 CSS blobs: ${blobs.join(', ')}`);
  }
  if (version === '1.65.1' && matchesIssue1448 && spanishOnly && spanishCopy) {
    return playwright1651ScreenshotBaselines;
  }
  if (version !== '1.63.0') {
    throw new Error(`Unapproved Concept 05 screenshot baseline for Playwright ${version}`);
  }
  if (matchesIssue1448 && spanishOnly && spanishCopy) return issue1442ScreenshotBaselines;
  if (matchesIssue1448) return issue1448ScreenshotBaselines;
  if (spanishOnly) return spanishOnlyScreenshotBaselines;
  return matchesMain ? canonicalScreenshotBaselines : issue1415ScreenshotBaselines;
}

test('Concept 05 screenshot baseline CSS blobs reject mixed and unknown revisions', () => {
  expect(baselineForCssBlobs(screenshotCssBlobs.main, false, false, '1.63.0'))
    .toBe(canonicalScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1415, false, false, '1.63.0'))
    .toBe(issue1415ScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1448, false, false, '1.63.0'))
    .toBe(issue1448ScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1448, true, false, '1.63.0'))
    .toBe(issue1448ScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1448, true, true, '1.63.0'))
    .toBe(issue1442ScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1415, true, false, '1.63.0'))
    .toBe(spanishOnlyScreenshotBaselines);
  expect(baselineForCssBlobs(screenshotCssBlobs.main, true, false, '1.63.0'))
    .toBe(spanishOnlyScreenshotBaselines);
  for (let index = 0; index < screenshotCssPaths.length; index += 1) {
    const mixed = [...screenshotCssBlobs.main];
    mixed[index] = screenshotCssBlobs.issue1415[index];
    expect(() => baselineForCssBlobs(mixed)).toThrow(/Unknown Concept 05 CSS blobs/);
  }
  for (let index = 0; index < screenshotCssPaths.length; index += 1) {
    const mixed = [...screenshotCssBlobs.main];
    mixed[index] = screenshotCssBlobs.issue1448[index];
    if (mixed[index] !== screenshotCssBlobs.main[index]) {
      expect(() => baselineForCssBlobs(mixed)).toThrow(/Unknown Concept 05 CSS blobs/);
    }
  }
  expect(() => baselineForCssBlobs([])).toThrow(/incomplete triple/);
  const unknown = [...screenshotCssBlobs.main];
  unknown[0] = '0'.repeat(40);
  expect(() => baselineForCssBlobs(unknown)).toThrow(/Unknown Concept 05 CSS blobs/);
  expect(baselineForCssBlobs(screenshotCssBlobs.issue1448, true, true, '1.65.1'))
    .toBe(playwright1651ScreenshotBaselines);
  for (const blobs of [screenshotCssBlobs.main, screenshotCssBlobs.issue1415]) {
    expect(() => baselineForCssBlobs(blobs, true, true, '1.65.1')).toThrow(/Unapproved/);
  }
  for (const [nav, copy] of [[false, false], [false, true], [true, false]]) {
    expect(() => baselineForCssBlobs(screenshotCssBlobs.issue1448, nav, copy, '1.65.1'))
      .toThrow(/Unapproved/);
  }
  expect(() => baselineForCssBlobs(unknown, true, true, '1.65.1')).toThrow(/Unknown/);
  expect(() => baselineForCssBlobs(screenshotCssBlobs.issue1448, true, true, '1.65.2'))
    .toThrow(/Unapproved/);
  expect(() => baselineForCssBlobs(screenshotCssBlobs.issue1448, true, true))
    .toThrow(/Unapproved/);
});


test('Concept 05 #1415 keeps long CMS artist names readable at 375, 390 and 1440', async ({page}) => {
  // Only the exact patched CSS may claim this acceptance; the original main
  // variant retains its own visual baselines and existing regressions.
  test.skip(
    !screenshotCssBlobs.issue1415.every((sha, index) => sha === currentScreenshotCssBlobs[index]),
    'Only applies to the #1415 CSS blob triple',
  );
  for (const viewport of [
    {width:375,height:812}, {width:390,height:844}, {width:1440,height:900},
  ]) {
    await mount(page, viewport);
    const names = await page.locator('.artists .roster-group .artist strong')
      .evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().width));
    expect(names).toHaveLength(2);
    expect(names.every(width => width >= 85)).toBe(true);
    expect(await page.evaluate(() =>
      document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
  }
});

/**
 * Reduce one real PNG screenshot to low-noise structural and palette signals.
 * The structural dHash tolerates antialiasing while retaining composition;
 * the coarse RGB grid protects the Concept 05 black/paper/red/green hierarchy.
 */
async function screenshotSignature(page, png) {
  return page.evaluate(async base64 => {
    const image = new Image();
    image.src = `data:image/png;base64,${base64}`;
    await image.decode();

    const structureCanvas = document.createElement('canvas');
    structureCanvas.width = 17;
    structureCanvas.height = 16;
    const structureContext = structureCanvas.getContext('2d', { willReadFrequently:true });
    structureContext.drawImage(image, 0, 0, 17, 16);
    const structurePixels = structureContext.getImageData(0, 0, 17, 16).data;

    const luminance = offset =>
      (structurePixels[offset] * 299 + structurePixels[offset + 1] * 587 + structurePixels[offset + 2] * 114) / 1000;

    let bits = '';
    for (let y = 0; y < 16; y += 1) {
      for (let x = 0; x < 16; x += 1) {
        const left = (y * 17 + x) * 4;
        const right = left + 4;
        bits += luminance(left) > luminance(right) ? '1' : '0';
      }
    }
    let structure = '';
    for (let index = 0; index < bits.length; index += 4) {
      structure += Number.parseInt(bits.slice(index, index + 4), 2).toString(16);
    }

    const colorCanvas = document.createElement('canvas');
    colorCanvas.width = 12;
    colorCanvas.height = 12;
    const colorContext = colorCanvas.getContext('2d', { willReadFrequently:true });
    colorContext.drawImage(image, 0, 0, 12, 12);
    const colorPixels = colorContext.getImageData(0, 0, 12, 12).data;
    const colorGrid = [];
    for (let offset = 0; offset < colorPixels.length; offset += 4) {
      const r = Math.min(3, Math.floor(colorPixels[offset] / 64));
      const g = Math.min(3, Math.floor(colorPixels[offset + 1] / 64));
      const b = Math.min(3, Math.floor(colorPixels[offset + 2] / 64));
      colorGrid.push((r << 4) | (g << 2) | b);
    }

    return {
      structure,
      color: btoa(String.fromCharCode(...colorGrid)),
    };
  }, png.toString('base64'));
}

/**
 * Capture all canonical Concept 05 modules and aggregate perceptual screenshot
 * signatures into compact baselines committed in this spec.
 */
async function captureCanonicalVisualFingerprint(page) {
  const regions = [];
  for (const selector of canonicalVisualRegions) {
    const locator = page.locator(selector).first();
    await expect(locator).toBeVisible();
    const png = await locator.screenshot({
      animations:'disabled',
      caret:'hide',
      scale:'css',
    });
    regions.push({ selector, ...(await screenshotSignature(page, png)) });
  }

  return {
    structure:createHash('sha256')
      .update(regions.map(region => `${region.selector}:${region.structure}`).join('|'))
      .digest('hex'),
    color:createHash('sha256')
      .update(regions.map(region => `${region.selector}:${region.color}`).join('|'))
      .digest('hex'),
    regions,
  };
}

for (const viewport of [{ width:390, height:844 }, { width:1440, height:900 }]) {
  test(`Concept 05 canonical ${viewport.width}px screenshot fingerprint stays approved`, async ({ page }) => {
    await mount(page, viewport);
    const actual = await captureCanonicalVisualFingerprint(page);
    const expected = baselineForCssBlobs(currentScreenshotCssBlobs, spanishOnlyPublicNav, spanishAuthoredHomeCopy, playwrightVersion)[viewport.width];

    if (expected.structure === 'PENDING_CALIBRATION') {
      console.log(`CONCEPT05_SCREENSHOT_BASELINE_${viewport.width}=${JSON.stringify(actual)}`);
    }

    // Preserve visual evidence of this public synthetic fixture for review.
    // The assertion below remains fail-closed until the baseline is approved.
    const fingerprintMismatch =
      actual.structure !== expected.structure || actual.color !== expected.color;

    // Keep the failing assertion: capture both affected viewports and the
    // approved owner source in Playwright test-results for a real A/B review.
    if (viewport.width === 390 && fingerprintMismatch) {
      const screenshotPath = test.info().outputPath('concept05-390-fullpage.png');
      await page.screenshot({path:screenshotPath, fullPage:true, animations:'disabled', caret:'hide'});
      await test.info().attach('concept05-390-fullpage', {
        path:screenshotPath,
        contentType:'image/png',
      });
    }
    if (viewport.width === 1440 && fingerprintMismatch) {
      const screenshotPath = test.info().outputPath('concept05-1440-fullpage.png');
      await page.screenshot({path:screenshotPath, fullPage:true, animations:'disabled', caret:'hide'});
      await test.info().attach('concept05-1440-fullpage', {
        path:screenshotPath,
        contentType:'image/png',
      });
    }
    if (fingerprintMismatch) {
      await test.info().attach('concept05-owner-reference-v2', {
        path:'docs/reference/home-concept05-owner-reference-v2.png',
        contentType:'image/png',
      });
    }

    expect(
      { structure:actual.structure, color:actual.color },
      'Intentional Concept 05 visual changes require explicit baseline refresh after review.'
    ).toEqual(expected);
  });
}

test('Concept 05 owner v2 pairs blocks 02 through 07 on desktop and stacks them on mobile', async ({ page }) => {
  await mount(page, { width:1440, height:900 });
  const desktop = await page.evaluate(() => {
    const box = id => document.getElementById(id).getBoundingClientRect();
    const events=box('events'), artists=box('artists'), sets=box('sets'), media=box('media');
    const journal=box('transmissions'), connected=box('connected');
    return {
      nightsArtists:Math.abs(events.top-artists.top),
      soundMemories:Math.abs(sets.top-media.top),
      journalConnected:Math.abs(journal.top-connected.top),
      noOverflow:document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    };
  });
  expect(desktop.nightsArtists).toBeLessThan(80);
  expect(desktop.soundMemories).toBeLessThan(80);
  expect(desktop.journalConnected).toBeLessThan(80);
  expect(desktop.noOverflow).toBe(true);

  await mount(page, { width:390, height:844 });
  const mobile = await page.evaluate(() => {
    const ids=['events','artists','sets','media','transmissions','connected'];
    const tops=ids.map(id => document.getElementById(id).getBoundingClientRect().top);
    return {
      ordered:tops.every((value,index) => index === 0 || value > tops[index-1]),
      noOverflow:document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    };
  });
  expect(mobile.ordered).toBe(true);
  expect(mobile.noOverflow).toBe(true);
});


test('C05 owner v2 board real partial layout 390 and 1440 evidence', async ({ page }, testInfo) => {
  const order=['nav','hero','experience','nights','artists','sound','memories','journal','connected','footer'];
  let html=readFileSync(join(root,'index.html'),'utf8');
  for(const name of order){
    const marker='<!-- BRVTAL-HOME-PARTIAL:'+name+' -->';
    expect(html.split(marker).length).toBe(2);
    html=html.replace(marker,readFileSync(join(root,'partials/home',name+'.html'),'utf8'));
  }
  expect(html).not.toContain('BRVTAL-HOME-PARTIAL:');
  expect(html).not.toMatch(/<section[^>]+id="manifesto"/);
  expect(html).not.toMatch(/\bsrc\s*=\s*["']\s*["']/);
  const ref=readFileSync(join(root,'docs/reference/home-concept05-owner-reference-v2.png'));
  expect(ref.subarray(0,8).toString('hex')).toBe('89504e470d0a1a0a');
  await testInfo.attach('owner-reference-v2',{body:ref,contentType:'image/png'});
  // The composed Home must resolve real checked-in artwork, not about:blank.
  // Keep the screenshot deterministic: injected CSS is used below, not JS/CSS network loads.
  const assetBase='http://127.0.0.1:4173/';
  const htmlWithAssets=html.replace('<base href="/">','<base href="'+assetBase+'">');
  expect(htmlWithAssets).not.toBe(html);
  await page.route(assetBase+'**',async route=>{
    const assetPath=new URL(route.request().url()).pathname;
    if(!assetPath.startsWith('/assets/')){
      await route.abort();
      return;
    }
    await route.fulfill({path:join(root,assetPath.slice(1))});
  });
  for(const width of [1440,390]){
    await page.setViewportSize({width,height:900});
    await page.setContent(htmlWithAssets,{waitUntil:'load'});
    await page.addStyleTag({content:css+'\n*{box-sizing:border-box}html,body{margin:0;max-width:100%}#loader,.cursor,.cursor-label,#fxCanvas,.screen-vignette{display:none!important}'});
    const artwork=await page.evaluate(async()=>{
      const images=[...document.images];
      for(const image of images) image.loading='eager';
      await Promise.all(images.map(image=>image.decode().catch(()=>{})));
      return {
        total:images.length,
        broken:images.filter(image=>!image.complete || image.naturalWidth===0)
          .map(image=>image.currentSrc || image.src),
      };
    });
    expect(artwork.total).toBeGreaterThan(0);
    expect(artwork.broken).toEqual([]);
    await page.evaluate(()=>{document.body.dataset.concept='05';});
    // Render the actual checked-in Journal and Connected scripts with an
    // explicit synthetic CMS fixture before capturing visual proof.
    // A static loading placeholder is never an AC-03 fidelity screenshot.
    await page.evaluate(() => {
      // Home partials use relative asset paths; choose an already decoded
      // editorial flyer rather than an absent absolute /assets/ selector.
      const cover = document.querySelector('#media img[src^="assets/flyers/"]')?.src || '';
      window.BRVTALPublicDataPromise = Promise.resolve({payload:{data:{
        events:[{id:7,slug:'genesis',title:'GENESIS'}],
        artists:[{id:2,slug:'pl0n3r',name:'PL0N3R'}],
        sets:[{id:3,slug:'ritual',title:'RITUAL SET'}],
        releases:[{id:4,slug:'signal',title:'SIGNAL 001'}],
        memories:[{id:5,title:'ARCHIVE IMAGE'}],
        // A/B uses four fabricated public records: one illustrated feature
        // and three date-ordered index entries, not production CMS data.
        blog:[{
          id:6,slug:'ciudad-como-pista',title:'LA CIUDAD COMO PISTA',
          published_at:'2026-10-12 12:00:00',status:'published',
          is_published:true,excerpt:'Crónica editorial del archivo BRVTAL.',
          cover_image:cover,
        },{
          id:7,slug:'noche-senal',title:'NOCHE / SEÑAL',
          published_at:'2026-10-09 19:00:00',status:'published',is_published:true,
          excerpt:'La comunidad se encuentra en la pista.'
        },{
          id:8,slug:'frecuencias-del-archivo',title:'FRECUENCIAS DEL ARCHIVO',
          published_at:'2026-10-05 15:00:00',status:'published',is_published:true,
          excerpt:'Relatos y sonidos del archivo editorial.'
        },{
          id:9,slug:'memorias-vivas',title:'MEMORIAS VIVAS',
          published_at:'2026-09-27 11:00:00',status:'published',is_published:true,
          excerpt:'Crónicas de una cultura en movimiento.'
        }],
        relations:{counts:{event_artist:2,event_memory:1}},
      }}});
    });
    await page.addScriptTag({content:readFileSync(join(root,'js/public-transmissions.js'),'utf8')});
    await page.addScriptTag({content:readFileSync(join(root,'js/public-concept05-connected.js'),'utf8')});
    await expect(page.locator('#transmissions .transmission-feature')).toHaveCount(1);
    await expect(page.locator('#transmissions .transmission-feature')).toContainText('LA CIUDAD COMO PISTA');
    await expect(page.locator('#transmissions .transmission-indexed .transmission-link h3'))
      .toHaveText(['NOCHE / SEÑAL', 'FRECUENCIAS DEL ARCHIVO', 'MEMORIAS VIVAS']);
    await expect(page.locator('#transmissions [data-transmissions-list] article')).toHaveCount(4);
    // AC-03 must document the populated visual state, never the missing-image fallback.
    await expect(page.locator('#transmissions .transmission-cover img')).toHaveCount(1);
    await expect.poll(async () => page.locator('#transmissions .transmission-cover img')
      .evaluate(image => image.complete && image.naturalWidth > 0)).toBe(true);
    await expect(page.locator('#transmissions .transmission-cover.is-media-missing')).toHaveCount(0);
    await expect(page.locator('#connected [data-connected-lines] line')).toHaveCount(2);
    await expect(page.locator('#connected [data-connected-edges]')).toContainText('3 VÍNCULOS VERIFICADOS EN EL ARCHIVO PÚBLICO.');

    const observed=await page.evaluate(()=>{
      const nodes=[...document.querySelectorAll('main#top>.c5-board-region')];
      return {ids:nodes.map(x=>x.dataset.c5Board),children:nodes.map(x=>[...x.children].map(y=>y.id)),overflow:document.documentElement.scrollWidth-innerWidth,columns:nodes.map(x=>getComputedStyle(x).gridTemplateColumns.split(' ').length),connected:document.querySelectorAll('#connected').length};
    });
    expect(observed.ids).toEqual(['01','02-03','04-05','06-07']);
    expect(observed.children[0]).toEqual(['genesis']);
    expect(observed.children[1]).toEqual(['events','artists']);
    expect(observed.children[2]).toEqual(['sets','media']);
    expect(observed.children[3]).toEqual(['transmissions','connected']);
    expect(observed.connected).toBeLessThanOrEqual(1);
    expect(observed.overflow).toBeLessThanOrEqual(1);
    expect(observed.columns[1]).toBe(width===1440?2:1);

    // BR973-OWNER-V2-REAL-PAIR-RATIO: the actual checked-in 06/07 home
    // must use the editor's majority/minority pairing, not the 50/50 shell.
    // The isolated fingerprint fixture lacks a real .c5-board-region wrapper
    // and intentionally retains its separately approved baseline.
    if (width===1440){
      const journalShare=await page.evaluate(()=>{
        const pair=document.querySelector('main#top>.c5-board-region[data-c5-board="06-07"]');
        if (!pair) return null;
        const tracks=getComputedStyle(pair).gridTemplateColumns.split(/\s+/).map(Number.parseFloat);
        return tracks.length===2 && tracks[1]>0 ? tracks[0]/tracks[1] : null;
      });
      expect(journalShare).not.toBeNull();
      expect(journalShare).toBeGreaterThan(2.1);
      expect(journalShare).toBeLessThan(2.6);
    }
    await testInfo.attach('board-'+width+'-actual',{body:await page.screenshot({fullPage:true}),contentType:'image/png'});
  }
  await testInfo.attach('board-comparison-note',{body:Buffer.from('Real desktop/mobile screenshots and owner reference attached for visual sign-off; browser structural checks do not claim pixel-perfect approval.'),contentType:'text/plain'});
});
