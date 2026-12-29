/**
 * TablasWP Admin SPA — Estilo Moderno wpDataTables (Zero-Build ES6+)
 * - Listado de tablas con exportación rápida (CSV, TXT, JSON, Excel) y copiado de shortcodes
 * - Constructor visual de tablas con tarjetas de fuentes, importación Drag & Drop (.csv, .txt, .tsv, .json),
 *   editor de columnas/fórmulas, hoja de cálculo visual, selector visual de 7 Skins y Vista Previa en Vivo
 * - Constructor visual de Gráficos (Chart.js, Google Charts, Highcharts, ApexCharts) con auto-detección de columnas
 */
(function () {
  'use strict';

  const cfg = window.TablasWPAdmin || {};
  const REST = cfg.restUrl || '';
  const NONCE = cfg.nonce || '';
  const ADMIN_URL = cfg.adminUrl || '';

  const SOURCE_CARDS = [
    { value: 'simple', icon: '📊', title: 'Tabla Simple', desc: 'Hoja de cálculo editable e importación CSV/TXT/JSON' },
    { value: 'csv', icon: '📄', title: 'CSV / TXT Remoto', desc: 'Conecta un archivo CSV o TXT por URL o servidor' },
    { value: 'excel', icon: '📗', title: 'Excel (.xlsx / .xls)', desc: 'Lee hojas de cálculo Excel directamente' },
    { value: 'google_sheets', icon: '🟢', title: 'Google Sheets', desc: 'Sincroniza hojas públicas de Google Sheets' },
    { value: 'json', icon: '🧩', title: 'JSON Feed', desc: 'Consume APIs o archivos JSON estructurados' },
    { value: 'xml', icon: '🏷️', title: 'XML Feed', desc: 'Importa nodos desde documentos XML' },
    { value: 'sql', icon: '🗄️', title: 'Consulta SQL', desc: 'Consultas SELECT sobre la base de datos WordPress' },
    { value: 'wp_query', icon: '📝', title: 'WordPress / CPT', desc: 'Entradas, páginas y Custom Post Types' },
    { value: 'woocommerce', icon: '🛒', title: 'WooCommerce', desc: 'Catálogo de productos con Añadir al carrito' },
  ];

  const SKIN_META = [
    { id: 'material', label: 'Material', bg: 'linear-gradient(135deg,#1976d2,#42a5f5)' },
    { id: 'light', label: 'Light', bg: 'linear-gradient(135deg,#f8fafc,#e2e8f0)' },
    { id: 'dark', label: 'Dark', bg: 'linear-gradient(135deg,#0f172a,#334155)' },
    { id: 'minimal', label: 'Minimal', bg: 'linear-gradient(135deg,#ffffff,#cbd5e1)' },
    { id: 'prism', label: 'Prism', bg: 'linear-gradient(135deg,#4f46e5,#9333ea)' },
    { id: 'aurora', label: 'Aurora', bg: 'linear-gradient(135deg,#0f766e,#0284c7)' },
    { id: 'editorial', label: 'Editorial', bg: 'linear-gradient(135deg,#f5f0e6,#b45309)' },
  ];

  const COL_TYPES = ['string', 'int', 'float', 'date', 'link', 'email', 'image', 'button', 'select', 'attachment', 'formula'];

  function esc(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function stripTags(s) {
    return String(s ?? '').replace(/<[^>]+>/g, '');
  }

  async function api(path, options = {}) {
    const res = await fetch(`${REST}${path}`, {
      ...options,
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': NONCE,
        ...(options.headers || {}),
      },
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(body?.message || `Error HTTP ${res.status}`);
    }
    return body;
  }

  function copyShortcode(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
      const orig = btn.textContent;
      btn.textContent = '¡Copiado!';
      setTimeout(() => (btn.textContent = orig), 1500);
    });
  }

  function showNotice(container, message, type = 'success') {
    const box = container.querySelector('.twp-notice-slot');
    if (!box) return;
    box.innerHTML = message ? `<div class="twp-notice twp-notice-${type}">${esc(message)}</div>` : '';
  }

  /* =========================================================================
   * UTILIDADES DE IMPORTACIÓN (CSV / TXT / TSV / JSON) Y EXPORTACIÓN
   * =======================================================================*/
  function detectDelimiter(text) {
    const firstLine = text.split(/\r?\n/)[0] || '';
    const candidates = [',', ';', '\t', '|'];
    let best = ',';
    let maxCount = 0;
    candidates.forEach((d) => {
      const count = firstLine.split(d).length - 1;
      if (count > maxCount) {
        maxCount = count;
        best = d;
      }
    });
    return best;
  }

  function parseDelimitedText(text, delimiter, hasHeaders = true) {
    const clean = text.replace(/^\uFEFF/, '').trim();
    if (!clean) return { columns: [], rows: [] };

    const sep = delimiter === 'auto' ? detectDelimiter(clean) : delimiter === '\\t' ? '\t' : delimiter;
    const matrix = [];
    let row = [];
    let field = '';
    let inQuotes = false;

    for (let i = 0; i < clean.length; i++) {
      const ch = clean[i];
      const next = clean[i + 1];
      if (inQuotes) {
        if (ch === '"' && next === '"') {
          field += '"';
          i++;
        } else if (ch === '"') {
          inQuotes = false;
        } else {
          field += ch;
        }
      } else if (ch === '"') {
        inQuotes = true;
      } else if (ch === sep) {
        row.push(field.trim());
        field = '';
      } else if (ch === '\r' && next === '\n') {
        row.push(field.trim());
        matrix.push(row);
        row = [];
        field = '';
        i++;
      } else if (ch === '\n' || ch === '\r') {
        row.push(field.trim());
        matrix.push(row);
        row = [];
        field = '';
      } else {
        field += ch;
      }
    }
    if (field.length > 0 || row.length > 0) {
      row.push(field.trim());
      matrix.push(row);
    }

    if (matrix.length === 0) return { columns: [], rows: [] };

    let rawHeaders;
    let dataLines;
    if (hasHeaders) {
      rawHeaders = matrix[0];
      dataLines = matrix.slice(1);
    } else {
      rawHeaders = matrix[0].map((_, idx) => `col_${idx + 1}`);
      dataLines = matrix;
    }

    const keys = rawHeaders.map((h, idx) => {
      const slug = String(h || '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[^a-z0-9_]+/g, '_')
        .replace(/^_|_$/g, '');
      return slug || `col_${idx + 1}`;
    });

    const rows = dataLines
      .filter((line) => line.some((v) => v !== ''))
      .map((line) => {
        const obj = {};
        keys.forEach((k, idx) => {
          obj[k] = line[idx] ?? '';
        });
        return obj;
      });

    const columns = keys.map((k, idx) => {
      const sample = rows.slice(0, 10).map((r) => r[k]).filter((v) => v !== '');
      const allNumeric = sample.length > 0 && sample.every((v) => !Number.isNaN(Number(String(v).replace(',', '.'))));
      return {
        orig_header: k,
        display_header: rawHeaders[idx] || k,
        column_type: allNumeric ? 'float' : 'string',
        visible: true,
        sortable: true,
        filterable: true,
        editable: true,
        formula: '',
        calc_total: '',
      };
    });

    return { columns, rows };
  }

  function parseImportedFile(filename, content, delimiter, hasHeaders) {
    if (filename.toLowerCase().endsWith('.json')) {
      const parsed = JSON.parse(content);
      const arr = Array.isArray(parsed) ? parsed : Array.isArray(parsed.data) ? parsed.data : [];
      if (arr.length === 0) return { columns: [], rows: [] };
      const keys = Object.keys(arr[0]).filter((k) => !k.startsWith('_'));
      const columns = keys.map((k) => ({
        orig_header: k,
        display_header: k,
        column_type: typeof arr[0][k] === 'number' ? 'float' : 'string',
        visible: true,
        sortable: true,
        filterable: true,
        editable: true,
        formula: '',
        calc_total: '',
      }));
      return { columns, rows: arr };
    }
    return parseDelimitedText(content, delimiter, hasHeaders);
  }

  function triggerDownload(blob, filename) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  function exportDataset(format, columns, rows, baseName) {
    const safeName = (baseName || 'tablaswp').replace(/[^a-zA-Z0-9_\-]+/g, '_');
    const cols = columns.filter((c) => c.visible !== false);

    if (format === 'json') {
      const cleanRows = rows.map((r) => {
        const obj = {};
        cols.forEach((c) => (obj[c.orig_header] = stripTags(r[c.orig_header] ?? '')));
        return obj;
      });
      triggerDownload(new Blob([JSON.stringify(cleanRows, null, 2)], { type: 'application/json;charset=utf-8;' }), `${safeName}.json`);
      return;
    }

    if (format === 'txt') {
      const header = cols.map((c) => c.display_header || c.orig_header).join('\t');
      const body = rows.map((r) => cols.map((c) => stripTags(r[c.orig_header] ?? '').replace(/[\r\n\t]+/g, ' ')).join('\t')).join('\n');
      triggerDownload(new Blob(['\uFEFF' + header + '\n' + body], { type: 'text/plain;charset=utf-8;' }), `${safeName}.txt`);
      return;
    }

    if (format === 'excel') {
      const th = cols.map((c) => `<th>${esc(c.display_header || c.orig_header)}</th>`).join('');
      const tb = rows.map((r) => `<tr>${cols.map((c) => `<td>${esc(stripTags(r[c.orig_header] ?? ''))}</td>`).join('')}</tr>`).join('');
      const html = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"/></head><body><table><thead><tr>${th}</tr></thead><tbody>${tb}</tbody></table></body></html>`;
      triggerDownload(new Blob([html], { type: 'application/vnd.ms-excel;charset=utf-8;' }), `${safeName}.xls`);
      return;
    }

    // Default: CSV
    const headers = cols.map((c) => `"${String(c.display_header || c.orig_header).replace(/"/g, '""')}"`).join(',');
    const lines = rows.map((r) => cols.map((c) => `"${stripTags(r[c.orig_header] ?? '').replace(/"/g, '""')}"`).join(','));
    triggerDownload(new Blob(['\uFEFF' + [headers, ...lines].join('\n')], { type: 'text/csv;charset=utf-8;' }), `${safeName}.csv`);
  }

  /* =========================================================================
   * 1. PANTALLA: TODAS LAS TABLAS (page=tablaswp)
   * =======================================================================*/
  function initTablesList(root) {
    let search = '';

    async function load() {
      root.innerHTML = `<div class="twp-notice-slot"></div><div class="twp-admin-card"><p>Cargando tablas...</p></div>`;
      try {
        const res = await api(`/tables?per_page=100&search=${encodeURIComponent(search)}`);
        const items = Array.isArray(res.items) ? res.items : [];

        root.innerHTML = `
          <div class="twp-notice-slot"></div>
          <div class="twp-admin-card">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px;">
              <input type="search" id="twp-list-search" class="regular-text" style="border-radius:8px;padding:6px 12px;" placeholder="Buscar tablas por título o slug..." value="${esc(search)}" />
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp-editor&tab=import" class="button">📥 Importar CSV / TXT / JSON</a>
                <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp-editor" class="button button-primary">+ Crear nueva tabla</a>
              </div>
            </div>
            ${
              items.length === 0
                ? `<div class="twp-notice twp-notice-info">Aún no has creado ninguna tabla. Haz clic en <strong>+ Crear nueva tabla</strong> o <strong>📥 Importar CSV / TXT / JSON</strong> para empezar.</div>`
                : `<table class="widefat striped">
                    <thead>
                      <tr>
                        <th style="width:60px;">ID</th>
                        <th>Título</th>
                        <th>Fuente</th>
                        <th>Skin</th>
                        <th>Shortcode</th>
                        <th>Acciones</th>
                      </tr>
                    </thead>
                    <tbody>
                      ${items
                        .map(
                          (t) => `
                        <tr>
                          <td><strong>#${t.id}</strong></td>
                          <td><a href="${esc(ADMIN_URL)}admin.php?page=tablaswp-editor&table_id=${t.id}"><strong>${esc(t.title)}</strong></a></td>
                          <td><span class="twp-badge">${esc(t.table_type)}</span></td>
                          <td><code>${esc(t.skin)}</code></td>
                          <td>
                            <span class="twp-shortcode-box">
                              <code>[tablaswp id="${t.id}"]</code>
                              <button type="button" class="button button-small twp-copy-sc" data-sc='[tablaswp id="${t.id}"]'>Copiar</button>
                            </span>
                          </td>
                          <td>
                            <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp-editor&table_id=${t.id}" class="button button-small button-primary">Editar</a>
                            <button type="button" class="button button-small twp-exp-quick" data-id="${t.id}" data-title="${esc(t.title)}">Exportar CSV</button>
                            <button type="button" class="button button-small twp-del-tbl" data-id="${t.id}">Eliminar</button>
                          </td>
                        </tr>`
                        )
                        .join('')}
                    </tbody>
                  </table>`
            }
          </div>`;

        root.querySelector('#twp-list-search')?.addEventListener('keydown', (e) => {
          if (e.key === 'Enter') {
            search = e.target.value;
            load();
          }
        });
        root.querySelectorAll('.twp-copy-sc').forEach((btn) => {
          btn.addEventListener('click', () => copyShortcode(btn.dataset.sc, btn));
        });
        root.querySelectorAll('.twp-exp-quick').forEach((btn) => {
          btn.addEventListener('click', async () => {
            try {
              const q = await api(`/tables/${btn.dataset.id}/query`, { method: 'POST', body: JSON.stringify({ page: 1, per_page: 500 }) });
              exportDataset('csv', q.columns || [], q.data || [], btn.dataset.title);
            } catch (err) {
              showNotice(root, err.message, 'error');
            }
          });
        });
        root.querySelectorAll('.twp-del-tbl').forEach((btn) => {
          btn.addEventListener('click', async () => {
            if (!window.confirm(`¿Eliminar la tabla #${btn.dataset.id} y todos sus datos y gráficos?`)) return;
            try {
              await api(`/tables/${btn.dataset.id}`, { method: 'DELETE' });
              load();
            } catch (err) {
              showNotice(root, err.message, 'error');
            }
          });
        });
      } catch (err) {
        root.innerHTML = `<div class="twp-notice twp-notice-error">${esc(err.message)}</div>`;
      }
    }

    load();
  }

  /* =========================================================================
   * 2. PANTALLA: CONSTRUCTOR VISUAL DE TABLAS (page=tablaswp-editor)
   * =======================================================================*/
  function initTableEditor(root) {
    const params = new URLSearchParams(window.location.search);
    let tableId = Number(params.get('table_id') || 0);
    let activeTab = params.get('tab') || 'source';
    let importPreview = null;
    let importDelimiter = 'auto';
    let importHasHeaders = true;
    let importMode = 'replace';

    let table = {
      title: '',
      table_type: 'simple',
      source_config: {},
      server_side: false,
      editable: false,
      inline_editing: false,
      user_only_rows: false,
      skin: cfg.defaultSkin || 'material',
      responsive: true,
      cache_ttl: 0,
      auto_refresh: 0,
      settings: {
        show_title: true,
        rows_per_page: cfg.defaultPerPage || 25,
        custom_css: '',
        table_tools: ['copy', 'csv', 'txt', 'excel', 'json', 'print'],
        texts: {},
        button_icons: {},
        style_config: {},
      },
      columns: [
        { orig_header: 'nombre', display_header: 'Nombre', column_type: 'string', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: '' },
        { orig_header: 'categoria', display_header: 'Categoría', column_type: 'string', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: '' },
        { orig_header: 'monto', display_header: 'Monto', column_type: 'float', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: 'SUM' },
      ],
    };

    let rowsList = [];
    let rowsSearch = '';
    let rowsSearchTimer = null;

    function normalizeDateForInput(val) {
      const str = String(val ?? '').trim();
      if (!str) return '';
      if (/^\d{4}-\d{2}-\d{2}/.test(str)) return str.slice(0, 10);
      const dmy = str.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/);
      if (dmy) return `${dmy[3]}-${dmy[2].padStart(2, '0')}-${dmy[1].padStart(2, '0')}`;
      return str;
    }

    function getAdminInputType(col) {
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

    function openAdminRowModal(rowObj) {
      const isEdit = Boolean(rowObj && rowObj._row_id);
      const editableCols = table.columns.filter((c) => c.column_type !== 'formula');
      const backdrop = document.createElement('div');
      backdrop.className = 'twp-admin-modal-backdrop';
      backdrop.innerHTML = `
        <div class="twp-admin-modal" role="dialog" aria-modal="true">
          <div class="twp-admin-modal-header">
            <h3>${isEdit ? `Editar Fila #${rowObj._row_id}` : 'Agregar Nueva Fila'}</h3>
            <button type="button" class="twp-admin-modal-close" aria-label="Cerrar">✕</button>
          </div>
          <form class="twp-admin-row-form">
            <div class="twp-form-grid">
              ${editableCols
                .map((c) => {
                  const inputType = getAdminInputType(c);
                  const rawVal = rowObj ? rowObj[c.orig_header] ?? '' : '';
                  const val = inputType === 'date' ? normalizeDateForInput(rawVal) : rawVal;
                  const stepAttr = c.column_type === 'float' ? ' step="any"' : '';
                  return `
                    <div class="twp-field">
                      <label>${esc(c.display_header || c.orig_header)} <span style="color:#94a3b8;font-weight:400;font-size:11px;">(${esc(c.column_type)})</span></label>
                      <input type="${inputType}"${stepAttr} name="${esc(c.orig_header)}" value="${esc(val)}" />
                    </div>`;
                })
                .join('')}
            </div>
            <div class="twp-admin-modal-footer">
              <button type="button" class="button twp-admin-modal-cancel">Cancelar</button>
              <button type="submit" class="button button-primary">${isEdit ? 'Guardar cambios' : 'Agregar fila'}</button>
            </div>
          </form>
        </div>`;

      const close = () => backdrop.remove();
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) close();
      });
      backdrop.querySelector('.twp-admin-modal-close').addEventListener('click', close);
      backdrop.querySelector('.twp-admin-modal-cancel').addEventListener('click', close);

      backdrop.querySelector('.twp-admin-row-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const submitBtn = e.target.querySelector('button[type="submit"]');
        submitBtn.disabled = true;
        const fd = new FormData(e.target);
        const data = {};
        editableCols.forEach((c) => {
          data[c.orig_header] = fd.get(c.orig_header) ?? '';
        });

        try {
          if (isEdit) {
            await api(`/tables/${tableId}/rows/${rowObj._row_id}`, {
              method: 'PUT',
              body: JSON.stringify({ data }),
            });
          } else {
            await api(`/tables/${tableId}/rows`, {
              method: 'POST',
              body: JSON.stringify({ data }),
            });
          }
          close();
          await loadRows();
          render();
          showNotice(root, isEdit ? 'Fila actualizada correctamente.' : 'Nueva fila agregada al inicio de la tabla.', 'success');
        } catch (err) {
          submitBtn.disabled = false;
          window.alert(err.message);
        }
      });

      document.body.appendChild(backdrop);
      const firstInput = backdrop.querySelector('input');
      if (firstInput) firstInput.focus();
    }

    async function loadExisting() {
      if (tableId > 0) {
        try {
          table = await api(`/tables/${tableId}`);
          if (!Array.isArray(table.columns)) table.columns = [];
          if (!table.source_config || typeof table.source_config !== 'object') table.source_config = {};
          if (!table.settings || typeof table.settings !== 'object') table.settings = {};
          if (!table.settings.texts || typeof table.settings.texts !== 'object') table.settings.texts = {};
          if (!table.settings.button_icons || typeof table.settings.button_icons !== 'object') table.settings.button_icons = {};
          if (!table.settings.style_config || typeof table.settings.style_config !== 'object') table.settings.style_config = {};
          if (table.settings.show_title === undefined) table.settings.show_title = true;
          await loadRows();
        } catch (err) {
          root.innerHTML = `<div class="twp-notice twp-notice-error">${esc(err.message)}</div>`;
          return;
        }
      }
      render();
    }

    async function loadRows() {
      if (tableId <= 0) return;
      try {
        const res = await api(`/tables/${tableId}/query`, {
          method: 'POST',
          body: JSON.stringify({ page: 1, per_page: 200, search: rowsSearch }),
        });
        rowsList = Array.isArray(res.data) ? res.data : [];
      } catch (_e) {
        rowsList = [];
      }
    }

    function renderSourceFields() {
      const sc = table.source_config || {};
      switch (table.table_type) {
        case 'simple':
          return `<div class="twp-notice twp-notice-info">Edita columnas y filas manualmente en las pestañas <strong>Columnas</strong> y <strong>Datos</strong>, o carga un archivo local en <strong>📥 Importar / Exportar</strong>.</div>`;
        case 'csv':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>URL o ruta en wp-content/uploads (.csv / .txt)</label><input type="text" data-sc="source" value="${esc(sc.source || '')}" placeholder="https://ejemplo.com/datos.csv" /></div>
              <div class="twp-field">
                <label>Delimitador</label>
                <select data-sc="delimiter">
                  <option value="," ${sc.delimiter === ',' || !sc.delimiter ? 'selected' : ''}>Coma (,)</option>
                  <option value=";" ${sc.delimiter === ';' ? 'selected' : ''}>Punto y coma (;)</option>
                  <option value="|" ${sc.delimiter === '|' ? 'selected' : ''}>Barra (|)</option>
                </select>
              </div>
            </div>`;
        case 'excel':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>URL o ruta del archivo Excel (.xlsx / .xls)</label><input type="text" data-sc="source" value="${esc(sc.source || '')}" /></div>
              <div class="twp-field"><label>Índice de Hoja (0 = primera)</label><input type="number" min="0" data-sc="sheet_index" value="${esc(sc.sheet_index ?? 0)}" /></div>
            </div>`;
        case 'google_sheets':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>URL pública de Google Sheets</label><input type="text" data-sc="spreadsheet_url" value="${esc(sc.spreadsheet_url || '')}" placeholder="https://docs.google.com/spreadsheets/d/..." /></div>
              <div class="twp-field"><label>GID de pestaña (por defecto 0)</label><input type="text" data-sc="gid" value="${esc(sc.gid || '0')}" /></div>
            </div>`;
        case 'json':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>URL o ruta JSON</label><input type="text" data-sc="source" value="${esc(sc.source || '')}" /></div>
              <div class="twp-field"><label>Nodo raíz (opcional, ej. data.items)</label><input type="text" data-sc="root_path" value="${esc(sc.root_path || '')}" /></div>
            </div>`;
        case 'xml':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>URL o ruta XML</label><input type="text" data-sc="source" value="${esc(sc.source || '')}" /></div>
              <div class="twp-field"><label>Nodo de fila (opcional)</label><input type="text" data-sc="row_node" value="${esc(sc.row_node || '')}" /></div>
            </div>`;
        case 'sql':
          return `<div class="twp-field"><label>Consulta SQL (solo SELECT)</label><textarea rows="4" class="code" data-sc="query" placeholder="SELECT ID, post_title, post_date FROM wp_posts WHERE post_status = 'publish' LIMIT 50">${esc(sc.query || '')}</textarea></div>`;
        case 'wp_query':
        case 'woocommerce':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>Post Type</label><input type="text" data-sc="post_type" value="${esc(table.table_type === 'woocommerce' ? 'product' : sc.post_type || 'post')}" ${table.table_type === 'woocommerce' ? 'readonly' : ''} /></div>
              <div class="twp-field"><label>Máximo de registros</label><input type="number" min="1" max="500" data-sc="posts_per_page" value="${esc(sc.posts_per_page || 50)}" /></div>
              <div class="twp-field"><label>Estado</label><input type="text" data-sc="post_status" value="${esc(sc.post_status || 'publish')}" /></div>
            </div>`;
        default:
          return '';
      }
    }

    function render() {
      const scText = tableId > 0 ? `[tablaswp id="${tableId}"]` : '';

      root.innerHTML = `
        <div class="twp-notice-slot"></div>
        <div class="twp-admin-card">
          <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
              <strong style="font-size:15px;">${tableId > 0 ? `Tabla #${tableId}: ${esc(table.title)}` : 'Nueva Tabla'}</strong>
              ${
                scText
                  ? `<span class="twp-shortcode-box"><code>${esc(scText)}</code> <button type="button" class="button button-small" id="twp-copy-editor-sc">Copiar Shortcode</button></span>`
                  : ''
              }
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp" class="button">← Todas las Tablas</a>
              <button type="button" class="button button-primary" id="twp-save-table-btn">💾 Guardar Tabla</button>
            </div>
          </div>

          <div class="twp-tabs">
            <button type="button" class="twp-tab-btn ${activeTab === 'source' ? 'is-active' : ''}" data-tab="source">1. Fuente de Datos</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'import' ? 'is-active' : ''}" data-tab="import">📥 Importar / Exportar (CSV, TXT, JSON)</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'columns' ? 'is-active' : ''}" data-tab="columns">2. Columnas (${table.columns.length})</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'rows' ? 'is-active' : ''}" data-tab="rows">3. Datos (${rowsList.length})</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'design' ? 'is-active' : ''}" data-tab="design">4. Diseño y Skins</button>
            ${tableId > 0 ? `<button type="button" class="twp-tab-btn ${activeTab === 'preview' ? 'is-active' : ''}" data-tab="preview">👁️ Vista Previa</button>` : ''}
          </div>

          ${
            activeTab === 'source'
              ? `
            <div class="twp-field" style="margin-bottom:18px;max-width:520px;">
              <label>Nombre / Título de la Tabla</label>
              <input type="text" id="twp-f-title" value="${esc(table.title)}" placeholder="Ej. Reporte de Ventas 2026" />
            </div>
            <label style="display:block;font-weight:700;margin-bottom:8px;font-size:13px;">Elige el origen de datos</label>
            <div class="twp-source-grid">
              ${SOURCE_CARDS.map(
                (c) => `
                <button type="button" class="twp-source-card ${table.table_type === c.value ? 'is-selected' : ''}" data-pick-source="${c.value}">
                  <span class="twp-source-icon">${c.icon}</span>
                  <span class="twp-source-title">${esc(c.title)}</span>
                  <span class="twp-source-desc">${esc(c.desc)}</span>
                </button>`
              ).join('')}
            </div>
            ${renderSourceFields()}
            ${
              table.table_type !== 'simple'
                ? `<p style="margin-top:14px;">
                    <button type="button" class="button" id="twp-test-source-btn">Probar Conexión</button>
                    ${tableId > 0 ? '<button type="button" class="button" id="twp-sync-source-btn">Sincronizar Columnas</button>' : ''}
                  </p>`
                : ''
            }`
              : ''
          }

          ${
            activeTab === 'import'
              ? `
            <div class="twp-split-layout">
              <div>
                <h3 style="margin-top:0;">📥 Importar desde archivo local (.csv, .txt, .tsv, .json)</h3>
                <div class="twp-form-grid" style="margin-bottom:14px;">
                  <div class="twp-field">
                    <label>Delimitador (CSV / TXT)</label>
                    <select id="twp-imp-delim">
                      <option value="auto" ${importDelimiter === 'auto' ? 'selected' : ''}>Auto-detectar</option>
                      <option value="," ${importDelimiter === ',' ? 'selected' : ''}>Coma (,)</option>
                      <option value=";" ${importDelimiter === ';' ? 'selected' : ''}>Punto y coma (;)</option>
                      <option value="\\t" ${importDelimiter === '\\t' ? 'selected' : ''}>Tabulación (TXT / TSV)</option>
                      <option value="|" ${importDelimiter === '|' ? 'selected' : ''}>Barra vertical (|)</option>
                    </select>
                  </div>
                  <div class="twp-field">
                    <label>Modo de importación</label>
                    <select id="twp-imp-mode">
                      <option value="replace" ${importMode === 'replace' ? 'selected' : ''}>Reemplazar filas existentes</option>
                      <option value="append" ${importMode === 'append' ? 'selected' : ''}>Añadir filas al final</option>
                    </select>
                  </div>
                </div>
                <p><label><input type="checkbox" id="twp-imp-headers" ${importHasHeaders ? 'checked' : ''} /> La primera fila contiene los encabezados de columna</label></p>
                <div class="twp-dropzone" id="twp-dropzone">
                  <h4>Arrastra tu archivo aquí o haz clic para seleccionar</h4>
                  <p>Formatos soportados: <strong>.CSV, .TXT, .TSV, .JSON</strong></p>
                  <input type="file" id="twp-file-input" accept=".csv,.txt,.tsv,.json,text/csv,text/plain,application/json" style="display:none;" />
                  <button type="button" class="button button-primary" id="twp-pick-file-btn">Seleccionar archivo</button>
                </div>
                ${
                  importPreview
                    ? `<div class="twp-notice twp-notice-info" style="margin-top:14px;">
                        Archivo listo: <strong>${esc(importPreview.filename)}</strong> — ${importPreview.columns.length} columnas y ${importPreview.rows.length} filas detectadas.
                        <div style="margin-top:10px;">
                          <button type="button" class="button button-primary" id="twp-commit-import-btn">✅ Importar datos ahora</button>
                          <button type="button" class="button" id="twp-clear-import-btn">Cancelar</button>
                        </div>
                      </div>`
                    : ''
                }
              </div>

              <div>
                <h3 style="margin-top:0;">📤 Exportar datos de esta tabla</h3>
                ${
                  tableId <= 0
                    ? `<div class="twp-notice twp-notice-info">Guarda o importa la tabla primero para habilitar la exportación de sus datos.</div>`
                    : `<p class="description">Descarga instantáneamente los registros actuales de <strong>${esc(table.title)}</strong> (${rowsList.length} filas):</p>
                      <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;">
                        <button type="button" class="button button-primary twp-export-btn" data-fmt="csv">⬇️ Exportar CSV (.csv)</button>
                        <button type="button" class="button twp-export-btn" data-fmt="txt">⬇️ Exportar TXT (.txt)</button>
                        <button type="button" class="button twp-export-btn" data-fmt="excel">⬇️ Exportar Excel (.xls)</button>
                        <button type="button" class="button twp-export-btn" data-fmt="json">⬇️ Exportar JSON (.json)</button>
                      </div>`
                }
              </div>
            </div>`
              : ''
          }

          ${
            activeTab === 'columns'
              ? `
            <p><button type="button" class="button button-primary" id="twp-add-col-btn">+ Agregar columna</button></p>
            <div style="overflow-x:auto;">
              <table class="twp-spreadsheet-table">
                <thead>
                  <tr>
                    <th>Clave</th>
                    <th>Título visible</th>
                    <th>Tipo</th>
                    <th>Fórmula</th>
                    <th>Total</th>
                    <th>Visible</th>
                    <th>Editable</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  ${table.columns
                    .map(
                      (c, idx) => `
                    <tr>
                      <td><input type="text" data-col-idx="${idx}" data-col-field="orig_header" value="${esc(c.orig_header)}" /></td>
                      <td><input type="text" data-col-idx="${idx}" data-col-field="display_header" value="${esc(c.display_header)}" /></td>
                      <td><select data-col-idx="${idx}" data-col-field="column_type">${COL_TYPES.map((ct) => `<option value="${ct}" ${c.column_type === ct ? 'selected' : ''}>${ct}</option>`).join('')}</select></td>
                      <td><input type="text" data-col-idx="${idx}" data-col-field="formula" value="${esc(c.formula || '')}" placeholder="{precio}*{cant}" /></td>
                      <td>
                        <select data-col-idx="${idx}" data-col-field="calc_total">
                          <option value="">Ninguno</option>
                          ${['SUM', 'AVG', 'MIN', 'MAX'].map((op) => `<option value="${op}" ${c.calc_total === op ? 'selected' : ''}>${op}</option>`).join('')}
                        </select>
                      </td>
                      <td style="text-align:center;"><input type="checkbox" data-col-idx="${idx}" data-col-bool="visible" ${c.visible !== false ? 'checked' : ''} /></td>
                      <td style="text-align:center;"><input type="checkbox" data-col-idx="${idx}" data-col-bool="editable" ${c.editable !== false ? 'checked' : ''} /></td>
                      <td><button type="button" class="button button-small twp-del-col-btn" data-idx="${idx}">✕</button></td>
                    </tr>`
                    )
                    .join('')}
                </tbody>
              </table>
            </div>`
              : ''
          }

          ${
            activeTab === 'rows'
              ? tableId <= 0
                ? `<div class="twp-notice twp-notice-info">Guarda primero la tabla con <strong>💾 Guardar Tabla</strong> para agregar y editar filas aquí.</div>`
                : `
                  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                      <button type="button" class="button button-primary" id="twp-admin-add-row">+ Agregar fila</button>
                      <input type="search" id="twp-admin-rows-search" class="twp-rows-search-input" placeholder="Buscar datos en las filas para editar..." value="${esc(rowsSearch)}" />
                    </div>
                    <div style="display:flex;gap:6px;">
                      <button type="button" class="button twp-export-btn" data-fmt="csv">CSV</button>
                      <button type="button" class="button twp-export-btn" data-fmt="txt">TXT</button>
                      <button type="button" class="button twp-export-btn" data-fmt="excel">Excel</button>
                      <button type="button" class="button twp-export-btn" data-fmt="json">JSON</button>
                    </div>
                  </div>
                  <div style="overflow-x:auto;">
                    <table class="twp-spreadsheet-table">
                      <thead>
                        <tr>
                          ${table.columns.map((c) => `<th>${esc(c.display_header || c.orig_header)}</th>`).join('')}
                          <th style="width:150px;">Acciones</th>
                        </tr>
                      </thead>
                      <tbody>
                        ${
                          rowsList.length === 0
                            ? `<tr><td colspan="${table.columns.length + 1}">${rowsSearch ? 'No se encontraron filas que coincidan con tu búsqueda.' : 'Sin filas aún. Haz clic en <strong>+ Agregar fila</strong> o importa un CSV/TXT.'}</td></tr>`
                            : rowsList
                                .map(
                                  (r, rIdx) => `
                                <tr>
                                  ${table.columns
                                    .map((c) => `<td>${esc(stripTags(r[c.orig_header] ?? ''))}</td>`)
                                    .join('')}
                                  <td>
                                    <button type="button" class="button button-small button-primary twp-admin-edit-row" data-idx="${rIdx}">Editar</button>
                                    <button type="button" class="button button-small twp-admin-del-row" data-id="${Number(r._row_id || 0)}">Eliminar</button>
                                  </td>
                                </tr>`
                                )
                                .join('')
                        }
                      </tbody>
                    </table>
                  </div>`
              : ''
          }

          ${
            activeTab === 'design'
              ? (() => {
                  const st = table.settings.style_config || {};
                  const tx = table.settings.texts || {};
                  const showTitle = table.settings.show_title !== false;
                  return `
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
              <label style="font-weight:700;font-size:13.5px;margin:0;">1. Skin Visual Base (7 temas configurables)</label>
              <button type="button" class="button button-small" id="twp-reset-skin-colors">Restablecer colores del Skin</button>
            </div>
            <div class="twp-skin-grid" style="margin-bottom:18px;">
              ${SKIN_META.map(
                (sk) => `
                <button type="button" class="twp-skin-card ${table.skin === sk.id ? 'is-selected' : ''}" data-pick-skin="${sk.id}">
                  <div class="twp-skin-swatch" style="background:${sk.bg};"></div>
                  <strong>${sk.label}</strong>
                </button>`
              ).join('')}
            </div>

            <h3 style="margin:18px 0 10px;font-size:14px;">2. Personalización de Colores del Skin</h3>
            <div class="twp-form-grid" style="margin-bottom:18px;">
              <div class="twp-field"><label>Fondo encabezado</label><input type="color" data-style="header_bg" value="${esc(st.header_bg || '#1976d2')}" /></div>
              <div class="twp-field"><label>Texto encabezado</label><input type="color" data-style="header_text" value="${esc(st.header_text || '#ffffff')}" /></div>
              <div class="twp-field"><label>Fondo tabla</label><input type="color" data-style="table_bg" value="${esc(st.table_bg || '#ffffff')}" /></div>
              <div class="twp-field"><label>Color texto filas</label><input type="color" data-style="text_color" value="${esc(st.text_color || '#1e293b')}" /></div>
              <div class="twp-field"><label>Hover de fila</label><input type="color" data-style="row_hover_bg" value="${esc(st.row_hover_bg || '#f0f9ff')}" /></div>
              <div class="twp-field"><label>Color bordes</label><input type="color" data-style="border_color" value="${esc(st.border_color || '#e2e8f0')}" /></div>
              <div class="twp-field"><label>Color acento principal</label><input type="color" data-style="accent_color" value="${esc(st.accent_color || '#2563eb')}" /></div>
            </div>

            <h3 style="margin:18px 0 10px;font-size:14px;">3. Título y Tipografía</h3>
            <div class="twp-form-grid" style="margin-bottom:18px;">
              <div class="twp-field">
                <label>Visibilidad del título</label>
                <label><input type="checkbox" id="twp-f-showtitle" ${showTitle ? 'checked' : ''} /> Mostrar título de la tabla en Frontend</label>
              </div>
              <div class="twp-field"><label>Color del título</label><input type="color" data-style="title_color" value="${esc(st.title_color || '#0f172a')}" /></div>
              <div class="twp-field"><label>Tamaño título (px)</label><input type="number" min="12" max="36" data-style="title_size" value="${esc(st.title_size || 16)}" /></div>
              <div class="twp-field">
                <label>Grosor del título</label>
                <select data-style="title_weight">
                  ${['400', '500', '600', '700', '800'].map((w) => `<option value="${w}" ${(st.title_weight || '700') === w ? 'selected' : ''}>${w}</option>`).join('')}
                </select>
              </div>
              <div class="twp-field"><label>Tamaño texto tabla (px)</label><input type="number" min="10" max="22" data-style="text_size" value="${esc(st.text_size || 13)}" /></div>
            </div>

            <h3 style="margin:18px 0 10px;font-size:14px;">4. Estilo de Botones (Colores, Tamaño, Grosor y Hover)</h3>
            <div class="twp-form-grid" style="margin-bottom:18px;">
              <div class="twp-field"><label>Fondo botón</label><input type="color" data-style="btn_bg" value="${esc(st.btn_bg || '#ffffff')}" /></div>
              <div class="twp-field"><label>Texto botón</label><input type="color" data-style="btn_color" value="${esc(st.btn_color || '#1e293b')}" /></div>
              <div class="twp-field"><label>Borde botón</label><input type="color" data-style="btn_border" value="${esc(st.btn_border || '#cbd5e1')}" /></div>
              <div class="twp-field"><label>Fondo Hover botón</label><input type="color" data-style="btn_hover_bg" value="${esc(st.btn_hover_bg || '#0284c7')}" /></div>
              <div class="twp-field"><label>Texto Hover botón</label><input type="color" data-style="btn_hover_color" value="${esc(st.btn_hover_color || '#ffffff')}" /></div>
              <div class="twp-field"><label>Tamaño fuente botón (px)</label><input type="number" min="10" max="20" data-style="btn_size" value="${esc(st.btn_size || 12)}" /></div>
              <div class="twp-field">
                <label>Grosor texto botón</label>
                <select data-style="btn_weight">
                  ${['400', '500', '600', '700'].map((w) => `<option value="${w}" ${(st.btn_weight || '600') === w ? 'selected' : ''}>${w}</option>`).join('')}
                </select>
              </div>
              <div class="twp-field">
                <label>Tamaño / Espaciado botón</label>
                <select data-style="btn_density">
                  <option value="compact" ${(st.btn_density || 'compact') === 'compact' ? 'selected' : ''}>Compacto</option>
                  <option value="normal" ${st.btn_density === 'normal' ? 'selected' : ''}>Normal</option>
                  <option value="large" ${st.btn_density === 'large' ? 'selected' : ''}>Amplio</option>
                </select>
              </div>
              <div class="twp-field"><label>Borde redondeado (px)</label><input type="number" min="0" max="24" data-style="btn_radius" value="${esc(st.btn_radius ?? 6)}" /></div>
            </div>

            <h3 style="margin:18px 0 10px;font-size:14px;">5. Textos y Etiquetas Configurables</h3>
            <div class="twp-form-grid" style="margin-bottom:18px;">
              <div class="twp-field"><label>Placeholder buscador</label><input type="text" data-tx="search_placeholder" value="${esc(tx.search_placeholder || 'Buscar...')}" /></div>
              <div class="twp-field"><label>Botón principal Exportar</label><input type="text" data-tx="btn_export" value="${esc(tx.btn_export || 'Exportar')}" /></div>
              <div class="twp-field"><label>Opción Copiar</label><input type="text" data-tx="btn_copy" value="${esc(tx.btn_copy || 'Copiar')}" /></div>
              <div class="twp-field"><label>Opción CSV</label><input type="text" data-tx="btn_csv" value="${esc(tx.btn_csv || 'CSV')}" /></div>
              <div class="twp-field"><label>Opción TXT</label><input type="text" data-tx="btn_txt" value="${esc(tx.btn_txt || 'TXT')}" /></div>
              <div class="twp-field"><label>Opción Excel</label><input type="text" data-tx="btn_excel" value="${esc(tx.btn_excel || 'Excel')}" /></div>
              <div class="twp-field"><label>Opción JSON</label><input type="text" data-tx="btn_json" value="${esc(tx.btn_json || 'JSON')}" /></div>
              <div class="twp-field"><label>Botón Imprimir / PDF</label><input type="text" data-tx="btn_print" value="${esc(tx.btn_print || 'Imprimir / PDF')}" /></div>
              <div class="twp-field"><label>Botón Nueva fila</label><input type="text" data-tx="btn_add_row" value="${esc(tx.btn_add_row || 'Nueva fila')}" /></div>
              <div class="twp-field"><label>Texto sin registros</label><input type="text" data-tx="empty_text" value="${esc(tx.empty_text || 'No se encontraron registros.')}" /></div>
              <div class="twp-field"><label>Botón Anterior</label><input type="text" data-tx="prev_text" value="${esc(tx.prev_text || 'Anterior')}" /></div>
              <div class="twp-field"><label>Botón Siguiente</label><input type="text" data-tx="next_text" value="${esc(tx.next_text || 'Siguiente')}" /></div>
            </div>

            <h3 style="margin:18px 0 10px;font-size:14px;">6. Íconos de Botones</h3>
            ${(() => {
              const bi = table.settings.button_icons || {};
              const iconChoices = [
                { v: 'none', l: 'Sin ícono' },
                { v: 'download', l: 'Descargar' },
                { v: 'print', l: 'Imprimir' },
                { v: 'plus', l: 'Más (+)' },
                { v: 'link', l: 'Enlace externo' },
                { v: 'eye', l: 'Ver (Ojo)' },
                { v: 'copy', l: 'Copiar' },
                { v: 'chevronLeft', l: 'Flecha izquierda' },
                { v: 'chevronRight', l: 'Flecha derecha' },
              ];
              const renderIconSelect = (key, label, def) => `
                <div class="twp-field">
                  <label>${label}</label>
                  <select data-bicon="${key}">
                    ${iconChoices.map((o) => `<option value="${o.v}" ${(bi[key] || def) === o.v ? 'selected' : ''}>${o.l}</option>`).join('')}
                  </select>
                </div>`;
              return `<div class="twp-form-grid" style="margin-bottom:18px;">
                ${renderIconSelect('export', 'Ícono botón Exportar', 'download')}
                ${renderIconSelect('print', 'Ícono botón Imprimir / PDF', 'print')}
                ${renderIconSelect('add_row', 'Ícono botón Nueva fila', 'plus')}
                ${renderIconSelect('cell_btn', 'Ícono botones de celda (enlace/descarga)', 'link')}
                ${renderIconSelect('prev', 'Ícono botón Anterior', 'chevronLeft')}
                ${renderIconSelect('next', 'Ícono botón Siguiente', 'chevronRight')}
              </div>`;
            })()}

            <h3 style="margin:18px 0 10px;font-size:14px;">7. Comportamiento y CSS Personalizado</h3>
            <div class="twp-form-grid">
              <div class="twp-field"><label>Filas por página</label><input type="number" min="5" max="200" id="twp-f-perpage" value="${esc(table.settings?.rows_per_page || 25)}" /></div>
              <div class="twp-field"><label>Caché TTL (segundos)</label><input type="number" min="0" id="twp-f-cache" value="${esc(table.cache_ttl || 0)}" /></div>
              <div class="twp-field">
                <label>Funcionalidades interactivas</label>
                <label><input type="checkbox" id="twp-f-serverside" ${table.server_side ? 'checked' : ''} /> Server-Side Processing</label>
                <label><input type="checkbox" id="twp-f-editable" ${table.editable ? 'checked' : ''} /> Edición en Frontend</label>
                <label><input type="checkbox" id="twp-f-inline" ${table.inline_editing ? 'checked' : ''} /> Edición Inline (doble clic)</label>
                <label><input type="checkbox" id="twp-f-useronly" ${table.user_only_rows ? 'checked' : ''} /> Cada usuario solo ve/edita sus filas</label>
              </div>
            </div>
            <div class="twp-field" style="margin-top:14px;">
              <label>CSS Personalizado adicional</label>
              <textarea rows="3" class="code" id="twp-f-css">${esc(table.settings?.custom_css || '')}</textarea>
            </div>`;
                })()
              : ''
          }

          ${
            activeTab === 'preview' && tableId > 0
              ? `<div id="twp-live-table-preview" class="tablaswp-mount twp-container twp-skin-${esc(table.skin)}"></div>`
              : ''
          }
        </div>`;

      // Tab switching
      root.querySelectorAll('.twp-tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          activeTab = btn.dataset.tab;
          render();
        });
      });

      root.querySelector('#twp-copy-editor-sc')?.addEventListener('click', (e) => copyShortcode(scText, e.target));

      // Live Preview mount
      if (activeTab === 'preview' && tableId > 0) {
        const prevEl = root.querySelector('#twp-live-table-preview');
        if (prevEl && window.TablasWPFrontend?.bootstrapAll) {
          const hasEditableCol =
            table.columns.length === 0 ||
            table.columns.some((c) => c.editable !== false && c.column_type !== 'formula');
          const previewEditable = Boolean(table.editable) && hasEditableCol;
          prevEl.dataset.config = JSON.stringify({
            tableId,
            title: table.title,
            showTitle: table.settings?.show_title !== false,
            skin: table.skin,
            serverSide: Boolean(table.server_side),
            editable: previewEditable,
            inlineEditing: previewEditable && Boolean(table.inline_editing),
            responsive: table.responsive !== false,
            perPage: Number(table.settings?.rows_per_page || 25),
            tableTools: ['copy', 'csv', 'txt', 'excel', 'json', 'print'],
            texts: table.settings?.texts || {},
            buttonIcons: table.settings?.button_icons || {},
            styleConfig: table.settings?.style_config || {},
            columns: table.columns,
            restUrl: REST,
            nonce: NONCE,
          });
          window.TablasWPFrontend.bootstrapAll();
        }
      }

      // Source cards & inputs
      root.querySelector('#twp-f-title')?.addEventListener('input', (e) => (table.title = e.target.value));
      root.querySelectorAll('[data-pick-source]').forEach((card) => {
        card.addEventListener('click', () => {
          table.table_type = card.dataset.pickSource;
          table.source_config = {};
          render();
        });
      });
      root.querySelectorAll('[data-sc]').forEach((el) => {
        el.addEventListener('input', (e) => (table.source_config[el.dataset.sc] = e.target.value));
      });

      // Import/Export handlers
      root.querySelector('#twp-imp-delim')?.addEventListener('change', (e) => (importDelimiter = e.target.value));
      root.querySelector('#twp-imp-mode')?.addEventListener('change', (e) => (importMode = e.target.value));
      root.querySelector('#twp-imp-headers')?.addEventListener('change', (e) => (importHasHeaders = e.target.checked));

      const fileInput = root.querySelector('#twp-file-input');
      const dropzone = root.querySelector('#twp-dropzone');
      function handleFile(file) {
        if (!file) return;
        const reader = new FileReader();
        reader.onload = () => {
          try {
            const parsed = parseImportedFile(file.name, String(reader.result || ''), importDelimiter, importHasHeaders);
            if (parsed.columns.length === 0) {
              showNotice(root, 'El archivo no contiene columnas válidas.', 'error');
              return;
            }
            importPreview = { filename: file.name, ...parsed };
            if (!table.title) {
              table.title = file.name.replace(/\.[^.]+$/, '');
            }
            render();
          } catch (err) {
            showNotice(root, 'Error al leer el archivo: ' + err.message, 'error');
          }
        };
        reader.readAsText(file, 'UTF-8');
      }

      root.querySelector('#twp-pick-file-btn')?.addEventListener('click', (e) => {
        e.stopPropagation();
        fileInput?.click();
      });
      dropzone?.addEventListener('click', () => fileInput?.click());
      dropzone?.addEventListener('dragover', (e) => {
        e.preventDefault();
        dropzone.classList.add('is-dragover');
      });
      dropzone?.addEventListener('dragleave', () => dropzone.classList.remove('is-dragover'));
      dropzone?.addEventListener('drop', (e) => {
        e.preventDefault();
        dropzone.classList.remove('is-dragover');
        handleFile(e.dataTransfer?.files?.[0]);
      });
      fileInput?.addEventListener('change', (e) => handleFile(e.target.files?.[0]));

      root.querySelector('#twp-clear-import-btn')?.addEventListener('click', () => {
        importPreview = null;
        render();
      });

      root.querySelector('#twp-commit-import-btn')?.addEventListener('click', async () => {
        if (!importPreview) return;
        try {
          if (tableId <= 0) {
            const created = await api('/tables', {
              method: 'POST',
              body: JSON.stringify({
                ...table,
                title: table.title || importPreview.filename.replace(/\.[^.]+$/, ''),
                table_type: 'simple',
                columns: importPreview.columns,
              }),
            });
            tableId = Number(created.id);
            table = created;
            window.history.replaceState({}, '', `${ADMIN_URL}admin.php?page=tablaswp-editor&table_id=${tableId}`);
          }
          const res = await api(`/tables/${tableId}/import`, {
            method: 'POST',
            body: JSON.stringify({
              mode: importMode,
              columns: importMode === 'replace' ? importPreview.columns : [],
              rows: importPreview.rows,
            }),
          });
          table = res.table || table;
          importPreview = null;
          await loadRows();
          activeTab = 'rows';
          render();
          showNotice(root, `¡Importación exitosa! ${res.imported} filas importadas en Tabla #${tableId}.`, 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });

      root.querySelectorAll('.twp-export-btn').forEach((btn) => {
        btn.addEventListener('click', () => exportDataset(btn.dataset.fmt, table.columns, rowsList, table.title));
      });

      // Columns tab
      root.querySelector('#twp-add-col-btn')?.addEventListener('click', () => {
        const n = table.columns.length + 1;
        table.columns.push({ orig_header: `col_${n}`, display_header: `Columna ${n}`, column_type: 'string', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: '' });
        render();
      });
      root.querySelectorAll('[data-col-field]').forEach((el) => {
        el.addEventListener('input', (e) => (table.columns[Number(el.dataset.colIdx)][el.dataset.colField] = e.target.value));
      });
      root.querySelectorAll('[data-col-bool]').forEach((el) => {
        el.addEventListener('change', (e) => (table.columns[Number(el.dataset.colIdx)][el.dataset.colBool] = e.target.checked));
      });
      root.querySelectorAll('.twp-del-col-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          table.columns.splice(Number(btn.dataset.idx), 1);
          render();
        });
      });

      // Rows tab (Popups para Agregar/Editar + Buscador en vivo)
      root.querySelector('#twp-admin-add-row')?.addEventListener('click', () => openAdminRowModal(null));

      const rowsSearchInput = root.querySelector('#twp-admin-rows-search');
      if (rowsSearchInput) {
        rowsSearchInput.addEventListener('input', (e) => {
          rowsSearch = e.target.value;
          clearTimeout(rowsSearchTimer);
          rowsSearchTimer = setTimeout(async () => {
            await loadRows();
            render();
            const restored = root.querySelector('#twp-admin-rows-search');
            if (restored) {
              restored.focus();
              restored.setSelectionRange(restored.value.length, restored.value.length);
            }
          }, 250);
        });
      }

      root.querySelectorAll('.twp-admin-edit-row').forEach((btn) => {
        btn.addEventListener('click', () => {
          const row = rowsList[Number(btn.dataset.idx)];
          if (row) openAdminRowModal(row);
        });
      });

      root.querySelectorAll('.twp-admin-del-row').forEach((btn) => {
        btn.addEventListener('click', async () => {
          if (!window.confirm('¿Eliminar esta fila?')) return;
          await api(`/tables/${tableId}/rows/${btn.dataset.id}`, { method: 'DELETE' });
          await loadRows();
          render();
        });
      });

      // Design tab
      root.querySelectorAll('[data-pick-skin]').forEach((card) => {
        card.addEventListener('click', () => {
          table.skin = card.dataset.pickSkin;
          render();
        });
      });
      root.querySelector('#twp-reset-skin-colors')?.addEventListener('click', () => {
        table.settings.style_config = {};
        render();
        showNotice(root, 'Colores restablecidos al Skin predeterminado. Haz clic en Guardar Tabla para aplicar.', 'info');
      });
      root.querySelector('#twp-f-showtitle')?.addEventListener('change', (e) => (table.settings.show_title = e.target.checked));
      root.querySelectorAll('[data-style]').forEach((el) => {
        el.addEventListener('input', (e) => {
          if (!table.settings.style_config) table.settings.style_config = {};
          table.settings.style_config[el.dataset.style] = e.target.value;
        });
      });
      root.querySelectorAll('[data-tx]').forEach((el) => {
        el.addEventListener('input', (e) => {
          if (!table.settings.texts) table.settings.texts = {};
          table.settings.texts[el.dataset.tx] = e.target.value;
        });
      });
      root.querySelectorAll('[data-bicon]').forEach((el) => {
        el.addEventListener('change', (e) => {
          if (!table.settings.button_icons) table.settings.button_icons = {};
          table.settings.button_icons[el.dataset.bicon] = e.target.value;
        });
      });
      root.querySelector('#twp-f-perpage')?.addEventListener('input', (e) => (table.settings.rows_per_page = Number(e.target.value) || 25));
      root.querySelector('#twp-f-cache')?.addEventListener('input', (e) => (table.cache_ttl = Number(e.target.value) || 0));
      root.querySelector('#twp-f-serverside')?.addEventListener('change', (e) => (table.server_side = e.target.checked));
      root.querySelector('#twp-f-editable')?.addEventListener('change', (e) => (table.editable = e.target.checked));
      root.querySelector('#twp-f-inline')?.addEventListener('change', (e) => (table.inline_editing = e.target.checked));
      root.querySelector('#twp-f-useronly')?.addEventListener('change', (e) => (table.user_only_rows = e.target.checked));
      root.querySelector('#twp-f-responsive')?.addEventListener('change', (e) => (table.responsive = e.target.checked));
      root.querySelector('#twp-f-css')?.addEventListener('input', (e) => (table.settings.custom_css = e.target.value));

      // Test, Sync, Save
      root.querySelector('#twp-test-source-btn')?.addEventListener('click', async () => {
        try {
          const res = await api('/sources/test', { method: 'POST', body: JSON.stringify({ table_type: table.table_type, source_config: table.source_config }) });
          showNotice(root, res.message || 'Conexión válida.', res.ok ? 'success' : 'error');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });
      root.querySelector('#twp-sync-source-btn')?.addEventListener('click', async () => {
        try {
          const res = await api(`/tables/${tableId}/sync`, { method: 'POST' });
          await loadExisting();
          showNotice(root, `Sincronizado (${res.columns} columnas, ${res.total} filas).`, 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });
      root.querySelector('#twp-save-table-btn')?.addEventListener('click', async () => {
        try {
          if (!table.title.trim()) table.title = 'Nueva tabla';
          const saved =
            tableId > 0
              ? await api(`/tables/${tableId}`, { method: 'PUT', body: JSON.stringify(table) })
              : await api('/tables', { method: 'POST', body: JSON.stringify(table) });
          tableId = Number(saved.id);
          table = saved;
          window.history.replaceState({}, '', `${ADMIN_URL}admin.php?page=tablaswp-editor&table_id=${tableId}`);
          await loadRows();
          render();
          showNotice(root, `Tabla #${tableId} guardada. Shortcode: [tablaswp id="${tableId}"]`, 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });
    }

    loadExisting();
  }

  /* =========================================================================
   * 3. PANTALLA: CONSTRUCTOR MODERNO DE GRÁFICOS (page=tablaswp-charts)
   * =======================================================================*/
  function initChartsManager(root) {
    let tables = [];
    let charts = [];
    let editing = null;
    let selectedTableCols = [];
    let previewCleanup = null;

    async function load() {
      root.innerHTML = `<div class="twp-notice-slot"></div><div class="twp-admin-card"><p>Cargando gráficos...</p></div>`;
      try {
        const [tblRes, chRes] = await Promise.all([api('/tables?per_page=100'), api('/charts')]);
        tables = Array.isArray(tblRes.items) ? tblRes.items : [];
        charts = Array.isArray(chRes) ? chRes : [];
        render();
      } catch (err) {
        root.innerHTML = `<div class="twp-notice twp-notice-error">${esc(err.message)}</div>`;
      }
    }

    async function loadParentColumns(tableId) {
      if (!tableId) {
        selectedTableCols = [];
        return;
      }
      try {
        const t = await api(`/tables/${tableId}`);
        selectedTableCols = Array.isArray(t.columns) ? t.columns : [];
      } catch (_e) {
        selectedTableCols = [];
      }
    }

    async function openEditor(chartObj) {
      editing = chartObj;
      await loadParentColumns(editing.table_id);
      render();
      if (editing.id) renderPreview(editing.id);
    }

    async function renderPreview(chartId) {
      const box = root.querySelector('#twp-chart-preview-host');
      if (!box || !chartId) return;
      if (typeof previewCleanup === 'function') previewCleanup();
      try {
        const res = await api(`/charts/${chartId}/data`);
        if (window.TablasWPFrontend?.renderChartEngine) {
          previewCleanup = window.TablasWPFrontend.renderChartEngine(
            box,
            { engine: 'chartjs', chartType: res.chart.chart_type, title: res.chart.title, options: res.chart.options || {} },
            { labels: res.labels, series: res.series }
          );
        }
      } catch (err) {
        box.innerHTML = `<div class="twp-notice twp-notice-error">${esc(err.message)}</div>`;
      }
    }

    function render() {
      if (!editing) {
        root.innerHTML = `
          <div class="twp-notice-slot"></div>
          <div class="twp-admin-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px;">
              <strong>Gráficos Dinámicos (Chart.js · Google Charts · Highcharts · ApexCharts)</strong>
              <button type="button" class="button button-primary" id="twp-new-chart-btn" ${tables.length === 0 ? 'disabled' : ''}>+ Crear nuevo gráfico</button>
            </div>
            ${
              tables.length === 0
                ? `<div class="twp-notice twp-notice-info">Crea primero una tabla para poder generar gráficos vinculados.</div>`
                : charts.length === 0
                  ? `<div class="twp-notice twp-notice-info">Aún no hay gráficos creados. Haz clic en <strong>+ Crear nuevo gráfico</strong>.</div>`
                  : `<table class="widefat striped">
                      <thead><tr><th>ID</th><th>Título</th><th>Motor</th><th>Tipo</th><th>Tabla</th><th>Shortcode</th><th>Acciones</th></tr></thead>
                      <tbody>
                        ${charts
                          .map(
                            (c) => `
                          <tr>
                            <td>#${c.id}</td>
                            <td><strong>${esc(c.title)}</strong></td>
                            <td><span class="twp-badge">${esc(c.engine)}</span></td>
                            <td><code>${esc(c.chart_type)}</code></td>
                            <td>Tabla #${c.table_id}</td>
                            <td><span class="twp-shortcode-box"><code>[tablaswp_chart id="${c.id}"]</code> <button type="button" class="button button-small twp-copy-ch" data-sc='[tablaswp_chart id="${c.id}"]'>Copiar</button></span></td>
                            <td>
                              <button type="button" class="button button-small button-primary twp-edit-ch" data-id="${c.id}">Editar</button>
                              <button type="button" class="button button-small twp-del-ch" data-id="${c.id}">Eliminar</button>
                            </td>
                          </tr>`
                          )
                          .join('')}
                      </tbody>
                    </table>`
            }
          </div>`;

        root.querySelector('#twp-new-chart-btn')?.addEventListener('click', () =>
          openEditor({
            id: 0,
            table_id: tables[0]?.id || 0,
            title: 'Nuevo Gráfico',
            engine: 'chartjs',
            chart_type: 'bar',
            follow_filtering: true,
            group_data: true,
            series_config: { label_column: '', value_columns: [], aggregation: 'SUM' },
            options: { height: 360, show_legend: true },
          })
        );
        root.querySelectorAll('.twp-copy-ch').forEach((b) => b.addEventListener('click', () => copyShortcode(b.dataset.sc, b)));
        root.querySelectorAll('.twp-edit-ch').forEach((b) => {
          b.addEventListener('click', () => openEditor(JSON.parse(JSON.stringify(charts.find((x) => x.id === Number(b.dataset.id))))));
        });
        root.querySelectorAll('.twp-del-ch').forEach((b) => {
          b.addEventListener('click', async () => {
            if (!window.confirm('¿Eliminar este gráfico?')) return;
            await api(`/charts/${b.dataset.id}`, { method: 'DELETE' });
            load();
          });
        });
        return;
      }

      const selectedValues = (editing.series_config?.value_columns || []).map((v) => (typeof v === 'string' ? v : v.key));

      root.innerHTML = `
        <div class="twp-notice-slot"></div>
        <div class="twp-split-layout">
          <div class="twp-admin-card">
            <h2 style="margin-top:0;">${editing.id ? `Editar Gráfico #${editing.id}` : 'Asistente de Gráficos'}</h2>
            <div class="twp-field" style="margin-bottom:14px;">
              <label>Título del Gráfico</label>
              <input type="text" id="ch-title" value="${esc(editing.title)}" />
            </div>
            <div class="twp-field" style="margin-bottom:14px;">
              <label>Tabla Fuente</label>
              <select id="ch-table">
                ${tables.map((t) => `<option value="${t.id}" ${Number(editing.table_id) === Number(t.id) ? 'selected' : ''}>#${t.id} — ${esc(t.title)}</option>`).join('')}
              </select>
            </div>
            <div class="twp-field" style="margin-bottom:14px;">
              <label>Motor de Gráficos</label>
              <div class="twp-pill-group">
                ${[
                  { id: 'chartjs', label: 'Chart.js' },
                  { id: 'google', label: 'Google Charts' },
                  { id: 'highcharts', label: 'Highcharts' },
                  { id: 'apexcharts', label: 'ApexCharts' },
                ]
                  .map((e) => `<button type="button" class="twp-pill ${editing.engine === e.id ? 'is-selected' : ''}" data-ch-engine="${e.id}">${e.label}</button>`)
                  .join('')}
              </div>
            </div>
            <div class="twp-field" style="margin-bottom:14px;">
              <label>Tipo de Gráfico</label>
              <div class="twp-pill-group">
                ${[
                  { id: 'bar', label: '📊 Barras' },
                  { id: 'line', label: '📈 Líneas' },
                  { id: 'area', label: '🏔️ Área' },
                  { id: 'pie', label: '🥧 Pastel' },
                  { id: 'doughnut', label: '🍩 Dona' },
                  { id: 'radar', label: '🕸️ Radar' },
                ]
                  .map((t) => `<button type="button" class="twp-pill ${editing.chart_type === t.id ? 'is-selected' : ''}" data-ch-type="${t.id}">${t.label}</button>`)
                  .join('')}
              </div>
            </div>
            <div class="twp-form-grid" style="margin-bottom:14px;">
              <div class="twp-field">
                <label>Columna de Etiquetas (Eje X)</label>
                <select id="ch-label-col">
                  <option value="">Automática</option>
                  ${selectedTableCols.map((c) => `<option value="${esc(c.orig_header)}" ${editing.series_config?.label_column === c.orig_header ? 'selected' : ''}>${esc(c.display_header || c.orig_header)}</option>`).join('')}
                </select>
              </div>
              <div class="twp-field">
                <label>Operación de Agrupación</label>
                <select id="ch-agg">
                  ${['SUM', 'AVG', 'COUNT', 'MIN', 'MAX'].map((op) => `<option value="${op}" ${(editing.series_config?.aggregation || 'SUM') === op ? 'selected' : ''}>${op}</option>`).join('')}
                </select>
              </div>
            </div>
            <div class="twp-field" style="margin-bottom:14px;">
              <label>Columnas de Valores (Eje Y)</label>
              <div style="display:flex;flex-wrap:wrap;gap:10px;padding:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                ${
                  selectedTableCols.length === 0
                    ? '<span class="description">La tabla aún no tiene columnas definidas.</span>'
                    : selectedTableCols
                        .map(
                          (c) =>
                            `<label style="font-weight:500;margin:0;"><input type="checkbox" class="ch-val-cb" value="${esc(c.orig_header)}" ${selectedValues.includes(c.orig_header) ? 'checked' : ''} /> ${esc(c.display_header || c.orig_header)}</label>`
                        )
                        .join('')
                }
              </div>
            </div>
            <div class="twp-form-grid" style="margin-bottom:14px;">
              <div class="twp-field"><label>Altura (px)</label><input type="number" min="200" max="900" id="ch-height" value="${esc(editing.options?.height || 360)}" /></div>
              <div class="twp-field">
                <label>Opciones dinámicas</label>
                <label><input type="checkbox" id="ch-follow" ${editing.follow_filtering ? 'checked' : ''} /> Seguir filtros de la tabla</label>
                <label><input type="checkbox" id="ch-group" ${editing.group_data ? 'checked' : ''} /> Agrupar valores repetidos</label>
              </div>
            </div>
            <div style="display:flex;gap:8px;">
              <button type="button" class="button button-primary" id="ch-save-btn">💾 Guardar Gráfico</button>
              <button type="button" class="button" id="ch-cancel-btn">← Volver</button>
            </div>
          </div>

          <div class="twp-chart-preview-box">
            <h3 style="margin-top:0;">👁️ Vista Previa en Vivo</h3>
            <div id="twp-chart-preview-host"><p class="description">Haz clic en <strong>Guardar Gráfico</strong> para visualizar la vista previa.</p></div>
          </div>
        </div>`;

      root.querySelector('#ch-table').addEventListener('change', async (e) => {
        editing.table_id = Number(e.target.value);
        await loadParentColumns(editing.table_id);
        render();
      });
      root.querySelectorAll('[data-ch-engine]').forEach((b) =>
        b.addEventListener('click', () => {
          editing.engine = b.dataset.chEngine;
          render();
        })
      );
      root.querySelectorAll('[data-ch-type]').forEach((b) =>
        b.addEventListener('click', () => {
          editing.chart_type = b.dataset.chType;
          render();
        })
      );
      root.querySelector('#ch-cancel-btn').addEventListener('click', () => {
        editing = null;
        load();
      });
      root.querySelector('#ch-save-btn').addEventListener('click', async () => {
        const valCols = Array.from(root.querySelectorAll('.ch-val-cb:checked')).map((cb) => cb.value);
        const payload = {
          title: root.querySelector('#ch-title').value.trim() || 'Gráfico',
          table_id: Number(root.querySelector('#ch-table').value),
          engine: editing.engine,
          chart_type: editing.chart_type,
          follow_filtering: root.querySelector('#ch-follow').checked,
          group_data: root.querySelector('#ch-group').checked,
          series_config: {
            label_column: root.querySelector('#ch-label-col').value,
            value_columns: valCols,
            aggregation: root.querySelector('#ch-agg').value,
          },
          options: {
            height: Number(root.querySelector('#ch-height').value) || 360,
            show_legend: true,
          },
        };
        try {
          const saved = editing.id
            ? await api(`/charts/${editing.id}`, { method: 'PUT', body: JSON.stringify(payload) })
            : await api('/charts', { method: 'POST', body: JSON.stringify(payload) });
          editing = saved;
          showNotice(root, `Gráfico #${saved.id} guardado. Shortcode: [tablaswp_chart id="${saved.id}"]`, 'success');
          renderPreview(saved.id);
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });

      if (editing.id) renderPreview(editing.id);
    }

    load();
  }

  document.addEventListener('DOMContentLoaded', () => {
    const app = document.getElementById('tablaswp-admin-app');
    if (!app) return;
    const screen = app.dataset.screen || 'tables';
    if (screen === 'tables') initTablesList(app);
    else if (screen === 'editor') initTableEditor(app);
    else if (screen === 'charts') initChartsManager(app);
  });
})();
