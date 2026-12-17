document.addEventListener('DOMContentLoaded', () => {
  const loginForm = document.querySelector('[data-login-form]');
  if (loginForm) loginForm.addEventListener('submit', async event => {
    event.preventDefault();
    const fd = new FormData(loginForm);
    const role = fd.get('role');
    if (!role) { showFormMessage(loginForm, 'Please select your account type.', true); return; }
    const button = loginForm.querySelector('[type="submit"]');
    if (button) button.disabled = true;
    try {
      const data = await apiRequest('login', { method: 'POST', body: {
        role, username: fd.get('username'), password: fd.get('password')
      }});
      location.href = data.redirect;
    } catch (error) {
      showFormMessage(loginForm, error.message, true);
      if (button) button.disabled = false;
    }
  });

  document.querySelectorAll('[data-register-role]').forEach(form => form.addEventListener('submit', async event => {
    event.preventDefault();
    const fd = new FormData(form);
    const payload = Object.fromEntries(fd.entries());
    payload.role = form.dataset.registerRole;
    const button = form.querySelector('[type="submit"]');
    if (button) button.disabled = true;
    try {
      const data = await apiRequest('register', { method: 'POST', body: payload });
      showFormMessage(form, data.message);
      form.reset();
    } catch (error) {
      showFormMessage(form, error.message, true);
    } finally {
      if (button) button.disabled = false;
    }
  }));

  document.querySelectorAll('[data-logout]').forEach(link => link.addEventListener('click', async event => {
    event.preventDefault();
    try { await apiRequest('logout', { method: 'POST' }); }
    finally { location.href = '/login.html'; }
  }));
});
