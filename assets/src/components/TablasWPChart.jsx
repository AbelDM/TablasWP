import React, { useEffect, useRef, useState } from 'react';
import { renderChartWithAdapter, transformRowsForChart } from '../charts/ChartAdapters';

export default function TablasWPChart({ config }) {
  const hostRef = useRef(null);
  const [chartData, setChartData] = useState(null);
  const [error, setError] = useState('');

  // Carga inicial desde REST API /tablaswp/v1/charts/{id}/data
  useEffect(() => {
    let active = true;
    fetch(`${config.restUrl}/charts/${config.chartId}/data`, {
      headers: { 'X-WP-Nonce': config.nonce },
    })
      .then((res) => res.json().then((body) => ({ ok: res.ok, body })))
      .then(({ ok, body }) => {
        if (!active) return;
        if (!ok) {
          setError(body?.message || 'Error al cargar datos del gráfico.');
          return;
        }
        setChartData({ labels: body.labels || [], series: body.series || [] });
      })
      .catch((err) => active && setError(err.message));

    return () => {
      active = false;
    };
  }, [config.restUrl, config.chartId, config.nonce]);

  // Vinculación dinámica a los filtros de la tabla padre (`tablaswp:filtered`)
  useEffect(() => {
    if (!config.followFiltering) return undefined;

    const handleTableFiltered = (event) => {
      const detail = event.detail || {};
      if (Number(detail.tableId) !== Number(config.tableId)) {
        return;
      }
      const transformed = transformRowsForChart(Array.isArray(detail.rows) ? detail.rows : [], config);
      setChartData(transformed);
    };

    window.addEventListener('tablaswp:filtered', handleTableFiltered);
    return () => window.removeEventListener('tablaswp:filtered', handleTableFiltered);
  }, [config]);

  // Renderizado con el adaptador seleccionado (Google Charts, Chart.js, Highcharts o ApexCharts)
  useEffect(() => {
    if (!hostRef.current || !chartData) return undefined;
    const cleanup = renderChartWithAdapter(config.engine, hostRef.current, {
      title: config.title,
      chartType: config.chartType,
      labels: chartData.labels,
      series: chartData.series,
      options: config.options || {},
    });
    return () => {
      if (typeof cleanup === 'function') cleanup();
    };
  }, [chartData, config.engine, config.title, config.chartType, config.options]);

  if (error) {
    return <div className="twp-alert twp-alert-error">{error}</div>;
  }

  return <div ref={hostRef} className="twp-chart-canvas-host" style={{ width: '100%', minHeight: `${config.options?.height || 360}px` }} />;
}
