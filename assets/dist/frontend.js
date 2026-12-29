/**
 * TablasWP Frontend Runtime v1.3.0 (Zero-Build ES6+):
 * - Diseño compacto sin columna "+" ni filtros internos por columna
 * - Título visible/ocultable, textos configurables, botones y skins personalizables
 * - Impresión / PDF exclusiva de los datos de la tabla (iframe aislado)
 * - Exportación CSV, TXT, Excel, JSON y Copiar + Edición Inline/Modal + Gráficos Multi-Motor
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

  const ICONS = {
    none: '',
    download: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
    copy: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
    csv: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>',
    txt: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="12" y1="17" x2="8" y2="17"/></svg>',
    excel: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="9" y1="3" x2="9" y2="21"/></svg>',
    json: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>',
    print: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>',
    plus: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>',
    link: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
    eye: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',
    chevronLeft: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>',
    chevronRight: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>',
    chevronDown: '<svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>',
  };

  function getIconSvg(name) {
    if (!name || name === 'none') return '';
    return ICONS[name] || '';
  }

  function renderCellHtml(col, rawValue, buttonIcons) {
    const str = String(rawValue ?? '');
    if (!str) return '';
    if (str.includes('twp-woo-atc')) return str;

    switch (col.column_type) {
      case 'email':
        return `<a href="mailto:${escHtml(str)}">${escHtml(str)}</a>`;
      case 'link':
        return `<a href="${escHtml(str)}" target="_blank" rel="noopener noreferrer">${escHtml(str)}</a>`;
      case 'image':
        return `<img src="${escHtml(str)}" alt="${escHtml(col.display_header || '')}" class="twp-cell-img" loading="lazy" />`;
      case 'attachment':
        return `<a href="${escHtml(str)}" target="_blank" rel="noopener noreferrer" class="twp-btn">${getIconSvg(buttonIcons?.cell_btn || 'download')}Descargar</a>`;
      case 'button': {
        if (str.trim().startsWith('<')) return str;
        const iconHtml = getIconSvg(buttonIcons?.cell_btn ?? 'link');
        return `<a href="${escHtml(str)}" class="twp-btn twp-btn-primary" target="_blank" rel="noopener noreferrer">${iconHtml}${escHtml(col.settings?.button_label || 'Abrir')}</a>`;
      }
      default:
        return escHtml(str);
    }
  }

  function exportCsv(columns, rows, filename) {
    const headers = columns.map((c) => `"${String(c.display_header || c.orig_header).replace(/"/g, '""')}"`);
    const lines = [headers.join(',')];
    rows.forEach((r) => {
      lines.push(columns.map((c) => `"${stripTags(r[c.orig_header] ?? '').replace(/"/g, '""')}"`).join(','));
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

  /**
   * Imprime o guarda como PDF ÚNICAMENTE los datos de la tabla mediante un iframe aislado
   * (sin cabeceras, menús ni contenido del resto de la página de WordPress).
   */
  function printTableOnly(title, showTitle, columns, rows, totals) {
    const th = columns.map((c) => `<th>${escHtml(c.display_header || c.orig_header)}</th>`).join('');
    const tb = rows
      .map((r) => `<tr>${columns.map((c) => `<td>${escHtml(stripTags(r[c.orig_header] ?? ''))}</td>`).join('')}</tr>`)
      .join('');
    const hasTotals = totals && Object.keys(totals).length > 0;
    const tf = hasTotals
      ? `<tfoot><tr>${columns
          .map((c) => {
            const t = totals[c.orig_header];
            return `<td>${t ? escHtml(`${t.operation}: ${t.value}`) : ''}</td>`;
          })
          .join('')}</tr></tfoot>`
      : '';

    const docHtml = `<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8" />
<title>${escHtml(title || 'Tabla')}</title>
<style>
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #0f172a; margin: 16px; }
  h2 { margin: 0 0 12px 0; font-size: 16px; }
  table { width: 100%; border-collapse: collapse; font-size: 12px; }
  th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; }
  th { background: #f1f5f9; font-weight: 700; }
  tbody tr:nth-child(even) { background: #f8fafc; }
  tfoot td { background: #f1f5f9; font-weight: 700; }
  @page { margin: 12mm; }
</style>
</head>
<body>
  ${showTitle && title ? `<h2>${escHtml(title)}</h2>` : ''}
  <table>
    <thead><tr>${th}</tr></thead>
    <tbody>${tb}</tbody>
    ${tf}
  </table>
</body>
</html>`;

    const iframe = document.createElement('iframe');
    iframe.style.position = 'fixed';
    iframe.style.right = '0';
    iframe.style.bottom = '0';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    document.body.appendChild(iframe);

    const frameDoc = iframe.contentWindow.document;
    frameDoc.open();
    frameDoc.write(docHtml);
    frameDoc.close();

    setTimeout(() => {
      iframe.contentWindow.focus();
      iframe.contentWindow.print();
      setTimeout(() => iframe.remove(), 1200);
    }, 120);
  }

  /**
   * Aplica overrides visuales configurados por tabla (colores del skin, textos y botones).
   */
  function applyCustomStyles(container, styleConfig) {
    if (!styleConfig || typeof styleConfig !== 'object') return;
    const map = {
      table_bg: '--twp-bg',
      text_color: '--twp-text',
      header_bg: '--twp-header-bg',
      header_text: '--twp-header-text',
      row_hover_bg: '--twp-row-hover',
      border_color: '--twp-border',
      accent_color: '--twp-accent',
      title_color: '--twp-title-color',
      title_weight: '--twp-title-weight',
      btn_bg: '--twp-btn-bg',
      btn_color: '--twp-btn-color',
      btn_border: '--twp-btn-border',
      btn_hover_bg: '--twp-btn-hover-bg',
      btn_hover_color: '--twp-btn-hover-color',
      btn_weight: '--twp-btn-weight',
    };

    Object.entries(map).forEach(([key, cssVar]) => {
      if (styleConfig[key]) {
        container.style.setProperty(cssVar, String(styleConfig[key]));
      }
    });

    // Asegurar que botones primarios y enlaces-botón respeten los colores de botón configurados.
    if (styleConfig.btn_bg) {
      container.style.setProperty('--twp-btn-primary-bg', String(styleConfig.btn_bg));
    }
    if (styleConfig.btn_color) {
      container.style.setProperty('--twp-btn-primary-color', String(styleConfig.btn_color));
    }

    if (styleConfig.title_size) container.style.setProperty('--twp-title-size', `${Number(styleConfig.title_size)}px`);
    if (styleConfig.text_size) container.style.setProperty('--twp-text-size', `${Number(styleConfig.text_size)}px`);
    if (styleConfig.btn_size) container.style.setProperty('--twp-btn-size', `${Number(styleConfig.btn_size)}px`);
    if (styleConfig.btn_radius !== undefined && styleConfig.btn_radius !== '') {
      container.style.setProperty('--twp-btn-radius', `${Number(styleConfig.btn_radius)}px`);
    }
    if (styleConfig.btn_density === 'compact') {
      container.style.setProperty('--twp-btn-pad', '3px 8px');
    } else if (styleConfig.btn_density === 'large') {
      container.style.setProperty('--twp-btn-pad', '7px 14px');
    } else if (styleConfig.btn_density === 'normal') {
      container.style.setProperty('--twp-btn-pad', '5px 11px');
    }
  }

  /* =========================================================================
   * 1. MOTOR DE TABLAS FRONTEND ([tablaswp])
   * =======================================================================*/
  function mountTable(container, config) {
    applyCustomStyles(container, config.styleConfig);

    const tx = {
      search_placeholder: 'Buscar...',
      btn_export: 'Exportar',
      btn_copy: 'Copiar',
      btn_csv: 'CSV',
      btn_txt: 'TXT',
      btn_excel: 'Excel',
      btn_json: 'JSON',
      btn_print: 'Imprimir / PDF',
      btn_add_row: 'Nueva fila',
      empty_text: 'No se encontraron registros.',
      prev_text: 'Anterior',
      next_text: 'Siguiente',
      ...(config.texts || {}),
    };

    const btnIcons = {
      export: 'download',
      print: 'print',
      add_row: 'plus',
      prev: 'chevronLeft',
      next: 'chevronRight',
      cell_btn: 'link',
      ...(config.buttonIcons || {}),
    };

    const showTitle = config.showTitle !== false;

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
      sortCol: '',
      sortDir: 'ASC',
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

  function normalizeDateForInput(val) {
    const str = String(val ?? '').trim();
    if (!str) return '';
    if (/^\d{4}-\d{2}-\d{2}/.test(str)) return str.slice(0, 10);
    const dmy = str.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/);
    if (dmy) {
      return `${dmy[3]}-${dmy[2].padStart(2, '0')}-${dmy[1].padStart(2, '0')}`;
    }
    return str;
  }

  function getInputTypeForCol(col) {
    switch (col.column_type) {
      case 'date':
        return 'date';
      case 'int':
      case 'float':
        return 'number';
      case 'email':
        return 'email';
      case 'link':
      case 'image':
      case 'button':
      case 'attachment':
        return 'url';
      default:
        return 'text';
    }
  }

  function openRowModal(row) {
      const cols = getVisibleColumns().filter((c) => c.editable !== false && c.column_type !== 'formula');
      const backdrop = document.createElement('div');
      backdrop.className = 'twp-modal-backdrop';
      backdrop.innerHTML = `
        <div class="twp-modal">
          <h3 style="margin-top:0;">${row && row._row_id ? 'Editar fila' : escHtml(tx.btn_add_row)}</h3>
          <form class="twp-modal-form">
            ${cols
              .map((c) => {
                const inputType = getInputTypeForCol(c);
                const rawVal = row ? row[c.orig_header] ?? '' : '';
                const val = inputType === 'date' ? normalizeDateForInput(rawVal) : rawVal;
                const stepAttr = c.column_type === 'float' ? ' step="any"' : '';
                return `
              <div class="twp-modal-field">
                <label>${escHtml(c.display_header || c.orig_header)}</label>
                <input type="${inputType}"${stepAttr} class="twp-input" name="${escHtml(c.orig_header)}" value="${escHtml(val)}" />
              </div>`;
              })
              .join('')}
            <div class="twp-toolbar-actions" style="justify-content:flex-end;margin-top:0.9rem;">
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
      const tools = Array.isArray(config.tableTools) ? config.tableTools : ['copy', 'csv', 'txt', 'excel', 'json', 'print'];
      const totalPages = Math.max(1, Math.ceil(state.filteredRecords / state.perPage));
      const hasTotals = Object.keys(state.totals).length > 0;
      const hasEditableCols =
        visibleCols.length === 0 || visibleCols.some((c) => c.editable !== false && c.column_type !== 'formula');
      const canEditUi = Boolean(config.editable) && hasEditableCols;
      const colSpan = visibleCols.length + (canEditUi ? 1 : 0);

      const styleTag = container.querySelector('style');
      const preservedStyle = styleTag ? styleTag.outerHTML : '';

      const hasExportOptions = ['copy', 'csv', 'txt', 'excel', 'json'].some((k) => tools.includes(k));

      container.innerHTML = `${preservedStyle}
        <div class="twp-grid-root">
          <div class="twp-toolbar">
            ${showTitle ? `<h3 class="twp-title">${escHtml(config.title || '')}</h3>` : '<div></div>'}
            <div class="twp-toolbar-actions">
              <input type="search" class="twp-input twp-global-search" placeholder="${escHtml(tx.search_placeholder)}" value="${escHtml(state.search)}" />
              ${
                hasExportOptions
                  ? `<div class="twp-export-dropdown">
                      <button type="button" class="twp-btn twp-export-toggle">${getIconSvg(btnIcons.export)}<span>${escHtml(tx.btn_export)}</span>${ICONS.chevronDown}</button>
                      <div class="twp-export-menu">
                        ${tools.includes('csv') ? `<button type="button" class="twp-export-item twp-tool-csv">${ICONS.csv}<span>${escHtml(tx.btn_csv)}</span></button>` : ''}
                        ${tools.includes('txt') ? `<button type="button" class="twp-export-item twp-tool-txt">${ICONS.txt}<span>${escHtml(tx.btn_txt)}</span></button>` : ''}
                        ${tools.includes('excel') ? `<button type="button" class="twp-export-item twp-tool-excel">${ICONS.excel}<span>${escHtml(tx.btn_excel)}</span></button>` : ''}
                        ${tools.includes('json') ? `<button type="button" class="twp-export-item twp-tool-json">${ICONS.json}<span>${escHtml(tx.btn_json)}</span></button>` : ''}
                        ${tools.includes('copy') ? `<button type="button" class="twp-export-item twp-tool-copy">${ICONS.copy}<span>${escHtml(tx.btn_copy)}</span></button>` : ''}
                      </div>
                    </div>`
                  : ''
              }
              ${tools.includes('print') || tools.includes('pdf') ? `<button type="button" class="twp-btn twp-tool-print">${getIconSvg(btnIcons.print)}<span>${escHtml(tx.btn_print)}</span></button>` : ''}
              ${canEditUi ? `<button type="button" class="twp-btn twp-btn-primary twp-add-row">${getIconSvg(btnIcons.add_row)}<span>${escHtml(tx.btn_add_row)}</span></button>` : ''}
            </div>
          </div>
          ${state.toast ? `<div class="twp-alert">${escHtml(state.toast)}</div>` : ''}
          ${state.error ? `<div class="twp-alert twp-alert-error">${escHtml(state.error)}</div>` : ''}
          <div class="twp-table-scroll">
            <table class="twp-table">
              <thead>
                <tr>
                  ${visibleCols
                    .map((col) => {
                      const hide = Array.isArray(col.responsive_hide) ? col.responsive_hide.map((b) => `twp-hide-${b}`).join(' ') : '';
                      const arrow = state.sortCol === col.orig_header ? (state.sortDir === 'ASC' ? ' ▲' : ' ▼') : '';
                      return `<th class="${col.sortable !== false ? 'twp-sortable' : ''} ${hide}" data-sort="${escHtml(col.orig_header)}">${escHtml(col.display_header || col.orig_header)}${arrow}</th>`;
                    })
                    .join('')}
                  ${canEditUi ? '<th class="twp-col-actions">Acciones</th>' : ''}
                </tr>
              </thead>
              <tbody>
                ${
                  state.loading
                    ? `<tr><td colspan="${colSpan}">Cargando datos...</td></tr>`
                    : state.rows.length === 0
                      ? `<tr><td colspan="${colSpan}">${escHtml(tx.empty_text)}</td></tr>`
                      : state.rows
                          .map((row, idx) => {
                            const fmt = state.formatting[idx] || {};
                            let html = `<tr class="${escHtml(fmt.row_class || '')}">`;
                            visibleCols.forEach((col) => {
                              const key = col.orig_header;
                              const cellFmt = fmt.cells?.[key] || {};
                              const hide = Array.isArray(col.responsive_hide) ? col.responsive_hide.map((b) => `twp-hide-${b}`).join(' ') : '';
                              const canInline = canEditUi && config.inlineEditing && col.editable !== false && col.column_type !== 'formula';
                              const inlineStyle = cellFmt.style
                                ? Object.entries(cellFmt.style)
                                    .map(([k, v]) => `${k.replace(/[A-Z]/g, (m) => '-' + m.toLowerCase())}:${v}`)
                                    .join(';')
                                : '';
                              const colLabel = col.display_header || col.orig_header;
                              html += `<td class="${escHtml(col.css_class || '')} ${escHtml(cellFmt.css_class || '')} ${hide} ${canInline ? 'twp-cell-editable' : ''}" style="${escHtml(inlineStyle)}" data-label="${escHtml(colLabel)}" data-row-idx="${idx}" data-col-key="${escHtml(key)}">${renderCellHtml(col, row[key], btnIcons)}</td>`;
                            });
                            if (canEditUi) {
                              html += `<td class="twp-col-actions" data-label="Acciones"><button type="button" class="twp-btn twp-edit-row" data-idx="${idx}">Editar</button> <button type="button" class="twp-btn twp-del-row" data-id="${Number(row._row_id || 0)}">Eliminar</button></td>`;
                            }
                            html += '</tr>';
                            return html;
                          })
                          .join('')
                }
              </tbody>
              ${
                hasTotals
                  ? `<tfoot><tr>${visibleCols
                      .map((c) => {
                        const t = state.totals[c.orig_header];
                        const colLabel = c.display_header || c.orig_header;
                        return `<td data-label="${escHtml(colLabel)}">${t ? escHtml(`${t.operation}: ${t.value}`) : ''}</td>`;
                      })
                      .join('')}${canEditUi ? '<td class="twp-col-actions"></td>' : ''}</tr></tfoot>`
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
              <button type="button" class="twp-btn twp-prev-page" ${state.page <= 1 ? 'disabled' : ''}>${getIconSvg(btnIcons.prev)}<span>${escHtml(tx.prev_text)}</span></button>
              <span>Página ${state.page} de ${totalPages}</span>
              <button type="button" class="twp-btn twp-next-page" ${state.page >= totalPages ? 'disabled' : ''}><span>${escHtml(tx.next_text)}</span>${getIconSvg(btnIcons.next)}</button>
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

      // Export dropdown toggle
      const expDropdown = container.querySelector('.twp-export-dropdown');
      const expToggle = container.querySelector('.twp-export-toggle');
      if (expDropdown && expToggle) {
        expToggle.addEventListener('click', (e) => {
          e.stopPropagation();
          expDropdown.classList.toggle('is-open');
        });
        document.addEventListener(
          'click',
          () => {
            expDropdown.classList.remove('is-open');
          },
          { once: false }
        );
      }

      container.querySelector('.twp-tool-copy')?.addEventListener('click', async () => {
        expDropdown?.classList.remove('is-open');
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
      container.querySelector('.twp-tool-csv')?.addEventListener('click', () => {
        expDropdown?.classList.remove('is-open');
        exportCsv(visibleCols, state.rows, config.title);
      });
      container.querySelector('.twp-tool-txt')?.addEventListener('click', () => {
        expDropdown?.classList.remove('is-open');
        exportTxt(visibleCols, state.rows, config.title);
      });
      container.querySelector('.twp-tool-excel')?.addEventListener('click', () => {
        expDropdown?.classList.remove('is-open');
        exportExcel(visibleCols, state.rows, config.title);
      });
      container.querySelector('.twp-tool-json')?.addEventListener('click', () => {
        expDropdown?.classList.remove('is-open');
        exportJson(visibleCols, state.rows, config.title);
      });
      container.querySelector('.twp-tool-print')?.addEventListener('click', () =>
        printTableOnly(config.title, showTitle, visibleCols, state.rows, state.totals)
      );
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
            const colObj = visibleCols.find((c) => c.orig_header === key) || {};
            const input = document.createElement('input');
            const inputType = getInputTypeForCol(colObj);
            input.type = inputType;
            if (colObj.column_type === 'float') input.step = 'any';
            input.className = 'twp-input';
            input.value = inputType === 'date' ? normalizeDateForInput(row[key]) : String(row[key] ?? '');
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
