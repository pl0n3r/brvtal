/*
 * BRVTAL — Cromo home (public).
 * Builds the approved artifact (docs/design/cromo-prototype.html) from the real
 * public data (/api/public.php) and mounts it as #cromo-home. If the data does
 * not load or anything throws, nothing is mounted and the Concept 05 home stays.
 * Every string from the CMS is inserted with textContent, never as HTML.
 */
(() => {
  const root = document.documentElement;
  // Public markup is cacheable: resolve buyer state after rendering, never from
  // a readable cookie or a server-personalized HTML fragment.
  let buyerAccountHref = '/mi-cuenta/acceso';
  const refreshBuyerAccountLinks = async () => {
    try {
      const response = await fetch('/api/buyer/auth.php', { credentials: 'same-origin', cache: 'no-store' });
      if (!response.ok) return;
      const session = await response.json();
      if (session?.ok !== true) return;
      buyerAccountHref = session.authenticated === true ? '/mi-cuenta' : '/mi-cuenta/acceso';
      document.querySelectorAll('a[data-buyer-account-link]').forEach((link) =>
        link.setAttribute('href', buyerAccountHref));
    } catch (_) { /* Fail closed to the public login link. */ }
  };
  const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

  const el = (tag, attrs, ...kids) => {
    const node = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([key, value]) => {
      if (value === false || value === null || value === undefined) return;
      if (key === 'class') node.className = String(value).split(/\s+/).filter(Boolean).map((c) => 'cr-' + c).join(' ');
      else if (key === 'text') node.textContent = value;
      else node.setAttribute(key, value === true ? '' : String(value));
    });
    kids.flat().forEach((kid) => {
      if (kid === null || kid === undefined || kid === false) return;
      node.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
    });
    return node;
  };
  const text = (value, max) => {
    const clean = String(value ?? '').replace(/\s+/g, ' ').trim();
    return max && clean.length > max ? clean.slice(0, max - 1).trimEnd() + '…' : clean;
  };

  // Read balanced Markdown destinations without consuming editorial parentheses.
  const stripLinks = source => {
    const chunks = [];
    let start = 0, cursor = 0;
    while (cursor < source.length) {
      const open = source.indexOf('[', cursor);
      if (open === -1) break;
      const close = source.indexOf(']', open + 1);
      if (close === -1) break;
      const label = source.slice(open + 1, close);
      if (!label || /[\[\r\n]/.test(label) || source[close + 1] !== '(') {
        cursor = close + 1;
        continue;
      }
      let level = 1, i = close + 2;
      while (i < source.length && level && source[i] !== '\n' && source[i] !== '\r') {
        if (source[i] === '(') level++;
        else if (source[i] === ')') level--;
        i++;
      }
      if (level === 0 && i > close + 3) {
        chunks.push(source.slice(start, open), label);
        start = i;
        cursor = i;
      } else cursor = close + 1;
    }
    chunks.push(source.slice(start));
    return chunks.join('');
  };

  // Remove recognized Markdown delimiters, not literal C#, #1, or unpaired *.
  const stripPlainMarkdown = value => stripLinks(String(value ?? ''))
    // Each pair is bounded by its delimiter; unmatched editorial marks survive.
    .replace(/(?<!\*)\*\*([^*\r\n]+)\*\*(?!\*)/g, (_, inner) => inner.trim())
    .replace(/(?<!\*)\*([^*\r\n]+)\*(?!\*)/g, (_, inner) => inner.trim())
    .replace(/(?<![\p{L}\p{N}_])__([^_\r\n]+)__(?![\p{L}\p{N}_])/gu, (_, inner) => inner.trim())
    .replace(/(?<![\p{L}\p{N}_])_([^_\r\n]+)_(?![\p{L}\p{N}_])/gu, (_, inner) => inner.trim())
    .replace(/^[ \t]{0,3}#{1,3}[ \t]+/gm, '')
    .replace(/^[ \t]*[-*][ \t]+/gm, '');

  // CMS Markdown in short cards stays textContent, never HTML.
  const plain = (value, max) => text(stripPlainMarkdown(value), max);

  const safeUrl = (value) => {
    const raw = String(value || '').trim();
    if (!raw) return '';
    if (raw.startsWith('/') && !raw.startsWith('//')) return raw;
    try {
      const url = new URL(raw, location.origin);
      return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : '';
    } catch (error) { return ''; }
  };
  const parseDate = (value) => {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
    if (!match) return null;
    return new Date(+match[1], +match[2] - 1, +match[3], +(match[4] || 0), +(match[5] || 0));
  };
  const two = (n) => String(n).padStart(2, '0');
  // Render a local event clock as 9:00 pm without changing the parsed date or ISO fields.
  const formatPublicTime = (when) => {
    const hours = when.getHours();
    return (hours % 12 || 12) + ':' + two(when.getMinutes()) + ' ' + (hours < 12 ? 'am' : 'pm');
  };
  const titleCase = (s) => s.toLowerCase().replace(/(^|\s)(\S)/g, (m, a, b) => a + b.toUpperCase());
  const joinNames = (names) => (names.length < 2 ? names.join('') : names.slice(0, -1).join(', ') + ' y ' + names[names.length - 1]);

  const nextEvent = (events) => {
    const now = Date.now() - 6 * 3600 * 1000;
    return events
      .filter((e) => !e.cancelled_at && !e.finished_at && parseDate(e.event_date) && parseDate(e.event_date).getTime() >= now)
      .sort((a, b) => parseDate(a.event_date) - parseDate(b.event_date));
  };

  const lineupText = (artists) => {
    const node = document.querySelector('#genesis .experience-lineup p');
    const raw = node ? text(node.textContent) : '';
    if (!raw) return '';
    const names = raw.split('/').map((s) => s.trim()).filter(Boolean).map((name) => {
      const known = artists.find((a) => String(a.name).toLowerCase() === name.toLowerCase());
      return known ? known.name : titleCase(name);
    });
    return joinNames(names);
  };

  // SoundCloud-only track/playlist embeds. Profiles, untrusted origins and CMS
  // iframe HTML must never become an in-page player.
  const soundcloudTrackUrl = (raw) => {
    try {
      const url = new URL(String(raw || ''));
      if (url.protocol !== 'https:' || !['soundcloud.com', 'www.soundcloud.com'].includes(url.hostname)
        || url.username || url.password || url.port) return '';
      const path = url.pathname.split('/').filter(Boolean);
      if (!(path.length === 2 || (path.length === 3 && path[1] === 'sets'))) return '';
      if (path.some((part) => !/^[a-z0-9_-]{1,120}$/i.test(part))
        || ['discover', 'stream', 'search', 'you', 'charts', 'upload', 'tracks', 'settings'].includes(path[0].toLowerCase())) return '';
      return 'https://soundcloud.com/' + path.join('/');
    } catch (_) { return ''; }
  };
  const soundcloudArtworkUrl = (raw) => {
    try {
      const url = new URL(String(raw || ''));
      return url.protocol === 'https:' && /^i[0-9]{1,2}\.sndcdn\.com$/i.test(url.hostname)
        && /^\/artworks-[a-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(url.pathname)
        && !url.username && !url.password && !url.port ? url.origin + url.pathname : '';
    } catch (_) { return ''; }
  };
  const buildSets = (sets) => {
    let active = null;
    // Transitions.dev timing + optional GSAP: progressive enhancement only.
    // All cards are already in the DOM and usable without animation or GSAP.
    const revealBatch = (cards) => {
      if (!cards.length || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
      const gsap = window.gsap;
      if (typeof gsap?.fromTo !== 'function') return;
      gsap.fromTo(cards, { opacity: 0, y: 12 }, {
        opacity: 1, y: 0, duration: .36, ease: 'power3.out', stagger: .045,
        overwrite: 'auto', clearProps: 'opacity,transform',
      });
    };
    // Official SoundCloud is mounted in its own card's ESCUCHAR action zone.
    // Never create an overlay, modal, fixed deck or separate listening surface.
    let playerSequence = 0;
    const stop = (restoreFocus = false) => {
      if (!active) return;
      const button = active.button;
      active.player.remove(); // Destroy provider iframe and stop playback.
      button.textContent = button.disabled ? 'NO DISPONIBLE' : 'ESCUCHAR';
      button.setAttribute('aria-expanded', 'false');
      button.removeAttribute('aria-controls');
      active.card.classList.remove('cr-is-playing');
      active = null;
      if (restoreFocus && button.isConnected && !button.disabled) button.focus();
    };
    window.addEventListener('brvtal:cromo-ambient-start', () => stop());

    const artwork = (set, featured = false) => {
      const fallback = safeUrl(set.cover_image);
      const box = el('span', { class: 'set-art is-empty' + (featured ? ' set-art-featured' : ''), 'aria-hidden': 'true' });
      const image = el('img', { alt: '', loading: featured ? 'eager' : 'lazy', decoding: 'async' });
      const show = (source) => {
        if (!source) { image.removeAttribute('src'); box.classList.add('cr-is-empty'); return; }
        image.src = source;
        box.classList.remove('cr-is-empty');
      };
      image.addEventListener('error', () => {
        if (fallback && image.getAttribute('src') !== fallback) show(fallback);
        else show('');
      });
      box.append(image);
      show(fallback);

      const url = soundcloudTrackUrl(set.external_url);
      const ready = (button) => {
        if (!url) return;
        // Requests are to our same-origin, allowlisted and cached oEmbed adapter.
        fetch('/api/soundcloud-artwork.php?url=' + encodeURIComponent(url),
          { credentials: 'same-origin', headers: { Accept: 'application/json' } })
          .then(async (response) => ({ status: response.status, body: await response.json() }))
          .then(({ status, body }) => {
            if (!box.isConnected) return;
            const original = body?.ok ? soundcloudArtworkUrl(body.artwork_url) : '';
            if (original) show(original);
            if (status === 404 && button) {
              // Late 404 can retire a player that already owns keyboard focus.
              const wasActive = active?.button === button;
              const focusedInside = wasActive && (
                document.activeElement === button || active.player.contains(document.activeElement)
              );
              button.disabled = true;
              button.textContent = 'NO DISPONIBLE';
              button.title = 'El enlace de SoundCloud no permite reproducir este set';
              if (wasActive) stop();
              if (focusedInside) button.parentElement?.querySelector('a.cr-sound-external')?.focus();
            }
          }).catch(() => { /* Keep CMS artwork and external link on metadata failure. */ });
      };
      return { box, ready, url };
    };

    const makeActions = (set, card, art) => {
      const actions = el('div', { class: 'sound-actions' });
      const playerId = 'cromo-inline-player-' + (++playerSequence);
      const button = el('button', {
        class: 'pl sound-listen', type: 'button', 'aria-expanded': 'false',
        text: art.url ? 'ESCUCHAR' : 'NO DISPONIBLE',
      });
      button.disabled = !art.url;
      button.addEventListener('click', () => {
        if (active?.card === card) { stop(true); return; }
        stop();
        window.BRVTALCromoSound?.stop?.();

        const player = el('div', {
          class: 'set-player inline-player', id: playerId, role: 'region',
          'aria-label': 'Escuchar ' + text(set.title || 'set BRVTAL') + ' en SoundCloud',
        });
        const source = el('p', { class: 'inline-player-label',
          text: 'BRVTAL / SOUND SYSTEM — SOUNDCLOUD' });
        // Official widget. Never fake playback, waveforms, duration or controls.
        const embed = 'https://w.soundcloud.com/player/?url=' + encodeURIComponent(art.url)
          + '&auto_play=true&visual=false&color=%23ff2a1a'
          + '&show_artwork=false&show_comments=false&show_user=false&hide_related=true';
        const frame = el('iframe', {
          src: embed, title: 'Reproductor SoundCloud: ' + text(set.title || 'set BRVTAL'),
          loading: 'eager', allow: 'autoplay; encrypted-media',
          sandbox: 'allow-scripts allow-same-origin allow-presentation',
          referrerpolicy: 'no-referrer',
        });
        const playerBody = el('div', { class: 'inline-player-body' }, frame);
        const help = el('p', { class: 'inline-player-help',
          text: '¿No se reproduce? Abre el set directamente en SoundCloud.' });
        player.append(source, playerBody, help);
        actions.append(player); // Within the clicked card, beside ESCUCHAR.
        card.classList.add('cr-is-playing');
        button.textContent = 'CERRAR';
        button.setAttribute('aria-controls', playerId);
        button.setAttribute('aria-expanded', 'true');
        active = { card, player, button };
        player.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            event.stopPropagation();
            stop(true);
          }
        });
        if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches
          && typeof window.gsap?.fromTo === 'function') {
          window.gsap.fromTo(player, { y: 8, opacity: 0 }, {
            y: 0, opacity: 1, duration: .26, ease: 'power2.out',
            overwrite: 'auto', clearProps: 'opacity,transform',
          });
        }
      });
      actions.append(button);
      const external = safeUrl(set.external_url);
      if (external) actions.append(el('a', {
        class: 'sound-external', href: external, target: '_blank', rel: 'noopener noreferrer',
        text: 'ABRIR EN ' + (String(set.platform || 'SOUNDCLOUD').toUpperCase()) + ' ↗',
      }));
      art.ready(button);
      return actions;
    };

    // The public API already filters published records and applies the
    // editorial sort_order. The first record is the featured Set, not
    // necessarily the most recently published one.
    const publishedArtistNames = (set) => {
      const names = Array.isArray(set.artist_names)
        ? set.artist_names.filter((name) => typeof name === 'string').map((name) => text(name)).filter(Boolean)
        : [];
      return names.length ? joinNames(names) : text(set.artist_name);
    };
    const makeRow = (set) => {
      const art = artwork(set);
      const row = el('article', { class: 'plate chrome-b sound-row' },
        art.box,
        el('span', { class: 'sound-row-meta' },
          el('b', { text: text(set.title) }),
          el('small', { text: publishedArtistNames(set) })));
      row.append(makeActions(set, row, art));
      return row;
    };

    let setsSec = el('section', { class: 'sec', id: 'discos' },
      el('h2', { class: 'u', text: 'Sets' }),
      el('p', { class: 'm', text: 'Los próximos sets aparecerán aquí cuando estén publicados.' }),
      el('p', { class: 'set-count', role: 'status', 'aria-live': 'polite', text: '0 sets publicados' }));
    if (sets.length) {
      const [first, ...rest] = sets;
      const featureArt = artwork(first, true);
      const featCopy = el('div', { class: 'sound-feature-copy' },
        el('h3', { text: text(first.title) }),
        el('p', { text: [publishedArtistNames(first), first.event_title ? 'en ' + text(first.event_title) : ''].filter(Boolean).join(', ') }));
      const featBody = el('div', { class: 'sound-feature-meta' },
        el('p', { class: 'sound-feature-kicker', text: 'Último set publicado' }),
        featureArt.box,
        featCopy);
      const feat = el('article', { class: 'feat plate chrome-b' },
        el('div', { class: 'disc', 'aria-hidden': 'true' }),
        featBody);
      featCopy.append(makeActions(first, feat, featureArt));

      let visible = Math.min(4, rest.length);
      const list = el('div', { class: 'sl', id: 'cromo-set-list',
        'aria-live': 'polite', 'aria-relevant': 'additions' }, rest.slice(0, visible).map(makeRow));
      const count = el('p', { class: 'set-count', role: 'status', 'aria-live': 'polite', tabindex: '-1' });
      const more = el('button', {
        class: 'set-more', type: 'button', 'aria-controls': 'cromo-set-list',
        'aria-expanded': 'false', text: 'VER MÁS SETS',
      });
      const updateCount = () => {
        count.textContent = (visible + 1) + ' de ' + sets.length + ' ' +
          (sets.length === 1 ? 'set publicado' : 'sets publicados') +
          (visible >= rest.length ? ' · Catálogo completo' : '');
        more.hidden = visible >= rest.length;
      };
      more.addEventListener('click', () => {
        if (visible >= rest.length) return;
        const added = rest.slice(visible, visible + 4).map(makeRow);
        added.forEach((row) => list.append(row));
        visible += added.length;
        more.setAttribute('aria-expanded', 'true');
        updateCount();
        // Keep the first newly focused card visible during the GSAP reveal.
        // A hidden final button must not strand keyboard focus.
        let nextFocus = null;
        if (more.hidden) {
          nextFocus = added.map((row) =>
            row.querySelector('button.cr-sound-listen:not([disabled]), a.cr-sound-external')).find(Boolean);
          (nextFocus || count).focus();
        }
        revealBatch(nextFocus ? added.filter((row) => !row.contains(nextFocus)) : added);
      });
      updateCount();
      setsSec = el('section', { class: 'sec', id: 'discos' },
        el('h2', { class: 'u', text: 'Sets' }),
        el('div', { class: 'sets' },
          feat, el('div', { class: 'sets-catalog' }, list, count, more)));
    }
    return setsSec;
  };

  const buildMemories = (memories) => {
    // --- Memorias. Videos play inside their own tile, like Sets: never a new tab.
    let activeMemory = null;
    const stopMemory = (restoreFocus = false) => {
      if (!activeMemory) return;
      const { tile, player, play, close } = activeMemory;
      player.remove(); // Destroys the element/iframe and stops playback.
      close.remove();
      tile.classList.remove('cr-is-playing');
      play.hidden = false;
      activeMemory = null;
      if (restoreFocus && play.isConnected) play.focus();
    };
    window.addEventListener('brvtal:cromo-ambient-start', () => stopMemory());
    const youtubeId = (value) => (/^[A-Za-z0-9_-]{11}$/.test(String(value || '')) ? String(value) : '');
    const tileStyle = (index, url, isImage) => (index === 0 ? 'grid-column:span 2;grid-row:span 2;' : '')
      + '--a:' + ((index * 90 + 20) % 360) + 'deg'
      + (isImage ? ';--img:url("' + url.replace(/["()\\]/g, '') + '")' : '');
    const playableTile = (m, index, url, isImage, yt) => {
      const title = text(m.title) || 'memoria';
      const tile = el('div', { class: 't chrome-b is-playable' + (isImage ? ' has-img' : ''), 'data-type': 'video',
        style: tileStyle(index, url, isImage) });
      if (!yt) {
        const poster = el('video', { class: 'mem-poster', src: url + '#t=0.1', preload: 'metadata',
          playsinline: true, muted: true, tabindex: '-1', 'aria-hidden': 'true' });
        poster.muted = true;
        tile.append(poster);
      }
      const play = el('button', { class: 'mem-play', type: 'button', 'aria-label': 'Reproducir ' + title },
        el('span', { class: 'mem-play-icon', 'aria-hidden': 'true' }));
      const start = () => {
        stopMemory();
        window.BRVTALCromoSound?.stop?.();
        const player = yt
          ? el('iframe', { class: 'mem-player', title: 'Video de YouTube: ' + title, loading: 'eager',
            src: 'https://www.youtube-nocookie.com/embed/' + yt + '?autoplay=1&rel=0&playsinline=1',
            allow: 'autoplay; encrypted-media; picture-in-picture; fullscreen', allowfullscreen: true,
            referrerpolicy: 'strict-origin-when-cross-origin' })
          : el('video', { class: 'mem-player', src: url, controls: true, autoplay: true, playsinline: true,
            preload: 'auto', 'aria-label': title });
        const close = el('button', { class: 'mem-close', type: 'button', text: 'Cerrar', 'aria-label': 'Cerrar ' + title });
        close.addEventListener('click', () => stopMemory(true));
        tile.append(player, close);
        tile.classList.add('cr-is-playing');
        play.hidden = true;
        activeMemory = { tile, player, play, close };
        if (!yt) {
          const playing = player.play?.();
          if (playing?.catch) playing.catch(() => {});
          player.focus();
        } else close.focus();
      };
      play.addEventListener('click', start);
      tile.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && activeMemory?.tile === tile) {
          event.stopPropagation();
          stopMemory(true);
        }
      });
      tile.append(play, el('span', { text: text(m.title) }));
      return tile;
    };
    const tiles = memories.slice(0, 9).map((m, index) => {
      const url = safeUrl(m.file_path);
      const isImage = m.type === 'image' && url;
      // Paint the light WebP variant; originals can weigh tens of MB.
      const cover = isImage ? (safeUrl(m.display_path) || url) : url;
      const yt = isImage ? youtubeId(m.youtube_id) : '';
      if (yt || (m.type === 'video' && url)) return playableTile(m, index, cover, isImage, yt);
      const tile = el('a', Object.assign({ class: 't chrome-b' + (isImage ? ' has-img' : ''), href: url || '#memorias', 'data-type': m.type || 'image', style: tileStyle(index, cover, isImage) }, url ? { target: '_blank', rel: 'noopener noreferrer' } : {}), el('span', { text: text(m.title) }));
      return tile;
    });
    const chipDefs = [['Todo', ''], ['Imágenes', 'image'], ['Video', 'video'], ['Audio', 'audio']];
    const chips = el('div', { class: 'chips', role: 'group', 'aria-label': 'Filtrar medios' }, chipDefs.map(([label, type], i) => {
      const chip = el('button', { class: 'chip' + (i === 0 ? ' on' : ''), type: 'button', 'aria-pressed': i === 0 ? 'true' : 'false', text: label });
      chip.addEventListener('click', () => {
        stopMemory();
        chips.querySelectorAll('.cr-chip').forEach((c) => { c.classList.toggle('cr-on', c === chip); c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
        tiles.forEach((tile) => { tile.hidden = !!type && tile.dataset.type !== type; });
      });
      return chip;
    }));
    const memoriesSec = el('section', { class: 'sec', id: 'memorias' }, el('h2', { class: 'u', text: 'Memorias' }), chips,
      tiles.length ? el('div', { class: 'mem' }, tiles) : el('p', { style: 'background:#030303;display:inline-block;padding:10px 16px;font:600 22px/1.4 var(--body)', text: 'Aquí irán las fotos y videos reales de cada noche.' }));

    return memoriesSec;
  };


  // Only public, absolute HTTP(S) destinations may leave the site.
  const safeSocialUrl = (value) => {
    if (typeof value !== 'string') return '';
    const raw = value.trim();
    const authority = /^https?:\/\/([^/?#]+)/i.exec(raw)?.[1] || '';
    if (!authority || authority.includes('@') || /\s/.test(raw) || /[\\\u0000-\u001f\u007f]/.test(raw)) return '';
    try {
      const parsed = new URL(raw);
      return ['http:', 'https:'].includes(parsed.protocol) && parsed.hostname && !parsed.username && !parsed.password ? parsed.href : '';
    } catch (error) {
      // URL validation only normalizes known invalid-input errors; unexpected failures reach the home fallback.
      if (error instanceof TypeError) return '';
      throw error;
    }
  };

  const buildSocialLinks = (settings) => {
    const social = settings && typeof settings === 'object' && !Array.isArray(settings) ? settings : {};
    const destinations = [
      ['instagram', 'Instagram'], ['soundcloud', 'SoundCloud'], ['youtube', 'YouTube'],
      ['spotify', 'Spotify'], ['website', 'Sitio web'],
    ];
    const links = destinations.map(([key, label]) => {
      const href = safeSocialUrl(social[key] || social[key + '_url']);
      return href ? el('a', {
        class: 'social-link', href, target: '_blank', rel: 'noopener noreferrer',
        text: label + ' ↗', 'aria-label': label + ' (abre en una nueva pestaña)',
      }) : null;
    }).filter(Boolean);
    if (!links.length) return null;
    return el('div', { class: 'social', 'aria-label': 'Redes y enlaces oficiales' },
      el('h2', { class: 'u social-title', text: 'Enlaces oficiales' }),
      el('div', { class: 'social-grid' }, links));
  };

  const buildContact = (social) => {
    // --- Contacto
    const status = el('p', { class: 'form-status', role: 'status', 'aria-live': 'polite', 'data-state': 'idle' });
    const captchaLabel = el('label', { for: 'cromo-c', text: 'Cargando…' });
    const token = el('input', { type: 'hidden', name: 'captcha_token' });
    const submit = el('button', { class: 'btn r', type: 'submit', text: 'Enviar mensaje', disabled: true });
    const retry = el('button', { class: 'form-retry', type: 'button', text: 'Reintentar verificación', hidden: true });
    const field = (id, label, control, name) => {
      control.setAttribute('aria-describedby', 'cromo-err-' + name);
      return el('div', { class: 'form-field' }, el('label', { for: id, text: label }), control,
        el('span', { class: 'form-err', id: 'cromo-err-' + name, 'data-error-for': name }));
    };
    const form = el('form', { class: 'form plate chrome-b', novalidate: true },
      field('cromo-n', 'Nombre', el('input', { id: 'cromo-n', name: 'name', type: 'text', autocomplete: 'name', maxlength: '100', required: true }), 'name'),
      field('cromo-e', 'Correo', el('input', { id: 'cromo-e', name: 'email', type: 'email', autocomplete: 'email', maxlength: '190', required: true }), 'email'),
      field('cromo-m', 'Mensaje', el('textarea', { id: 'cromo-m', name: 'message', rows: '4', maxlength: '5000', required: true }), 'message'),
      el('div', { class: 'hp', 'aria-hidden': 'true' }, el('input', { name: 'website', tabindex: '-1', autocomplete: 'off' })),
      token,
      el('div', { class: 'form-challenge' },
        el('div', { class: 'form-field' }, captchaLabel,
          el('input', { id: 'cromo-c', name: 'captcha_answer', type: 'text', inputmode: 'numeric', pattern: '[0-9]*', required: true, autocomplete: 'off', 'aria-describedby': 'cromo-err-captcha' }),
          el('span', { class: 'form-err', id: 'cromo-err-captcha', 'data-error-for': 'captcha' })),
        el('div', { class: 'form-buttons' }, submit, retry)),
      status);
    const setStatus = (msg, state) => { status.textContent = msg; status.dataset.state = state; };
    const loadChallenge = async () => {
      captchaLabel.textContent = 'Cargando verificación…';
      token.value = '';
      submit.disabled = true;
      retry.hidden = true;
      form.elements.captcha_answer.value = '';
      try {
        const res = await fetch('/api/contact.php', { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
        const payload = await res.json();
        if (!res.ok || !payload.data || !payload.data.token || !text(payload.data.question)) throw new Error('captcha');
        captchaLabel.textContent = text(payload.data.question).replace(/\?\s*$/, '');
        token.value = String(payload.data.token);
        if (status.dataset.state === 'error' && status.textContent.includes('anti-bot')) setStatus('', 'idle');
      } catch (error) {
        captchaLabel.textContent = 'Verificación anti-bot no disponible';
        // A completed message stays completed even if the next challenge cannot load.
        if (status.dataset.state !== 'success') setStatus('No pudimos cargar la verificación anti-bot. Usa Reintentar verificación.', 'error');
        retry.hidden = false;
      } finally {
        submit.disabled = !token.value;
      }
    };
    retry.addEventListener('click', loadChallenge);
    // One random intent per message attempt (#2321); editing starts a new one.
    let intentKey = '';
    const nextIntentKey = () => {
      if (!intentKey) {
        const bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        intentKey = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
      }
      return intentKey;
    };
    form.addEventListener('input', () => { intentKey = ''; });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      form.querySelectorAll('[aria-invalid]').forEach((n) => n.removeAttribute('aria-invalid'));
      form.querySelectorAll('.cr-form-err').forEach((n) => { n.textContent = ''; });
      const body = Object.fromEntries(new FormData(form).entries());
      body.subject = 'Contacto desde el home';
      submit.disabled = true;
      setStatus('Enviando…', 'idle');
      try {
        const res = await fetch('/api/contact.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': nextIntentKey() }, body: JSON.stringify(body) });
        const payload = await res.json().catch(() => ({}));
        if (res.ok && payload.ok !== false) { intentKey = ''; form.reset(); setStatus('Mensaje enviado. Gracias, te respondemos pronto.', 'success'); await loadChallenge(); return; }
        if (res.status === 422) {
          Object.keys(payload.fields || {}).forEach((name) => {
            const key = ['form', 'captcha_answer', 'captcha'].includes(name) ? 'captcha' : name;
            const control = form.elements[key === 'captcha' ? 'captcha_answer' : key];
            const slot = form.querySelector('[data-error-for="' + key + '"]');
            if (slot) slot.textContent = 'Revisa este campo.';
            if (control) control.setAttribute('aria-invalid', 'true');
          });
          setStatus('Revisa los campos marcados.', 'error');
          const firstInvalid = form.querySelector('[aria-invalid="true"]');
          if (payload.fields && (payload.fields.captcha || payload.fields.captcha_answer || payload.fields.form)) await loadChallenge();
          firstInvalid?.focus();
          return;
        }
        if (res.status === 409) intentKey = '';
        setStatus(res.status === 429 ? 'Demasiados intentos. Espera un momento e inténtalo de nuevo.' : 'No pudimos enviar el mensaje. Inténtalo de nuevo.', 'error');
      } catch (error) {
        setStatus('No pudimos enviar el mensaje. Revisa tu conexión.', 'error');
      } finally {
        submit.disabled = !token.value;
      }
    });
    const end = el('section', { class: 'end', id: 'contacto' }, el('a', { class: 'u', href: '#contacto', text: 'Hablemos' }), form, buildSocialLinks(social));

    return { end, loadChallenge };
  };

  const nextEventHref = (next) => {
    const slug = typeof next?.slug === 'string' ? next.slug.trim() : '';
    return slug ? '/events/' + encodeURIComponent(slug) : '';
  };

  const buildNextCard = (next, artists) => {
    const when = parseDate(next.event_date);
    const today = new Date();
    // Compare calendar dates, not elapsed local-midnight hours (DST may add one).
    const dayUTC = (date) => Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());
    const days = Math.round((dayUTC(when) - dayUTC(today)) / 86400000);
    const k = days <= 0 ? 'Es hoy' : days === 1 ? 'Falta 1 día' : 'Faltan ' + days + ' días';
    const lineup = lineupText(artists);
    const place = [text(next.city), text(next.venue)].filter(Boolean).join(', ');
    const href = nextEventHref(next);
    const details = [lineup, place].filter(Boolean).join(' · ');
    const attrs = {
      class: href ? 'next next-link' : 'next',
      'aria-label': href ? 'Ver evento ' + plain(next.title, 90) + '. ' + k : 'Próxima noche',
      ...(href ? { href } : {}),
    };
    return el(href ? 'a' : 'aside', attrs,
      el('span', { class: 'next-tag', text: 'PRÓXIMA NOCHE' }),
      el('b', { class: 'next-count', text: k }),
      el('span', { class: 'next-date', text: when.getDate() + ' ' + MONTHS[when.getMonth()] }),
      el('strong', { class: 'next-event', text: plain(next.title, 90) }),
      details ? el('small', { class: 'next-details', text: details }) : null,
      href ? el('span', { class: 'next-action' },
        el('span', { text: 'VER EVENTO' }), el('span', { class: 'next-arrow', 'aria-hidden': 'true', text: '↗' })) : null
    );
  };

  const buildHero = (next, artists, site, hasSets) => {
    // --- Hero
    const word = el('h1', { class: 'u', id: 'word', 'aria-label': 'BRVTAL' }, Array.from('BRVTAL').map((c) => el('span', { 'aria-hidden': 'true', text: c })));
    const nextCard = next ? buildNextCard(next, artists) : null;
    const heroActions = [
      next ? el('a', { class: 'btn r', href: nextEventHref(next) || '#noches', text: 'Ver la próxima noche' }) : null,
      hasSets ? el('a', { class: 'btn', href: '#discos', text: 'Escuchar sets' }) : null,
    ].filter(Boolean);
    const hero = el('section', { class: 'hero' },
      el('div', { class: 'core' }, word, el('p', { text: plain(site?.description, 240) || 'Más que fiestas. Una cultura en movimiento.' })),
      nextCard,
      heroActions.length ? el('div', { class: 'cta' }, heroActions) : null);
    const bandItems = ['Rave till grave', 'Pereira, Colombia', 'Más que fiestas'];
    const band = el('div', { class: 'band', 'aria-hidden': 'true' }, el('div', {}, [...bandItems, ...bandItems].map((t) => el('span', { text: t }))));

    return { word, hero, band };
  };

  const buildNights = (upcoming, next, artists, archive) => {
    // --- Noches
    const nights = el('section', { class: 'sec', id: 'noches' }, el('h2', { class: 'u', text: 'Noches' }));
    upcoming.slice(0, 6).forEach((event) => {
      const when = parseDate(event.event_date);
      const place = [text(event.city), text(event.venue)].filter(Boolean).join(', ');
      const meta = (event === next ? lineupText(artists) : '') ;
      const line = [meta, place + ', ' + formatPublicTime(when)].filter(Boolean).join('. ') + '.';
      nights.append(el('a', { class: 'night', href: '/events/' + encodeURIComponent(event.slug) },
        el('span', { class: 'u n', text: two(when.getDate()) + '.' + two(when.getMonth() + 1) }),
        el('span', {}, el('span', { class: 't', text: plain(event.title) }), el('span', { class: 'm', text: line })),
        el('span', { class: 'go', text: safeUrl(event.ticket_url) ? 'Comprar tickets' : 'Ver noche' })));
    });
    nights.append(el('a', { class: 'night', href: '#contacto' },
      el('span', { class: 'u n', text: 'Sigue' }),
      el('span', {}, el('span', { class: 't', text: 'Aún sin fecha' }), el('span', { class: 'm', text: 'Escríbenos y te avisamos cuando se anuncie la siguiente.' })),
      el('span', { class: 'go', text: 'Avísame' })));

    // --- Últimas noches: the archive, as posters (the old #events / #archive links land here).
    const past = (Array.isArray(archive) ? archive : []).filter((event) => event?.slug && parseDate(event.event_date))
      .sort((a, b) => parseDate(b.event_date) - parseDate(a.event_date));
    if (past.length) {
      const LIMIT_PAST = 8;
      const cards = past.map((event, i) => {
        const when = parseDate(event.event_date);
        const cover = safeUrl(event.cover_image);
        const meta = [two(when.getDate()) + ' ' + MONTHS[when.getMonth()] + ' ' + when.getFullYear(), text(event.city)].filter(Boolean).join(' · ');
        const card = el('a', { class: 'pst chrome-b', href: '/events/' + encodeURIComponent(event.slug) },
          cover ? el('img', { src: cover, alt: '', loading: 'lazy', decoding: 'async' }) : el('i', { class: 'orb', 'aria-hidden': 'true' }),
          el('span', { class: 'pst-t u', text: plain(event.title, 40) }), el('span', { class: 'pst-m', text: meta }));
        if (i >= LIMIT_PAST) card.classList.add('cr-is-extra');
        return card;
      });
      const title = el('h3', { class: 'u glitch', 'data-text': 'Últimas noches', text: 'Últimas noches' });
      const wrap = el('div', { class: 'arch', id: 'archivo' }, title, el('div', { class: 'pst-grid' }, cards));
      if (past.length > LIMIT_PAST) {
        const more = el('button', { class: 'pst-more', type: 'button', 'aria-expanded': 'false', text: 'Ver todas (' + past.length + ')' });
        more.addEventListener('click', () => {
          const open = wrap.classList.toggle('cr-is-open');
          more.setAttribute('aria-expanded', String(open));
          more.textContent = open ? 'Ver menos' : 'Ver todas (' + past.length + ')';
        });
        wrap.append(more);
      }
      nights.append(wrap);
    }

    return nights;
  };

  const buildArtists = (artists) => {
    // --- Artistas
    const isCollective = (a) => a.is_collective_member === true || Number(a.is_collective_member) === 1;
    const roster = [...artists].sort((a, b) => Number(isCollective(b)) - Number(isCollective(a))).slice(0, 5);
    const artistCard = (a) => {
      const card = el('a', { class: 'ac plate chrome-b', href: '/artists/' + encodeURIComponent(a.slug) });
      const fallback = el('i', { class: 'orb', 'aria-hidden': 'true' });
      const photo = safeUrl(a.photo) || safeUrl(a.instagram_photo_url);
      const cms = safeUrl(a.photo_cms || a.photo);
      const sameOrigin = (value) => value && new URL(value, location.origin).origin === location.origin;
      // Only same-origin CMS media or the authenticated, server-side Meta proxy are usable.
      if (sameOrigin(photo)) {
        // Same full-photo card as DISCADMIN › Edit Artists: whole photo, no crop or zoom.
        // hero_framing belongs to the artist page header, not to this card.
        const frame = el('span', { class: 'ac-frame' });
        const image = el('img', { class: 'photo', alt: '', loading: 'lazy', decoding: 'async' });
        image.addEventListener('error', () => {
          if (sameOrigin(cms) && image.src !== new URL(cms, location.origin).href) {
            image.src = cms; // Official Meta photo failed: preserve editorial CMS source.
            return;
          }
          frame.remove();
          card.classList.remove('cr-has-photo');
          fallback.hidden = false;
        });
        image.src = photo;
        fallback.hidden = true;
        card.classList.add('cr-has-photo');
        frame.append(image);
        card.append(frame);
      }
      // el() prefixes every class with "cr-": pass "artist-membership", not "cr-artist-membership".
      card.append(fallback, el('span', { class: 'ac-cap' },
        el('span', { class: 'nm', text: text(a.name) }),
        el('span', { class: 'artist-membership', text: isCollective(a) ? 'MIEMBRO DEL COLECTIVO BRVTAL' : 'ARTISTA INVITADO' })));
      return card;
    };
    const artistsGrid = el('div', { class: 'artists' }, roster.map(artistCard));
    artistsGrid.append(el('a', { class: 'ac plate chrome-b', href: '#contacto' },
      el('i', { class: 'orb', 'aria-hidden': 'true' }), el('span', { class: 'nm', text: 'Tú' }),
      el('span', { class: 'rl', text: '¿Quieres sumarte al roster? Escríbenos y cuéntanos qué suenas.' })));
    const artistsSec = el('section', { class: 'sec', id: 'artistas' }, el('h2', { class: 'u', text: 'Artistas' }), artistsGrid);

    return artistsSec;
  };

  const buildJournal = (posts) => {
    // --- Journal
    const post = posts[0];
    const cards = [];
    if (post) {
      cards.push(el('article', { class: 'jn plate chrome-b' },
        el('div', {}, el('p', { class: 'k', text: 'Crónica' }), el('h3', { style: 'margin-top:10px', text: plain(post.title) })),
        el('p', { text: plain(post.excerpt, 180) }),
        el('div', {}, el('a', { class: 'btn', href: '/blog/' + encodeURIComponent(post.slug), text: 'Leer la crónica' }))));
    }
    cards.push(el('article', { class: 'jn plate chrome-b' },
      el('div', {}, el('p', { class: 'k', text: 'Archivo' }), el('h3', { style: 'margin-top:10px', text: 'Todo está conectado' })),
      el('p', { text: 'De una noche puedes llegar a su música y a quien la tocó: eventos, artistas, sets y memorias, enlazados.' }),
      el('div', {}, el('a', { class: 'btn', href: '#memorias', text: 'Explorar el archivo' }))));
    const journalSec = el('section', { class: 'sec', id: 'journal' }, el('h2', { class: 'u', text: 'Journal' }), el('div', { class: 'journal' }, cards));

    return journalSec;
  };

  const buildExperience = (next, artists, relations) => {
    // --- Experiencia: the next night as a feature, from the same data as Noches.
    if (!next) return null;
    const when = parseDate(next.event_date);
    const ids = (relations.events?.[next.id]?.artists || []).map(Number);
    const names = ids.map((id) => artists.find((a) => Number(a.id) === id)).filter(Boolean).map((a) => text(a.name));
    const cover = safeUrl(next.cover_image);
    const tickets = safeUrl(next.ticket_url);
    const fact = (k, v) => el('div', {}, el('dt', { text: k }), el('dd', { text: v }));
    const body = el('div', { class: 'xp-body plate chrome-b' },
      el('p', { class: 'k', text: 'Próxima experiencia' }),
      el('h3', { class: 'u', text: plain(next.title) }),
      el('dl', { class: 'xp-facts' },
        fact('Fecha', two(when.getDate()) + ' ' + MONTHS[when.getMonth()] + ' ' + when.getFullYear()),
        fact('Hora', formatPublicTime(when)),
        fact('Lugar', [text(next.venue), text(next.city)].filter(Boolean).join(', '))),
      next.description ? el('p', { class: 'xp-desc', text: plain(next.description, 240) }) : null,
      names.length ? el('p', { class: 'xp-line' }, el('span', { text: 'Cartel' }), ' ' + joinNames(names)) : null,
      el('div', { class: 'xp-cta' },
        tickets ? el('a', { class: 'btn r', href: tickets, rel: 'noopener noreferrer', text: 'Comprar tickets' }) : null,
        el('a', { class: 'btn', href: '/events/' + encodeURIComponent(next.slug), text: 'Ver la noche' })));
    const fly = cover ? el('a', { class: 'xp-fly chrome-b', href: '/events/' + encodeURIComponent(next.slug), 'aria-label': plain(next.title) },
      el('img', { src: cover, alt: '', loading: 'lazy', decoding: 'async' })) : null;
    return el('section', { class: 'sec', id: 'experiencia' }, el('h2', { class: 'u', text: 'Experiencia' }),
      el('div', { class: fly ? 'xp' : 'xp xp-solo' }, fly, body));
  };

  // Motion timing is read from the shared tokens (css/public-cromo-home.css), never hardcoded here.
  const ms = (name) => Number.parseFloat(getComputedStyle(document.getElementById('cromo-home') || root).getPropertyValue(name)) || 0;
  const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // transitions.dev "text swap soft": old and new text cross-blur in place and the width eases.
  const softSwap = (node, next) => {
    const prev = node.dataset.text ?? node.textContent;
    if (prev === next) return;
    node.dataset.text = next;
    clearTimeout(node._softTimer);
    if (reduced()) { node.textContent = next; return; }
    const out = document.createElement('span');
    out.className = 't-text-soft-old';
    out.setAttribute('aria-hidden', 'true');
    out.textContent = prev;
    const inn = document.createElement('span');
    inn.className = 't-text-soft-new';
    inn.textContent = next;
    const w0 = node.getBoundingClientRect().width;
    node.classList.remove('is-swapping');
    node.replaceChildren(out, inn);
    const w1 = inn.getBoundingClientRect().width;
    node.style.width = w0 + 'px';
    node.getBoundingClientRect(); // force reflow so every transition runs
    node.classList.add('is-swapping');
    node.style.width = w1 + 'px';
    node._softTimer = setTimeout(() => {
      node.classList.remove('is-swapping');
      node.style.removeProperty('width');
      node.textContent = next;
    }, Math.max(ms('--text-soft-dur'), ms('--text-soft-resize-dur')) + 40);
  };

  const buildConnected = (data) => {
    // --- Conectado: an explorer of real connections. Three columns (noches, artistas, sonido) list the
    // actual items; choosing one highlights what it is linked to, draws the links and says it in a sentence.
    // Only relations the CMS publishes are used; nothing is invented.
    const list = (key) => (Array.isArray(data[key]) ? data[key] : []);
    const rel = data.relations || {};
    const entities = new Map();
    const columns = { noches: [], artistas: [], sonido: [], memorias: [] };
    const route = (path, slug) => (slug ? '/' + path + '/' + encodeURIComponent(slug) : '');
    const add = (column, key, kind, label, sub, href) => {
      if (!label) return;
      const entity = { key, column, kind, label, sub, href };
      entities.set(key, entity);
      columns[column].push(entity);
    };
    list('events').slice().sort((a, b) => String(a.event_date).localeCompare(String(b.event_date))).forEach((e) => {
      const when = parseDate(e.event_date);
      add('noches', 'e' + e.id, 'noche', text(e.title, 60),
        [when ? two(when.getDate()) + ' ' + MONTHS[when.getMonth()] + ' ' + when.getFullYear() : '', text(e.city)].filter(Boolean).join(' · '), route('events', e.slug));
    });
    list('artists').slice().sort((a, b) => Number(b.is_collective_member) - Number(a.is_collective_member)).forEach((a) =>
      add('artistas', 'a' + a.id, 'artista', text(a.name, 60), (a.is_collective_member === true || Number(a.is_collective_member) === 1) ? 'Miembro del colectivo BRVTAL' : 'Artista invitado', route('artists', a.slug)));
    list('sets').forEach((x) => add('sonido', 's' + x.id, 'set', text(x.title, 60), 'Set' + (x.artist_name ? ' · ' + text(x.artist_name, 30) : ''), route('sets', x.slug)));
    list('releases').forEach((r) => add('sonido', 'r' + r.id, 'disco', text(r.title, 60), 'Disco' + (r.release_type ? ' · ' + text(r.release_type, 20) : ''), route('releases', r.slug)));

    const adjacency = new Map();
    const join = (a, b) => {
      if (!entities.has(a) || !entities.has(b) || a === b) return;
      if (!adjacency.has(a)) adjacency.set(a, new Set());
      if (!adjacency.has(b)) adjacency.set(b, new Set());
      adjacency.get(a).add(b);
      adjacency.get(b).add(a);
    };
    const ids = (value) => {
      if (Array.isArray(value)) return value;
      return value === null || value === undefined ? [] : [value];
    };
    const entries = (value) => (value && typeof value === 'object' && !Array.isArray(value) ? Object.entries(value) : []);
    entries(rel.events).forEach(([id, r]) => { ids(r?.artists).forEach((x) => join('e' + id, 'a' + x)); ids(r?.sets).forEach((x) => join('e' + id, 's' + x)); });
    entries(rel.artists).forEach(([id, r]) => {
      ids(r?.events).forEach((x) => join('a' + id, 'e' + x));
      ids(r?.sets).forEach((x) => join('a' + id, 's' + x));
      ids(r?.releases).forEach((x) => join('a' + id, 'r' + x));
    });
    entries(rel.sets).forEach(([id, r]) => { ids(r?.artist).forEach((x) => join('s' + id, 'a' + x)); ids(r?.event).forEach((x) => join('s' + id, 'e' + x)); });
    entries(rel.releases).forEach(([id, r]) => { ids(r?.artist || r?.artists).forEach((x) => join('r' + id, 'a' + x)); ids(r?.event).forEach((x) => join('r' + id, 'e' + x)); });

    // The API already filters Memories and their target relations to published records.
    // Only put a Memory on the board when its target also has a visible node.
    const memoryTargets = new Map([['event', 'e'], ['artist', 'a'], ['set', 's'], ['release', 'r']]);
    list('memories').forEach((memory) => {
      const memoryId = Number(memory?.id);
      if (!Number.isSafeInteger(memoryId) || memoryId < 1) return;
      const links = (Array.isArray(memory.relations) ? memory.relations : []).map((relation) => {
        const prefix = memoryTargets.get(relation?.related_type);
        const id = Number(relation?.related_id);
        return prefix && Number.isSafeInteger(id) && id > 0 ? prefix + id : null;
      }).filter((key) => key && entities.has(key));
      if (!links.length) return;
      const key = 'm' + memoryId;
      add('memorias', key, 'memoria', text(memory.title, 60), 'Memoria', '#memorias');
      if (!entities.has(key)) return;
      links.forEach((target) => join(key, target));
    });

    const related = (key) => [...(adjacency.get(key) || [])].map((k) => entities.get(k)).filter(Boolean);
    // Summary never serializes whole CMS catalogs into a single paragraph.
    const groupsFor = (entity) => {
      const around = related(entity.key);
      return [
        { title: 'Noches', items: around.filter((x) => x.kind === 'noche') },
        { title: 'Artistas', items: around.filter((x) => x.kind === 'artista') },
        { title: 'Sets', items: around.filter((x) => x.kind === 'set') },
        { title: 'Releases', items: around.filter((x) => x.kind === 'disco') },
        { title: 'Memorias', items: around.filter((x) => x.kind === 'memoria') },
      ].filter((group) => group.items.length);
    };
    const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
    const memoryCaption = (entity, memories) => {
      if (!memories.length) return '';
      const verb = entity.kind === 'noche' ? 'Quedó registrada' : 'Aparece';
      return verb + ' en ' + plural(memories.length, 'memoria', 'memorias') + '.';
    };
    const detailForMemory = (groups) => [
      groups.find((g) => g.title === 'Noches') ? 'Recuerda ' + plural(groups.find((g) => g.title === 'Noches').items.length, 'noche', 'noches') + '.' : '',
      groups.find((g) => g.title === 'Artistas') ? 'Conecta con ' + plural(groups.find((g) => g.title === 'Artistas').items.length, 'artista', 'artistas') + '.' : '',
      groups.find((g) => g.title === 'Sets') ? 'Incluye ' + plural(groups.find((g) => g.title === 'Sets').items.length, 'set', 'sets') + '.' : '',
    ].filter(Boolean).join(' ');
    const sentenceOf = (entity) => {
      const groups = groupsFor(entity);
      if (!groups.length) return entity.label + ' todavía no tiene conexiones publicadas.';
      const count = (title) => groups.find((group) => group.title === title)?.items.length || 0;
      let context = '';
      if (entity.kind === 'noche' && count('Artistas')) {
        context = count('Artistas') === 1 ? 'Toca 1 artista. ' : 'Tocan ' + count('Artistas') + ' artistas. ';
      } else if (entity.kind === 'artista') {
        if (count('Noches')) context += entity.label + ' toca en ' + count('Noches') + ' ' + (count('Noches') === 1 ? 'noche. ' : 'noches. ');
        if (count('Sets')) context += 'Puedes escuchar ' + count('Sets') + ' ' + (count('Sets') === 1 ? 'set. ' : 'sets. ');
      } else if (entity.kind === 'memoria') {
        context += detailForMemory(groups) + ' ';
      }
      const memoryText = memoryCaption(entity, groups.find((g) => g.title === 'Memorias')?.items || []);
      const withMemories = (message) => memoryText ? message + ' ' + memoryText : message;
      return withMemories(context + 'Conexiones publicadas: '
        + groups.map(({ title, items }) => title + ' (' + items.length + ')').join(' · ')
        + '. Explora los vínculos debajo.');
    };
    const relatedCard = (entity) => entity.href
      ? el('a', { href: entity.href, text: entity.label })
      : el('span', { text: entity.label });
    const renderGroups = (entity) => {
      const fragment = document.createDocumentFragment();
      groupsFor(entity).forEach(({ title, items }) => {
        const visible = el('ul', { class: 'cn2-links' }, items.slice(0, 2).map((item) => el('li', {}, relatedCard(item))));
        const hidden = el('ul', { class: 'cn2-links', hidden: true }, items.slice(2).map((item) => el('li', {}, relatedCard(item))));
        const more = items.length > 2 ? el('button', {
          class: 'cn2-more', type: 'button', 'aria-expanded': 'false',
          text: 'Ver todos (' + items.length + ')',
        }) : null;
        if (more) more.addEventListener('click', () => {
          hidden.hidden = !hidden.hidden;
          more.setAttribute('aria-expanded', String(!hidden.hidden));
          more.textContent = hidden.hidden ? 'Ver todos (' + items.length + ')' : 'Ver menos';
        });
        fragment.append(el('section', { class: 'cn2-related', 'aria-label': title },
          el('h4', { text: title + ' · ' + items.length }), visible, hidden, more));
      });
      return fragment;
    };
    const actionOf = (entity) => ({ noche: 'Ver la noche', artista: 'Ver el artista', set: 'Escuchar el set', disco: 'Ver el disco', memoria: 'Ver la memoria' }[entity.kind]);

    let selected = null;
    const items = new Map();
    const TITLES = { noches: 'Noches', artistas: 'Artistas', sonido: 'Sonido', memorias: 'Memorias' };
    const LIMIT = 6;
    const board = el('div', { class: 'cn2-board' });
    if (columns.memorias.length) board.classList.add('cr-has-memories');
    // Preserve the SVG accessibility host without drawing crossing lines.
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('class', 'cr-cn2-lines');
    svg.setAttribute('aria-hidden', 'true');
    board.append(svg);
    const columnNodes = Object.keys(columns).filter((name) => columns[name].length).map((name) => {
      const ul = el('ul', { class: 'cn2-list' });
      const more = columns[name].length > LIMIT ? el('button', { class: 'cn2-more', type: 'button', 'aria-expanded': 'false', text: 'Ver todos (' + columns[name].length + ')' }) : null;
      columns[name].forEach((entity, i) => {
        const button = el('button', { class: 'cn2-item', type: 'button', 'aria-pressed': 'false', 'data-key': entity.key },
          el('strong', { text: entity.label }), entity.sub ? el('small', { text: entity.sub }) : null);
        if (i >= LIMIT) button.classList.add('cr-is-extra');
        items.set(entity.key, button);
        button.addEventListener('click', () => choose(entity.key));
        const listItem = el('li', {}, button);
        // Hide the Grid item itself: an invisible child button still leaves a ghost track.
        if (i >= LIMIT) listItem.classList.add('cr-is-extra');
        ul.append(listItem);
      });
      const column = el('div', { class: 'cn2-col', 'data-col': name }, el('h3', { class: 'u', text: TITLES[name] }), ul, more);
      if (more) more.addEventListener('click', () => {
        const open = column.classList.toggle('cr-is-open');
        more.setAttribute('aria-expanded', String(open));
        more.textContent = open ? 'Ver menos' : 'Ver todos (' + columns[name].length + ')';
      });
      return column;
    });
    board.append(...columnNodes);

    const heading = el('p', { class: 'cn2-sel u' });
    const headingText = document.createElement('span');
    headingText.className = 't-text-soft';
    heading.append(headingText);
    const sentence = el('p', { class: 'cn2-sentence' });
    const sentenceText = document.createElement('span');
    sentenceText.className = 't-text-soft';
    sentence.append(sentenceText);
    const groups = el('div', { class: 'cn2-groups', 'aria-label': 'Relaciones publicadas' });
    const open = el('a', { class: 'btn r', href: '#', hidden: true });
    const clear = el('button', { class: 'btn', type: 'button', text: 'Quitar selección', hidden: true });
    const intro = el('p', { class: 'cn2-intro', text: columns.memorias.length
      ? 'Toca una noche, un artista, un set o una memoria y mira con qué se conecta.'
      : 'Toca una noche, un artista o un set y mira con qué se conecta.' });

    const focusKey = () => selected;
    function paint() {
      const key = focusKey();
      const around = key ? new Set((adjacency.get(key) || [])) : new Set();
      items.forEach((button, k) => {
        button.setAttribute('aria-pressed', String(k === selected));
        button.classList.toggle('cr-is-focus', k === key);
        button.classList.toggle('cr-is-linked', around.has(k));
        button.classList.toggle('cr-is-dim', Boolean(key) && k !== key && !around.has(k));
      });
    }

    function choose(key) {
      selected = selected === key ? null : key;
      const entity = selected ? entities.get(selected) : null;
      if (entity) {
        // A hidden (collapsed) item becomes visible when chosen from a link or the keyboard.
        const column = board.querySelector('[data-col="' + entity.column + '"]');
        if (column && items.get(key).classList.contains('cr-is-extra')) { column.classList.add('cr-is-open'); const more = column.querySelector('.cr-cn2-more'); if (more) { more.setAttribute('aria-expanded', 'true'); more.textContent = 'Ver menos'; } }
      }
      softSwap(headingText, entity ? entity.label : 'Elige un punto de partida');
      softSwap(sentenceText, entity ? sentenceOf(entity) : 'Selecciona una noche, un artista o un set para explorar sus vínculos publicados.');
      groups.replaceChildren();
      if (entity) groups.append(renderGroups(entity));
      open.hidden = !entity?.href;
      if (entity?.href) { open.setAttribute('href', entity.href); open.textContent = actionOf(entity); }
      clear.hidden = !entity;
      // Safari/WebKit may leave focus on body after tapping an expand button.
      // Escape must still clear the current relation without requiring pointer focus.
      document.removeEventListener('keydown', clearOnEscape);
      if (selected) document.addEventListener('keydown', clearOnEscape);
      paint();
    }
    function clearOnEscape(event) {
      if (!section.isConnected) {
        document.removeEventListener('keydown', clearOnEscape);
        return;
      }
      if (event.key === 'Escape' && selected && !event.defaultPrevented) choose(selected);
    }
    clear.addEventListener('click', () => choose(selected));

    headingText.textContent = 'Elige un punto de partida';
    headingText.dataset.text = headingText.textContent;
    sentenceText.textContent = 'Selecciona una noche, un artista o un set para explorar sus vínculos publicados.';
    sentenceText.dataset.text = sentenceText.textContent;
    const section = el('section', { class: 'sec', id: 'conectado' }, el('h2', { class: 'u', text: 'Conectado' }), intro, board,
      el('div', { class: 'cn2-sum plate chrome-b' }, heading, sentence, groups,
        el('div', { class: 'cn2-actions' }, open, clear)));
    // Escape is handled at document level only during an active selection.
    return section;
  };

  const buildBanners = (cfg) => {
    // --- Destacados: the slides managed in DISCADMIN (Banners). Same data and options as before
    // (autoplay, interval, fade/slide/zoom, positioned layers with mobile overrides, video), shown in the
    // Cromo frame. Every string is inserted as text; URLs go through safeUrl.
    const list = (Array.isArray(cfg.slides) ? cfg.slides : []).filter((slide) => safeUrl(slide.desktopSrc));
    if (!cfg.enabled || !list.length) return null;
    const mobile = window.matchMedia('(max-width: 700px)');
    const pct = (value) => (value === null || value === undefined || value === '' || !Number.isFinite(Number(value)) ? '' : Number(value) + '%');
    const align = (value) => (['left', 'center', 'right'].includes(value) ? value : 'left');

    const mediaNode = (slide, first) => {
      const desktop = safeUrl(slide.desktopSrc);
      const small = safeUrl(slide.mobileSrc);
      if (slide.mediaType === 'video') {
        const video = el('video', { class: 'bn-media', loop: true, playsinline: true, preload: 'metadata', poster: safeUrl(slide.poster) || false, 'aria-hidden': 'true' });
        video.muted = true;
        video.append(el('source', { src: mobile.matches && small ? small : desktop }));
        return video;
      }
      const picture = document.createElement('picture');
      if (small) {
        const source = document.createElement('source');
        source.media = '(max-width: 700px)';
        source.srcset = small;
        picture.append(source);
      }
      picture.append(el('img', { class: 'bn-media', src: desktop, alt: '', decoding: 'async', loading: first ? 'eager' : 'lazy' }));
      return picture;
    };

    const layerNode = (layer) => {
      const vars = ['--x:' + pct(layer.x), '--y:' + pct(layer.y), '--w:' + pct(layer.width),
        pct(layer.mobileX) ? '--mx:' + pct(layer.mobileX) : '', pct(layer.mobileY) ? '--my:' + pct(layer.mobileY) : '',
        pct(layer.mobileWidth) ? '--mw:' + pct(layer.mobileWidth) : '',
        '--d:' + (Number(layer.delay) || 0) + 'ms', '--t:' + (Number(layer.duration) || 650) + 'ms'].filter((v) => v.length > 4).join(';');
      const animation = ['none', 'fade', 'slide-up', 'slide-left', 'zoom'].includes(layer.animation) ? layer.animation : 'fade';
      const cls = 'bn-layer bn-' + (['text', 'image', 'logo', 'cta'].includes(layer.type) ? layer.type : 'text') + ' bn-a-' + animation + ' bn-al-' + align(layer.align) + (layer.hiddenMobile ? ' bn-hm' : '');
      if (layer.type === 'image' || layer.type === 'logo') {
        const desktop = safeUrl(layer.src);
        if (!desktop) return null;
        const picture = document.createElement('picture');
        const small = safeUrl(layer.mobileSrc);
        if (small) { const source = document.createElement('source'); source.media = '(max-width: 700px)'; source.srcset = small; picture.append(source); }
        picture.append(el('img', { src: desktop, alt: '', decoding: 'async', loading: 'lazy' }));
        return el('div', { class: cls, style: vars }, picture);
      }
      if (layer.type === 'cta') {
        const href = safeUrl(layer.url);
        return el(href ? 'a' : 'span', { class: cls + ' btn r', href: href || false, style: vars, text: text(layer.text, 80) });
      }
      // The text sits on a plate (like a subtitle) so it reads over any artwork, including flyers that carry their own text.
      return el('div', { class: cls, style: vars }, el('span', { class: 'bn-t', text: text(layer.text, 220) }));
    };

    const legacyCopy = (slide) => {
      const href = safeUrl(slide.ctaUrl);
      const title = text(slide.title, 140);
      if (!slide.kicker && !title && !slide.body && !(href && slide.ctaLabel)) return [];
      return [el('div', { class: 'bn-copy bn-al-' + align(slide.contentAlign) },
        slide.kicker ? el('p', { class: 'k', text: text(slide.kicker, 120) }) : null,
        title ? el('h3', { class: 'u glitch', 'data-text': title, text: title }) : null,
        slide.body ? el('p', { class: 'bn-body', text: text(slide.body, 320) }) : null,
        href && slide.ctaLabel ? el('a', { class: 'btn r', href, text: text(slide.ctaLabel, 80) }) : null)];
    };

    const nodes = list.map((slide, i) => {
      const transition = ['fade', 'slide', 'zoom'].includes(slide.transition) ? slide.transition : 'fade';
      const layers = (Array.isArray(slide.layers) ? slide.layers : []).map(layerNode).filter(Boolean);
      const overlay = Math.max(0, Math.min(85, Number(slide.overlay) || 0)) / 100;
      return el('div', { class: 'bn-slide bn-t-' + transition + (i === 0 ? ' is-active' : ''), role: 'group', 'aria-roledescription': 'slide',
        'aria-label': (i + 1) + ' de ' + list.length, 'aria-hidden': i === 0 ? false : 'true', style: '--ov:' + overlay },
        mediaNode(slide, i === 0), el('div', { class: 'bn-tint' }), el('div', { class: 'bn-ov' }), layers.length ? layers : legacyCopy(slide));
    });
    // The class helper prefixes everything with cr-, including state classes.
    nodes.forEach((node, i) => { node.classList.remove('is-active'); if (i === 0) node.classList.add('cr-is-active'); });

    const stage = el('div', { class: 'bn-stage', style: '--bn-ms:' + Math.max(2500, Number(cfg.interval) || 7000) + 'ms' }, nodes);
    const section = el('section', { class: 'sec bn', id: 'destacados', 'aria-roledescription': 'carousel', 'aria-label': 'Destacados' },
      el('h2', { class: 'sr', text: 'Destacados' }), stage);
    if (list.length < 2) return section;

    let index = 0;
    let paused = false;
    let timer = null;
    const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const dots = list.map((slide, i) => el('button', { class: 'bn-dot', type: 'button', 'aria-label': 'Ir al banner ' + (i + 1), 'aria-current': i === 0 ? 'true' : false }));
    const playPause = el('button', { class: 'bn-pp', type: 'button', 'aria-pressed': 'false', 'aria-label': 'Pausar los banners', text: 'Pausa' });
    const prev = el('button', { class: 'bn-nav', type: 'button', 'aria-label': 'Banner anterior', text: '←' });
    const next = el('button', { class: 'bn-nav', type: 'button', 'aria-label': 'Banner siguiente', text: '→' });
    const pad = (n) => String(n).padStart(2, '0');
    const countNow = el('b', { text: pad(1) });
    const counter = el('p', { class: 'bn-count u', 'aria-hidden': 'true' }, countNow, el('span', { text: '/ ' + pad(list.length) }));
    const controls = el('div', { class: 'bn-ctl' }, el('div', { class: 'bn-dots' }, dots), prev, next, playPause);
    stage.append(counter, controls);

    const schedule = () => {
      clearTimeout(timer);
      if (!cfg.autoplay || paused || reduced() || document.hidden) return;
      timer = setTimeout(() => show(index + 1), Math.max(2500, Number(cfg.interval) || 7000));
    };
    const show = (to) => {
      const target = (to + nodes.length) % nodes.length;
      if (target === index) { schedule(); return; }
      nodes[index].classList.remove('cr-is-active');
      nodes[index].setAttribute('aria-hidden', 'true');
      const outgoing = nodes[index].querySelector('video');
      if (outgoing) outgoing.pause();
      dots[index].removeAttribute('aria-current');
      index = target;
      nodes[index].classList.add('cr-is-active');
      nodes[index].removeAttribute('aria-hidden');
      const incoming = nodes[index].querySelector('video');
      incoming?.play()?.catch(() => {});
      dots[index].setAttribute('aria-current', 'true');
      countNow.textContent = pad(index + 1);
      schedule();
    };
    prev.addEventListener('click', () => show(index - 1));
    next.addEventListener('click', () => show(index + 1));
    dots.forEach((dot, i) => dot.addEventListener('click', () => show(i)));
    playPause.addEventListener('click', () => {
      paused = !paused;
      playPause.setAttribute('aria-pressed', String(paused));
      playPause.setAttribute('aria-label', paused ? 'Reanudar los banners' : 'Pausar los banners');
      playPause.textContent = paused ? 'Seguir' : 'Pausa';
      stage.classList.toggle('cr-is-paused', paused);
      schedule();
    });
    const hold = () => { clearTimeout(timer); stage.classList.add('cr-is-held'); };
    const release = () => { stage.classList.remove('cr-is-held'); schedule(); };
    stage.addEventListener('mouseenter', hold);
    stage.addEventListener('mouseleave', release);
    stage.addEventListener('focusin', hold);
    stage.addEventListener('focusout', (event) => { if (!stage.contains(event.relatedTarget)) release(); });
    document.addEventListener('visibilitychange', schedule);
    // The site's own pulse: the frame flashes on each kick of the sound loop.
    window.addEventListener('cromo:beat', () => {
      if (reduced()) return;
      stage.classList.add('cr-beat');
      setTimeout(() => stage.classList.remove('cr-beat'), ms('--duration-quick') || 150);
    });
    schedule();
    return section;
  };

  const build = (data, slider) => {
    const events = Array.isArray(data.events) ? data.events : [];
    const artists = Array.isArray(data.artists) ? data.artists : [];
    const sets = Array.isArray(data.sets) ? data.sets : [];
    const memories = Array.isArray(data.memories) ? data.memories : [];
    const posts = Array.isArray(data.blog) ? data.blog : [];
    const upcoming = nextEvent(events);
    const next = upcoming[0] || null;
    const nextTicket = next ? safeUrl(next.ticket_url) : '';
    const home = el('div', { id: 'cromo-home' });

    // --- Header
    const sndLabel = el('span', { 'data-cromo-sound-label': true, text: 'Activar sonido' });
    const snd = el('button', { class: 'snd', id: 'snd', type: 'button', 'aria-pressed': 'false', 'data-cromo-sound': true, 'data-cromo-sound-off': 'Activar sonido', 'data-cromo-sound-on': 'Apagar el pulso' }, el('i'), sndLabel);
    // The successfully fetched public catalog is the only authority for visibility.
    // A failed API fetch never mounts Cromo, so it cannot be mistaken for empty data.
    const hasNights = events.length > 0 || (Array.isArray(data.archive?.events) && data.archive.events.length > 0);
    const navLinks = [
      ...(hasNights ? [['noches', 'Noches']] : []),
      ...(artists.length ? [['artistas', 'Artistas']] : []),
      ...(sets.length ? [['sonido', 'Sonido'], ['discos', 'Sets']] : []),
      ...(memories.length ? [['memorias', 'Memorias']] : []),
      ...(posts.length ? [['journal', 'Journal']] : []),
      ['contacto', 'Contacto'],
    ];
    const nav = el('nav', { id: 'cromo-section-nav', 'aria-label': 'Secciones' },
      navLinks.map(([id, label]) => el('a', { href: '#' + id, text: label })));
    const menuToggle = el('button', { class: 'nav-toggle', type: 'button',
      'aria-controls': 'cromo-section-nav', 'aria-expanded': 'false', text: 'MENÚ' });
    const ticketsLink = nextTicket ? el('a', { class: 'tickets', text: 'Tickets', href: nextTicket,
      target: '_blank', rel: 'noopener noreferrer' }) : null;
    const header = el('header', { class: 'top' },
      el('a', { href: '#cromo-top', class: 'u', text: 'BRVTAL' }), nav,
      el('div', { class: 'nav-actions' },
        el('a', { class: 'account', href: buyerAccountHref, 'data-buyer-account-link': true, text: 'Mi cuenta' }),
        snd, ticketsLink, menuToggle));

    // The mobile navigation is an actual keyboard/touch surface, not a hidden desktop nav.
    // A small interruptible transition follows the authorised transitions.dev dropdown rules.
    const mobileMenu = window.matchMedia('(max-width: 900px)');
    const setMenuOpen = (open, restoreFocus = false) => {
      const active = Boolean(open && mobileMenu.matches);
      nav.classList.toggle('cr-nav-open', active);
      root.classList.toggle('cromo-menu-open', active);
      menuToggle.setAttribute('aria-expanded', String(active));
      menuToggle.textContent = active ? 'CERRAR MENÚ' : 'MENÚ';
      if (active) nav.querySelector('a')?.focus();
      else if (restoreFocus && mobileMenu.matches) menuToggle.focus();
    };
    menuToggle.addEventListener('click', () =>
      setMenuOpen(menuToggle.getAttribute('aria-expanded') !== 'true'));
    nav.addEventListener('click', (event) => {
      const link = event.target.closest('a');
      if (!link) return;
      setMenuOpen(false);
      const destination = document.getElementById(link.getAttribute('href').slice(1));
      if (destination) {
        destination.setAttribute('tabindex', '-1');
        window.requestAnimationFrame(() => destination.focus({ preventScroll: true }));
      }
    });
    document.addEventListener('pointerdown', (event) => {
      if (nav.classList.contains('cr-nav-open') && !header.contains(event.target)) setMenuOpen(false);
    });
    document.addEventListener('keydown', (event) => {
      if (!nav.classList.contains('cr-nav-open')) return;
      if (event.key === 'Escape') { event.preventDefault(); setMenuOpen(false, true); return; }
      if (event.key !== 'Tab') return;
      const links = [...nav.querySelectorAll('a')];
      const first = links[0];
      const last = links[links.length - 1];
      if (event.shiftKey && document.activeElement === menuToggle) {
        event.preventDefault(); last?.focus();
      } else if (event.shiftKey && document.activeElement === first) {
        event.preventDefault(); menuToggle.focus();
      } else if (!event.shiftKey && document.activeElement === menuToggle) {
        event.preventDefault(); first?.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault(); menuToggle.focus();
      }
    });
    mobileMenu.addEventListener?.('change', () => setMenuOpen(false));

    // --- Hero
    const { word, hero: heroSec, band } = buildHero(next, artists, data.settings?.site, sets.length > 0);

    // --- Noches
    const nights = hasNights ? buildNights(upcoming, next, artists, data.archive && data.archive.events) : null;
    const experience = buildExperience(next, artists, data.relations || {});
    const connected = (hasNights || artists.length || sets.length) ? buildConnected(data) : null;
    const banners = slider ? buildBanners(slider) : null;

    // --- Artistas
    const artistsSec = artists.length ? buildArtists(artists) : null;

    // --- Sonido
    const snd2Label = el('span', { 'data-cromo-sound-label': true, text: 'Encender el pulso' });
    const snd2 = el('button', { class: 'btn r', id: 'snd2', type: 'button', 'aria-pressed': 'false', 'data-cromo-sound': true, 'data-cromo-sound-off': 'Encender el pulso', 'data-cromo-sound-on': 'Apagar el pulso' }, snd2Label);
    const sound = sets.length ? el('section', { class: 'sound', id: 'sonido' }, el('h2', { class: 'u', text: 'Sonido' }),
      el('p', { text: 'Enciende el pulso y el metal líquido late con la pista.' }), el('div', {}, snd2)) : null;

    // --- Sets
    const setsSec = sets.length ? buildSets(sets) : null;

    // --- Memorias
    const memoriesSec = memories.length ? buildMemories(memories) : null;

    // --- Journal
    const journalSec = posts.length ? buildJournal(posts) : null;

    // --- Contacto
    const { end, loadChallenge } = buildContact(data.settings?.social);

    // --- Footer
    const cookiePrefs = document.querySelector('.brvtal-cookie-preferences');
    const footer = el('footer', {}, el('span', { text: 'BRVTAL, Pereira, Colombia' }), el('span', { text: 'Rave till grave' }),
      el('a', { href: '/privacy', text: 'Privacidad y mis derechos' }),
      el('a', { href: buyerAccountHref, 'data-buyer-account-link': true, text: 'Mi cuenta' }),
      cookiePrefs ? el('button', { type: 'button', text: 'Preferencias de cookies' }) : null);
    const cookieBtn = footer.querySelector('button');
    if (cookieBtn) cookieBtn.addEventListener('click', () => cookiePrefs.click());

    home.append(el('a', { class: 'skip', href: hasNights ? '#noches' : '#cromo-top', text: 'Saltar al contenido' }), header,
      el('main', { id: 'cromo-top' }, heroSec, band, banners, nights, artistsSec, experience,
        sound, setsSec, memoriesSec, journalSec, connected, end), footer);
    return { home, snd, snd2: sets.length ? snd2 : null, nav, loadChallenge, word };
  };

  // Progressive GSAP enhancement: the CMS event link works before/without motion scripts.
  const enhanceNextCard = (home) => {
    const card = home.querySelector('.cr-next-link');
    if (!card || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    Promise.resolve(window.BRVTALRuntimeReady).then(() => {
      const gsap = window.gsap;
      if (!card.isConnected || !gsap || typeof gsap.matchMedia !== 'function'
        || typeof gsap.context !== 'function' || typeof gsap.timeline !== 'function') return;
      const media = gsap.matchMedia();
      media.add('(prefers-reduced-motion: no-preference)', () => {
        const arrow = card.querySelector('.cr-next-arrow');
        const context = gsap.context(() => {
          const intro = gsap.timeline();
          intro.from(card, { opacity: 0, x: 22, y: 12, rotation: -5,
            duration: .7, ease: 'power3.out', clearProps: 'opacity,transform' });
          intro.from(card.querySelector('.cr-next-action'), { opacity: 0, y: 8,
            duration: .25, ease: 'power2.out', clearProps: 'opacity,transform' }, '-=.24');
        }, card);
        const enter = () => { if (arrow) gsap.to(arrow, { x: 7, duration: .2, ease: 'power2.out', overwrite: 'auto' }); };
        const leave = () => { if (arrow) gsap.to(arrow, { x: 0, duration: .2, ease: 'power2.out', overwrite: 'auto' }); };
        card.addEventListener('pointerenter', enter);
        card.addEventListener('pointerleave', leave);
        card.addEventListener('focusin', enter);
        card.addEventListener('focusout', leave);
        return () => {
          // A reduced-motion switch can happen mid-tween: stop the hover
          // animation and reset its position before dropping the context.
          if (arrow) {
            if (typeof gsap.killTweensOf === 'function') gsap.killTweensOf(arrow);
            if (typeof gsap.set === 'function') gsap.set(arrow, { x: 0 });
            else arrow.style.removeProperty('transform');
          }
          card.removeEventListener('pointerenter', enter);
          card.removeEventListener('pointerleave', leave);
          card.removeEventListener('focusin', enter);
          card.removeEventListener('focusout', leave);
          context.revert();
        };
      });
      const onPageHide = (event) => {
        // In bfcache the document resumes with the same context and listeners.
        if (event.persisted) return;
        window.removeEventListener('pagehide', onPageHide);
        media.revert();
      };
      window.addEventListener('pagehide', onPageHide);
    }).catch(() => { /* GSAP is optional; the link and CSS remain usable. */ });
  };

  const mount = (data, slider) => {
    const parts = build(data, slider);
    window.BRVTAL_CROMO_ACCENT = [1, .17, .05];
    // Section titles carry a green glitch layer (same idea as the old Genesis title): the layer
    // copies the text through data-text, so the heading itself stays plain text for assistive tech.
    parts.home.querySelectorAll('h2.cr-u, .cr-end > a.cr-u').forEach((title) => {
      title.dataset.text = text(title.textContent);
      title.classList.add('cr-glitch');
    });
    document.body.appendChild(parts.home);
    root.classList.add('cromo-home');
    enhanceNextCard(parts.home);
    const sound = window.BRVTALCromoSound;
    if (sound && sound.bind) { sound.bind(parts.snd); if (parts.snd2) sound.bind(parts.snd2); }
    // Captcha fetch handles its own errors; initialization is intentionally non-blocking.
    void parts.loadChallenge();

    const links = Array.from(parts.nav.querySelectorAll('a'));
    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          links.forEach((a) => a.removeAttribute('aria-current'));
          const link = links.find((a) => a.getAttribute('href') === '#' + entry.target.id);
          if (link) link.setAttribute('aria-current', 'true');
        });
      }, { rootMargin: '-45% 0px -50% 0px' });
      parts.home.querySelectorAll('section[id]').forEach((s) => io.observe(s));
    }
    // Resolve legacy hashes after mounting: an empty archive has no #archivo.
    const hiddenDynamicIds = ['noches', 'artistas', 'sonido', 'discos', 'memorias', 'journal', 'conectado'];
    const absentHash = window.location.hash.slice(1);
    if (hiddenDynamicIds.includes(absentHash) && !document.getElementById(absentHash)) {
      window.history.replaceState(null, '', '#cromo-top');
    }
    const legacyTarget = { '#events': 'noches', '#archive': 'archivo' }[window.location.hash];
    if (legacyTarget) {
      // #archivo is only mounted when a published archive event exists.
      const target = legacyTarget === 'archivo' && !document.getElementById('archivo')
        ? 'noches' : legacyTarget;
      const node = document.getElementById(target);
      if (node) {
        window.history.replaceState(null, '', '#' + target);
        // Programmatic focus preserves the keyboard destination for old links.
        if (!node.hasAttribute('tabindex')) node.setAttribute('tabindex', '-1');
        window.requestAnimationFrame(() => {
          node.focus({ preventScroll: true });
          node.scrollIntoView();
        });
        // Fonts/images can shift layout; never steal focus after a user's Tab.
        window.setTimeout(() => {
          if (document.activeElement === node) node.scrollIntoView();
        }, 400);
      }
    }
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    if (!reduce.matches) {
      let px = .5, py = .5, beat = 0;
      window.addEventListener('pointermove', (e) => { px = e.clientX / window.innerWidth; py = e.clientY / window.innerHeight; }, { passive: true });
      window.addEventListener('cromo:beat', () => { beat = 1; });
      const tick = () => {
        beat *= .88;
        parts.word.style.transform = 'translate(' + ((px - .5) * -40) + 'px,' + ((py - .5) * 30) + 'px) scale(' + (1 + beat * .05) + ')';
        window.requestAnimationFrame(tick);
      };
      window.requestAnimationFrame(tick);
    }
  };

  const start = () => {
    void refreshBuyerAccountLinks();
    const json = (url) => fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((res) => (res.ok ? res.json() : Promise.reject(new Error('http'))));
    // The banners are optional: if their endpoint fails the home still mounts without them.
    const banners = json('/api/hero-slider.php').then((payload) => (payload?.ok === true ? payload.data : null)).catch(() => null);
    Promise.all([json('/api/public.php'), banners])
      .then(([payload, slider]) => { if (payload?.data && !document.getElementById('cromo-home')) mount(payload.data, slider); })
      .catch(() => { /* keep the Concept 05 home */ });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
