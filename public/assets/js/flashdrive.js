document.addEventListener('DOMContentLoaded', () => {
  const panel = document.querySelector('[data-flashdrive-panel]');
  if (!panel) return;

  const statusNode = panel.querySelector('[data-flashdrive-status]');
  const badge = panel.querySelector('[data-flashdrive-badge]');
  const resultBox = panel.querySelector('[data-import-result]');
  const scanBtn = panel.querySelector('[data-flashdrive-scan]');
  const form = panel.querySelector('[data-import-form]');
  const fileInput = panel.querySelector('[data-import-file]');
  const POLL_MS = 4000;
  let polling = false;
  let uploading = false;
  let reloading = false;
  let timer = null;

  const setBadge = (text, cls) => {
    if (!badge) return;
    badge.textContent = text;
    badge.className = 'status ' + cls;
  };
  const setStatus = (text, isError = false) => {
    if (!statusNode) return;
    statusNode.textContent = text;
    statusNode.style.color = isError ? '#b42318' : '';
  };

  async function call(action, { force = false, body = null } = {}) {
    const options = { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: {} };
    if (body instanceof FormData) {
      options.body = body;
    } else {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify({ force: !!force });
    }
    const response = await fetch('/api/index.php?action=' + encodeURIComponent(action), options);
    const raw = await response.text();
    let data = null;
    try { data = JSON.parse(raw); } catch (_) {}
    if (!response.ok || !data || !data.success) {
      const error = new Error((data && data.message) || `Request failed (HTTP ${response.status}).`);
      error.status = response.status;
      throw error;
    }
    return data;
  }

  function renderResult(data) {
    const res = data && data.result;
    if (!res || !resultBox) return;
    resultBox.hidden = false;
    resultBox.textContent = '';

    const title = document.createElement('strong');
    const when = data.imported_at ? new Date(data.imported_at) : null;
    const whenText = when && !Number.isNaN(when.getTime()) ? ' · ' + when.toLocaleString() : '';
    const driveText = !data.skipped && data.drive ? ' from ' + data.drive : '';
    title.textContent = (data.skipped === false ? 'Imported library from ' : 'Loaded library from ') + (data.file || 'Excel file') + driveText + whenText;
    resultBox.appendChild(title);

    const entities = res.entities || {};
    const summary = document.createElement('p');
    summary.style.marginTop = '4px';
    summary.textContent = [
      ['staff', 'staff'],
      ['students', 'students'],
      ['subjects', 'subjects'],
      ['enrollments', 'enrollments']
    ].map(([key, label]) => {
      const item = entities[key] || { added: 0, updated: 0 };
      return `${Number(item.added) || 0} ${label} added, ${Number(item.updated) || 0} updated`;
    }).join(' · ');
    resultBox.appendChild(summary);

    const addList = (heading, items, color) => {
      if (!Array.isArray(items) || !items.length) return;
      const label = document.createElement('p');
      label.style.cssText = `margin-top:8px;font-weight:700;color:${color}`;
      label.textContent = `${heading} (${items.length})`;
      resultBox.appendChild(label);
      const list = document.createElement('ul');
      list.style.cssText = 'margin:4px 0 0 18px;padding:0';
      items.forEach(item => {
        const li = document.createElement('li');
        li.textContent = String(item);
        list.appendChild(li);
      });
      resultBox.appendChild(list);
    };
    addList('Errors', res.errors, '#b42318');
    addList('Warnings', res.warnings, '#a8660e');
  }

  async function poll(force = false) {
    if (polling || uploading || reloading) return;
    polling = true;
    if (scanBtn) scanBtn.disabled = true;
    if (force) {
      setBadge('Checking...', 'status-warning');
      setStatus('Checking for the flashdrive...');
    }
    try {
      const data = await call('flashdrive-import', { force });
      if (!data.detected) {
        setBadge(force ? 'No flashdrive' : 'Waiting', 'status-warning');
        setStatus(data.message || 'Plug in the flashdrive with the Excel library, or upload the file below.');
        return;
      }
      renderResult(data);
      if (data.skipped === false) {
        setBadge('Imported', 'active-status');
        setStatus(`Imported ${data.file || 'Excel file'}${data.drive ? ' from ' + data.drive : ''}. Refreshing the page data...`);
        reloading = true;
        if (timer) clearInterval(timer);
        timer = null;
        setTimeout(() => location.reload(), 700);
        return;
      }
      setBadge('Loaded', 'active-status');
      setStatus(`Flashdrive library detected (${data.drive || 'flashdrive'} · ${data.file || 'Excel file'}). Data is already loaded.`);
    } catch (err) {
      if (err && err.status === 401) {
        if (timer) clearInterval(timer);
        timer = null;
        return;
      }
      setBadge('Import issue', 'status-alert');
      setStatus((err && err.message) || 'The Excel import failed.', true);
    } finally {
      polling = false;
      if (scanBtn) scanBtn.disabled = false;
    }
  }

  if (scanBtn) scanBtn.addEventListener('click', () => poll(true));

  if (form) form.addEventListener('submit', async event => {
    event.preventDefault();
    if (uploading || reloading) return;
    const file = fileInput && fileInput.files && fileInput.files[0];
    if (!file) {
      setStatus('Choose an Excel file (.xlsx) first.', true);
      return;
    }
    if (!/\.(xlsx|xlsm)$/i.test(file.name)) {
      setStatus('Only .xlsx or .xlsm files are supported. For old .xls files, open the file in Excel and use Save As > Excel Workbook (.xlsx).', true);
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      setStatus('The Excel file is larger than 10 MB.', true);
      return;
    }
    uploading = true;
    setBadge('Importing...', 'status-warning');
    setStatus('Importing ' + file.name + '...');
    try {
      const body = new FormData();
      body.append('file', file);
      const data = await call('import-upload', { body });
      renderResult(data);
      try { sessionStorage.setItem('flashdriveUploadResult', JSON.stringify(data)); } catch (_) {}
      setBadge('Imported', 'active-status');
      setStatus(`Imported ${data.file || file.name}. Refreshing the page data...`);
      reloading = true;
      if (timer) clearInterval(timer);
      timer = null;
      setTimeout(() => location.reload(), 700);
    } catch (err) {
      if (!err || err.status !== 401) {
        setBadge('Import issue', 'status-alert');
        setStatus((err && err.message) || 'The Excel import failed.', true);
      }
    } finally {
      uploading = false;
    }
  });

  // Show the summary of a file that was uploaded just before the page reloaded.
  try {
    const saved = sessionStorage.getItem('flashdriveUploadResult');
    if (saved) {
      sessionStorage.removeItem('flashdriveUploadResult');
      renderResult(JSON.parse(saved));
    }
  } catch (_) {}

  poll(false);
  timer = setInterval(() => { if (!document.hidden) poll(false); }, POLL_MS);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(false); });
});
