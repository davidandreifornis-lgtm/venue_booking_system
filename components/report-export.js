/**
 * "Generate report" panel for the Reviewing Officer and Administrator dashboards.
 * Choose a date or period (today by default) and download the management report.
 * The server only allows these two roles; the panel is simply not placed on other dashboards.
 */
import { downloadReportPdf } from '../js/api.js';
import { toast } from './toast.js';
import { panel } from './dashboard-kit.js';

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

/** Today, as a one-day period (the report is a daily operational report). */
export function dayRange(now = new Date()) {
  return { from: iso(now), to: iso(now) };
}

/** First and last day of the month containing `now`. */
export function monthRange(now = new Date()) {
  return { from: iso(new Date(now.getFullYear(), now.getMonth(), 1)), to: iso(new Date(now.getFullYear(), now.getMonth() + 1, 0)) };
}

export function reportExportPanel() {
  const { from, to } = dayRange();
  return panel({
    title: 'Generate report',
    id: 'report-export',
    body: `<div class="panel-body">
      <p class="muted" style="margin:0 0 10px;font-size:.82rem">PDF with the daily overview, venue utilization, booking activity and items needing attention. It covers events dated in the period.</p>
      <div class="form-grid">
        <div><span class="form-label">From</span><input type="date" id="rx-from" class="form-control" value="${from}" /></div>
        <div><span class="form-label">To</span><input type="date" id="rx-to" class="form-control" value="${to}" /></div>
      </div>
      <p id="rx-err" class="form-error hidden" role="alert" style="margin-top:8px"></p>
      <button type="button" id="rx-btn" class="btn btn-primary" style="margin-top:12px;width:100%">Generate report (PDF)</button>
      <a href="reports.html" class="btn btn-outline" style="margin-top:8px;width:100%">View report on screen</a>
    </div>`,
  });
}

/** Call after the panel is in the page. */
export function bindReportExport(root = document) {
  const btn = root.querySelector('#rx-btn');
  if (!btn) return;
  const err = root.querySelector('#rx-err');
  const show = (m) => { err.textContent = m || ''; err.classList.toggle('hidden', !m); };
  btn.addEventListener('click', async () => {
    const from = root.querySelector('#rx-from').value;
    const to = root.querySelector('#rx-to').value;
    show('');
    if (!from || !to) return show('Choose both dates.');
    if (from > to) return show('"From" must not be after "To".');
    const label = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Preparing report…';
    try {
      await downloadReportPdf({ from, to });
      toast('Report download started.', 'success');
    } catch (e) {
      show(e.message || 'The report could not be created.');
    } finally {
      btn.disabled = false;
      btn.textContent = label;
    }
  });
}
