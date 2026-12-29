import React, { useState } from 'react';

/**
 * Panel lateral TablasWP AI:
 * Genera borradores de Tablas, Consultas SQL y Gráficos con vista previa editable
 * antes de guardar en la base de datos.
 */
export default function TablasWPAiSidebar({ restUrl, nonce, activeTableId = 0, onSaved }) {
  const [mode, setMode] = useState('table'); // 'table' | 'sql' | 'chart'
  const [prompt, setPrompt] = useState('');
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [draft, setDraft] = useState(null);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');

  const handleGenerate = async (e) => {
    e.preventDefault();
    if (!prompt.trim()) return;

    setLoading(true);
    setError('');
    setSuccess('');
    setDraft(null);

    try {
      const endpoint = `${restUrl}/ai/draft/${mode}`;
      const body = mode === 'chart' ? { table_id: activeTableId, prompt } : { prompt };

      const res = await fetch(endpoint, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': nonce,
        },
        body: JSON.stringify(body),
      });

      const payload = await res.json();
      if (!res.ok) {
        throw new Error(payload?.message || 'Error al generar borrador con TablasWP AI.');
      }
      setDraft(payload);
    } catch (err) {
      setError(err.message);
    } finally {
      setLoading(false);
    }
  };

  const handleCommitDraft = async () => {
    if (!draft) return;
    setSaving(true);
    setError('');

    try {
      const res = await fetch(`${restUrl}/ai/draft/commit`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': nonce,
        },
        body: JSON.stringify(draft),
      });

      const payload = await res.json();
      if (!res.ok) {
        throw new Error(payload?.message || 'No se pudo guardar el borrador.');
      }

      setSuccess(`Borrador guardado correctamente (ID #${payload.id}).`);
      setDraft(null);
      if (typeof onSaved === 'function') {
        onSaved(payload);
      }
    } catch (err) {
      setError(err.message);
    } finally {
      setSaving(false);
    }
  };

  return (
    <aside className="twp-container" style={{ maxWidth: '460px', padding: '1rem' }}>
      <h3 className="twp-title" style={{ marginBottom: '0.75rem' }}>
        TablasWP AI — Asistente Inteligente
      </h3>

      <div className="twp-toolbar-actions" style={{ marginBottom: '0.75rem' }}>
        {[
          { id: 'table', label: 'Generar Tabla' },
          { id: 'sql', label: 'Consulta SQL' },
          { id: 'chart', label: 'Sugerir Gráfico' },
        ].map((tab) => (
          <button
            key={tab.id}
            type="button"
            className={`twp-btn ${mode === tab.id ? 'twp-btn-primary' : ''}`}
            onClick={() => {
              setMode(tab.id);
              setDraft(null);
              setError('');
            }}
          >
            {tab.label}
          </button>
        ))}
      </div>

      <form onSubmit={handleGenerate}>
        <textarea
          className="twp-input"
          rows={4}
          style={{ width: '100%', boxSizing: 'border-box', marginBottom: '0.6rem' }}
          placeholder={
            mode === 'table'
              ? 'Ej: Crea una tabla de control de inventario con código, producto, categoría, stock y precio...'
              : mode === 'sql'
                ? 'Ej: Lista los últimos 50 pedidos publicados ordenados por fecha descendente...'
                : 'Ej: Sugiere un gráfico comparando ingresos agrupados por categoría...'
          }
          value={prompt}
          onChange={(e) => setPrompt(e.target.value)}
        />
        <button type="submit" className="twp-btn twp-btn-primary" disabled={loading}>
          {loading ? 'Generando borrador...' : 'Generar Borrador IA'}
        </button>
      </form>

      {error && <div className="twp-alert twp-alert-error">{error}</div>}
      {success && <div className="twp-alert">{success}</div>}

      {draft && (
        <div style={{ marginTop: '1rem', paddingTop: '1rem', borderTop: '1px solid var(--twp-border)' }}>
          <h4 style={{ margin: '0 0 0.5rem 0' }}>Vista de Borrador (antes de guardar)</h4>
          <p style={{ margin: '0 0 0.5rem 0', fontSize: '0.85rem' }}>
            <strong>Título:</strong> {draft.title}
          </p>

          {draft.draft_type === 'sql' && (
            <>
              <pre style={{ background: 'var(--twp-surface)', padding: '0.6rem', overflowX: 'auto', fontSize: '0.8rem' }}>
                {draft.query}
              </pre>
              {draft.explanation && <p style={{ fontSize: '0.82rem' }}>{draft.explanation}</p>}
            </>
          )}

          {draft.draft_type === 'table' && (
            <p style={{ fontSize: '0.82rem' }}>
              Columnas detectadas: {(draft.columns || []).map((c) => c.display_header || c.orig_header).join(', ')} ({(draft.rows || []).length} filas sugeridas)
            </p>
          )}

          {draft.draft_type === 'chart' && (
            <div style={{ fontSize: '0.82rem' }}>
              <p>
                <strong>Motor:</strong> {draft.engine} | <strong>Tipo:</strong> {draft.chart_type} |{' '}
                <strong>Agrupar:</strong> {draft.group_data ? 'Sí' : 'No'}
              </p>
              {draft.rationale && <p>{draft.rationale}</p>}
            </div>
          )}

          <div className="twp-toolbar-actions" style={{ marginTop: '0.75rem' }}>
            <button type="button" className="twp-btn twp-btn-primary" disabled={saving} onClick={handleCommitDraft}>
              {saving ? 'Guardando...' : 'Confirmar y Guardar'}
            </button>
            <button type="button" className="twp-btn" onClick={() => setDraft(null)}>
              Descartar
            </button>
          </div>
        </div>
      )}
    </aside>
  );
}
