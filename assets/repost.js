(() => {
  'use strict';

  const body = document.body;
  const base = (body.dataset.base || '').replace(/\/$/, '');
  const csrf = body.dataset.csrf || '';

  const $ = (id) => document.getElementById(id);
  const endpoint = (path) => `${base}${path}`;

  let channels = [];
  let source = null;
  let posts = [];
  let selectedPostIds = new Set();
  let selectedTargetIds = new Set();
  let pollTimer = null;
  let pollTicks = 0;
  let hasMore = false;
  let loadingMore = false;
  // Shift+click range state lives outside renderPosts so the anchor
  // survives re-renders (e.g. after loading an older batch).
  let shiftPending = false;
  let lastCheckedIndex = null;

  const fmtBytes = (n) => {
    n = Math.max(0, Number(n) || 0);
    if (n < 1024) return `${n} B`;
    const units = ['KiB', 'MiB', 'GiB', 'TiB'];
    let v = n;
    for (const u of units) {
      v /= 1024;
      if (v < 1024) return `${v >= 100 ? v.toFixed(0) : v.toFixed(1)} ${u}`;
    }
    return `${v.toFixed(1)} PiB`;
  };

  const toast = (message, isError = false) => {
    const el = $('toast');
    if (!el) return;
    el.textContent = message;
    el.className = `toast ${isError ? 'toast-error' : ''}`;
    el.hidden = false;
    clearTimeout(toast._timer);
    toast._timer = setTimeout(() => { el.hidden = true; }, isError ? 6000 : 3500);
  };

  async function api(path, options = {}) {
    const opts = Object.assign({ credentials: 'same-origin' }, options);
    const headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
    if (opts.body !== undefined && opts.body !== null) {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(opts.body);
    }
    if ((opts.method || 'GET').toUpperCase() !== 'GET') {
      headers['X-CSRF-Token'] = csrf;
    }
    opts.headers = headers;
    const res = await fetch(endpoint(path), opts);
    if (res.status === 401) {
      location.reload();
      throw new Error('Unauthorized');
    }
    const text = await res.text();
    let data = null;
    try { data = text ? JSON.parse(text) : null; } catch { data = { error: text }; }
    if (!res.ok) throw new Error((data && data.error) || res.statusText || 'Request failed');
    return data;
  }

  const unameOf = (channel) => (channel.username ? String(channel.username).replace(/^@/, '') : null);

  function channelLink(channel) {
    const uname = unameOf(channel);
    return uname ? `https://t.me/${uname}` : null;
  }

  function postLink(post) {
    if (!source) return null;
    const uname = unameOf(source);
    if (uname) return `https://t.me/${uname}/${post.message_id}`;
    const peer = String(source.peer_id || '');
    if (peer.startsWith('-100')) return `https://t.me/c/${peer.slice(4)}/${post.message_id}`;
    return null;
  }

  function fmtDate(ts) {
    const n = Number(ts) || 0;
    if (!n) return '';
    try {
      return new Date(n * 1000).toLocaleString();
    } catch {
      return '';
    }
  }

  function selectedTargets() {
    const sel = $('repostTargets');
    if (!sel || !sel.selectedOptions) return [];
    return Array.from(sel.selectedOptions).map((opt) => opt.value).filter(Boolean);
  }

  function updateSubmit() {
    const btn = $('repostSubmit');
    const summary = $('repostSummary');
    if (!btn) return;
    const targets = selectedTargets();
    const count = selectedPostIds.size;
    btn.disabled = !(count > 0);
    btn.textContent = count > 1 ? `Re-post ${count} posts` : 'Re-post selected post';
    const reuploadBtn = $('repostReupload');
    if (reuploadBtn) {
      reuploadBtn.disabled = !(count > 0);
    }
    if (summary) {
      summary.textContent = count > 0
        ? (targets.length > 0
          ? `${count} post(s) → ${targets.length} channel(s)`
          : `${count} post(s) → same channel`)
        : '';
    }
  }

  function renderChannels() {
    const box = $('repostChannels');
    if (!box) return;
    box.textContent = '';
    if (channels.length === 0) {
      const p = document.createElement('p');
      p.className = 'muted';
      p.textContent = 'No channels yet. Add the bot as a channel admin, wait for its channel scan, then reload this page.';
      box.appendChild(p);
      return;
    }
    for (const channel of channels) {
      const row = document.createElement('div');
      row.className = 'repost-channel';

      const info = document.createElement('div');
      const title = document.createElement('strong');
      title.textContent = channel.title || channel.peer_id;
      info.appendChild(title);
      const meta = document.createElement('div');
      meta.className = 'muted';
      meta.textContent = [channel.username || '', channel.peer_id].filter(Boolean).join(' · ');
      info.appendChild(meta);
      row.appendChild(info);

      const actions = document.createElement('div');
      actions.className = 'repost-channel-actions';
      const link = channelLink(channel);
      if (link) {
        const open = document.createElement('a');
        open.className = 'button ghost tiny';
        open.href = link;
        open.target = '_blank';
        open.rel = 'noopener';
        open.textContent = 'Open channel ↗';
        actions.appendChild(open);
      }
      // A real link so it can be shared, bookmarked or opened in a new
      // tab (the page reads ?channel=... and opens this channel's modal).
      const browse = document.createElement('a');
      browse.className = 'button ghost tiny';
      browse.href = `${endpoint('/channels')}?channel=${encodeURIComponent(String(channel.peer_id))}`;
      browse.textContent = 'Browse posts';
      browse.addEventListener('click', (event) => {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
          return;
        }
        event.preventDefault();
        selectSource(channel, false);
      });
      actions.appendChild(browse);
      row.appendChild(actions);

      box.appendChild(row);
    }
  }

  function renderTargets() {
    const sel = $('repostTargets');
    if (!sel) return;
    sel.textContent = '';
    const destinations = channels.filter((c) => String(c.peer_id) !== String(source.peer_id));
    const available = new Set(destinations.map((c) => String(c.peer_id)));
    selectedTargetIds = new Set(Array.from(selectedTargetIds).filter((id) => available.has(id)));
    if (destinations.length === 0) {
      const opt = document.createElement('option');
      opt.textContent = 'No other channels available';
      opt.disabled = true;
      sel.appendChild(opt);
      sel.size = 1;
      return;
    }
    for (const channel of destinations) {
      const opt = document.createElement('option');
      opt.value = String(channel.peer_id);
      opt.textContent = channel.username
        ? `${channel.title || channel.peer_id} (${channel.username})`
        : (channel.title || channel.peer_id);
      opt.selected = selectedTargetIds.has(String(channel.peer_id));
      sel.appendChild(opt);
    }
    // Size the select to exactly fit all options: no inner scrollbar.
    sel.size = destinations.length;
  }

  // The Load more button appears when the modal body is scrolled near
  // the bottom (or when the list is too short to scroll at all), and
  // stays visible while the next older batch is loading.
  function updateLoadMoreVisibility() {
    const btn = $('repostLoadMore');
    if (!btn) return;
    const scroller = document.querySelector('.repost-modal-body');
    let nearBottom = true;
    if (scroller) {
      const gap = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight;
      nearBottom = gap < 160 || scroller.scrollHeight <= scroller.clientHeight + 4;
    }
    const show = hasMore && posts.length > 0 && (loadingMore || nearBottom);
    btn.hidden = !show;
    btn.disabled = loadingMore;
    btn.textContent = loadingMore ? 'Loading older posts…' : 'Load more';
  }

  function renderPosts(list) {
    posts = Array.isArray(list) ? list : [];
    const box = $('repostPosts');
    if (!box) return;
    box.textContent = '';
    if (posts.length === 0) {
      const p = document.createElement('p');
      p.className = 'muted';
      p.textContent = 'No media posts found in the recent history of this channel.';
      box.appendChild(p);
      updateLoadMoreVisibility();
      return;
    }
    for (const post of posts) {
      const label = document.createElement('label');
      label.className = 'repost-post';
      if (selectedPostIds.has(post.message_id)) {
        label.classList.add('is-selected');
      }

      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.value = String(post.message_id);
      checkbox.checked = selectedPostIds.has(post.message_id);
      checkbox.addEventListener('click', (event) => {
        shiftPending = Boolean(shiftPending || event.shiftKey);
      });
      // Clicking the row text activates the wrapped checkbox via the
      // label; remember Shift from that click too (the synthetic
      // checkbox click that follows may not carry it).
      label.addEventListener('click', (event) => {
        shiftPending = Boolean(shiftPending || event.shiftKey);
      });
      checkbox.addEventListener('change', () => {
        const state = checkbox.checked;
        const all = Array.from(box.querySelectorAll('input[type="checkbox"]'));
        const current = all.indexOf(checkbox);
        const applyState = (index, checked) => {
          const target = posts[index];
          if (!target) return;
          if (checked) {
            selectedPostIds.add(target.message_id);
          } else {
            selectedPostIds.delete(target.message_id);
          }
          const cb = all[index];
          if (cb) {
            cb.checked = checked;
            const row = cb.closest('label');
            if (row) row.classList.toggle('is-selected', checked);
          }
        };
        if (current < 0) {
          if (state) {
            selectedPostIds.add(post.message_id);
          } else {
            selectedPostIds.delete(post.message_id);
          }
          label.classList.toggle('is-selected', state);
        } else if (shiftPending && lastCheckedIndex !== null) {
          const from = Math.min(lastCheckedIndex, current);
          const to = Math.max(lastCheckedIndex, current);
          for (let i = from; i <= to; i++) {
            applyState(i, state);
          }
        } else {
          applyState(current, state);
        }
        if (current >= 0) {
          lastCheckedIndex = current;
        }
        shiftPending = false;
        updateSubmit();
      });
      label.appendChild(checkbox);

      if (post.thumb && (post.kind === 'video' || post.kind === 'gif')) {
        const img = document.createElement('img');
        img.className = 'repost-thumb';
        img.alt = '';
        img.loading = 'lazy';
        img.src = `${base}/api/repost/thumb/${encodeURIComponent(String(source.peer_id))}/${post.message_id}`;
        label.appendChild(img);
        label.classList.add('has-thumb');
      }

      const kind = document.createElement('span');
      kind.className = 'kind-pill';
      kind.textContent = post.kind || 'document';
      label.appendChild(kind);

      const link = postLink(post);
      if (link) {
        const open = document.createElement('a');
        open.className = 'ghost tiny repost-post-open';
        open.href = link;
        open.target = '_blank';
        open.rel = 'noopener';
        open.textContent = 'Open post ↗';
        open.addEventListener('click', (e) => e.stopPropagation());
        label.appendChild(open);
      }

      const main = document.createElement('div');
      main.className = 'repost-post-main';
      const name = document.createElement('span');
      name.className = 'repost-post-name';
      name.textContent = post.name || `post #${post.message_id}`;
      name.title = name.textContent;
      main.appendChild(name);
      const meta = document.createElement('span');
      meta.className = 'muted repost-post-meta';
      meta.textContent = [fmtBytes(post.size), fmtDate(post.date), `#${post.message_id}`]
        .filter(Boolean)
        .join(' · ');
      main.appendChild(meta);
      if (post.caption) {
        const caption = document.createElement('div');
        caption.className = 'muted repost-caption';
        caption.textContent = post.caption;
        caption.title = post.caption;
        main.appendChild(caption);
      }
      label.appendChild(main);

      box.appendChild(label);
    }
    updateLoadMoreVisibility();
  }

  function stopPoll() {
    if (pollTimer !== null) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  function setStatus(text) {
    const el = $('repostPostsStatus');
    if (el) el.textContent = text;
  }

  function startPoll(append = false) {
    stopPoll();
    pollTicks = 0;
    const peer = String(source.peer_id);
    pollTimer = setInterval(async () => {
      pollTicks += 1;
      try {
        const data = await api(`/api/repost/browse/${encodeURIComponent(peer)}`);
        const browse = data.browse || null;
        if (browse && browse.status === 'ready') {
          stopPoll();
          loadingMore = false;
          hasMore = Boolean(browse.has_more);
          const scroller = document.querySelector('.repost-modal-body');
          const prevScroll = append && scroller ? scroller.scrollTop : 0;
          renderPosts(browse.posts || []);
          if (append && scroller) {
            // Keep the user's place; the older posts were added below.
            scroller.scrollTop = prevScroll;
          }
          const loadError = browse.error ? ` · last load failed: ${browse.error}` : '';
          setStatus(`Loaded ${posts.length} media post(s)${browse.updated_at ? ` · updated ${fmtDate(browse.updated_at)}` : ''}.${loadError}`);
          updateLoadMoreVisibility();
          updateSubmit();
          return;
        }
        if (browse && browse.status === 'failed') {
          stopPoll();
          loadingMore = false;
          setStatus(`Could not load posts: ${browse.error || 'unknown error'}`);
          toast('Loading posts failed. The worker may be offline — is it running?', true);
          updateLoadMoreVisibility();
          return;
        }
        if (pollTicks > 60) {
          stopPoll();
          loadingMore = false;
          setStatus('Still loading… the worker may be offline. Click “Refresh posts” to try again.');
          updateLoadMoreVisibility();
          return;
        }
        setStatus(append ? 'Loading older posts from Telegram via the worker…' : 'Loading posts from Telegram via the worker…');
      } catch (e) {
        stopPoll();
        loadingMore = false;
        setStatus('');
        toast(e.message, true);
        updateLoadMoreVisibility();
      }
    }, 2000);
  }

  async function requestBrowse(force) {
    const peer = String(source.peer_id);
    if (!force) {
      try {
        const current = await api(`/api/repost/browse/${encodeURIComponent(peer)}`);
        if (current.browse && current.browse.status === 'ready') {
          hasMore = Boolean(current.browse.has_more);
          renderPosts(current.browse.posts || []);
          setStatus(`Loaded ${posts.length} media post(s)${current.browse.updated_at ? ` · updated ${fmtDate(current.browse.updated_at)}` : ''}.`);
          updateSubmit();
          return;
        }
      } catch {
        // Fall through and request a fresh browse.
      }
    }
    setStatus('Loading posts from Telegram via the worker…');
    await api('/api/repost/browse', { method: 'POST', body: { peer_id: peer } });
    startPoll();
  }

  function setUrlChannel(peer) {
    const url = new URL(location.href);
    if (peer) {
      url.searchParams.set('channel', String(peer));
    } else {
      url.searchParams.delete('channel');
    }
    const next = url.pathname + url.search + url.hash;
    const now = location.pathname + location.search + location.hash;
    if (next !== now) {
      history.pushState({ channel: peer ? String(peer) : null }, '', next);
    }
  }

  function channelFromUrl() {
    let peer = null;
    try {
      peer = new URLSearchParams(location.search).get('channel');
    } catch {
      return null;
    }
    if (!peer) return null;
    return channels.find((c) => String(c.peer_id) === String(peer)) || null;
  }

  function openModal() {
    const modal = $('repostModal');
    if (!modal || !modal.hidden) return;
    modal.hidden = false;
    document.body.style.overflow = 'hidden';
  }

  function closeModal() {
    const modal = $('repostModal');
    if (!modal || modal.hidden) return;
    modal.hidden = true;
    document.body.style.overflow = '';
    setUrlChannel(null);
  }

  async function selectSource(channel, force, openAfter = true) {
    source = channel;
    selectedPostIds.clear();
    hasMore = false;
    loadingMore = false;
    shiftPending = false;
    lastCheckedIndex = null;
    stopPoll();
    const title = $('repostSourceTitle');
    if (title) title.textContent = channel.title || 'Posts';
    const meta = $('repostSourceMeta');
    if (meta) meta.textContent = [channel.username || '', channel.peer_id].filter(Boolean).join(' · ');
    renderTargets();
    renderPosts([]);
    updateSubmit();
    if (openAfter) {
      openModal();
      setUrlChannel(channel.peer_id);
    }
    try {
      await requestBrowse(force);
    } catch (e) {
      setStatus('');
      toast(e.message, true);
    }
  }

  async function loadChannels() {
    try {
      const data = await api('/api/repost/channels');
      channels = data.channels || [];
      renderChannels();
      const initial = channelFromUrl();
      if (initial) selectSource(initial, false, true);
    } catch (e) {
      toast(e.message, true);
    }
  }

  function bind() {
    if ($('repostClose')) {
      $('repostClose').addEventListener('click', closeModal);
    }
    const backdrop = $('repostModal');
    if (backdrop) {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModal();
      });
    }
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') closeModal();
    });
    window.addEventListener('popstate', () => {
      const channel = channelFromUrl();
      if (channel) {
        if (!source || String(source.peer_id) !== String(channel.peer_id)) {
          selectSource(channel, false, true);
        }
        openModal();
      } else {
        const modal = $('repostModal');
        if (modal) modal.hidden = true;
        document.body.style.overflow = '';
      }
    });
    if ($('repostTargets')) {
      $('repostTargets').addEventListener('change', () => {
        selectedTargetIds = new Set(selectedTargets());
        updateSubmit();
      });
    }
    if ($('repostRefresh')) {
      $('repostRefresh').addEventListener('click', () => {
        if (source) selectSource(source, true);
      });
    }
    const modalBody = document.querySelector('.repost-modal-body');
    if (modalBody) {
      modalBody.addEventListener('scroll', () => updateLoadMoreVisibility(), { passive: true });
    }
    if ($('repostLoadMore')) {
      $('repostLoadMore').addEventListener('click', async () => {
        if (!source || loadingMore || !hasMore) return;
        loadingMore = true;
        updateLoadMoreVisibility();
        setStatus('Loading older posts from Telegram via the worker…');
        try {
          await api('/api/repost/browse/more', {
            method: 'POST',
            body: { peer_id: String(source.peer_id) },
          });
          startPoll(true);
        } catch (e) {
          loadingMore = false;
          updateLoadMoreVisibility();
          toast(e.message, true);
        }
      });
    }
    if ($('repostSelectAll')) {
      $('repostSelectAll').addEventListener('click', () => {
        posts.forEach((post) => selectedPostIds.add(post.message_id));
        renderPosts(posts);
        updateSubmit();
      });
    }
    if ($('repostSelectNone')) {
      $('repostSelectNone').addEventListener('click', () => {
        selectedPostIds.clear();
        renderPosts(posts);
        updateSubmit();
      });
    }
    if ($('repostReupload')) {
      $('repostReupload').addEventListener('click', async () => {
        if (!source || selectedPostIds.size === 0) return;
        const btn = $('repostReupload');
        btn.disabled = true;
        try {
          const data = await api('/api/repost/reupload', {
            method: 'POST',
            body: {
              source_peer: String(source.peer_id),
              message_ids: Array.from(selectedPostIds),
            },
          });
          closeModal();
          const count = data.count || selectedPostIds.size;
          toast(count === 1
            ? `Re-upload queued as job #${data.id} — watch it on the dashboard.`
            : `${count} re-upload jobs queued — watch them on the dashboard.`);
          window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (e) {
          toast(e.message, true);
        } finally {
          updateSubmit();
        }
      });
    }
    if ($('repostSubmit')) {
      $('repostSubmit').addEventListener('click', async () => {
        if (!source || selectedPostIds.size === 0) return;
        const btn = $('repostSubmit');
        btn.disabled = true;
        try {
          const data = await api('/api/repost', {
            method: 'POST',
            body: {
              source_peer: String(source.peer_id),
              message_ids: Array.from(selectedPostIds),
              targets: selectedTargets(),
              keep_caption: ($('repostKeepCaption') || {}).checked !== false,
            },
          });
          const count = data.count || selectedPostIds.size;
          closeModal();
          toast(count === 1
            ? `Re-post queued as job #${data.id} — watch it on the dashboard.`
            : `${count} re-post jobs queued — watch them on the dashboard.`);
          window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (e) {
          toast(e.message, true);
        } finally {
          updateSubmit();
        }
      });
    }
  }

  bind();
  loadChannels();
})();
