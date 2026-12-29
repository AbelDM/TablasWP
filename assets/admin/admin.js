/**
 * TablasWP Admin SPA (Zero-Build ES6+):
 * - Gestión completa de Tablas (listar, crear, editar, importar, probar conexión, sincronizar, copiar shortcode)
 * - Editor de Columnas, Fórmulas (SUM/AVG/MIN/MAX), Hoja de Cálculo de Filas y 7 Skins
 * - Constructor de Gráficos (Chart.js, Google Charts, Highcharts, ApexCharts) con vista previa en vivo
 * - Asistente TablasWP AI (Generar Tabla, SQL, Gráfico con borrador previo antes de guardar)
 */
(function () {
  'use strict';

  const cfg = window.TablasWPAdmin || {};
  const REST = cfg.restUrl || '';
  const NONCE = cfg.nonce || '';
  const ADMIN_URL = cfg.adminUrl || '';

  const TABLE_TYPES = [
    { value: 'simple', label: 'Tabla Simple (Hoja de cálculo manual)' },
    { value: 'csv', label: 'Archivo o URL CSV' },
    { value: 'excel', label: 'Archivo o URL Excel (.xlsx / .xls)' },
    { value: 'json', label: 'Feed o archivo JSON' },
    { value: 'xml', label: 'Feed o archivo XML' },
    { value: 'serialized', label: 'Serialized PHP Array' },
    { value: 'google_sheets', label: 'Google Sheets (Pública o Privada)' },
    { value: 'sql', label: 'Consulta SQL / MySQL (WordPress)' },
    { value: 'external_db', label: 'Base de Datos Externa (MySQL / PostgreSQL / SQL Server)' },
    { value: 'wp_query', label: 'WordPress Query / Custom Post Types' },
    { value: 'woocommerce', label: 'Catálogo WooCommerce (con Añadir al carrito)' },
    { value: 'airtable', label: 'Airtable (Addon)' },
    { value: 'form_bridge', label: 'Formularios: Gravity / Formidable / Forminator (Addon)' },
  ];

  const SKINS = ['material', 'light', 'dark', 'minimal', 'prism', 'aurora', 'editorial'];
  const COL_TYPES = ['string', 'int', 'float', 'date', 'link', 'email', 'image', 'button', 'select', 'attachment', 'formula'];

  function esc(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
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
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;margin-bottom:14px;">
              <input type="search" id="twp-list-search" class="regular-text" placeholder="Buscar tablas por título o slug..." value="${esc(search)}" />
              <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp-editor" class="button button-primary">+ Crear nueva tabla</a>
            </div>
            ${
              items.length === 0
                ? `<div class="twp-notice twp-notice-info">Aún no has creado ninguna tabla. Haz clic en <strong>+ Crear nueva tabla</strong> para empezar (Tabla Simple, CSV, Excel, Google Sheets, SQL, WooCommerce, etc.).</div>`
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
                            <button type="button" class="button button-small twp-sync-tbl" data-id="${t.id}">Sincronizar</button>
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
        root.querySelectorAll('.twp-sync-tbl').forEach((btn) => {
          btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
              const r = await api(`/tables/${btn.dataset.id}/sync`, { method: 'POST' });
              showNotice(root, `Tabla #${btn.dataset.id} sincronizada (${r.columns} columnas, ${r.total} filas).`, 'success');
            } catch (err) {
              showNotice(root, err.message, 'error');
            } finally {
              btn.disabled = false;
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
   * 2. PANTALLA: CREAR / EDITAR TABLA (page=tablaswp-editor)
   * =======================================================================*/
  function initTableEditor(root) {
    const params = new URLSearchParams(window.location.search);
    let tableId = Number(params.get('table_id') || 0);
    let activeTab = 'source';

    let table = {
      title: '',
      table_type: 'simple',
      source_config: {},
      server_side: false,
      editable: true,
      inline_editing: true,
      user_only_rows: false,
      skin: 'material',
      responsive: true,
      cache_ttl: 0,
      auto_refresh: 0,
      settings: { rows_per_page: 25, custom_css: '', table_tools: ['copy', 'csv', 'excel', 'print'] },
      columns: [
        { orig_header: 'nombre', display_header: 'Nombre', column_type: 'string', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: '' },
        { orig_header: 'categoria', display_header: 'Categoría', column_type: 'string', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: '' },
        { orig_header: 'monto', display_header: 'Monto', column_type: 'float', visible: true, sortable: true, filterable: true, editable: true, formula: '', calc_total: 'SUM' },
      ],
    };

    let rowsList = [];

    async function loadExisting() {
      if (tableId > 0) {
        try {
          table = await api(`/tables/${tableId}`);
          if (!Array.isArray(table.columns)) table.columns = [];
          if (!table.source_config || typeof table.source_config !== 'object') table.source_config = {};
          if (!table.settings || typeof table.settings !== 'object') table.settings = {};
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
          body: JSON.stringify({ page: 1, per_page: 100 }),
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
          return `<div class="twp-notice twp-notice-info">Las <strong>Tablas Simples</strong> se editan como hoja de cálculo directamente en las pestañas <strong>Columnas</strong> y <strong>Datos (Filas)</strong>.</div>`;
        case 'csv':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>URL o ruta en wp-content/uploads del archivo CSV</label>
                <input type="text" data-sc="source" value="${esc(sc.source || '')}" placeholder="https://ejemplo.com/datos.csv" />
              </div>
              <div class="twp-field">
                <label>Delimitador</label>
                <select data-sc="delimiter">
                  <option value="," ${sc.delimiter === ',' || !sc.delimiter ? 'selected' : ''}>Coma (,)</option>
                  <option value=";" ${sc.delimiter === ';' ? 'selected' : ''}>Punto y coma (;)</option>
                  <option value="|" ${sc.delimiter === '|' ? 'selected' : ''}>Barra vertical (|)</option>
                </select>
              </div>
            </div>`;
        case 'excel':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>URL o ruta del archivo Excel (.xlsx / .xls)</label>
                <input type="text" data-sc="source" value="${esc(sc.source || '')}" placeholder="https://ejemplo.com/archivo.xlsx" />
              </div>
              <div class="twp-field">
                <label>Índice de Hoja (0 = primera hoja)</label>
                <input type="number" min="0" data-sc="sheet_index" value="${esc(sc.sheet_index ?? 0)}" />
              </div>
            </div>`;
        case 'json':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>URL o ruta del archivo JSON</label>
                <input type="text" data-sc="source" value="${esc(sc.source || '')}" placeholder="https://api.ejemplo.com/datos.json" />
              </div>
              <div class="twp-field">
                <label>Ruta nodo raíz (opcional, ej. data.items)</label>
                <input type="text" data-sc="root_path" value="${esc(sc.root_path || '')}" />
              </div>
            </div>`;
        case 'xml':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>URL o ruta del archivo XML</label>
                <input type="text" data-sc="source" value="${esc(sc.source || '')}" />
              </div>
              <div class="twp-field">
                <label>Nombre del nodo de fila (opcional, ej. item)</label>
                <input type="text" data-sc="row_node" value="${esc(sc.row_node || '')}" />
              </div>
            </div>`;
        case 'serialized':
          return `
            <div class="twp-field">
              <label>URL o ruta del archivo Serialized PHP Array</label>
              <input type="text" data-sc="source" value="${esc(sc.source || '')}" />
            </div>`;
        case 'google_sheets':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>URL o ID de Google Spreadsheet</label>
                <input type="text" data-sc="spreadsheet_url" value="${esc(sc.spreadsheet_url || '')}" placeholder="https://docs.google.com/spreadsheets/d/..." />
              </div>
              <div class="twp-field">
                <label>GID de pestaña (hojas públicas, ej. 0)</label>
                <input type="text" data-sc="gid" value="${esc(sc.gid || '0')}" />
              </div>
              <div class="twp-field">
                <label>Rango (hojas privadas, ej. Hoja1!A1:Z1000)</label>
                <input type="text" data-sc="range" value="${esc(sc.range || 'A1:ZZ1000')}" />
              </div>
              <div class="twp-field">
                <label><input type="checkbox" data-sc-bool="is_private" ${sc.is_private ? 'checked' : ''} /> Hoja privada (usa Service Account en Configuración)</label>
              </div>
            </div>`;
        case 'sql':
          return `
            <div class="twp-field">
              <label>Consulta SQL (solo lectura SELECT sobre la BD de WordPress)</label>
              <textarea rows="5" class="code" data-sc="query" placeholder="SELECT ID, post_title, post_date FROM wp_posts WHERE post_status = 'publish' LIMIT 50">${esc(sc.query || '')}</textarea>
            </div>`;
        case 'external_db':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>ID de perfil de conexión externa</label>
                <input type="text" data-sc="profile_id" value="${esc(sc.profile_id || '')}" />
              </div>
              <div class="twp-field">
                <label>Consulta SQL SELECT</label>
                <textarea rows="4" class="code" data-sc="query">${esc(sc.query || '')}</textarea>
              </div>
            </div>`;
        case 'wp_query':
        case 'woocommerce':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>Post Type</label>
                <input type="text" data-sc="post_type" value="${esc(table.table_type === 'woocommerce' ? 'product' : sc.post_type || 'post')}" ${table.table_type === 'woocommerce' ? 'readonly' : ''} />
              </div>
              <div class="twp-field">
                <label>Cantidad máxima de registros</label>
                <input type="number" min="1" max="500" data-sc="posts_per_page" value="${esc(sc.posts_per_page || 50)}" />
              </div>
              <div class="twp-field">
                <label>Estado (publish, draft, any)</label>
                <input type="text" data-sc="post_status" value="${esc(sc.post_status || 'publish')}" />
              </div>
            </div>`;
        case 'airtable':
          return `
            <div class="twp-form-grid">
              <div class="twp-field"><label>Base ID (app...)</label><input type="text" data-sc="base_id" value="${esc(sc.base_id || '')}" /></div>
              <div class="twp-field"><label>Nombre de Tabla</label><input type="text" data-sc="table_name" value="${esc(sc.table_name || '')}" /></div>
              <div class="twp-field"><label>Vista (opcional)</label><input type="text" data-sc="view" value="${esc(sc.view || '')}" /></div>
            </div>`;
        case 'form_bridge':
          return `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>Plugin de Formularios</label>
                <select data-sc="provider">
                  <option value="gravity" ${sc.provider === 'gravity' ? 'selected' : ''}>Gravity Forms</option>
                  <option value="formidable" ${sc.provider === 'formidable' ? 'selected' : ''}>Formidable Forms</option>
                  <option value="forminator" ${sc.provider === 'forminator' ? 'selected' : ''}>Forminator Forms</option>
                </select>
              </div>
              <div class="twp-field"><label>ID del Formulario</label><input type="number" min="1" data-sc="form_id" value="${esc(sc.form_id || '')}" /></div>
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
          <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;">
            <div>
              <strong>${tableId > 0 ? `Editando Tabla #${tableId}` : 'Nueva Tabla'}</strong>
              ${
                scText
                  ? `<span class="twp-shortcode-box" style="margin-left:10px;"><code>${esc(scText)}</code> <button type="button" class="button button-small" id="twp-copy-editor-sc">Copiar Shortcode</button></span>`
                  : ''
              }
            </div>
            <div>
              <a href="${esc(ADMIN_URL)}admin.php?page=tablaswp" class="button">← Volver al listado</a>
              <button type="button" class="button button-primary" id="twp-save-table-btn">Guardar Tabla</button>
            </div>
          </div>

          <div class="twp-tabs">
            <button type="button" class="twp-tab-btn ${activeTab === 'source' ? 'is-active' : ''}" data-tab="source">1. Fuente de Datos</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'columns' ? 'is-active' : ''}" data-tab="columns">2. Columnas y Fórmulas (${table.columns.length})</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'rows' ? 'is-active' : ''}" data-tab="rows">3. Datos / Hoja de Cálculo (${rowsList.length})</button>
            <button type="button" class="twp-tab-btn ${activeTab === 'design' ? 'is-active' : ''}" data-tab="design">4. Diseño, Skins y Permisos</button>
          </div>

          ${
            activeTab === 'source'
              ? `
            <div class="twp-form-grid" style="margin-bottom:16px;">
              <div class="twp-field">
                <label>Título de la Tabla</label>
                <input type="text" id="twp-f-title" value="${esc(table.title)}" placeholder="Ej. Ventas Mensuales 2026" />
              </div>
              <div class="twp-field">
                <label>Tipo de Fuente de Datos</label>
                <select id="twp-f-type">
                  ${TABLE_TYPES.map((t) => `<option value="${t.value}" ${table.table_type === t.value ? 'selected' : ''}>${esc(t.label)}</option>`).join('')}
                </select>
              </div>
            </div>
            ${renderSourceFields()}
            ${
              table.table_type !== 'simple'
                ? `<p style="margin-top:14px;">
                    <button type="button" class="button" id="twp-test-source-btn">Probar Conexión</button>
                    ${tableId > 0 ? '<button type="button" class="button" id="twp-sync-source-btn">Detectar / Sincronizar Columnas</button>' : ''}
                  </p>`
                : ''
            }`
              : ''
          }

          ${
            activeTab === 'columns'
              ? `
            <p><button type="button" class="button" id="twp-add-col-btn">+ Agregar columna</button></p>
            <div style="overflow-x:auto;">
              <table class="twp-spreadsheet-table">
                <thead>
                  <tr>
                    <th>Clave (orig_header)</th>
                    <th>Título visible</th>
                    <th>Tipo</th>
                    <th>Fórmula (opcional)</th>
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
                      <td>
                        <select data-col-idx="${idx}" data-col-field="column_type">
                          ${COL_TYPES.map((ct) => `<option value="${ct}" ${c.column_type === ct ? 'selected' : ''}>${ct}</option>`).join('')}
                        </select>
                      </td>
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
                ? `<div class="twp-notice twp-notice-info">Guarda primero la tabla con el botón <strong>Guardar Tabla</strong> para agregar y editar filas aquí.</div>`
                : `
                  <p>
                    <button type="button" class="button button-primary" id="twp-admin-add-row">+ Agregar fila</button>
                  </p>
                  <div style="overflow-x:auto;">
                    <table class="twp-spreadsheet-table">
                      <thead>
                        <tr>
                          ${table.columns.map((c) => `<th>${esc(c.display_header || c.orig_header)}</th>`).join('')}
                          <th style="width:140px;">Acciones</th>
                        </tr>
                      </thead>
                      <tbody>
                        ${
                          rowsList.length === 0
                            ? `<tr><td colspan="${table.columns.length + 1}">Sin filas aún. Haz clic en <strong>+ Agregar fila</strong>.</td></tr>`
                            : rowsList
                                .map(
                                  (r, rIdx) => `
                                <tr>
                                  ${table.columns
                                    .map((c) => {
                                      const val = r[c.orig_header] ?? '';
                                      if (c.column_type === 'formula') {
                                        return `<td><strong>${esc(val)}</strong></td>`;
                                      }
                                      return `<td><input type="text" data-row-idx="${rIdx}" data-row-key="${esc(c.orig_header)}" value="${esc(val)}" /></td>`;
                                    })
                                    .join('')}
                                  <td>
                                    <button type="button" class="button button-small button-primary twp-admin-save-row" data-idx="${rIdx}">Guardar</button>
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
              ? `
            <div class="twp-form-grid">
              <div class="twp-field">
                <label>Skin Visual (7 temas)</label>
                <select id="twp-f-skin">
                  ${SKINS.map((s) => `<option value="${s}" ${table.skin === s ? 'selected' : ''}>${s.toUpperCase()}</option>`).join('')}
                </select>
              </div>
              <div class="twp-field">
                <label>Filas por página</label>
                <input type="number" min="5" max="200" id="twp-f-perpage" value="${esc(table.settings?.rows_per_page || 25)}" />
              </div>
              <div class="twp-field">
                <label>Caché TTL (segundos, 0 = desactivado)</label>
                <input type="number" min="0" id="twp-f-cache" value="${esc(table.cache_ttl || 0)}" />
              </div>
              <div class="twp-field">
                <label>Opciones interactivas y RBAC</label>
                <label><input type="checkbox" id="twp-f-serverside" ${table.server_side ? 'checked' : ''} /> Server-Side Processing (grandes volúmenes)</label>
                <label><input type="checkbox" id="twp-f-editable" ${table.editable ? 'checked' : ''} /> Permitir edición en Frontend</label>
                <label><input type="checkbox" id="twp-f-inline" ${table.inline_editing ? 'checked' : ''} /> Edición Inline (doble clic en celda)</label>
                <label><input type="checkbox" id="twp-f-useronly" ${table.user_only_rows ? 'checked' : ''} /> Cada usuario solo ve/edita sus propias filas (RBAC)</label>
                <label><input type="checkbox" id="twp-f-responsive" ${table.responsive !== false ? 'checked' : ''} /> Diseño responsivo con filas expandibles</label>
              </div>
            </div>
            <div class="twp-field" style="margin-top:14px;">
              <label>CSS Personalizado (opcional)</label>
              <textarea rows="4" class="code" id="twp-f-css">${esc(table.settings?.custom_css || '')}</textarea>
            </div>`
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

      // Bind Source tab fields
      root.querySelector('#twp-f-title')?.addEventListener('input', (e) => (table.title = e.target.value));
      root.querySelector('#twp-f-type')?.addEventListener('change', (e) => {
        table.table_type = e.target.value;
        table.source_config = {};
        render();
      });
      root.querySelectorAll('[data-sc]').forEach((el) => {
        el.addEventListener('input', (e) => {
          table.source_config[el.dataset.sc] = e.target.value;
        });
      });
      root.querySelectorAll('[data-sc-bool]').forEach((el) => {
        el.addEventListener('change', (e) => {
          table.source_config[el.dataset.scBool] = e.target.checked;
        });
      });

      // Bind Columns tab
      root.querySelector('#twp-add-col-btn')?.addEventListener('click', () => {
        const n = table.columns.length + 1;
        table.columns.push({
          orig_header: `col_${n}`,
          display_header: `Columna ${n}`,
          column_type: 'string',
          visible: true,
          sortable: true,
          filterable: true,
          editable: true,
          formula: '',
          calc_total: '',
        });
        render();
      });
      root.querySelectorAll('[data-col-field]').forEach((el) => {
        el.addEventListener('input', (e) => {
          table.columns[Number(el.dataset.colIdx)][el.dataset.colField] = e.target.value;
        });
      });
      root.querySelectorAll('[data-col-bool]').forEach((el) => {
        el.addEventListener('change', (e) => {
          table.columns[Number(el.dataset.colIdx)][el.dataset.colBool] = e.target.checked;
        });
      });
      root.querySelectorAll('.twp-del-col-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          table.columns.splice(Number(btn.dataset.idx), 1);
          render();
        });
      });

      // Bind Rows tab
      root.querySelector('#twp-admin-add-row')?.addEventListener('click', async () => {
        const empty = {};
        table.columns.forEach((c) => {
          if (c.column_type !== 'formula') empty[c.orig_header] = '';
        });
        try {
          await api(`/tables/${tableId}/rows`, { method: 'POST', body: JSON.stringify({ data: empty }) });
          await loadRows();
          render();
          showNotice(root, 'Fila agregada.', 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });
      root.querySelectorAll('[data-row-key]').forEach((el) => {
        el.addEventListener('input', (e) => {
          rowsList[Number(el.dataset.rowIdx)][el.dataset.rowKey] = e.target.value;
        });
      });
      root.querySelectorAll('.twp-admin-save-row').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const r = { ...rowsList[Number(btn.dataset.idx)] };
          const rId = r._row_id;
          delete r._row_id;
          delete r._row_index;
          try {
            await api(`/tables/${tableId}/rows/${rId}`, { method: 'PUT', body: JSON.stringify({ data: r }) });
            await loadRows();
            render();
            showNotice(root, 'Fila guardada correctamente.', 'success');
          } catch (err) {
            showNotice(root, err.message, 'error');
          }
        });
      });
      root.querySelectorAll('.twp-admin-del-row').forEach((btn) => {
        btn.addEventListener('click', async () => {
          if (!window.confirm('¿Eliminar esta fila?')) return;
          try {
            await api(`/tables/${tableId}/rows/${btn.dataset.id}`, { method: 'DELETE' });
            await loadRows();
            render();
          } catch (err) {
            showNotice(root, err.message, 'error');
          }
        });
      });

      // Bind Design tab
      root.querySelector('#twp-f-skin')?.addEventListener('change', (e) => (table.skin = e.target.value));
      root.querySelector('#twp-f-perpage')?.addEventListener('input', (e) => {
        table.settings.rows_per_page = Number(e.target.value) || 25;
      });
      root.querySelector('#twp-f-cache')?.addEventListener('input', (e) => (table.cache_ttl = Number(e.target.value) || 0));
      root.querySelector('#twp-f-serverside')?.addEventListener('change', (e) => (table.server_side = e.target.checked));
      root.querySelector('#twp-f-editable')?.addEventListener('change', (e) => (table.editable = e.target.checked));
      root.querySelector('#twp-f-inline')?.addEventListener('change', (e) => (table.inline_editing = e.target.checked));
      root.querySelector('#twp-f-useronly')?.addEventListener('change', (e) => (table.user_only_rows = e.target.checked));
      root.querySelector('#twp-f-responsive')?.addEventListener('change', (e) => (table.responsive = e.target.checked));
      root.querySelector('#twp-f-css')?.addEventListener('input', (e) => (table.settings.custom_css = e.target.value));

      // Test & Sync source
      root.querySelector('#twp-test-source-btn')?.addEventListener('click', async () => {
        try {
          const res = await api('/sources/test', {
            method: 'POST',
            body: JSON.stringify({ table_type: table.table_type, source_config: table.source_config }),
          });
          showNotice(root, res.message || 'Conexión exitosa.', res.ok ? 'success' : 'error');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });

      root.querySelector('#twp-sync-source-btn')?.addEventListener('click', async () => {
        try {
          const res = await api(`/tables/${tableId}/sync`, { method: 'POST' });
          await loadExisting();
          showNotice(root, `Columnas sincronizadas (${res.columns} columnas, ${res.total} filas).`, 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });

      // Save table
      root.querySelector('#twp-save-table-btn')?.addEventListener('click', async () => {
        try {
          if (!table.title.trim()) {
            table.title = 'Nueva tabla';
          }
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
   * 3. PANTALLA: GRÁFICOS / CHARTS (page=tablaswp-charts)
   * =======================================================================*/
  function initChartsManager(root) {
    let tables = [];
    let charts = [];
    let editing = null;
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

    function openNewChart() {
      editing = {
        id: 0,
        table_id: tables[0]?.id || 0,
        title: 'Nuevo Gráfico',
        engine: 'chartjs',
        chart_type: 'bar',
        follow_filtering: true,
        group_data: true,
        series_config: { label_column: '', value_columns: [], aggregation: 'SUM' },
        options: { height: 360, show_legend: true },
      };
      render();
    }

    async function renderPreview(chartId) {
      const box = root.querySelector('#twp-chart-preview-host');
      if (!box || !chartId) return;
      if (typeof previewCleanup === 'function') previewCleanup();
      try {
        const res = await api(`/charts/${chartId}/data`);
        if (window.TablasWPFrontend?.renderChartEngine) {
          previewCleanup = window.TablasWPFrontend.renderChartEngine(box, {
            engine: res.chart.engine,
            chartType: res.chart.chart_type,
            title: res.chart.title,
            options: res.chart.options || {},
          }, { labels: res.labels, series: res.series });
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
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
              <strong>Gráficos Dinámicos (Google Charts · Chart.js · Highcharts · ApexCharts)</strong>
              <button type="button" class="button button-primary" id="twp-new-chart-btn" ${tables.length === 0 ? 'disabled' : ''}>+ Crear nuevo gráfico</button>
            </div>
            ${
              tables.length === 0
                ? `<div class="twp-notice twp-notice-info">Crea primero al menos una tabla en <strong>TablasWP → Todas las Tablas</strong> para generar gráficos vinculados.</div>`
                : charts.length === 0
                  ? `<div class="twp-notice twp-notice-info">Aún no hay gráficos creados. Haz clic en <strong>+ Crear nuevo gráfico</strong>.</div>`
                  : `<table class="widefat striped">
                      <thead>
                        <tr><th>ID</th><th>Título</th><th>Motor</th><th>Tipo</th><th>Tabla Padre</th><th>Shortcode</th><th>Acciones</th></tr>
                      </thead>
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
                            <td>
                              <span class="twp-shortcode-box">
                                <code>[tablaswp_chart id="${c.id}"]</code>
                                <button type="button" class="button button-small twp-copy-ch" data-sc='[tablaswp_chart id="${c.id}"]'>Copiar</button>
                              </span>
                            </td>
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

        root.querySelector('#twp-new-chart-btn')?.addEventListener('click', openNewChart);
        root.querySelectorAll('.twp-copy-ch').forEach((b) => b.addEventListener('click', () => copyShortcode(b.dataset.sc, b)));
        root.querySelectorAll('.twp-edit-ch').forEach((b) => {
          b.addEventListener('click', () => {
            editing = JSON.parse(JSON.stringify(charts.find((x) => x.id === Number(b.dataset.id))));
            render();
            renderPreview(editing.id);
          });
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

      root.innerHTML = `
        <div class="twp-notice-slot"></div>
        <div class="twp-split-layout">
          <div class="twp-admin-card">
            <h2 style="margin-top:0;">${editing.id ? `Editar Gráfico #${editing.id}` : 'Constructor de Gráfico'}</h2>
            <div class="twp-field" style="margin-bottom:12px;">
              <label>Título del Gráfico</label>
              <input type="text" id="ch-title" value="${esc(editing.title)}" />
            </div>
            <div class="twp-field" style="margin-bottom:12px;">
              <label>Tabla Fuente</label>
              <select id="ch-table">
                ${tables.map((t) => `<option value="${t.id}" ${Number(editing.table_id) === Number(t.id) ? 'selected' : ''}>#${t.id} — ${esc(t.title)}</option>`).join('')}
              </select>
            </div>
            <div class="twp-form-grid" style="margin-bottom:12px;">
              <div class="twp-field">
                <label>Motor de Gráficos</label>
                <select id="ch-engine">
                  <option value="chartjs" ${editing.engine === 'chartjs' ? 'selected' : ''}>Chart.js</option>
                  <option value="google" ${editing.engine === 'google' ? 'selected' : ''}>Google Charts</option>
                  <option value="highcharts" ${editing.engine === 'highcharts' ? 'selected' : ''}>Highcharts</option>
                  <option value="apexcharts" ${editing.engine === 'apexcharts' ? 'selected' : ''}>ApexCharts</option>
                </select>
              </div>
              <div class="twp-field">
                <label>Tipo de Gráfico</label>
                <select id="ch-type">
                  ${['bar', 'line', 'area', 'pie', 'doughnut', 'radar'].map((t) => `<option value="${t}" ${editing.chart_type === t ? 'selected' : ''}>${t}</option>`).join('')}
                </select>
              </div>
            </div>
            <div class="twp-form-grid" style="margin-bottom:12px;">
              <div class="twp-field">
                <label>Columna de Etiquetas / Eje X (vacío = automática)</label>
                <input type="text" id="ch-label-col" value="${esc(editing.series_config?.label_column || '')}" placeholder="ej. categoria" />
              </div>
              <div class="twp-field">
                <label>Columnas de Valores / Eje Y (separadas por coma)</label>
                <input type="text" id="ch-val-cols" value="${esc((editing.series_config?.value_columns || []).map((v) => (typeof v === 'string' ? v : v.key)).join(', '))}" placeholder="ej. monto, cantidad" />
              </div>
            </div>
            <div class="twp-form-grid" style="margin-bottom:12px;">
              <div class="twp-field">
                <label>Agrupación</label>
                <select id="ch-agg">
                  ${['SUM', 'AVG', 'COUNT', 'MIN', 'MAX'].map((op) => `<option value="${op}" ${(editing.series_config?.aggregation || 'SUM') === op ? 'selected' : ''}>${op}</option>`).join('')}
                </select>
              </div>
              <div class="twp-field">
                <label>Altura (px)</label>
                <input type="number" min="200" max="900" id="ch-height" value="${esc(editing.options?.height || 360)}" />
              </div>
            </div>
            <p>
              <label style="display:block;"><input type="checkbox" id="ch-follow" ${editing.follow_filtering ? 'checked' : ''} /> Seguir filtros de la tabla en tiempo real</label>
              <label style="display:block;"><input type="checkbox" id="ch-group" ${editing.group_data ? 'checked' : ''} /> Agrupar valores con la misma etiqueta</label>
            </p>
            <p>
              <button type="button" class="button button-primary" id="ch-save-btn">Guardar Gráfico</button>
              <button type="button" class="button" id="ch-cancel-btn">Volver</button>
            </p>
          </div>
          <div class="twp-chart-preview-box">
            <h3 style="margin-top:0;">Vista Previa</h3>
            <div id="twp-chart-preview-host"><p>Guarda el gráfico para ver la vista previa en vivo.</p></div>
          </div>
        </div>`;

      root.querySelector('#ch-cancel-btn').addEventListener('click', () => {
        editing = null;
        load();
      });

      root.querySelector('#ch-save-btn').addEventListener('click', async () => {
        const valRaw = root.querySelector('#ch-val-cols').value.trim();
        const valCols = valRaw ? valRaw.split(',').map((s) => s.trim()).filter(Boolean) : [];
        const payload = {
          title: root.querySelector('#ch-title').value.trim() || 'Gráfico',
          table_id: Number(root.querySelector('#ch-table').value),
          engine: root.querySelector('#ch-engine').value,
          chart_type: root.querySelector('#ch-type').value,
          follow_filtering: root.querySelector('#ch-follow').checked,
          group_data: root.querySelector('#ch-group').checked,
          series_config: {
            label_column: root.querySelector('#ch-label-col').value.trim(),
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

      if (editing.id) {
        renderPreview(editing.id);
      }
    }

    load();
  }

  /* =========================================================================
   * 4. PANTALLA: TABLASWP AI (page=tablaswp-ai)
   * =======================================================================*/
  function initAiWorkspace(root) {
    let mode = 'table';
    let draft = null;
    let tables = [];

    api('/tables?per_page=100')
      .then((r) => {
        tables = Array.isArray(r.items) ? r.items : [];
        render();
      })
      .catch(() => render());

    function render() {
      root.innerHTML = `
        <div class="twp-notice-slot"></div>
        <div class="twp-split-layout">
          <div class="twp-admin-card">
            <h2 style="margin-top:0;">TablasWP AI — Asistente Generativo</h2>
            <div class="twp-tabs">
              <button type="button" class="twp-tab-btn ${mode === 'table' ? 'is-active' : ''}" data-mode="table">Generar Tabla</button>
              <button type="button" class="twp-tab-btn ${mode === 'sql' ? 'is-active' : ''}" data-mode="sql">Generar SQL</button>
              <button type="button" class="twp-tab-btn ${mode === 'chart' ? 'is-active' : ''}" data-mode="chart">Sugerir Gráfico</button>
            </div>
            ${
              mode === 'chart'
                ? `<div class="twp-field" style="margin-bottom:12px;">
                    <label>Tabla objetivo</label>
                    <select id="ai-table-id">${tables.map((t) => `<option value="${t.id}">#${t.id} — ${esc(t.title)}</option>`).join('')}</select>
                  </div>`
                : ''
            }
            <div class="twp-field" style="margin-bottom:12px;">
              <label>Describe lo que necesitas</label>
              <textarea id="ai-prompt" rows="5" placeholder="Ej. Crea una tabla de inventario de productos con código, nombre, categoría, stock y precio..."></textarea>
            </div>
            <button type="button" class="button button-primary" id="ai-gen-btn">Generar Borrador IA</button>
            <p class="description" style="margin-top:10px;">Configura tu API Key de Gemini u OpenAI en <strong>TablasWP → Configuración</strong>.</p>
          </div>
          <div class="twp-admin-card">
            <h2 style="margin-top:0;">Vista Previa de Borrador (antes de guardar)</h2>
            ${
              !draft
                ? '<p class="description">Aquí aparecerá el borrador generado por la IA para que puedas revisarlo antes de guardarlo en WordPress.</p>'
                : `
                  <p><strong>Título:</strong> ${esc(draft.title)}</p>
                  <pre style="background:#f8fafc;padding:12px;border-radius:6px;overflow:auto;max-height:320px;">${esc(JSON.stringify(draft, null, 2))}</pre>
                  <p>
                    <button type="button" class="button button-primary" id="ai-commit-btn">Confirmar y Guardar</button>
                    <button type="button" class="button" id="ai-discard-btn">Descartar</button>
                  </p>`
            }
          </div>
        </div>`;

      root.querySelectorAll('[data-mode]').forEach((b) => {
        b.addEventListener('click', () => {
          mode = b.dataset.mode;
          draft = null;
          render();
        });
      });

      root.querySelector('#ai-gen-btn')?.addEventListener('click', async (e) => {
        const prompt = root.querySelector('#ai-prompt').value.trim();
        if (!prompt) return;
        e.target.disabled = true;
        e.target.textContent = 'Generando...';
        try {
          const payload = mode === 'chart' ? { table_id: Number(root.querySelector('#ai-table-id')?.value || 0), prompt } : { prompt };
          draft = await api(`/ai/draft/${mode}`, { method: 'POST', body: JSON.stringify(payload) });
          render();
          showNotice(root, 'Borrador generado. Revísalo y haz clic en Confirmar y Guardar.', 'info');
        } catch (err) {
          showNotice(root, err.message, 'error');
        } finally {
          e.target.disabled = false;
          e.target.textContent = 'Generar Borrador IA';
        }
      });

      root.querySelector('#ai-discard-btn')?.addEventListener('click', () => {
        draft = null;
        render();
      });

      root.querySelector('#ai-commit-btn')?.addEventListener('click', async () => {
        try {
          const res = await api('/ai/draft/commit', { method: 'POST', body: JSON.stringify(draft) });
          draft = null;
          render();
          showNotice(root, `Guardado correctamente (${res.type} #${res.id}).`, 'success');
        } catch (err) {
          showNotice(root, err.message, 'error');
        }
      });
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    const app = document.getElementById('tablaswp-admin-app');
    if (!app) return;
    const screen = app.dataset.screen || 'tables';
    if (screen === 'tables') initTablesList(app);
    else if (screen === 'editor') initTableEditor(app);
    else if (screen === 'charts') initChartsManager(app);
    else if (screen === 'ai') initAiWorkspace(app);
  });
})();
