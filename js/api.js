/**
 * Backend seam for XAMPP at /venue_booking_system/
 * Uses backend/api/index.php?r=/path so NO mod_rewrite is required.
 */

// Resolve relative to this module so the app works under any virtual directory / base path.
export const API_ENTRY = new URL('../backend/api/index.php', import.meta.url).pathname;

async function request(method, path, body = null) {
  // Split path and its query string (e.g. /bookings?status=Approved)
  let route = path;
  let extraQuery = '';
  const qPos = path.indexOf('?');
  if (qPos >= 0) {
    route = path.slice(0, qPos);
    extraQuery = path.slice(qPos + 1);
  }

  let url = `${API_ENTRY}?r=${encodeURIComponent(route)}`;
  if (extraQuery) url += '&' + extraQuery;

  const opts = {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    credentials: 'same-origin',
  };
  if (body !== null) opts.body = JSON.stringify(body);

  let res;
  try {
    res = await fetch(url, opts);
  } catch (err) {
    const e = new Error('Network error: unable to reach the server.');
    e.cause = err;
    e.status = 0;
    throw e;
  }

  if (!res.ok) {
    let message = `Request failed (${res.status})`;
    let errors = null;
    let payload = null;
    try {
      const data = await res.json();
      payload = data;
      if (data && data.message) message = data.message;
      if (data && data.errors && typeof data.errors === 'object') errors = data.errors;
    } catch (_) {}
    const e = new Error(message);
    e.status = res.status;
    e.errors = errors;
    e.payload = payload;
    throw e;
  }

  if (res.status === 204) return null;
  return res.json();
}

// ── Auth ────────────────────────────────────────────────
export function getSession() {
  return request('GET', '/auth/session');
}

export function login(email, password) {
  return request('POST', '/auth/login', { email, password });
}

export function logout() {
  return request('POST', '/auth/logout');
}

// ── Bookings ────────────────────────────────────────────
export function getBookings(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/bookings${q ? `?${q}` : ''}`);
}

export function getBooking(id) {
  return request('GET', `/bookings/${id}`);
}

export function createBooking(payload) {
  return request('POST', '/bookings', payload);
}

export function updateBooking(id, payload) {
  return request('PUT', `/bookings/${id}`, payload);
}

export function validateBooking(id, payload) {
  return request('POST', `/bookings/${id}/validate`, payload);
}

export function approveBooking(id, payload) {
  return request('POST', `/bookings/${id}/approve`, payload);
}

export function declineBooking(id, payload) {
  return request('POST', `/bookings/${id}/decline`, payload);
}

export function rescheduleBooking(id, payload) {
  return request('POST', `/bookings/${id}/reschedule`, payload);
}

export function requestRevision(id, payload) {
  return request('POST', `/bookings/${id}/request-revision`, payload);
}

export function respondReschedule(id, payload) {
  return request('POST', `/bookings/${id}/respond-reschedule`, payload);
}

export function resubmitBooking(id, payload) {
  return request('PUT', `/bookings/${id}`, payload);
}

export function cancelBooking(id, payload) {
  return request('POST', `/bookings/${id}/cancel`, payload);
}

/** HR/Admin only: name = utilization | peak-hours | turnaround | status-summary. params: { from, to } (YYYY-MM-DD). */
export function getReport(name, params = {}) {
  const qs = new URLSearchParams(params).toString();
  return request('GET', `/reports/${name}${qs ? `?${qs}` : ''}`);
}

export function getReportOverview(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/reports/overview${q ? `?${q}` : ''}`);
}

/** Management report (overview, venue utilization, activity, highlights, conclusion) for params { from, to }. */
export function getDailyReport(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/reports/daily${q ? `?${q}` : ''}`);
}

/** Download PDF report (uses session cookie). */
export async function downloadReportPdf(params = {}) {
  const q = new URLSearchParams(params).toString();
  const url = `${API_ENTRY}?r=${encodeURIComponent('/reports/export-pdf')}${q ? '&' + q : ''}`;
  const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/pdf' } });
  if (!res.ok) {
    let message = `PDF export failed (${res.status})`;
    try {
      const data = await res.json();
      if (data?.message) message = data.message;
    } catch (_) {}
    throw new Error(message);
  }
  const blob = await res.blob();
  const a = document.createElement('a');
  const objectUrl = URL.createObjectURL(blob);
  a.href = objectUrl;
  const same = !params.to || params.to === params.from;
  a.download = `venue-operational-report-${params.from || 'report'}${same ? '' : `_to_${params.to}`}.pdf`;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(objectUrl);
}

export function getVenueHours(id) {
  return request('GET', `/venues/${id}/hours`);
}
export function setVenueHours(id, hours) {
  return request('PUT', `/venues/${id}/hours`, { hours });
}
export function getVenueBlackouts(id, params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/venues/${id}/blackouts${q ? `?${q}` : ''}`);
}
export function addVenueBlackout(id, payload) {
  return request('POST', `/venues/${id}/blackouts`, payload);
}
export function deleteBlackout(id) {
  return request('DELETE', `/blackouts/${id}`);
}
export function runSlaJobs() {
  return request('POST', '/bookings/run-sla-jobs', {});
}
export function getBookingQueue(id) {
  return request('GET', `/bookings/${id}/queue`);
}


/** Where a request stands in HR's first-come queue for its time slot. */
export function getQueue(id) {
  return request('GET', `/bookings/${id}/queue`);
}

/** HR/Admin: mark an approved booking whose start time has passed as a no-show. */
export function markNoShow(id, payload) {
  return request('POST', `/bookings/${id}/no-show`, payload);
}

/** Repeat a booking weekly. rule example: FREQ=WEEKLY;BYDAY=TU,TH;COUNT=8 */
export function expandRecurrence(id, rule) {
  return request('POST', `/bookings/${id}/expand-recurrence`, { rule });
}

/** HR/Admin only: move or cancel an already-approved booking in an emergency. payload: { mode, reason, date?, startTime?, endTime? } */
export function emergencyOverride(id, payload) {
  return request('POST', `/bookings/${id}/emergency-override`, payload);
}

/** HR/Admin only: other requests for the same time that approving this one would handle automatically. */
export function getCompeting(id) {
  return request('GET', `/bookings/${id}/competing`);
}

// ── Venues ──────────────────────────────────────────────
export function getVenues(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/venues${q ? `?${q}` : ''}`);
}

export function getVenue(id) {
  return request('GET', `/venues/${id}`);
}

export function createVenue(payload) {
  return request('POST', '/venues', payload);
}

export function updateVenue(id, payload) {
  return request('PUT', `/venues/${id}`, payload);
}

/** `exclude` = a booking id whose own slot should count as free (used while editing that booking). */
export function getVenueAvailability(id, from, to, exclude) {
  return request('GET', `/venues/${id}/availability?from=${from}&to=${to}${exclude ? `&exclude=${encodeURIComponent(exclude)}` : ''}`);
}

export function deactivateVenue(id) {
  return request('POST', `/venues/${id}/deactivate`);
}

// ── Users ───────────────────────────────────────────────
export function getUsers(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/users${q ? `?${q}` : ''}`);
}

export function getUser(id) {
  return request('GET', `/users/${id}`);
}

export function createUser(payload) {
  return request('POST', '/users', payload);
}

export function updateUser(id, payload) {
  return request('PUT', `/users/${id}`, payload);
}

export function deactivateUser(id) {
  return request('POST', `/users/${id}/deactivate`);
}

/**
 * Permanently remove a user (Administrator only).
 * Tries HTTP DELETE first; falls back to POST /users/{id}/remove when the host
 * rejects DELETE (some IIS / reverse-proxy setups).
 */
export async function deleteUser(id) {
  try {
    return await request('DELETE', `/users/${id}`);
  } catch (err) {
    // 404/405 often means the verb was blocked or the route was not matched
    if (err && (err.status === 404 || err.status === 405 || err.status === 501)) {
      return request('POST', `/users/${id}/remove`);
    }
    throw err;
  }
}

// ── Requirement options ─────────────────────────────────
export function getRequirementOptions(all = false) {
  return request('GET', `/requirement-options${all ? '?all=1' : ''}`);
}
export function getRequirementAvailability({ venueId, date, startTime, endTime, exclude }) {
  const q = new URLSearchParams({ venueId, date, startTime, endTime, ...(exclude ? { exclude } : {}) }).toString();
  return request('GET', `/requirement-options/availability?${q}`);
}
export function createRequirementOption(payload) {
  return request('POST', '/requirement-options', payload);
}
/** Delete an option nobody has requested yet (409 with an explanation if it is in use). POST works on hosts that block DELETE. */
export function removeRequirementOption(id) {
  return request('POST', `/requirement-options/${id}/remove`);
}

export function updateRequirementOption(id, payload) {
  return request('PUT', `/requirement-options/${id}`, payload);
}

// ── Departments ─────────────────────────────────────────
/** Employee self-service: remember department on the user profile. */
export function setMyDepartment(departmentId) {
  return request('POST', '/users/me/department', { departmentId });
}

export function getDepartments(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/departments${q ? `?${q}` : ''}`);
}

export function createDepartment(payload) {
  return request('POST', '/departments', payload);
}

export function updateDepartment(id, payload) {
  return request('PUT', `/departments/${id}`, payload);
}

export function removeDepartment(id) {
  return request('POST', `/departments/${id}/remove`);
}

export function assignManager(id, managerId) {
  return request('POST', `/departments/${id}/assign-manager`, { managerId });
}

// ── Notifications ───────────────────────────────────────
export function getNotifications(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/notifications${q ? `?${q}` : ''}`);
}

export function markNotificationRead(id) {
  return request('POST', `/notifications/${id}/read`);
}

// ── Activity Logs ───────────────────────────────────────
export function getActivityLogs(params = {}) {
  const q = new URLSearchParams(params).toString();
  return request('GET', `/activity-logs${q ? `?${q}` : ''}`);
}

// ── Settings ────────────────────────────────────────────
/** Company logo (used on the PDF report). Upload = base64 data URL; the server checks type and size. */
export const logoUrl = (v = '') => `${API_ENTRY}?r=${encodeURIComponent('/branding/logo')}${v ? '&v=' + encodeURIComponent(v) : ''}`;
export function getLogoInfo() {
  return request('GET', '/branding/logo/info');
}
export function uploadLogo({ data, fileName }) {
  return request('PUT', '/branding/logo', { data, fileName });
}
export function resetLogo() {
  return request('DELETE', '/branding/logo');
}

export function getSettings() {
  return request('GET', '/settings');
}

export function updateSettings(settings) {
  return request('PUT', '/settings', { settings });
}
