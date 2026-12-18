/**
 * Compact sidebar: grouped, role-based navigation. Collapsible on desktop (remembered), drawer on mobile.
 */

import { role } from '../js/auth.js';
import { escapeHtml } from '../js/utils.js';
import { icon } from '../js/ui.js';
import { getBookings, logoUrl } from '../js/api.js';

const REVIEWER = [
  { section: 'Overview' },
  { href: 'reviewing-officer-dashboard.html', label: 'Dashboard', icon: 'dash' },
  { href: 'pending-requests.html', label: 'Pending Decisions', icon: 'inbox', badge: 'awaiting' },
  { section: 'Bookings' },
  { href: 'booking-form.html', label: 'New Booking', icon: 'plus' },
  { href: 'all-bookings.html', label: 'All Bookings', icon: 'list' },
  { href: 'my-requests.html', label: 'My Bookings', icon: 'user' },
  { href: 'calendar.html', label: 'Calendar', icon: 'cal' },
  { href: 'venue-availability.html', label: 'Venue Availability', icon: 'map' },
  { href: 'reports.html', label: 'Reports', icon: 'chart' },
  { section: 'Account' },
  { href: 'notifications.html', label: 'Notifications', icon: 'bell' },
];

const NAV = {
  Employee: [
    { section: 'Overview' },
    { href: 'employee-dashboard.html', label: 'Dashboard', icon: 'dash' },
    { section: 'Bookings' },
    { href: 'booking-form.html', label: 'New Booking', icon: 'plus' },
    { href: 'my-requests.html', label: 'My Bookings', icon: 'list' },
    { href: 'calendar.html', label: 'Calendar', icon: 'cal' },
    { section: 'Account' },
    { href: 'notifications.html', label: 'Notifications', icon: 'bell' },
  ],
  Manager: [
    { section: 'Overview' },
    { href: 'manager-dashboard.html', label: 'Dashboard', icon: 'dash' },
    { href: 'pending-requests.html', label: 'Pending Requests', icon: 'inbox', badge: 'awaiting' },
    { section: 'Bookings' },
    { href: 'booking-form.html', label: 'New Booking', icon: 'plus' },
    { href: 'my-requests.html', label: 'My Bookings', icon: 'list' },
    { href: 'calendar.html', label: 'Calendar', icon: 'cal' },
    { section: 'Account' },
    { href: 'notifications.html', label: 'Notifications', icon: 'bell' },
  ],
  ReviewingOfficer: REVIEWER,
  Administrator: [
    { section: 'Overview' },
    { href: 'admin-dashboard.html', label: 'Dashboard', icon: 'dash' },
    { href: 'pending-requests.html', label: 'Pending Decisions', icon: 'inbox', badge: 'awaiting' },
    { section: 'Bookings' },
    { href: 'booking-form.html', label: 'New Booking', icon: 'plus' },
    { href: 'all-bookings.html', label: 'All Bookings', icon: 'list' },
    { href: 'calendar.html', label: 'Calendar', icon: 'cal' },
    { href: 'reports.html', label: 'Reports', icon: 'chart' },
    { section: 'Manage' },
    { href: 'venues.html', label: 'Venues', icon: 'map' },
    { href: 'users.html', label: 'Users', icon: 'users' },
    { href: 'departments.html', label: 'Departments', icon: 'building' },
    { href: 'requirement-options.html', label: 'Requirement Options', icon: 'box' },
    { section: 'System' },
    { href: 'activity-logs.html', label: 'Activity Logs', icon: 'activity' },
    { href: 'settings.html', label: 'Settings', icon: 'settings' },
    { href: 'notifications.html', label: 'Notifications', icon: 'bell' },
  ],
};

const COLLAPSE_KEY = 'vbs.sidebar.collapsed';

export function applyStoredCollapse() {
  try {
    if (localStorage.getItem(COLLAPSE_KEY) === '1') document.body.classList.add('sb-collapsed');
  } catch (_) { /* storage may be unavailable; default expanded */ }
}

export function toggleCollapse() {
  const on = document.body.classList.toggle('sb-collapsed');
  try { localStorage.setItem(COLLAPSE_KEY, on ? '1' : '0'); } catch (_) { /* ignore */ }
}

export function renderSidebar(container) {
  const r = role() === 'FinalValidator' || role() === 'HR' ? 'ReviewingOfficer' : (role() || 'Employee');
  const items = NAV[r] || NAV.Employee;
  const file = window.location.pathname.split('/').pop() || '';

  let html = `
    <div class="sidebar-top">
      <span class="brand-mark">${icon('building', 16)}<img class="brand-logo" alt="Company logo" hidden /></span>
      <div class="brand-text">
        <a href="index.html" class="brand-name">Venue Booking</a>
        <span class="brand-sub">Reservation system</span>
      </div>
    </div>
    <div class="sidebar-nav" role="list">`;

  items.forEach((item) => {
    if (item.section) {
      html += `<div class="nav-section">${escapeHtml(item.section)}</div>`;
      return;
    }
    const active = file === item.href ? 'active' : '';
    html += `
      <a href="${item.href}" class="${active}" title="${escapeHtml(item.label)}" ${active ? 'aria-current="page"' : ''}>
        ${icon(item.icon, 18)}
        <span>${escapeHtml(item.label)}</span>
        ${item.badge ? `<em class="nav-count hidden" data-badge="${item.badge}" style="font-style:normal"></em>` : ''}
      </a>`;
  });
  html += '</div>';
  container.innerHTML = html;
  // Company logo (editable in Settings) takes the place of the small icon. Until it loads, or if it cannot, the icon stays.
  const logo = container.querySelector('.brand-logo');
  if (logo) {
    logo.addEventListener('load', () => { logo.hidden = false; container.querySelector('.sidebar-top')?.classList.add('has-logo'); });
    logo.src = logoUrl();
  }
  loadAwaitingBadge(container);
}

/** Show how many requests wait for THIS user (the server decides; never their own bookings). */
async function loadAwaitingBadge(container) {
  const el = container.querySelector('[data-badge="awaiting"]');
  if (!el) return;
  try {
    const data = await getBookings({ scope: 'awaiting' });
    const n = (Array.isArray(data) ? data : data?.items || []).length;
    if (n > 0) {
      el.textContent = n > 99 ? '99+' : String(n);
      el.classList.remove('hidden');
    }
  } catch (_) { /* badge is a convenience only */ }
}

export function openDrawer() {
  document.getElementById('sidebar')?.classList.add('is-open');
  document.getElementById('sidebar-backdrop')?.classList.add('is-open');
}

export function closeDrawer() {
  document.getElementById('sidebar')?.classList.remove('is-open');
  document.getElementById('sidebar-backdrop')?.classList.remove('is-open');
}
