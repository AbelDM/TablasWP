/**
 * Adaptadores modulares de motores de gráficos para TablasWP:
 * - Chart.js
 * - Google Charts
 * - Highcharts
 * - ApexCharts
 *
 * Incluye transformación/agrupación client-side para sincronización en vivo con tablas filtradas.
 */

const DEFAULT_PALETTE = ['#2563eb', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4', '#ec4899'];

function toNumber(val) {
  if (typeof val === 'number') return val;
  const cleaned = String(val ?? '0').replace(/<[^>]+>/g, '').replace(',', '.').replace(/[^0-9.-]/g, '');
  const num = Number(cleaned);
  return Number.isFinite(num) ? num : 0;
}

/**
 * Transforma filas filtradas en vivo desde el evento `tablaswp:filtered`
 * respetando agrupación (`groupData`) y operación (`SUM`, `AVG`, `COUNT`, `MIN`, `MAX`).
 */
export function transformRowsForChart(rows, config) {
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

  const normalized = valueCols.map((c, idx) =>
    typeof c === 'string'
      ? { key: c, label: c, color: DEFAULT_PALETTE[idx % DEFAULT_PALETTE.length] }
      : { key: c.key, label: c.label || c.key, color: c.color || DEFAULT_PALETTE[idx % DEFAULT_PALETTE.length] }
  );

  if (config.groupData) {
    const buckets = new Map();
    rows.forEach((row) => {
      const lbl = String(row[labelCol] ?? 'Sin categoría').replace(/<[^>]+>/g, '');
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
        if (vals.length === 0) return 0;
        switch (aggregation) {
          case 'AVG':
            return Number((vals.reduce((a, b) => a + b, 0) / vals.length).toFixed(4));
          case 'COUNT':
            return vals.length;
          case 'MIN':
            return Math.min(...vals);
          case 'MAX':
            return Math.max(...vals);
          default:
            return Number(vals.reduce((a, b) => a + b, 0).toFixed(4));
        }
      }),
    }));

    return { labels, series };
  }

  const labels = rows.map((r) => String(r[labelCol] ?? '').replace(/<[^>]+>/g, ''));
  const series = normalized.map((col) => ({
    name: col.label,
    key: col.key,
    color: col.color,
    data: rows.map((r) => toNumber(r[col.key])),
  }));

  return { labels, series };
}

/**
 * 1. Adaptador Chart.js
 */
function renderChartJs(container, { title, chartType, labels, series, options }) {
  if (!window.Chart) {
    container.innerHTML = '<div class="twp-alert twp-alert-warning">Chart.js no está cargado.</div>';
    return () => {};
  }

  container.innerHTML = '';
  const canvas = document.createElement('canvas');
  container.appendChild(canvas);

  const typeMap = { bar: 'bar', line: 'line', pie: 'pie', doughnut: 'doughnut', radar: 'radar', polarArea: 'polarArea', area: 'line' };
  const resolvedType = typeMap[chartType] || 'bar';

  const instance = new window.Chart(canvas.getContext('2d'), {
    type: resolvedType,
    data: {
      labels,
      datasets: series.map((s) => ({
        label: s.name,
        data: s.data,
        backgroundColor: resolvedType === 'pie' || resolvedType === 'doughnut' ? DEFAULT_PALETTE : s.color,
        borderColor: s.color,
        fill: chartType === 'area',
        tension: 0.25,
      })),
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        title: { display: Boolean(title), text: title },
        legend: { display: options?.show_legend !== false },
      },
    },
  });

  return () => instance.destroy();
}

/**
 * 2. Adaptador Google Charts
 */
function renderGoogleCharts(container, { title, chartType, labels, series, options }) {
  if (!window.google || !window.google.charts) {
    container.innerHTML = '<div class="twp-alert twp-alert-warning">Google Charts Loader no está cargado.</div>';
    return () => {};
  }

  let cancelled = false;
  window.google.charts.load('current', { packages: ['corechart'] });
  window.google.charts.setOnLoadCallback(() => {
    if (cancelled) return;
    const matrix = [['Categoría', ...series.map((s) => s.name)]];
    labels.forEach((lbl, idx) => {
      matrix.push([lbl, ...series.map((s) => s.data[idx] ?? 0)]);
    });

    const dataTable = window.google.visualization.arrayToDataTable(matrix);
    const chartClassMap = {
      bar: 'ColumnChart',
      column: 'ColumnChart',
      horizontal_bar: 'BarChart',
      line: 'LineChart',
      area: 'AreaChart',
      pie: 'PieChart',
      scatter: 'ScatterChart',
    };
    const ChartCtor = window.google.visualization[chartClassMap[chartType] || 'ColumnChart'];
    const chart = new ChartCtor(container);
    chart.draw(dataTable, {
      title,
      height: options?.height || 360,
      colors: series.map((s) => s.color),
      legend: { position: options?.show_legend === false ? 'none' : 'bottom' },
    });
  });

  return () => {
    cancelled = true;
    container.innerHTML = '';
  };
}

/**
 * 3. Adaptador Highcharts
 */
function renderHighcharts(container, { title, chartType, labels, series, options }) {
  if (!window.Highcharts) {
    container.innerHTML = '<div class="twp-alert twp-alert-warning">Highcharts no está cargado.</div>';
    return () => {};
  }

  const typeMap = { bar: 'column', horizontal_bar: 'bar', line: 'line', area: 'area', pie: 'pie', spline: 'spline' };
  const resolved = typeMap[chartType] || 'column';

  const hcSeries =
    resolved === 'pie'
      ? [
          {
            name: series[0]?.name || title,
            data: labels.map((lbl, idx) => ({ name: lbl, y: series[0]?.data?.[idx] ?? 0 })),
          },
        ]
      : series.map((s) => ({ name: s.name, data: s.data, color: s.color }));

  const instance = window.Highcharts.chart(container, {
    chart: { type: resolved, height: options?.height || 360 },
    title: { text: title },
    xAxis: { categories: labels },
    yAxis: { title: { text: options?.y_axis_title || '' } },
    legend: { enabled: options?.show_legend !== false },
    series: hcSeries,
    credits: { enabled: false },
  });

  return () => instance.destroy();
}

/**
 * 4. Adaptador ApexCharts
 */
function renderApexCharts(container, { title, chartType, labels, series, options }) {
  if (!window.ApexCharts) {
    container.innerHTML = '<div class="twp-alert twp-alert-warning">ApexCharts no está cargado.</div>';
    return () => {};
  }

  container.innerHTML = '';
  const typeMap = { bar: 'bar', line: 'line', area: 'area', pie: 'pie', donut: 'donut', radar: 'radar' };
  const resolved = typeMap[chartType] || 'bar';
  const isPie = resolved === 'pie' || resolved === 'donut';

  const instance = new window.ApexCharts(container, {
    chart: { type: resolved, height: options?.height || 360, toolbar: { show: true } },
    title: { text: title },
    colors: isPie ? DEFAULT_PALETTE : series.map((s) => s.color),
    labels: isPie ? labels : undefined,
    xaxis: isPie ? undefined : { categories: labels },
    series: isPie ? series[0]?.data || [] : series.map((s) => ({ name: s.name, data: s.data })),
    legend: { show: options?.show_legend !== false },
  });

  instance.render();
  return () => instance.destroy();
}

/**
 * Dispatcher modular por motor de gráficos.
 */
export function renderChartWithAdapter(engine, container, payload) {
  switch (engine) {
    case 'google':
      return renderGoogleCharts(container, payload);
    case 'highcharts':
      return renderHighcharts(container, payload);
    case 'apexcharts':
      return renderApexCharts(container, payload);
    case 'chartjs':
    default:
      return renderChartJs(container, payload);
  }
}
