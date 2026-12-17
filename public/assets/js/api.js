const API_URL = '/api/index.php';

async function apiRequest(action, options = {}) {
  const url = `${API_URL}?action=${encodeURIComponent(action)}${options.query || ''}`;
  const response = await fetch(url, {
    method: options.method || 'GET',
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    credentials: 'same-origin',
    cache: 'no-store',
    body: options.body ? JSON.stringify(options.body) : undefined
  });
  const raw = await response.text();
  let data;
  try {
    data = JSON.parse(raw);
  } catch {
    const hint = raw.includes('<!DOCTYPE') || raw.includes('<html')
      ? 'The server returned an HTML page instead of JSON. Check the API URL and PHP error log.'
      : 'The server returned an invalid response. Check the PHP error log.';
    throw new Error(`${hint} (HTTP ${response.status})`);
  }
  if (!response.ok || !data.success) throw new Error(data.message || `Request failed (HTTP ${response.status}).`);
  return data;
}

function showFormMessage(form, message, isError = false) {
  let node = form.querySelector('[data-form-message]');
  if (!node) {
    node = document.createElement('p');
    node.dataset.formMessage = '';
    node.setAttribute('role', 'status');
    form.appendChild(node);
  }
  node.textContent = message;
  node.style.color = isError ? '#b42318' : '#16803c';
}
