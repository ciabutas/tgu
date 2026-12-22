(() => {
  'use strict';

  const body = document.body;
  const base = (body.dataset.base || '').replace(/\/$/, '');
  const csrf = body.dataset.csrf || '';
  const maxFileBytes = Number(body.dataset.maxFileBytes || 0);
  const splitLarge = body.dataset.splitLarge === 'true';
  const videoNameRe = /\.(mp4|m4v|mov|mkv|webm|avi|ogv|flv|wmv|ts|m2ts|3gp|mpg|mpeg)$/i;
  const isVideoFile = (file) => String(file.type || '').toLowerCase().startsWith('video/') || videoNameRe.test(file.name || '');
  const defaultTarget = body.dataset.defaultTarget || '';
  let selectedFiles = [];
  let knownTargets = [];
  let uploading = false;
  let refreshTimer = null;
  let jobsOffset = 0;
  let jobsLimit = 50;
  let jobsStatus = '';

  const $ = (id) => document.getElementById(id);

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

  const endpoint = (path) => `${base}${path}`;

  async function api(path, options = {}) {
    const opts = Object.assign({ credentials: 'same-origin' }, options);
    const headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
    const body = opts.body;
    if (body !== undefined && body !== null && !(body instanceof Blob) && !(body instanceof FormData)) {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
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
    if (res.status === 413) {
      const raw = data && typeof data.error === 'string' ? data.error : '';
      const message = raw && !raw.includes('<') ? raw : 'File exceeds the configured maximum upload size';
      toast(message, true);
      throw new Error(message);
    }
    if (!res.ok) throw new Error((data && data.error) || res.statusText || 'Request failed');
    return data;
  }

  // Per-job download staging: POST queues the file on the worker, then
  // we poll until it is ready and trigger the browser download once.
  const downloadPolls = new Map();
  const triggeredDownloads = new Set();

  function triggerDownload(id, name) {
    const a = document.createElement('a');
    a.href = endpoint(`/api/jobs/${id}/download/file`);
    if (name) a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }

  function pollDownload(id, name) {
    if (downloadPolls.has(id)) return;
    let ticks = 0;
    const timer = setInterval(async () => {
      ticks += 1;
      try {
        const data = await api(`/api/jobs/${id}/download`);
        const download = data.download || null;
        if (download && download.status === 'ready') {
          clearInterval(timer);
          downloadPolls.delete(id);
          if (!triggeredDownloads.has(id)) {
            triggeredDownloads.add(id);
            triggerDownload(id, name || download.file_name || '');
            toast('Download started');
            setTimeout(refresh, 1500);
          }
          return;
        }
        if (!download || download.status === 'failed' || ticks > 300) {
          clearInterval(timer);
          downloadPolls.delete(id);
          if (download && download.status === 'failed') {
            toast(`Download failed for #${id}: ${download.error || 'unknown error'}`, true);
          } else if (ticks > 300) {
            toast(`Download for #${id} is taking too long. It will keep preparing on the worker; click download again later.`, true);
          }
          await refresh();
          return;
        }
        await refresh();
      } catch (e) {
        clearInterval(timer);
        downloadPolls.delete(id);
        toast(e.message, true);
      }
    }, 2000);
    downloadPolls.set(id, timer);
  }

  async function startDownload(id, name, btn) {
    triggeredDownloads.delete(id);
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'preparing…';
    }
    try {
      const data = await api(`/api/jobs/${id}/download`, { method: 'POST' });
      const download = data.download || null;
      if (download && download.status === 'ready') {
        triggeredDownloads.add(id);
        triggerDownload(id, name || download.file_name || '');
        toast('Download started');
        setTimeout(refresh, 1500);
        return;
      }
      if (data.daemon_alive === false) {
        toast('Worker is offline — download queued and will start when it is back.', true);
      } else {
        toast(`Preparing download for #${id}…`);
      }
      pollDownload(id, name);
      await refresh();
    } catch (e) {
      toast(e.message, true);
      await refresh();
    }
  }

  const statusClass = (status) => {
    switch (status) {
      case 'done': return 'badge badge-done';
      case 'failed': return 'badge badge-failed';
      case 'canceled': return 'badge badge-canceled';
      case 'uploading': return 'badge badge-uploading';
      case 'downloading': return 'badge badge-downloading';
      case 'probing':
      case 'starting': return 'badge badge-probing';
      default: return 'badge badge-queued';
    }
  };

  const timeAgo = (ts) => {
    if (!ts) return '';
    const s = Math.max(0, Math.floor(Date.now() / 1000 - ts));
    if (s < 60) return `${s}s ago`;
    if (s < 3600) return `${Math.floor(s / 60)}m ago`;
    if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
    return `${Math.floor(s / 86400)}d ago`;
  };

  function targetDisplayName(item) {
    const target = knownTargets.find((candidate) => candidate.peer_id === item
      || (candidate.username && candidate.username.toLowerCase() === item.toLowerCase()));
    return target ? target.title : item;
  }

  function targetLabel(value) {
    return splitTargets(value).map(targetDisplayName).join(', ');
  }

  function renderJobs(jobs) {
    const tbody = $('jobsBody');
    if (!tbody) return;
    tbody.textContent = '';
    if (!jobs || jobs.length === 0) {
      const tr = document.createElement('tr');
      tr.className = 'jobs-empty';
      const td = document.createElement('td');
      td.colSpan = 7;
      td.className = 'muted';
      td.textContent = jobsOffset > 0 ? 'No jobs on this page.' : 'No jobs yet.';
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }

    for (const job of jobs) {
      const tr = document.createElement('tr');

      const idTd = document.createElement('td');
      idTd.className = 'job-id';
      idTd.textContent = `#${job.id}`;
      tr.appendChild(idTd);

      const statusTd = document.createElement('td');
      statusTd.className = 'job-status';
      const badge = document.createElement('span');
      badge.className = statusClass(job.status);
      badge.textContent = job.status;
      statusTd.appendChild(badge);
      tr.appendChild(statusTd);

      const fileTd = document.createElement('td');
      fileTd.className = 'file-cell job-file';
      const name = document.createElement('div');
      name.textContent = job.file_name || job.source_type;
      fileTd.appendChild(name);
      if (job.file_size) {
        const size = document.createElement('small');
        size.className = 'muted';
        size.textContent = fmtBytes(job.file_size);
        fileTd.appendChild(size);
      }
      tr.appendChild(fileTd);

      const targetTd = document.createElement('td');
      targetTd.className = 'job-target';
      targetTd.dataset.label = 'Target';
      const rawTargets = splitTargets(job.target || defaultTarget);
      if (rawTargets.length === 0) {
        targetTd.textContent = '—';
      } else {
        rawTargets.forEach((item, index) => {
          if (index > 0) targetTd.appendChild(document.createTextNode(', '));
          const target = knownTargets.find((candidate) => candidate.peer_id === item
            || (candidate.username && candidate.username.toLowerCase() === item.toLowerCase()));
          const name = target ? target.title : item;
          const peerId = target ? String(target.peer_id) : (/^-?\d+$/.test(item) ? item : null);
          if (peerId) {
            const link = document.createElement('a');
            link.href = endpoint('/channels') + '?channel=' + encodeURIComponent(peerId);
            link.textContent = name || peerId;
            link.title = 'Open channel posts';
            targetTd.appendChild(link);
          } else {
            targetTd.appendChild(document.createTextNode(name || '—'));
          }
        });
      }
      tr.appendChild(targetTd);

      const progTd = document.createElement('td');
      progTd.className = 'job-progress';
      progTd.dataset.label = 'Progress';
      const bar = document.createElement('div');
      bar.className = 'mini-progress';
      const fill = document.createElement('div');
      fill.style.width = `${Math.max(0, Math.min(100, Number(job.progress) || 0))}%`;
      bar.appendChild(fill);
      progTd.appendChild(bar);
      const pct = document.createElement('small');
      pct.className = 'muted';
      pct.textContent = `${(Number(job.progress) || 0).toFixed(1)}%`;
      progTd.appendChild(pct);
      tr.appendChild(progTd);

      const resultTd = document.createElement('td');
      resultTd.className = 'result-cell job-result';
      if (job.file_id) {
        const code = document.createElement('code');
        code.textContent = String(job.file_id).slice(0, 26) + '…';
        code.title = job.file_id;
        resultTd.appendChild(code);
        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'ghost tiny';
        copy.textContent = 'copy';
        copy.addEventListener('click', async () => {
          try {
            await navigator.clipboard.writeText(job.file_id);
            toast('file_id copied');
          } catch {
            toast(job.file_id, false);
          }
        });
        resultTd.appendChild(copy);
        const dl = document.createElement('button');
        dl.type = 'button';
        dl.className = 'ghost tiny job-download';
        if (job.download_state === 'queued' || job.download_state === 'downloading') {
          dl.textContent = 'preparing…';
          dl.disabled = true;
        } else {
          dl.textContent = 'download';
          if (job.download_state === 'failed') dl.title = 'Retry download';
          dl.addEventListener('click', () => startDownload(job.id, job.file_name || '', dl));
        }
        resultTd.appendChild(dl);
      } else if (job.error) {
        const err = document.createElement('span');
        err.className = 'error-text';
        err.textContent = job.error.slice(0, 160);
        err.title = job.error;
        resultTd.appendChild(err);
      } else {
        resultTd.textContent = job.finished_at ? timeAgo(job.finished_at) : '';
      }
      if (job.note) {
        const note = document.createElement('div');
        note.className = 'muted';
        note.style.marginTop = '0.15rem';
        note.textContent = job.note;
        note.title = job.note;
        resultTd.appendChild(note);
      }
      if (resultTd.textContent.trim() !== '') resultTd.dataset.label = 'Result';
      tr.appendChild(resultTd);

      const actionsTd = document.createElement('td');
      actionsTd.className = 'actions job-actions';
      if (['queued', 'starting', 'downloading', 'probing', 'uploading'].includes(job.status)) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ghost tiny';
        btn.textContent = 'cancel';
        btn.dataset.action = 'cancel';
        btn.dataset.id = job.id;
        actionsTd.appendChild(btn);

        const hard = document.createElement('button');
        hard.type = 'button';
        hard.className = 'ghost tiny';
        hard.textContent = 'force cancel';
        hard.dataset.action = 'force-cancel';
        hard.dataset.id = job.id;
        hard.title = 'Marks as canceled immediately (useful if a worker is stuck)';
        actionsTd.appendChild(hard);
      } else if (job.status === 'failed' || job.status === 'canceled' || job.status === 'done') {
        if (job.status === 'failed' || job.status === 'canceled') {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'ghost tiny';
          btn.textContent = 'retry';
          btn.dataset.action = 'retry';
          btn.dataset.id = job.id;
          actionsTd.appendChild(btn);
        }
        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'ghost tiny danger';
        del.textContent = 'delete';
        del.dataset.action = 'delete';
        del.dataset.id = job.id;
        actionsTd.appendChild(del);
      }
      // Safety: allow deleting stuck active rows too via force delete action in menu? keep simple.
      if (['starting', 'downloading', 'probing', 'uploading'].includes(job.status)) {
        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'ghost tiny danger';
        del.textContent = 'delete';
        del.dataset.action = 'force-delete';
        del.dataset.id = job.id;
        del.title = 'Force-cancel and delete this stuck job';
        actionsTd.appendChild(del);
      }
      tr.appendChild(actionsTd);
      tbody.appendChild(tr);
    }
  }

  function updateStats(stats, daemon) {
    const q = (stats.queued || 0) + (stats.starting || 0);
    if ($('statQueued')) $('statQueued').textContent = q;
    if ($('statDownloading')) $('statDownloading').textContent = stats.downloading || 0;
    if ($('statUploading')) $('statUploading').textContent = stats.uploading || 0;
    if ($('statDone')) $('statDone').textContent = stats.done || 0;
    if ($('statFailed')) $('statFailed').textContent = (stats.failed || 0) + (stats.canceled || 0);

    const el = $('daemonStatus');
    if (!el) return;
    if (daemon && daemon.alive) {
      el.className = 'pill pill-ok';
      el.textContent = 'daemon online';
    } else {
      el.className = 'pill pill-bad';
      el.textContent = daemon && daemon.age !== null ? `daemon offline (${daemon.age}s)` : 'daemon offline';
    }
  }

  function renderJobsPaging(paging) {
    const info = $('jobsPageInfo');
    const prev = $('jobsPrevBtn');
    const next = $('jobsNextBtn');
    const total = paging && Number.isFinite(Number(paging.total)) ? Number(paging.total) : null;
    const offset = paging ? Number(paging.offset || 0) : jobsOffset;
    const limit = paging ? Number(paging.limit || jobsLimit) : jobsLimit;
    const count = $('jobsBody') ? $('jobsBody').querySelectorAll('tr:not(.jobs-empty)').length : 0;
    if (info) {
      if (total === null) {
        info.textContent = '';
      } else if (total === 0) {
        info.textContent = 'No jobs';
      } else {
        const from = Math.min(total, offset + 1);
        const to = Math.min(total, offset + count);
        info.textContent = `${from}-${to} of ${total}`;
      }
    }
    if (prev) prev.disabled = !paging || paging.prev_offset === null || paging.prev_offset === undefined;
    if (next) next.disabled = !paging || paging.next_offset === null || paging.next_offset === undefined;
  }

  async function refresh() {
    try {
      const health = await api('/api/stats');
      const qs = new URLSearchParams();
      qs.set('limit', String(jobsLimit));
      qs.set('offset', String(jobsOffset));
      if (jobsStatus) qs.set('status', jobsStatus);
      const data = await api('/api/jobs?' + qs.toString());
      updateStats(data.stats || health.stats || {}, health.daemon);
      renderJobs(data.jobs || []);
      renderJobsPaging(data.paging || null);
    } catch (e) {
      if (!uploading) toast(e.message, true);
    }
  }

  const splitTargets = (value) => String(value || '')
    .split(/[\s,;]+/)
    .map((item) => item.trim())
    .filter(Boolean);

  function selectedTarget() {
    const picked = [];
    const picker = $('targetSelect');
    if (picker) {
      for (const option of picker.selectedOptions) picked.push(option.value);
    }
    const input = $('targetInput');
    const typed = input ? splitTargets(input.value) : [];
    const merged = [...picked, ...typed];
    if (merged.length === 0) return defaultTarget;
    return [...new Set(merged)].join(', ');
  }

  async function loadTargets() {
    const picker = $('targetSelect');
    const empty = $('targetEmpty');
    if (!picker) return;
    try {
      const data = await api('/api/targets');
      const targets = data.targets || [];
      knownTargets = targets;
      if (targets.length === 0) {
        picker.textContent = '';
        picker.hidden = true;
        if (empty) empty.hidden = false;
        return;
      }
      const defaults = splitTargets(data.default_target || defaultTarget);
      let stored = [];
      try {
        stored = JSON.parse(localStorage.getItem('tgapp_targets') || '[]');
      } catch {
        stored = [];
      }
      const selected = Array.isArray(stored) && stored.length > 0 ? stored : defaults;
      const input = $('targetInput');
      if (input && splitTargets(input.value).every((value) => defaults.includes(value))) {
        input.value = '';
      }
      picker.textContent = '';
      for (const target of targets) {
        const option = document.createElement('option');
        option.value = target.peer_id;
        option.textContent = target.title || target.peer_id;
        if (target.username) option.textContent += ` (${target.username})`;
        option.selected = selected.includes(target.peer_id)
          || (target.username && selected.includes(target.username));
        picker.appendChild(option);
      }
      if (!picker.dataset.bound) {
        picker.addEventListener('change', () => {
          const picked = [...picker.selectedOptions].map((option) => option.value);
          if (picked.length > 0) {
            localStorage.setItem('tgapp_targets', JSON.stringify(picked));
          } else {
            localStorage.removeItem('tgapp_targets');
          }
        });
        picker.dataset.bound = '1';
      }
      picker.hidden = false;
      if (empty) empty.hidden = true;
      await refresh();
    } catch {
      picker.textContent = '';
      picker.hidden = true;
    }
  }

  function setSelectedFiles(files) {
    if (uploading) {
      toast('Upload in progress; wait for it to finish before selecting new files', true);
      return;
    }
    selectedFiles = Array.from(files || []).filter(Boolean);
    const label = $('fileLabel');
    if (label) {
      if (selectedFiles.length === 0) {
        label.textContent = 'Choose videos or documents, or drop them here';
      } else if (selectedFiles.length === 1) {
        const file = selectedFiles[0];
        label.textContent = `${file.name} · ${fmtBytes(file.size)}`;
      } else {
        const total = selectedFiles.reduce((sum, file) => sum + (Number(file.size) || 0), 0);
        label.textContent = `${selectedFiles.length} files selected · ${fmtBytes(total)}`;
      }
    }
    const tooLarge = maxFileBytes ? selectedFiles.find((file) => file.size > maxFileBytes) : null;
    if (tooLarge) {
      if (splitLarge && isVideoFile(tooLarge)) {
        toast(`"${tooLarge.name}" exceeds ${fmtBytes(maxFileBytes)}; it will be split into smaller parts`);
      } else {
        toast(`"${tooLarge.name}" is larger than the ${fmtBytes(maxFileBytes)} limit`, true);
      }
    }
  }

  async function uploadOne(file, index, total, target) {
    const wrap = $('uploadProgress');
    const bar = $('uploadBar');
    const text = $('uploadText');
    if (wrap) wrap.hidden = false;
    const prefix = total > 1 ? `[${index + 1}/${total}] ${file.name} · ` : '';
    const setProgress = (done, totalBytes, suffix = '') => {
      const pct = totalBytes > 0 ? (done / totalBytes) * 100 : 0;
      if (bar) bar.style.width = `${pct.toFixed(2)}%`;
      if (text) text.textContent = `${prefix}${pct.toFixed(1)}% · ${fmtBytes(done)} / ${fmtBytes(totalBytes)}${suffix}`;
    };
    setProgress(0, file.size);

    let uploadId = null;
    try {
      const init = await api('/api/uploads', {
        method: 'POST',
        body: {
          name: file.name,
          size: file.size,
          mime: file.type || '',
          target,
          caption: ($('captionInput') || {}).value || '',
          kind: ($('kindInput') || {}).value || 'auto',
        },
      });
      uploadId = init.upload_id;
      const chunkSize = Number(init.chunk_size);
      const chunks = Number(init.chunks);
      let uploaded = 0;

      for (let i = 0; i < chunks; i++) {
        const start = i * chunkSize;
        const end = Math.min(file.size, start + chunkSize);
        const blob = file.slice(start, end);
        await api(`/api/uploads/${uploadId}/${i}`, {
          method: 'PUT',
          headers: { 'Content-Type': 'application/octet-stream' },
          body: blob,
        });
        uploaded += blob.size;
        setProgress(uploaded, file.size, ` · chunk ${i + 1}/${chunks}`);
      }

      const done = await api(`/api/uploads/${uploadId}/complete`, { method: 'POST' });
      return { ok: true, id: done.id, name: file.name };
    } catch (e) {
      if (uploadId) {
        try { await api(`/api/uploads/${uploadId}`, { method: 'DELETE' }); } catch { /* ignore */ }
      }
      return { ok: false, name: file.name, error: e.message || String(e) };
    }
  }

  async function uploadSelectedFiles() {
    if (uploading) return;
    const files = selectedFiles.length > 0 ? selectedFiles : Array.from((($('fileInput') || {}).files) || []);
    if (files.length === 0) { toast('Choose files first', true); return; }
    const tooLarge = maxFileBytes
      ? files.find((file) => file.size > maxFileBytes && !(splitLarge && isVideoFile(file)))
      : null;
    if (tooLarge) {
      toast(`"${tooLarge.name}" exceeds the ${fmtBytes(maxFileBytes)} limit`, true);
      return;
    }
    const target = selectedTarget();
    if (!target) { toast('Set a target first', true); return; }

    uploading = true;
    const submit = $('fileSubmit');
    if (submit) submit.disabled = true;
    const wrap = $('uploadProgress');
    const bar = $('uploadBar');
    const text = $('uploadText');
    if (wrap) wrap.hidden = false;
    if (bar) bar.style.width = '0%';
    if (text) text.textContent = `Starting upload of ${files.length} file(s)...`;

    const results = [];
    try {
      for (let i = 0; i < files.length; i++) {
        const result = await uploadOne(files[i], i, files.length, target);
        results.push(result);
        if (result.ok) {
          toast(`Queued ${i + 1}/${files.length}: #${result.id}${files.length === 1 ? '' : ` (${result.name})`}`);
        } else {
          toast(`Failed ${i + 1}/${files.length}: ${result.name} — ${result.error}`, true);
        }
        await refresh();
      }
    } finally {
      uploading = false;
      if (submit) submit.disabled = false;
      const okCount = results.filter((r) => r.ok).length;
      const failCount = results.length - okCount;
      if (text) {
        text.textContent = failCount > 0
          ? `Finished: ${okCount} queued, ${failCount} failed.`
          : `Finished: ${okCount} file(s) queued.`;
      }
      if (failCount === 0) {
        setSelectedFiles([]);
        if ($('fileInput')) $('fileInput').value = '';
        if ($('captionInput')) $('captionInput').value = '';
      }
      setTimeout(() => { if (wrap && !uploading) wrap.hidden = true; }, 3500);
    }
  }

  function bind() {
    const storedTarget = localStorage.getItem('tgapp_target');
    if (storedTarget && $('targetInput')) $('targetInput').value = storedTarget;
    if ($('targetInput')) {
      $('targetInput').addEventListener('change', (e) => {
        localStorage.setItem('tgapp_target', e.target.value.trim());
      });
    }

    if ($('dropzone')) {
      const dz = $('dropzone');
      ['dragenter', 'dragover'].forEach((ev) => dz.addEventListener(ev, (e) => {
        e.preventDefault();
        dz.classList.add('dragging');
      }));
      ['dragleave', 'drop'].forEach((ev) => dz.addEventListener(ev, (e) => {
        e.preventDefault();
        dz.classList.remove('dragging');
      }));
      dz.addEventListener('drop', (e) => {
        const files = e.dataTransfer && e.dataTransfer.files ? Array.from(e.dataTransfer.files) : [];
        if (files.length > 0) setSelectedFiles(files);
      });
    }

    if ($('fileInput')) {
      $('fileInput').addEventListener('change', (e) => setSelectedFiles(e.target.files || []));
    }

    if ($('fileForm')) {
      $('fileForm').addEventListener('submit', (e) => {
        e.preventDefault();
        uploadSelectedFiles();
      });
    }

    if ($('urlForm')) {
      $('urlForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const url = ($('urlInput') || {}).value.trim();
        if (!url) return;
        const target = selectedTarget();
        if (!target) { toast('Set a target first', true); return; }
        const btn = e.target.querySelector('button[type=submit]');
        if (btn) btn.disabled = true;
        try {
          const data = await api('/api/jobs', {
            method: 'POST',
            body: {
              url,
              type: ($('urlType') || {}).value || 'auto',
              kind: ($('urlKind') || {}).value || 'auto',
              target,
              caption: ($('urlCaption') || {}).value || '',
            },
          });
          toast(`Queued job #${data.id}`);
          if ($('urlInput')) $('urlInput').value = '';
          await refresh();
        } catch (err) {
          toast(err.message, true);
        } finally {
          if (btn) btn.disabled = false;
        }
      });
    }

    if ($('jobsBody')) {
      $('jobsBody').addEventListener('click', async (e) => {
        const btn = e.target.closest('button[data-action]');
        if (!btn) return;
        const id = btn.dataset.id;
        const action = btn.dataset.action;
        btn.disabled = true;
        try {
          if (action === 'cancel') {
            await api(`/api/jobs/${id}/cancel`, { method: 'POST', body: {} });
            toast(`Job #${id} canceled`);
          } else if (action === 'force-cancel') {
            await api(`/api/jobs/${id}/cancel`, { method: 'POST', body: { force: true } });
            toast(`Job #${id} force-canceled`);
          } else if (action === 'retry') {
            await api(`/api/jobs/${id}/retry`, { method: 'POST' });
            toast(`Job #${id} queued again`);
          } else if (action === 'delete') {
            if (!confirm(`Delete job #${id}? This removes it from the list.`)) return;
            await api(`/api/jobs/${id}`, { method: 'DELETE', body: {} });
            toast(`Job #${id} deleted`);
          } else if (action === 'force-delete') {
            if (!confirm(`Force delete job #${id}? This will mark it canceled and remove it from the list.`)) return;
            await api(`/api/jobs/${id}`, { method: 'DELETE', body: { force: true } });
            toast(`Job #${id} deleted`);
          }
          await refresh();
        } catch (err) {
          toast(err.message, true);
        } finally {
          btn.disabled = false;
        }
      });
    }

    if ($('refreshBtn')) {
      $('refreshBtn').addEventListener('click', refresh);
    }

    if ($('jobsPrevBtn')) {
      $('jobsPrevBtn').addEventListener('click', async () => {
        jobsOffset = Math.max(0, jobsOffset - jobsLimit);
        await refresh();
      });
    }
    if ($('jobsNextBtn')) {
      $('jobsNextBtn').addEventListener('click', async () => {
        jobsOffset = jobsOffset + jobsLimit;
        await refresh();
      });
    }
    if ($('jobsStatusFilter')) {
      $('jobsStatusFilter').addEventListener('change', async (e) => {
        jobsStatus = e.target.value || '';
        jobsOffset = 0;
        await refresh();
      });
    }
    if ($('jobsClearBtn')) {
      $('jobsClearBtn').addEventListener('click', async () => {
        const status = jobsStatus || '';
        const label = status ? `${status} jobs` : 'finished jobs (done/failed/canceled)';
        if (!confirm(`Delete ${label} from the list? This cannot be undone.`)) return;
        const btn = $('jobsClearBtn');
        if (btn) btn.disabled = true;
        try {
          const body = status ? { status, scope: 'status' } : { scope: 'terminal' };
          const data = await api('/api/jobs', { method: 'DELETE', body });
          toast(`Deleted ${data.deleted || 0} job(s)`);
          jobsOffset = 0;
          await refresh();
        } catch (err) {
          toast(err.message, true);
        } finally {
          if (btn) btn.disabled = false;
        }
      });
    }
  }

  bind();
  loadTargets();
  refresh();
  refreshTimer = setInterval(() => { if (!uploading) refresh(); }, 3000);
})();
