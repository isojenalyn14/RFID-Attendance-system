document.addEventListener('DOMContentLoaded', async () => {
  if (!document.body.hasAttribute('data-protected')) return;
  try {
    const { user } = await apiRequest('me');
    const expected = document.body.dataset.role;
    if (expected && user.role !== expected) throw new Error('Wrong account role.');
    const name = user.full_name || 'User';
    document.querySelectorAll('[data-user-name]').forEach(node => node.textContent = name);
    document.querySelectorAll('[data-user-email]').forEach(node => node.textContent = user.email || '');
    document.querySelectorAll('[data-user-id]').forEach(node => node.textContent = user.student_id || user.employee_id || '');
    document.querySelectorAll('[data-user-program]').forEach(node => node.textContent = user.program || user.department || '');
    const initials = name.trim().split(/\s+/).slice(0, 2).map(part => part[0] || '').join('').toUpperCase();
    document.querySelectorAll('[data-user-initials]').forEach(node => node.textContent = initials);
    document.querySelectorAll('[data-profile-name]').forEach(node => node.textContent = name);
    document.querySelectorAll('[data-profile-program]').forEach(node => node.textContent = user.program || user.department || '');
    document.body.dataset.currentUser = String(user.id);
    window.currentPortalUser = user;
  } catch (error) {
    location.href = '/login.html';
  }
});
