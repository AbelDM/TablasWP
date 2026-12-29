/**
 * TablasWP Frontend Runtime (Zero-Build ES6+):
 * Renderiza [tablaswp] (grilla interactiva, filtros, ordenamiento, paginación,
 * edición inline/modal, filas expandibles, totales, formato condicional y TableTools)
 * y [tablaswp_chart] (Chart.js, Google Charts, Highcharts y ApexCharts con sync en vivo).
 */
(function () {
  'use strict';

  const DEFAULT_PALETTE = ['#2563eb', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4', '#ec4899'];

  function escHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function stripTags(str) {
    return String(str ?? '').replace(/<[^>]+>/g, '');
  }

  function toNumber(val) {
    if (typeof val === 'number') return val;
    const cleaned = stripTags(val).replace(',', '.').replace(/[^0-9.-]/g, '');
    const num = Number(cleaned);
    return Number.isFinite(num) ? num : 0;
  }

  function renderCellHtml(col, rawValue) {
    const str = String(rawValue ?? '');
    if (!str) return '';

    if (str.includes('twp-woo-atc')) {
      return str;
    }

    switch (col.column_type) {
      case 'email':
        return `<a href="mailto:${escHtml(str)}">${escHtml(str)}</a>`;
      case 'link':
        return `<a href="${escHtml(str)}" target="_blank" rel="noopener noreferrer">${escHtml(str)}</a>`;
      case 'image':
        return `<img src="${escHtml(str)}" alt="${escHtml(col.display_header || '')}" class="twp-cell-img" loading="lazy" />`;
      case 'attachment':
        return `<a href="${escHtml(str)}" target="_blank" rel="noopener noreferrer" class="twp-btn">Descargar</a>`;
      case 'button':
        if (str.trim().startsWith('<')) return str;
        return `<a href="${escHtml(str)}" class="twp-btn twp-btn-primary" target="_blank" rel="noopener noreferrer">${escHtml(col.settings?.button_label || 'Abrir')}</a>`;
      default:
        return escHtml(str);
    }
  }

  function exportCsv(columns, rows, filename) {
    const headers = columns.map((c) => `"${String(c.display_header || c.orig_header).replace(/"/g, '""')}"`);
    const lines = [headers.join(',')];
    rows.forEach((r) => {
      lines.push(
        columns
          .map((c) => `"${stripTags(r[c.orig_header] ?? '').replace(/"/g, '""')}"`)
          .join(',')
      );
    });
    const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${filename || 'tablaswp'}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  function exportTxt(columns, rows, filename) {
    const header = columns.map((c) => c.display_header || c.orig_header).join('\t');
    const body = rows
      .map((r) => columns.map((c) => stripTags(r[c.orig_header] ?? '').replace(/[\r\n\t]+/g, ' ')).join('\t'))
      .join('\n');
    const blob = new Blob(['\uFEFF' + header + '\n' + body], { type: 'text/plain;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${filename || 'tablaswp'}.txt`;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  function exportJson(columns, rows, filename) {
    const clean = rows.map((r) => {
      const obj = {};
      columns.forEach((c) => (obj[c.orig_header] = stripTags(r[c.orig_header] ?? '')));
      return obj;
    });
    const blob = new Blob([JSON.stringify(clean, null, 2)], { type: 'application/json;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${filename || 'tablaswp'}.json`;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  function exportExcel(columns, rows, filename) {
    const th = columns.map((c) => `<th>${escHtml(c.display_header || c.orig_header)}</th>`).join('');
    const tb = rows
      .map((r) => `<tr>${columns.map((c) => `<td>${escHtml(stripTags(r[c.orig_header] ?? ''))}</td>`).join('')}</tr>`)
      .join('');
    const html = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"/></head><body><table><thead><tr>${th}</tr></thead><tbody>${tb}</tbody></table></body></html>`;
    const blob = new Blob([html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${filename || 'tablaswp'}.xls`;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  /* =========================================================================
   * 1. MOTOR DE TABLAS FRONTEND ([tablaswp])
   * =======================================================================*/
  function mountTable(container, config) {
    const state = {
      columns: Array.isArray(config.columns) ? config.columns : [],
      rows: [],
      formatting: {},
      totals: {},
      totalRecords: 0,
      filteredRecords: 0,
      page: 1,
      perPage: Number(config.perPage) || 25,
      search: '',
      filters: {},
      sortCol: '',
      sortDir: 'ASC',
      expanded: {},
      loading: true,
      error: '',
      toast: '',
    };

    let debounceTimer = null;

    function getVisibleColumns() {
      return state.columns.filter((c) => c.visible !== false);
    }

    async function loadData() {
      state.loading = true;
      state.error = '';
      render();
      try {
        const res = await fetch(`${config.restUrl}/tables/${config.tableId}/query`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': config.nonce || '',
          },
          body: JSON.stringify({
            draw: Date.now(),
            page: state.page,
            per_page: state.perPage,
            search: state.search,
            sort_col: state.sortCol,
            sort_dir: state.sortDir,
            filters: state.filters,
          }),
        });
        const payload = await res.json();
        if (!res.ok) throw new Error(payload?.message || 'Error al consultar datos.');

        if (Array.isArray(payload.columns) && payload.columns.length > 0) {
          state.columns = payload.columns;
        }
        state.rows = Array.isArray(payload.data) ? payload.data : [];
        state.formatting = payload.formatting || {};
        state.totals = payload.totals || {};
        state.totalRecords = Number(payload.recordsTotal || 0);
        state.filteredRecords = Number(payload.recordsFiltered || 0);

        window.dispatchEvent(
          new CustomEvent('tablaswp:filtered', {
            detail: {
              tableId: config.tableId,
              columns: state.columns,
              rows: state.rows,
              totals: state.totals,
            },
          })
        );
      } catch (err) {
        state.error = err.message;
      } finally {
        state.loading = false;
        render();
      }
    }

    function scheduleLoad() {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(loadData, 200);
    }

    async function saveRow(rowId, rowData) {
      const endpoint = rowId
        ? `${config.restUrl}/tables/${config.tableId}/rows/${rowId}`
        : `${config.restUrl}/tables/${config.tableId}/rows`;
      const res = await fetch(endpoint, {
        method: rowId ? 'PUT' : 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce || '',
        },
        body: JSON.stringify({ data: rowData }),
      });
      const body = await res.json();
      if (!res.ok) throw new Error(body?.message || 'Error al guardar la fila.');
      loadData();
    }

    async function deleteRow(rowId) {
      if (!window.confirm('¿Eliminar esta fila permanentemente?')) return;
      const res = await fetch(`${config.restUrl}/tables/${config.tableId}/rows/${rowId}`, {
        method: 'DELETE',
        headers: { 'X-WP-Nonce': config.nonce || '' },
      });
      if (!res.ok) {
        const body = await res.json().catch(() => ({}));
        state.error = body?.message || 'No se pudo eliminar la fila.';
        render();
        return;
      }
      loadData();
    }

    function openRowModal(row) {
      const cols = getVisibleColumns().filter((c) => c.editable !== false && c.column_type !== 'formula');
      const backdrop = document.createElement('div');
      backdrop.className = 'twp-modal-backdrop';
      backdrop.innerHTML = `
        <div class="twp-modal">
          <h3 style="margin-top:0;">${row && row._row_id ? 'Editar fila' : 'Nueva fila'}</h3>
          <form class="twp-modal-form">
            ${cols
              .map(
                (c) => `
              <div class="twp-modal-field">
                <label>${escHtml(c.display_header || c.orig_header)}</label>
                <input class="twp-input" name="${escHtml(c.orig_header)}" value="${escHtml(row ? row[c.orig_header] ?? '' : '')}" />
              </div>`
              )
              .join('')}
            <div class="twp-toolbar-actions" style="justify-content:flex-end;margin-top:1rem;">
              <button type="button" class="twp-btn twp-modal-cancel">Cancelar</button>
              <button type="submit" class="twp-btn twp-btn-primary">Guardar</button>
            </div>
          </form>
        </div>`;

      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) backdrop.remove();
      });
      backdrop.querySelector('.twp-modal-cancel').addEventListener('click', () => backdrop.remove());
      backdrop.querySelector('.twp-modal-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        const data = {};
        cols.forEach((c) => {
          data[c.orig_header] = fd.get(c.orig_header) ?? '';
        });
        try {
          await saveRow(row ? row._row_id : null, data);
          backdrop.remove();
        } catch (err) {
          window.alert(err.message);
        }
      });
      document.body.appendChild(backdrop);
    }

    function render() {
      const visibleCols = getVisibleColumns();
      const tools = Array.isArray(config.tableTools) ? config.tableTools : ['copy', 'csv', 'excel', 'print'];
      const totalPages = Math.max(1, Math.ceil(state.filteredRecords / state.perPage));
      const hasTotals = Object.keys(state.totals).length > 0;

      const styleTag = container.querySelector('style');
      const preservedStyle = styleTag ? styleTag.outerHTML : '';

      container.innerHTML = `${preservedStyle}
        <div class="twp-grid-root">
          <div class="twp-toolbar">
            <h3 class="twp-title">${escHtml(config.title || '')}</h3>
            <div class="twp-toolbar-actions">
              <input type="search" class="twp-input twp-global-search" placeholder="Buscar..." value="${escHtml(state.search)}" />
              ${tools.includes('copy') ? '<button type="button" class="twp-btn twp-tool-copy">Copiar</button>' : ''}
              ${tools.includes('csv') ? '<button type="button" class="twp-btn twp-tool-csv">CSV</button>' : ''}
              ${tools.includes('txt') ? '<button type="button" class="twp-btn twp-tool-txt">TXT</button>' : ''}
              ${tools.includes('excel') ? '<button type="button" class="twp-btn twp-tool-excel">Excel</button>' : ''}
              ${tools.includes('json') ? '<button type="button" class="twp-btn twp-tool-json">JSON</button>' : ''}
              ${tools.includes('print') || tools.includes('pdf') ? '<button type="button" class="twp-btn twp-tool-print">Imprimir / PDF</button>' : ''}
              ${config.editable ? '<button type="button" class="twp-btn twp-btn-primary twp-add-row">+ Nueva fila</button>' : ''}
            </div>
          </div>
          ${state.toast ? `<div class="twp-alert">${escHtml(state.toast)}</div>` : ''}
          ${state.error ? `<div class="twp-alert twp-alert-error">${escHtml(state.error)}</div>` : ''}
          <div class="twp-table-scroll">
            <table class="twp-table">
              <thead>
                <tr>
                  ${config.responsive ? '<th style="width:36px;"></th>' : ''}
                  ${visibleCols
                    .map((col) => {
                      const hide = Array.isArray(col.responsive_hide) ? col.responsive_hide.map((b) => `twp-hide-${b}`).join(' ') : '';
                      const arrow = state.sortCol === col.orig_header ? (state.sortDir === 'ASC' ? ' ▲' : ' ▼') : '';
                      return `<th class="${col.sortable !== false ? 'twp-sortable' : ''} ${hide}" data-sort="${escHtml(col.orig_header)}">${escHtml(col.display_header || col.orig_header)}${arrow}</th>`;
                    })
                    .join('')}
                  ${config.editable ? '<th class="twp-col-actions">Acciones</th>' : ''}
                </tr>
                <tr>
                  ${config.responsive ? '<th></th>' : ''}
                  ${visibleCols
                    .map((col) => {
                      const hide = Array.isArray(col.responsive_hide) ? col.responsive_hide.map((b) => `twp-hide-${b}`).join(' ') : '';
                      if (col.filterable === false) return `<th class="${hide}"></th>`;
                      return `<th class="${hide}"><input type="text" class="twp-input twp-col-filter" style="width:100%;box-sizing:border-box;" data-col="${escHtml(col.orig_header)}" placeholder="Filtrar..." value="${escHtml(state.filters[col.orig_header] || '')}" /></th>`;
                    })
                    .join('')}
                  ${config.editable ? '<th class="twp-col-actions"></th>' : ''}
                </tr>
              </thead>
              <tbody>
                ${
                  state.loading
                    ? `<tr><td colspan="${visibleCols.length + 2}">Cargando datos...</td></tr>`
                    : state.rows.length === 0
                      ? `<tr><td colspan="${visibleCols.length + 2}">No se encontraron registros.</td></tr>`
                      : state.rows
                          .map((row, idx) => {
                            const fmt = state.formatting[idx] || {};
                            const exp = Boolean(state.expanded[idx]);
                            let html = `<tr class="${escHtml(fmt.row_class || '')}">`;
                            if (config.responsive) {
                              html += `<td><button type="button" class="twp-expand-btn" data-expand="${idx}">${exp ? '−' : '+'}</button></td>`;
                            }
                            visibleCols.forEach((col) => {
                              const key = col.orig_header;
                              const cellFmt = fmt.cells?.[key] || {};
                              const hide = Array.isArray(col.responsive_hide) ? col.responsive_hide.map((b) => `twp-hide-${b}`).join(' ') : '';
                              const canInline = config.inlineEditing && col.editable !== false && col.column_type !== 'formula';
                              const inlineStyle = cellFmt.style
                                ? Object.entries(cellFmt.style)
                                    .map(([k, v]) => `${k.replace(/[A-Z]/g, (m) => '-' + m.toLowerCase())}:${v}`)
                                    .join(';')
                                : '';
                              html += `<td class="${escHtml(col.css_class || '')} ${escHtml(cellFmt.css_class || '')} ${hide} ${canInline ? 'twp-cell-editable' : ''}" style="${escHtml(inlineStyle)}" data-row-idx="${idx}" data-col-key="${escHtml(key)}">${renderCellHtml(col, row[key])}</td>`;
                            });
                            if (config.editable) {
                              html += `<td class="twp-col-actions"><button type="button" class="twp-btn twp-edit-row" data-idx="${idx}">Editar</button> <button type="button" class="twp-btn twp-del-row" data-id="${Number(row._row_id || 0)}">Eliminar</button></td>`;
                            }
                            html += '</tr>';
                            if (config.responsive && exp) {
                              html += `<tr class="twp-child-row"><td colspan="${visibleCols.length + 2}"><ul class="twp-child-list">${visibleCols
                                .map((c) => `<li><strong>${escHtml(c.display_header || c.orig_header)}:</strong> ${renderCellHtml(c, row[c.orig_header])}</li>`)
                                .join('')}</ul></td></tr>`;
                            }
                            return html;
                          })
                          .join('')
                }
              </tbody>
              ${
                hasTotals
                  ? `<tfoot><tr>${config.responsive ? '<td></td>' : ''}${visibleCols
                      .map((c) => {
                        const t = state.totals[c.orig_header];
                        return `<td>${t ? escHtml(`${t.operation}: ${t.value}`) : ''}</td>`;
                      })
                      .join('')}${config.editable ? '<td class="twp-col-actions"></td>' : ''}</tr></tfoot>`
                  : ''
              }
            </table>
          </div>
          <div class="twp-footer">
            <div>Mostrando ${state.rows.length} de ${state.filteredRecords} registros (Total: ${state.totalRecords})</div>
            <div class="twp-toolbar-actions">
              <select class="twp-input twp-per-page">
                ${[10, 25, 50, 100].map((s) => `<option value="${s}" ${s === state.perPage ? 'selected' : ''}>${s} / pág</option>`).join('')}
              </select>
              <button type="button" class="twp-btn twp-prev-page" ${state.page <= 1 ? 'disabled' : ''}>Anterior</button>
              <span>Página ${state.page} de ${totalPages}</span>
              <button type="button" class="twp-btn twp-next-page" ${state.page >= totalPages ? 'disabled' : ''}>Siguiente</button>
            </div>
          </div>
        </div>`;

      // Bind events
      const searchInput = container.querySelector('.twp-global-search');
      if (searchInput) {
        searchInput.addEventListener('input', (e) => {
          state.search = e.target.value;
          state.page = 1;
          scheduleLoad();
        });
      }

      container.querySelectorAll('.twp-col-filter').forEach((inp) => {
        inp.addEventListener('input', (e) => {
          state.filters[e.target.dataset.col] = e.target.value;
          state.page = 1;
          scheduleLoad();
        });
      });

      container.querySelectorAll('th.twp-sortable').forEach((th) => {
        th.addEventListener('click', () => {
          const col = th.dataset.sort;
          if (state.sortCol === col) {
            state.sortDir = state.sortDir === 'ASC' ? 'DESC' : 'ASC';
          } else {
            state.sortCol = col;
            state.sortDir = 'ASC';
          }
          state.page = 1;
          loadData();
        });
      });

      container.querySelectorAll('.twp-expand-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          const i = btn.dataset.expand;
          state.expanded[i] = !state.expanded[i];
          render();
        });
      });

      container.querySelector('.twp-per-page')?.addEventListener('change', (e) => {
        state.perPage = Number(e.target.value);
        state.page = 1;
        loadData();
      });
      container.querySelector('.twp-prev-page')?.addEventListener('click', () => {
        if (state.page > 1) {
          state.page--;
          loadData();
        }
      });
      container.querySelector('.twp-next-page')?.addEventListener('click', () => {
        if (state.page < totalPages) {
          state.page++;
          loadData();
        }
      });

      container.querySelector('.twp-tool-copy')?.addEventListener('click', async () => {
        const header = visibleCols.map((c) => c.display_header || c.orig_header).join('\t');
        const body = state.rows.map((r) => visibleCols.map((c) => stripTags(r[c.orig_header] ?? '')).join('\t')).join('\n');
        await navigator.clipboard.writeText(`${header}\n${body}`);
        state.toast = 'Tabla copiada al portapapeles';
        render();
        setTimeout(() => {
          state.toast = '';
          render();
        }, 2000);
      });
      container.querySelector('.twp-tool-csv')?.addEventListener('click', () => exportCsv(visibleCols, state.rows, config.title));
      container.querySelector('.twp-tool-txt')?.addEventListener('click', () => exportTxt(visibleCols, state.rows, config.title));
      container.querySelector('.twp-tool-excel')?.addEventListener('click', () => exportExcel(visibleCols, state.rows, config.title));
      container.querySelector('.twp-tool-json')?.addEventListener('click', () => exportJson(visibleCols, state.rows, config.title));
      container.querySelector('.twp-tool-print')?.addEventListener('click', () => window.print());
      container.querySelector('.twp-add-row')?.addEventListener('click', () => openRowModal(null));

      container.querySelectorAll('.twp-edit-row').forEach((btn) => {
        btn.addEventListener('click', () => openRowModal(state.rows[Number(btn.dataset.idx)]));
      });
      container.querySelectorAll('.twp-del-row').forEach((btn) => {
        btn.addEventListener('click', () => deleteRow(Number(btn.dataset.id)));
      });

      if (config.inlineEditing) {
        container.querySelectorAll('td.twp-cell-editable').forEach((td) => {
          td.addEventListener('dblclick', () => {
            const idx = Number(td.dataset.rowIdx);
            const key = td.dataset.colKey;
            const row = state.rows[idx];
            if (!row || !row._row_id) return;
            const input = document.createElement('input');
            input.className = 'twp-input';
            input.value = String(row[key] ?? '');
            td.innerHTML = '';
            td.appendChild(input);
            input.focus();
            const commit = () => {
              const updated = { ...row, [key]: input.value };
              delete updated._row_id;
              delete updated._row_index;
              saveRow(row._row_id, updated).catch((err) => window.alert(err.message));
            };
            input.addEventListener('blur', commit);
            input.addEventListener('keydown', (ev) => {
              if (ev.key === 'Enter') input.blur();
              if (ev.key === 'Escape') render();
            });
          });
        });
      }
    }

    loadData();
  }

  /* =========================================================================
   * 2. MOTOR DE GRÁFICOS FRONTEND ([tablaswp_chart])
   * =======================================================================*/
  function transformRowsForChart(rows, config) {
    const seriesCfg = config.seriesConfig || {};
    let labelCol = seriesCfg.label_column || '';
    let valueCols = Array.isArray(seriesCfg.value_columns) ? seriesCfg.value_columns : [];
    const aggregation = String(seriesCfg.aggregation || 'SUM').toUpperCase();

    if (!labelCol && rows.length > 0) {
      labelCol = Object.keys(rows[0]).find((k) => !k.startsWith('_')) || '';
    }
    if (valueCols.length === 0 && rows.length > 0) {
      valueCols = Object.keys(rows[0])
        .filter((k) => k !== labelCol && !k.startsWith('_') && !Number.isNaN(Number(rows[0][k])))
        .map((k) => ({ key: k, label: k }));
    }

    const normalized = valueCols.map((c, i) =>
      typeof c === 'string'
        ? { key: c, label: c, color: DEFAULT_PALETTE[i % DEFAULT_PALETTE.length] }
        : { key: c.key, label: c.label || c.key, color: c.color || DEFAULT_PALETTE[i % DEFAULT_PALETTE.length] }
    );

    if (config.groupData) {
      const buckets = new Map();
      rows.forEach((row) => {
        const lbl = stripTags(row[labelCol] ?? 'Sin categoría');
        if (!buckets.has(lbl)) buckets.set(lbl, {});
        const entry = buckets.get(lbl);
        normalized.forEach((col) => {
          if (!entry[col.key]) entry[col.key] = [];
          entry[col.key].push(toNumber(row[col.key]));
        });
      });

      const labels = Array.from(buckets.keys());
      const series = normalized.map((col) => ({
        name: col.label,
        key: col.key,
        color: col.color,
        data: labels.map((lbl) => {
          const vals = buckets.get(lbl)[col.key] || [];
          if (!vals.length) return 0;
          if (aggregation === 'AVG') return Number((vals.reduce((a, b) => a + b, 0) / vals.length).toFixed(4));
          if (aggregation === 'COUNT') return vals.length;
          if (aggregation === 'MIN') return Math.min(...vals);
          if (aggregation === 'MAX') return Math.max(...vals);
          return Number(vals.reduce((a, b) => a + b, 0).toFixed(4));
        }),
      }));
      return { labels, series };
    }

    return {
      labels: rows.map((r) => stripTags(r[labelCol] ?? '')),
      series: normalized.map((col) => ({
        name: col.label,
        key: col.key,
        color: col.color,
        data: rows.map((r) => toNumber(r[col.key])),
      })),
    };
  }

  function renderChartEngine(host, config, data) {
    const engine = config.engine || 'chartjs';
    const chartType = config.chartType || 'bar';
    const title = config.title || '';
    const height = Number(config.options?.height || 360);

    if (engine === 'google' && window.google?.charts) {
      window.google.charts.load('current', { packages: ['corechart'] });
      window.google.charts.setOnLoadCallback(() => {
        const matrix = [['Categoría', ...data.series.map((s) => s.name)]];
        data.labels.forEach((lbl, i) => matrix.push([lbl, ...data.series.map((s) => s.data[i] ?? 0)]));
        const dt = window.google.visualization.arrayToDataTable(matrix);
        const map = { bar: 'ColumnChart', line: 'LineChart', area: 'AreaChart', pie: 'PieChart' };
        const Ctor = window.google.visualization[map[chartType] || 'ColumnChart'];
        new Ctor(host).draw(dt, { title, height, colors: data.series.map((s) => s.color) });
      });
      return () => {
        host.innerHTML = '';
      };
    }

    if (engine === 'highcharts' && window.Highcharts) {
      const map = { bar: 'column', line: 'line', area: 'area', pie: 'pie' };
      const resolved = map[chartType] || 'column';
      const hcSeries =
        resolved === 'pie'
          ? [{ name: data.series[0]?.name || title, data: data.labels.map((l, i) => ({ name: l, y: data.series[0]?.data?.[i] ?? 0 })) }]
          : data.series.map((s) => ({ name: s.name, data: s.data, color: s.color }));
      const inst = window.Highcharts.chart(host, {
        chart: { type: resolved, height },
        title: { text: title },
        xAxis: { categories: data.labels },
        series: hcSeries,
        credits: { enabled: false },
      });
      return () => inst.destroy();
    }

    if (engine === 'apexcharts' && window.ApexCharts) {
      host.innerHTML = '';
      const map = { bar: 'bar', line: 'line', area: 'area', pie: 'pie', donut: 'donut', radar: 'radar' };
      const resolved = map[chartType] || 'bar';
      const isPie = resolved === 'pie' || resolved === 'donut';
      const inst = new window.ApexCharts(host, {
        chart: { type: resolved, height },
        title: { text: title },
        labels: isPie ? data.labels : undefined,
        xaxis: isPie ? undefined : { categories: data.labels },
        series: isPie ? data.series[0]?.data || [] : data.series.map((s) => ({ name: s.name, data: s.data })),
      });
      inst.render();
      return () => inst.destroy();
    }

    if (window.Chart) {
      host.innerHTML = '';
      const canvas = document.createElement('canvas');
      canvas.style.maxHeight = `${height}px`;
      host.appendChild(canvas);
      const map = { bar: 'bar', line: 'line', area: 'line', pie: 'pie', doughnut: 'doughnut', radar: 'radar' };
      const resolved = map[chartType] || 'bar';
      const inst = new window.Chart(canvas.getContext('2d'), {
        type: resolved,
        data: {
          labels: data.labels,
          datasets: data.series.map((s) => ({
            label: s.name,
            data: s.data,
            backgroundColor: resolved === 'pie' || resolved === 'doughnut' ? DEFAULT_PALETTE : s.color,
            borderColor: s.color,
            fill: chartType === 'area',
            tension: 0.25,
          })),
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { title: { display: Boolean(title), text: title } },
        },
      });
      return () => inst.destroy();
    }

    host.innerHTML = '<div class="twp-alert twp-alert-warning">Librería de gráficos cargando...</div>';
    return () => {};
  }

  function mountChart(container, config) {
    let cleanup = null;

    function draw(data) {
      if (typeof cleanup === 'function') cleanup();
      cleanup = renderChartEngine(container, config, data);
    }

    fetch(`${config.restUrl}/charts/${config.chartId}/data`, {
      headers: { 'X-WP-Nonce': config.nonce || '' },
    })
      .then((r) => r.json())
      .then((body) => {
        if (body.labels && body.series) {
          draw({ labels: body.labels, series: body.series });
        } else {
          container.innerHTML = `<div class="twp-alert twp-alert-error">${escHtml(body?.message || 'Sin datos para graficar.')}</div>`;
        }
      })
      .catch((err) => {
        container.innerHTML = `<div class="twp-alert twp-alert-error">${escHtml(err.message)}</div>`;
      });

    if (config.followFiltering) {
      window.addEventListener('tablaswp:filtered', (ev) => {
        if (Number(ev.detail?.tableId) !== Number(config.tableId)) return;
        draw(transformRowsForChart(Array.isArray(ev.detail.rows) ? ev.detail.rows : [], config));
      });
    }
  }

  function bootstrapAll() {
    document.querySelectorAll('.tablaswp-mount[data-config]').forEach((node) => {
      if (node.dataset.twpMounted === '1') return;
      node.dataset.twpMounted = '1';
      try {
        mountTable(node, JSON.parse(node.dataset.config || '{}'));
      } catch (err) {
        node.innerHTML = `<div class="twp-alert twp-alert-error">${escHtml(err.message)}</div>`;
      }
    });

    document.querySelectorAll('.tablaswp-chart-mount[data-chart-config]').forEach((node) => {
      if (node.dataset.twpMounted === '1') return;
      node.dataset.twpMounted = '1';
      try {
        mountChart(node, JSON.parse(node.dataset.chartConfig || '{}'));
      } catch (err) {
        node.innerHTML = `<div class="twp-alert twp-alert-error">${escHtml(err.message)}</div>`;
      }
    });
  }

  window.TablasWPFrontend = { bootstrapAll, renderChartEngine, transformRowsForChart };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootstrapAll);
  } else {
    bootstrapAll();
  }
})();
