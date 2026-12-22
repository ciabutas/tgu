(() => {
  const base = (document.body.dataset.base || '').replace(/\/$/, '');
  const $ = (id) => document.getElementById(id);
  let timer = null;
  async function api(path, options = {}) {
    const opts = Object.assign({ credentials: 'same-origin' }, options);
    const headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
    const body = opts.body;
    if (body !== undefined && body !== null && !(body instanceof FormData) && !(body instanceof Blob)) {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    if ((opts.method || 'GET').toUpperCase() !== 'GET') {
      const csrf = document.body.dataset.csrf || '';
      if (csrf) headers['X-CSRF-Token'] = csrf;
    }
    opts.headers = headers;
    const res = await fetch(base + path, opts);
    const text = await res.text();
    let data = null;
    try { data = text ? JSON.parse(text) : null; } catch { data = { error: text }; }
    if (!res.ok) throw new Error((data && data.error) || ('HTTP ' + res.status));
    return data;
  }
  function fmtBytes(n){ n=Number(n)||0; if(n<1024) return n+' B'; const u=['KiB','MiB','GiB']; let v=n; for(const x of u){v/=1024; if(v<1024) return (v>=100?v.toFixed(0):v.toFixed(1))+' '+x;} return v.toFixed(1)+' TiB'; }
  async function loadFiles(selected) {
    const data = await api('/api/logs?file=' + encodeURIComponent(selected || $('logFile').value || 'worker') + '&lines=1');
    const sel = $('logFile');
    const prev = selected || sel.value || 'worker';
    sel.textContent = '';
    for (const f of (data.files || [])) {
      const opt = document.createElement('option');
      opt.value = f.name;
      opt.textContent = f.name + (f.exists ? ' ('+fmtBytes(f.size)+')' : ' (missing)');
      sel.appendChild(opt);
    }
    sel.value = Array.from(sel.options).some(o => o.value === prev) ? prev : (sel.options[0] ? sel.options[0].value : 'worker');
  }
  async function refresh() {
    const file = $('logFile').value || 'worker';
    const lines = $('logLines').value || '200';
    const q = $('logQuery').value || '';
    const data = await api('/api/logs?file=' + encodeURIComponent(file) + '&lines=' + encodeURIComponent(lines) + '&q=' + encodeURIComponent(q));
    const out = $('logOutput');
    const atBottom = (out.scrollTop + out.clientHeight) >= (out.scrollHeight - 40);
    out.textContent = data.content || '(empty / no matching lines)';
    const meta = (data.files || []).find(f => f.name === data.file);
    const mtime = meta && meta.mtime ? new Date(meta.mtime * 1000).toLocaleString() : 'n/a';
    const selMeta = data.selected || meta;
    const extra = selMeta && !selMeta.readable && selMeta.exists ? ' · not readable by web process' : '';
    const missing = selMeta && !selMeta.exists ? ' · file missing' : '';
    $('logMeta').textContent = 'Dir: ' + (data.log_dir || '') + ' · File: ' + data.file + (meta ? ' ('+meta.path+')' : '') + ' · size: ' + (meta ? fmtBytes(meta.size) : '0 B') + ' · mtime: ' + mtime + ' · lines: ' + data.lines + (data.query ? ' · filter: '+data.query : '') + missing + extra;
    if (atBottom) out.scrollTop = out.scrollHeight;
  }
  async function boot() {
    await loadFiles('worker');
    await refresh();
  }
  $('logRefresh').addEventListener('click', () => refresh().catch(e => { $('logOutput').textContent = String(e); }));
  $('logFile').addEventListener('change', () => refresh().catch(e => { $('logOutput').textContent = String(e); }));
  $('logLines').addEventListener('change', () => refresh().catch(e => { $('logOutput').textContent = String(e); }));
  $('logQuery').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); refresh().catch(err => { $('logOutput').textContent = String(err); }); } });
  $('logBottom').addEventListener('click', () => { const out=$('logOutput'); out.scrollTop = out.scrollHeight; });
  $('logAuto').addEventListener('click', () => {
    if (timer) { clearInterval(timer); timer = null; $('logAuto').textContent = 'Auto: off'; return; }
    $('logAuto').textContent = 'Auto: on';
    timer = setInterval(() => { refresh().catch(() => {}); }, 3000);
  });
  $('logClear').addEventListener('click', async () => {
    const file = $('logFile').value || 'worker';
    if (!confirm(`Clear log "${file}"? This truncates the file.`)) return;
    const btn = $('logClear');
    btn.disabled = true;
    try {
      await api('/api/logs/clear', { method: 'POST', body: { file } });
      await refresh();
    } catch (e) {
      $('logOutput').textContent = String(e);
    } finally {
      btn.disabled = false;
    }
  });
  boot().catch(e => { $('logOutput').textContent = String(e); });
})();
