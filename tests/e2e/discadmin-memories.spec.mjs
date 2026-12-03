import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const memoriesJs = readFileSync(join(process.cwd(), 'discadmin/memories.js'), 'utf8');
const memoriesCss = readFileSync(join(process.cwd(), 'discadmin/memories.css'), 'utf8');
const modalAccessibilityJs = readFileSync(join(process.cwd(), 'discadmin/admin-modal-accessibility.js'), 'utf8');
const harnessUrl = 'http://127.0.0.1:4173/discadmin-memories-e2e.html';

const initialMemory = {
  id: 7,
  media_id: 12,
  title: 'Existing Memory',
  context: 'Selected archive record',
  status: 'published',
  sort_order: 10,
  media_type: 'image',
  media_title: 'Existing source',
  file_path: '/uploads/media/existing.jpg',
  mime_type: 'image/jpeg',
  file_size: 1200,
  alt_text: 'Existing memory image',
  media_status: 'published',
  relations: [{related_type:'event',related_id:31,sort_order:0}],
};

async function mount(page) {
  let memories = [{...initialMemory}];
  let available = [
    {id:11,type:'video',title:'New floor clip',file_path:'/uploads/media/new.mp4',mime_type:'video/mp4',file_size:2200,alt_text:'',status:'published',memory_id:null},
    {id:12,type:'image',title:'Existing source',file_path:'/uploads/media/existing.jpg',mime_type:'image/jpeg',file_size:1200,alt_text:'Existing memory image',status:'published',memory_id:7},
    {id:14,type:'image',title:'Cover libre',file_path:'/uploads/media/cover.jpg',mime_type:'image/jpeg',file_size:900,alt_text:'',status:'published',memory_id:null},
    {id:13,type:'audio',title:'Draft source',file_path:'/uploads/media/draft.mp3',mime_type:'audio/mpeg',file_size:800,alt_text:'',status:'draft',memory_id:null},
  ];
  const requests = [];
  const relationCatalog = {
    event:{state:'ready',items:[{id:31,label:'GENESIS',status:'published'},{id:32,label:'NEXT SIGNAL',status:'draft'}]},
    artist:{state:'ready',items:[{id:41,label:'PL0N3R',status:'published'}]},
    set:{state:'ready',items:[]},
    release:{state:'ready',items:[]},
  };

  await page.route('**/uploads/media/**', route => route.fulfill({status:200,contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')}));
  await page.route('**/api/memories.php**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    const action = url.searchParams.get('action') || 'list';
    const id = Number(url.searchParams.get('id') || 0);
    const method = request.method();
    let body = null;
    try { body = request.postDataJSON(); } catch (_) {}
    requests.push({action,id,method,body,csrf:request.headers()['x-csrf-token'] || ''});

    if (method === 'GET' && action === 'list') return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:memories,relations_ready:true})});
    if (method === 'GET' && action === 'available') return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:available})});
    if (method === 'GET' && action === 'catalog') return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:relationCatalog,relations_ready:true})});
    if (method === 'POST' && action === 'create') {
      const source = available.find(item => item.id === Number(body.media_id));
      const next = {
        id:21,media_id:source.id,title:body.title,context:body.context,status:body.status,sort_order:body.sort_order,
        media_type:source.type,media_title:source.title,file_path:source.file_path,mime_type:source.mime_type,file_size:source.file_size,
        alt_text:source.alt_text,media_status:source.status,relations:[],
      };
      memories.push(next);
      available = available.map(item => item.id === source.id ? {...item,memory_id:next.id} : item);
      return route.fulfill({status:201,contentType:'application/json',body:JSON.stringify({ok:true,data:next})});
    }
    if (method === 'PUT' && action === 'update') {
      memories = memories.map(item => item.id === id ? {...item,...body,media_type:item.media_type,media_title:item.media_title,file_path:item.file_path,mime_type:item.mime_type,file_size:item.file_size,alt_text:item.alt_text,media_status:item.media_status} : item);
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,data:memories.find(item => item.id === id)})});
    }
    if (method === 'DELETE') {
      const removed = memories.find(item => item.id === id);
      memories = memories.filter(item => item.id !== id);
      available = available.map(item => item.id === removed?.media_id ? {...item,memory_id:null} : item);
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,deleted_id:id})});
    }
    return route.fulfill({status:400,contentType:'application/json',body:JSON.stringify({ok:false,error:'UNEXPECTED_REQUEST'})});
  });

  await page.route(harnessUrl, route => route.fulfill({
    contentType:'text/html; charset=utf-8',
    body:`<!doctype html><html><head><style>:root{--red:#ff2038}${memoriesCss}</style></head><body>
      <div class="shell"><aside class="side"><div class="nav"><button data-admin-nav="dashboard">DASHBOARD</button><div class="ia-navgroup">MEDIA</div><button data-admin-nav="media">MEDIA LIBRARY</button><button data-admin-nav="hero-slider">HERO SLIDER</button></div></aside><main class="main"><div class="top"><h1>DASHBOARD</h1></div><div id="admin-module-host"></div></main></div>
      <script>
        window.state={authed:true,section:'dashboard'};
        window.csrf='csrf-memory';
        window.BRVTALFeedback={success:(m)=>window.__feedback=m,error:(m)=>window.__error=m};
        window.go=async section=>{window.state.section=section;document.querySelector('.main>.top h1').textContent=section.toUpperCase();let h=document.getElementById('admin-module-host');if(!h){h=document.createElement('div');h.id='admin-module-host';document.querySelector('.main').appendChild(h);}h.replaceChildren();return true;};
      </script>
      <script>${modalAccessibilityJs}</script>
      <script>${memoriesJs}</script>
    </body></html>`,
  }));
  await page.goto(harnessUrl);
  return {requests};
}

test('Memories stays inside the DISCADMIN shell and curates existing Media Library assets', async ({ page }) => {
  const state = await mount(page);

  const navLabels = await page.locator('.side .nav > button').allTextContents();
  expect(navLabels).toEqual(['DASHBOARD','MEDIA LIBRARY','MEMORIAS','HERO SLIDER']);
  const memoriesNav = page.getByRole('button', {name:'MEMORIAS'});
  await expect(memoriesNav).toBeVisible();
  await memoriesNav.click();
  await expect(page.getByRole('heading', {name:'MEMORIAS', level:2})).toBeVisible();
  await expect(page.locator('.shell')).toHaveCount(1);
  await expect(page.locator('.side')).toHaveCount(1);
  await expect(page).toHaveURL(/module=media&view=memories/);
  await expect(page.locator('[data-memory-id]')).toHaveCount(1);
  await expect(page.locator('[data-memory-id="7"] [data-memory-title]')).toHaveValue('Existing Memory');

  const add = page.getByRole('button', {name:'+ AGREGAR MEMORIA'});
  await add.focus();
  await add.click();
  await expect(page.getByRole('dialog', {name:'Elegir archivo para una memoria'})).toBeVisible();
  await expect(page.locator('[data-memories-picker-search]')).toBeFocused();
  await page.getByRole('button', {name:'CERRAR ×'}).focus();
  await page.keyboard.press('Shift+Tab');
  await expect(page.getByRole('button', {name:/Draft source/})).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(page.getByRole('button', {name:'CERRAR ×'})).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(add).toBeFocused();

  await add.click();
  await expect(page.getByRole('button', {name:/Existing source/})).toBeDisabled();
  await page.getByRole('button', {name:/New floor clip/}).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.locator('[data-memory-id]')).toHaveCount(2);
  await expect(page.locator('[data-memory-id="21"] [data-memory-title]')).toHaveValue('New floor clip');

  const create = state.requests.find(entry => entry.method === 'POST' && entry.action === 'create');
  expect(create).toBeTruthy();
  expect(create.csrf).toBe('csrf-memory');
  expect(create.body.media_id).toBe(11);
  expect(create.body.status).toBe('draft');

  await page.evaluate(() => {
    history.pushState({}, '', '?module=media');
    window.dispatchEvent(new PopStateEvent('popstate'));
  });
  await expect(page.getByRole('heading', {name:'MEMORIAS', level:2})).toHaveCount(0);
  await expect(page.locator('.main > .top h1')).toHaveText('MEDIA');
});

test('Memories title/order/status edits persist and removing curation keeps the source asset available', async ({ page }) => {
  const state = await mount(page);
  await page.getByRole('button', {name:'MEMORIAS'}).click();

  const card = page.locator('[data-memory-id="7"]');
  await card.locator('[data-memory-title]').fill('Edited public title');
  await card.locator('[data-memory-context]').fill('Updated context');
  await card.locator('[data-memory-order]').fill('3');
  await card.locator('[data-memory-status]').selectOption('draft');
  await expect(card.locator('[data-memory-relations-summary]')).toContainText('1 SELECCIONADA');
  await expect(card.locator('[data-memory-relation-type]')).toHaveCount(0);

  await card.getByRole('button', {name:'GUARDAR'}).click();
  await expect(page.locator('[data-memory-id="7"] [data-memory-title]')).toHaveValue('Edited public title');

  let updates = state.requests.filter(entry => entry.method === 'PUT' && entry.id === 7);
  expect(updates).toHaveLength(1);
  expect(updates[0].body.relations).toEqual([
    {related_type:'event',related_id:31},
  ]);

  const refreshedCard = page.locator('[data-memory-id="7"]');
  await refreshedCard.locator('.memory-relations-details > summary').click();
  await expect(refreshedCard.locator('[data-memory-relation-type="event"][data-memory-relation-id="31"]')).toBeChecked();
  await refreshedCard.locator('[data-memory-relation-type="artist"][data-memory-relation-id="41"]').check();
  await expect(refreshedCard.locator('[data-memory-relations-summary]')).toContainText('2 SELECCIONADAS');
  await refreshedCard.getByRole('button', {name:'GUARDAR'}).click();

  updates = state.requests.filter(entry => entry.method === 'PUT' && entry.id === 7);
  const update = updates.at(-1);
  expect(update).toBeTruthy();
  expect(update.body).toMatchObject({media_id:12,title:'Edited public title',context:'Updated context',sort_order:3,status:'draft'});
  expect(update.body.relations).toEqual([
    {related_type:'event',related_id:31},
    {related_type:'artist',related_id:41},
  ]);
  expect(update.csrf).toBe('csrf-memory');

  page.once('dialog', dialog => dialog.accept());
  await page.locator('[data-memory-id="7"]').getByRole('button', {name:'QUITAR'}).click();
  await expect(page.locator('[data-memory-id="7"]')).toHaveCount(0);
  const deletion = state.requests.find(entry => entry.method === 'DELETE' && entry.id === 7);
  expect(deletion).toBeTruthy();
  expect(deletion.csrf).toBe('csrf-memory');

  await page.getByRole('button', {name:'+ AGREGAR MEMORIA'}).click();
  await expect(page.getByRole('button', {name:/Existing source/})).toBeEnabled();
});

test('#2443 Memorias en español: la vista previa de video pinta su primer cuadro', async ({ page }) => {
  await mount(page);
  await page.getByRole('button', {name:'MEMORIAS'}).click();
  await page.getByRole('button', {name:'+ AGREGAR MEMORIA'}).click();
  await expect(page.locator('[data-memories-picker-hint]')).toHaveText('Toca un archivo para agregarlo como memoria. Para un video de YouTube, pega primero su enlace.');
  await page.getByRole('button', {name:/New floor clip/}).click();
  const card = page.locator('[data-memory-id="21"]');
  await expect(card.locator('.memory-admin-preview video')).toHaveAttribute('src', '/uploads/media/new.mp4#t=0.1');
  await expect(card.locator('.memory-admin-badge')).toHaveText('VIDEO');
  await expect(card.getByText('TÍTULO PÚBLICO')).toBeVisible();
  await expect(card.locator('[data-memory-status] option')).toHaveText(['BORRADOR','PUBLICADA']);
  await expect(page.locator('[data-memories-status]')).toHaveText('2 MEMORIAS');
});

test('#2443 un enlace de transmisión de YouTube (live) se guarda eligiendo una imagen de portada', async ({ page }) => {
  const state = await mount(page);
  await page.getByRole('button', {name:'MEMORIAS'}).click();
  await page.getByRole('button', {name:'+ AGREGAR MEMORIA'}).click();
  const link = 'https://www.youtube.com/live/QBb7zKo6Ljk?si=iddWLCbkbPa';
  await page.locator('[data-memories-picker-youtube]').fill(link);
  await expect(page.locator('[data-memories-picker-hint]')).toHaveText('Ahora toca una imagen: será la portada del video de YouTube. La memoria se crea al tocarla.');
  await expect(page.getByRole('button', {name:/New floor clip/})).toBeDisabled();
  await expect(page.getByRole('button', {name:/New floor clip/})).toContainText('NO SIRVE DE PORTADA');
  await page.getByRole('button', {name:/Cover libre/}).click();
  await expect(page.getByRole('dialog', {name:'Elegir archivo para una memoria'})).toHaveCount(0);
  const create = state.requests.find(entry => entry.method === 'POST' && entry.action === 'create');
  expect(create.body).toMatchObject({media_id:14, youtube_url:link, status:'draft'});
});

test('#2443 un enlace que no es de YouTube se explica y no crea nada', async ({ page }) => {
  const state = await mount(page);
  await page.getByRole('button', {name:'MEMORIAS'}).click();
  await page.getByRole('button', {name:'+ AGREGAR MEMORIA'}).click();
  await page.locator('[data-memories-picker-youtube]').fill('https://vimeo.com/123456');
  const hint = page.locator('[data-memories-picker-hint]');
  await expect(hint).toHaveText('Ese enlace no parece de un video de YouTube. Copia el enlace del video desde YouTube.');
  await expect(hint).toHaveAttribute('data-kind', 'error');
  await page.getByRole('button', {name:/Cover libre/}).click();
  await expect(hint).toHaveText('El enlace de YouTube no es válido. Copia el enlace del video desde YouTube.');
  expect(state.requests.filter(entry => entry.method === 'POST')).toHaveLength(0);
});
