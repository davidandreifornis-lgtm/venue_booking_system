import { emptyState } from './empty-state.js';
import { escapeHtml } from '../js/utils.js';

/**
 * Compact sortable table with optional pagination.
 *
 *   dataTable({ container, columns, rows, empty, onRowClick, pageSize: 15, rowClass: (row) => '' })
 *
 * columns: [{ key, label, render?(row), sortable?, sortValue?(row), align?, className? }]
 * pageSize: 0 / undefined = show everything (no pager).
 * Returns { setRows(rows) } so callers can refresh in place.
 */
export function dataTable({ container, columns, rows, empty, onRowClick, pageSize = 0, rowClass, initialSort } = {}) {
  if (!container) return null;
  const state = {
    rows: rows || [],
    sortKey: initialSort?.key || null,
    sortDir: initialSort?.dir === 'desc' ? -1 : 1,
    page: 1,
    size: Number(pageSize) || 0,
  };

  function sorted() {
    const data = [...state.rows];
    if (!state.sortKey) return data;
    const col = columns.find((c) => c.key === state.sortKey);
    const val = (r) => {
      const v = col?.sortValue ? col.sortValue(r) : r[state.sortKey];
      return v == null ? '' : v;
    };
    data.sort((a, b) => {
      const va = val(a);
      const vb = val(b);
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * state.sortDir;
      return String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' }) * state.sortDir;
    });
    return data;
  }

  function pageButtons(totalPages) {
    const cur = state.page;
    const nums = new Set([1, totalPages, cur - 1, cur, cur + 1]);
    const list = [...nums].filter((n) => n >= 1 && n <= totalPages).sort((a, b) => a - b);
    let out = '';
    let prev = 0;
    for (const n of list) {
      if (n - prev > 1) out += '<span class="muted" aria-hidden="true">…</span>';
      out += `<button type="button" data-page="${n}" class="${n === cur ? 'is-current' : ''}" ${n === cur ? 'aria-current="page"' : ''}>${n}</button>`;
      prev = n;
    }
    return out;
  }

  function render() {
    if (!state.rows.length) {
      container.innerHTML = emptyState(empty || { title: 'No records found.' });
      return;
    }
    const data = sorted();
    const total = data.length;
    const size = state.size > 0 ? state.size : total;
    const totalPages = Math.max(1, Math.ceil(total / size));
    if (state.page > totalPages) state.page = totalPages;
    const start = (state.page - 1) * size;
    const slice = data.slice(start, start + size);

    const thead = columns.map((c) => {
      const sortable = c.sortable !== false;
      const active = state.sortKey === c.key;
      const arrow = active ? (state.sortDir === 1 ? ' ↑' : ' ↓') : '';
      const aria = sortable ? ` aria-sort="${active ? (state.sortDir === 1 ? 'ascending' : 'descending') : 'none'}"` : '';
      return `<th${sortable ? ` data-sort="${escapeHtml(c.key)}"` : ''}${aria}${c.align === 'right' ? ' class="num"' : ''}>${escapeHtml(c.label)}${arrow}</th>`;
    }).join('');

    const tbody = slice.map((row, i) => {
      const cells = columns.map((c) => {
        const content = c.render ? c.render(row) : escapeHtml(row[c.key] ?? '—');
        const cls = [c.className || '', c.align === 'right' ? 'num' : ''].filter(Boolean).join(' ');
        return `<td${cls ? ` class="${cls}"` : ''}>${content}</td>`;
      }).join('');
      const cls = [onRowClick ? 'clickable' : '', rowClass ? rowClass(row) : ''].filter(Boolean).join(' ');
      return `<tr class="${cls}" data-row="${i}"${onRowClick ? ' tabindex="0"' : ''}>${cells}</tr>`;
    }).join('');

    const pager = state.size > 0 && total > Math.min(...[10, state.size]) ? `
      <div class="pager">
        <span>Showing ${start + 1}–${Math.min(start + size, total)} of ${total}</span>
        <div class="pager-controls">
          <label class="muted" style="margin-right:6px">Rows
            <select data-size aria-label="Rows per page">${[10, 15, 25, 50].map((n) => `<option value="${n}" ${n === state.size ? 'selected' : ''}>${n}</option>`).join('')}</select>
          </label>
          <button type="button" data-page="${state.page - 1}" ${state.page <= 1 ? 'disabled' : ''} aria-label="Previous page">‹</button>
          ${pageButtons(totalPages)}
          <button type="button" data-page="${state.page + 1}" ${state.page >= totalPages ? 'disabled' : ''} aria-label="Next page">›</button>
        </div>
      </div>` : '';

    container.innerHTML = `
      <div class="table-responsive">
        <table class="table">
          <thead><tr>${thead}</tr></thead>
          <tbody>${tbody}</tbody>
        </table>
      </div>${pager}`;

    container.querySelectorAll('th[data-sort]').forEach((th) => {
      th.addEventListener('click', () => {
        const key = th.getAttribute('data-sort');
        if (state.sortKey === key) state.sortDir *= -1;
        else { state.sortKey = key; state.sortDir = 1; }
        state.page = 1;
        render();
      });
    });
    container.querySelectorAll('[data-page]').forEach((b) => {
      b.addEventListener('click', () => { state.page = Number(b.getAttribute('data-page')); render(); });
    });
    container.querySelector('[data-size]')?.addEventListener('change', (e) => {
      state.size = Number(e.target.value); state.page = 1; render();
    });
    if (onRowClick) {
      container.querySelectorAll('tr[data-row]').forEach((tr) => {
        const open = () => onRowClick(slice[Number(tr.getAttribute('data-row'))]);
        tr.addEventListener('click', (e) => { if (!e.target.closest('a,button,input,select')) open(); });
        tr.addEventListener('keydown', (e) => { if (e.key === 'Enter') open(); });
      });
    }
  }

  render();
  return {
    setRows(next) { state.rows = next || []; state.page = 1; render(); },
  };
}
