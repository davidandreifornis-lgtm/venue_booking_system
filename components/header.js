/**
 * Top bar: sidebar toggle, page title, notifications (with unread count) and the user menu.
 */

import { session, role, logout } from '../js/auth.js';
import { openDrawer, toggleCollapse } from './sidebar.js';
import { escapeHtml } from '../js/utils.js';
import { icon } from '../js/ui.js';
import { getNotifications } from '../js/api.js';

const ROLE_LABEL = {
  Administrator: 'Administrator',
  ReviewingOfficer: 'Reviewing Officer',
  Manager: 'Manager',
  Employee: 'Employee',
};

function initials(name) {
  const parts = String(name || '?').trim().split(/\s+/).filter(Boolean);
  return ((parts[0]?.[0] || '?') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

export function renderHeader(container) {
  const title = document.body.dataset.pageTitle || 'Dashboard';
  const user = session();
  const r = role() || '';
  const roleText = ROLE_LABEL[r] || r;
  const canSettings = r === 'Administrator';

  container.innerHTML = `
    <div class="topbar-left">
      <button type="button" class="icon-btn topbar-menu-btn" id="header-menu" aria-label="Open menu">${icon('menu', 20)}</button>
      <button type="button" class="icon-btn sidebar-toggle" id="header-collapse" aria-label="Collapse or expand the sidebar" title="Collapse / expand sidebar">${icon('panel', 18)}</button>
      <h1 class="topbar-title">${escapeHtml(title)}</h1>
    </div>
    <div class="topbar-right">
      <a href="notifications.html" class="icon-btn" aria-label="Notifications" title="Notifications" id="header-bell">
        ${icon('bell', 18)}
        <span class="dot hidden" id="header-bell-count"></span>
      </a>
      <div class="topbar-divider"></div>
      <div class="user-dropdown-wrap">
        <button type="button" class="user-btn" id="user-menu-btn" aria-haspopup="menu" aria-expanded="false">
          <span class="avatar">${escapeHtml(initials(user?.name))}</span>
          <span class="who"><b>${escapeHtml(user?.name || user?.email || 'User')}</b><small>${escapeHtml(roleText)}</small></span>
        </button>
        <div class="user-menu" id="user-menu" role="menu">
          <div class="user-menu-header">
            <strong>${escapeHtml(user?.name || '—')}</strong>
            <span>${escapeHtml(user?.email || '')}<br>${escapeHtml(roleText)}${user?.department ? ' · ' + escapeHtml(user.department) : ''}</span>
          </div>
          ${canSettings ? `<a href="settings.html" role="menuitem">${icon('settings', 16)} Settings</a>` : ''}
          <button type="button" id="header-logout" role="menuitem">${icon('logout', 16)} Sign out</button>
        </div>
      </div>
    </div>`;

  container.querySelector('#header-menu')?.addEventListener('click', openDrawer);
  container.querySelector('#header-collapse')?.addEventListener('click', toggleCollapse);
  container.querySelector('#header-logout')?.addEventListener('click', () => logout());

  const btn = container.querySelector('#user-menu-btn');
  const menu = container.querySelector('#user-menu');
  btn?.addEventListener('click', (e) => {
    e.stopPropagation();
    const open = menu?.classList.toggle('is-open');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  document.addEventListener('click', () => { menu?.classList.remove('is-open'); btn?.setAttribute('aria-expanded', 'false'); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') menu?.classList.remove('is-open'); });

  loadUnread(container);
}

async function loadUnread(container) {
  const el = container.querySelector('#header-bell-count');
  if (!el) return;
  try {
    const data = await getNotifications({ unread: '1' });
    const n = (Array.isArray(data) ? data : data?.items || []).length;
    if (n > 0) {
      el.textContent = n > 99 ? '99+' : String(n);
      el.classList.remove('hidden');
    }
  } catch (_) { /* the bell still works as a link */ }
}
