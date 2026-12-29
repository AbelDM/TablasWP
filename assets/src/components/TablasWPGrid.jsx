import React, { useEffect, useState, useCallback } from 'react';

/**
 * Renderiza el valor de una celda según su tipo de dato empresarial.
 */
function renderCellValue(col, rawValue) {
  const val = rawValue ?? '';
  const str = String(val);

  switch (col.column_type) {
    case 'email':
      return str ? <a href={`mailto:${str}`}>{str}</a> : '';
    case 'link':
      return str ? (
        <a href={str} target="_blank" rel="noopener noreferrer">
          {str}
        </a>
      ) : (
        ''
      );
    case 'image':
      return str ? <img src={str} alt={col.display_header || ''} className="twp-cell-img" loading="lazy" /> : '';
    case 'attachment':
      return str ? (
        <a href={str} target="_blank" rel="noopener noreferrer" className="twp-btn">
          Descargar
        </a>
      ) : (
        ''
      );
    case 'button':
      return str.startsWith('<') ? (
        <span dangerouslySetInnerHTML={{ __html: str }} />
      ) : str ? (
        <a href={str} className="twp-btn twp-btn-primary" target="_blank" rel="noopener noreferrer">
          {col.settings?.button_label || 'Abrir'}
        </a>
      ) : (
        ''
      );
    default:
      if (str.includes('twp-woo-atc')) {
        return <span dangerouslySetInnerHTML={{ __html: str }} />;
      }
      return str;
  }
}

/**
 * Exportación TableTools (CSV, Excel XML, Copiar, Imprimir / PDF).
 */
function exportRowsToCsv(columns, rows, filename) {
  const headers = columns.map((c) => `"${String(c.display_header || c.orig_header).replace(/"/g, '""')}"`);
  const lines = [headers.join(',')];

  rows.forEach((r) => {
    const line = columns.map((c) => {
      const v = String(r[c.orig_header] ?? '').replace(/<[^>]+>/g, '');
      return `"${v.replace(/"/g, '""')}"`;
    });
    lines.push(line.join(','));
  });

  const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = `${filename}.csv`;
  link.click();
  URL.revokeObjectURL(link.href);
}

function exportRowsToExcel(columns, rows, filename) {
  const esc = (s) =>
    String(s ?? '')
      .replace(/<[^>]+>/g, '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');

  const headerCells = columns.map((c) => `<th>${esc(c.display_header || c.orig_header)}</th>`).join('');
  const bodyRows = rows
    .map((r) => `<tr>${columns.map((c) => `<td>${esc(r[c.orig_header])}</td>`).join('')}</tr>`)
    .join('');

  const html = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"/></head><body><table><thead><tr>${headerCells}</tr></thead><tbody>${bodyRows}</tbody></table></body></html>`;
  const blob = new Blob([html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = `${filename}.xls`;
  link.click();
  URL.revokeObjectURL(link.href);
}

export default function TablasWPGrid({ config }) {
  const [columns, setColumns] = useState(config.columns || []);
  const [rows, setRows] = useState([]);
  const [formatting, setFormatting] = useState({});
  const [totals, setTotals] = useState({});
  const [totalRecords, setTotalRecords] = useState(0);
  const [filteredRecords, setFilteredRecords] = useState(0);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(config.perPage || 25);
  const [search, setSearch] = useState('');
  const [columnFilters, setColumnFilters] = useState({});
  const [sortCol, setSortCol] = useState('');
  const [sortDir, setSortDir] = useState('ASC');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [expandedRows, setExpandedRows] = useState({});
  const [inlineCell, setInlineCell] = useState(null);
  const [modalRow, setModalRow] = useState(null);
  const [toast, setToast] = useState('');

  const visibleColumns = columns.filter((c) => c.visible !== false);

  const fetchTableData = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`${config.restUrl}/tables/${config.tableId}/query`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce,
        },
        body: JSON.stringify({
          draw: Date.now(),
          page,
          per_page: perPage,
          search,
          sort_col: sortCol,
          sort_dir: sortDir,
          filters: columnFilters,
        }),
      });

      const payload = await response.json();
      if (!response.ok) {
        throw new Error(payload?.message || 'Error al cargar datos de TablasWP.');
      }

      if (Array.isArray(payload.columns) && payload.columns.length > 0) {
        setColumns(payload.columns);
      }
      setRows(Array.isArray(payload.data) ? payload.data : []);
      setFormatting(payload.formatting || {});
      setTotals(payload.totals || {});
      setTotalRecords(Number(payload.recordsTotal || 0));
      setFilteredRecords(Number(payload.recordsFiltered || 0));

      // Evento global para sincronización dinámica con Gráficos (Fase 4) y Addons (Fase 6).
      window.dispatchEvent(
        new CustomEvent('tablaswp:filtered', {
          detail: {
            tableId: config.tableId,
            columns: payload.columns || columns,
            rows: payload.data || [],
            totals: payload.totals || {},
          },
        })
      );
    } catch (err) {
      setError(err.message);
    } finally {
      setLoading(false);
    }
  }, [config.restUrl, config.tableId, config.nonce, page, perPage, search, sortCol, sortDir, columnFilters]);

  useEffect(() => {
    const timer = setTimeout(fetchTableData, 180);
    return () => clearTimeout(timer);
  }, [fetchTableData]);

  const handleSort = (origHeader) => {
    if (sortCol === origHeader) {
      setSortDir((prev) => (prev === 'ASC' ? 'DESC' : 'ASC'));
    } else {
      setSortCol(origHeader);
      setSortDir('ASC');
    }
    setPage(1);
  };

  const handleInlineSave = async (row, colKey, newValue) => {
    setInlineCell(null);
    if (!row._row_id) return;

    const updatedData = { ...row, [colKey]: newValue };
    delete updatedData._row_id;
    delete updatedData._row_index;

    try {
      const res = await fetch(`${config.restUrl}/tables/${config.tableId}/rows/${row._row_id}`, {
        method: 'PUT',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce,
        },
        body: JSON.stringify({ data: updatedData }),
      });
      if (!res.ok) {
        const err = await res.json();
        throw new Error(err?.message || 'No se pudo guardar el cambio.');
      }
      fetchTableData();
    } catch (err) {
      setError(err.message);
    }
  };

  const handleModalSave = async (e) => {
    e.preventDefault();
    if (!modalRow) return;

    const isUpdate = Boolean(modalRow._row_id);
    const endpoint = isUpdate
      ? `${config.restUrl}/tables/${config.tableId}/rows/${modalRow._row_id}`
      : `${config.restUrl}/tables/${config.tableId}/rows`;

    const payload = { ...modalRow };
    delete payload._row_id;
    delete payload._row_index;

    try {
      const res = await fetch(endpoint, {
        method: isUpdate ? 'PUT' : 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce,
        },
        body: JSON.stringify({ data: payload }),
      });
      if (!res.ok) {
        const err = await res.json();
        throw new Error(err?.message || 'Error al guardar la fila.');
      }
      setModalRow(null);
      fetchTableData();
    } catch (err) {
      setError(err.message);
    }
  };

  const handleDeleteRow = async (rowId) => {
    if (!rowId || !window.confirm('¿Eliminar esta fila permanentemente?')) return;
    try {
      const res = await fetch(`${config.restUrl}/tables/${config.tableId}/rows/${rowId}`, {
        method: 'DELETE',
        headers: { 'X-WP-Nonce': config.nonce },
      });
      if (!res.ok) {
        const err = await res.json();
        throw new Error(err?.message || 'No se pudo eliminar la fila.');
      }
      fetchTableData();
    } catch (err) {
      setError(err.message);
    }
  };

  const handleCopyTable = async () => {
    const header = visibleColumns.map((c) => c.display_header || c.orig_header).join('\t');
    const body = rows
      .map((r) => visibleColumns.map((c) => String(r[c.orig_header] ?? '').replace(/<[^>]+>/g, '')).join('\t'))
      .join('\n');
    await navigator.clipboard.writeText(`${header}\n${body}`);
    setToast('Tabla copiada al portapapeles');
    setTimeout(() => setToast(''), 2000);
  };

  const totalPages = Math.max(1, Math.ceil(filteredRecords / perPage));
  const tools = Array.isArray(config.tableTools) ? config.tableTools : [];

  return (
    <div className="twp-grid-root">
      <div className="twp-toolbar">
        <h3 className="twp-title">{config.title}</h3>
        <div className="twp-toolbar-actions">
          <input
            type="search"
            className="twp-input"
            placeholder="Buscar..."
            value={search}
            onChange={(e) => {
              setSearch(e.target.value);
              setPage(1);
            }}
          />

          {tools.includes('copy') && (
            <button type="button" className="twp-btn" onClick={handleCopyTable}>
              Copiar
            </button>
          )}
          {tools.includes('csv') && (
            <button type="button" className="twp-btn" onClick={() => exportRowsToCsv(visibleColumns, rows, config.title || 'tablaswp')}>
              CSV
            </button>
          )}
          {tools.includes('excel') && (
            <button type="button" className="twp-btn" onClick={() => exportRowsToExcel(visibleColumns, rows, config.title || 'tablaswp')}>
              Excel
            </button>
          )}
          {(tools.includes('print') || tools.includes('pdf')) && (
            <button type="button" className="twp-btn" onClick={() => window.print()}>
              Imprimir / PDF
            </button>
          )}
          {config.editable && (
            <button
              type="button"
              className="twp-btn twp-btn-primary"
              onClick={() => {
                const empty = {};
                visibleColumns.forEach((c) => {
                  if (c.column_type !== 'formula') empty[c.orig_header] = '';
                });
                setModalRow(empty);
              }}
            >
              + Nueva fila
            </button>
          )}
        </div>
      </div>

      {toast && <div className="twp-alert">{toast}</div>}
      {error && <div className="twp-alert twp-alert-error">{error}</div>}

      <div className="twp-table-scroll">
        <table className="twp-table">
          <thead>
            <tr>
              {config.responsive && <th style={{ width: '36px' }} />}
              {visibleColumns.map((col) => {
                const hideClasses = Array.isArray(col.responsive_hide)
                  ? col.responsive_hide.map((bp) => `twp-hide-${bp}`).join(' ')
                  : '';
                return (
                  <th
                    key={col.orig_header}
                    className={`${col.sortable !== false ? 'twp-sortable' : ''} ${hideClasses}`}
                    style={col.width ? { width: col.width } : undefined}
                    onClick={() => col.sortable !== false && handleSort(col.orig_header)}
                  >
                    {col.display_header || col.orig_header}
                    {sortCol === col.orig_header ? (sortDir === 'ASC' ? ' ▲' : ' ▼') : ''}
                  </th>
                );
              })}
              {config.editable && <th className="twp-col-actions">Acciones</th>}
            </tr>
            <tr>
              {config.responsive && <th />}
              {visibleColumns.map((col) => {
                const hideClasses = Array.isArray(col.responsive_hide)
                  ? col.responsive_hide.map((bp) => `twp-hide-${bp}`).join(' ')
                  : '';
                return (
                  <th key={`flt-${col.orig_header}`} className={hideClasses}>
                    {col.filterable !== false && (
                      <input
                        type="text"
                        className="twp-input"
                        style={{ width: '100%', boxSizing: 'border-box' }}
                        placeholder={`Filtrar ${col.display_header || col.orig_header}`}
                        value={columnFilters[col.orig_header] || ''}
                        onChange={(e) => {
                          setColumnFilters((prev) => ({ ...prev, [col.orig_header]: e.target.value }));
                          setPage(1);
                        }}
                      />
                    )}
                  </th>
                );
              })}
              {config.editable && <th className="twp-col-actions" />}
            </tr>
          </thead>

          <tbody>
            {loading ? (
              <tr>
                <td colSpan={visibleColumns.length + 2}>Cargando datos...</td>
              </tr>
            ) : rows.length === 0 ? (
              <tr>
                <td colSpan={visibleColumns.length + 2}>No se encontraron registros.</td>
              </tr>
            ) : (
              rows.map((row, rowIdx) => {
                const fmt = formatting[rowIdx] || {};
                const isExpanded = Boolean(expandedRows[rowIdx]);
                return (
                  <React.Fragment key={row._row_id || rowIdx}>
                    <tr className={fmt.row_class || ''}>
                      {config.responsive && (
                        <td>
                          <button
                            type="button"
                            className="twp-expand-btn"
                            aria-label="Expandir fila"
                            onClick={() => setExpandedRows((prev) => ({ ...prev, [rowIdx]: !prev[rowIdx] }))}
                          >
                            {isExpanded ? '−' : '+'}
                          </button>
                        </td>
                      )}

                      {visibleColumns.map((col) => {
                        const key = col.orig_header;
                        const cellFmt = fmt.cells?.[key] || {};
                        const hideClasses = Array.isArray(col.responsive_hide)
                          ? col.responsive_hide.map((bp) => `twp-hide-${bp}`).join(' ')
                          : '';
                        const canInline = config.inlineEditing && col.editable !== false && col.column_type !== 'formula';
                        const isEditing = inlineCell?.rowIdx === rowIdx && inlineCell?.colKey === key;

                        return (
                          <td
                            key={key}
                            className={`${col.css_class || ''} ${cellFmt.css_class || ''} ${hideClasses} ${canInline ? 'twp-cell-editable' : ''}`}
                            style={cellFmt.style || undefined}
                            onDoubleClick={() => canInline && setInlineCell({ rowIdx, colKey: key, value: String(row[key] ?? '') })}
                          >
                            {isEditing ? (
                              <input
                                type="text"
                                className="twp-input"
                                autoFocus
                                value={inlineCell.value}
                                onChange={(e) => setInlineCell({ ...inlineCell, value: e.target.value })}
                                onBlur={() => handleInlineSave(row, key, inlineCell.value)}
                                onKeyDown={(e) => {
                                  if (e.key === 'Enter') handleInlineSave(row, key, inlineCell.value);
                                  if (e.key === 'Escape') setInlineCell(null);
                                }}
                              />
                            ) : (
                              renderCellValue(col, row[key])
                            )}
                          </td>
                        );
                      })}

                      {config.editable && (
                        <td className="twp-col-actions">
                          <button type="button" className="twp-btn" onClick={() => setModalRow({ ...row })}>
                            Editar
                          </button>{' '}
                          <button type="button" className="twp-btn" onClick={() => handleDeleteRow(row._row_id)}>
                            Eliminar
                          </button>
                        </td>
                      )}
                    </tr>

                    {config.responsive && isExpanded && (
                      <tr className="twp-child-row">
                        <td colSpan={visibleColumns.length + 2}>
                          <ul className="twp-child-list">
                            {visibleColumns.map((col) => (
                              <li key={`child-${col.orig_header}`}>
                                <strong>{col.display_header || col.orig_header}:</strong> {renderCellValue(col, row[col.orig_header])}
                              </li>
                            ))}
                          </ul>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })
            )}
          </tbody>

          {Object.keys(totals).length > 0 && (
            <tfoot>
              <tr>
                {config.responsive && <td />}
                {visibleColumns.map((col) => {
                  const totalInfo = totals[col.orig_header];
                  return (
                    <td key={`tot-${col.orig_header}`}>
                      {totalInfo ? `${totalInfo.operation}: ${totalInfo.value}` : ''}
                    </td>
                  );
                })}
                {config.editable && <td className="twp-col-actions" />}
              </tr>
            </tfoot>
          )}
        </table>
      </div>

      <div className="twp-footer">
        <div>
          Mostrando {rows.length} de {filteredRecords} registros (Total: {totalRecords})
        </div>
        <div className="twp-toolbar-actions">
          <select
            className="twp-input"
            value={perPage}
            onChange={(e) => {
              setPerPage(Number(e.target.value));
              setPage(1);
            }}
          >
            {[10, 25, 50, 100].map((size) => (
              <option key={size} value={size}>
                {size} / pág
              </option>
            ))}
          </select>
          <button type="button" className="twp-btn" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
            Anterior
          </button>
          <span>
            Página {page} de {totalPages}
          </span>
          <button type="button" className="twp-btn" disabled={page >= totalPages} onClick={() => setPage((p) => p + 1)}>
            Siguiente
          </button>
        </div>
      </div>

      {modalRow && (
        <div className="twp-modal-backdrop" onClick={() => setModalRow(null)}>
          <div className="twp-modal" onClick={(e) => e.stopPropagation()}>
            <h3>{modalRow._row_id ? 'Editar fila' : 'Nueva fila'}</h3>
            <form onSubmit={handleModalSave}>
              {visibleColumns
                .filter((c) => c.editable !== false && c.column_type !== 'formula')
                .map((col) => (
                  <div className="twp-modal-field" key={`modal-${col.orig_header}`}>
                    <label>{col.display_header || col.orig_header}</label>
                    <input
                      type={col.editor_type === 'email' ? 'email' : col.editor_type === 'url' ? 'url' : 'text'}
                      className="twp-input"
                      value={modalRow[col.orig_header] ?? ''}
                      onChange={(e) => setModalRow({ ...modalRow, [col.orig_header]: e.target.value })}
                    />
                  </div>
                ))}
              <div className="twp-toolbar-actions" style={{ justifyContent: 'flex-end', marginTop: '1rem' }}>
                <button type="button" className="twp-btn" onClick={() => setModalRow(null)}>
                  Cancelar
                </button>
                <button type="submit" className="twp-btn twp-btn-primary">
                  Guardar
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
