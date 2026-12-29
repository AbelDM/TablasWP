import React from 'react';
import { createRoot } from 'react-dom/client';
import TablasWPGrid from './components/TablasWPGrid';
import TablasWPChart from './components/TablasWPChart';
import './skins.css';

function mountAllTables() {
  const containers = document.querySelectorAll('.tablaswp-mount[data-config]');
  containers.forEach((node) => {
    if (node.dataset.twpMounted === '1') {
      return;
    }
    try {
      const config = JSON.parse(node.dataset.config || '{}');
      node.dataset.twpMounted = '1';
      createRoot(node).render(<TablasWPGrid config={config} />);
    } catch (err) {
      // eslint-disable-next-line no-console
      console.error('TablasWP: Error al inicializar configuración de tabla.', err);
    }
  });
  const chartContainers = document.querySelectorAll('.tablaswp-chart-mount[data-chart-config]');
  chartContainers.forEach((node) => {
    if (node.dataset.twpMounted === '1') {
      return;
    }
    try {
      const config = JSON.parse(node.dataset.chartConfig || '{}');
      node.dataset.twpMounted = '1';
      createRoot(node).render(<TablasWPChart config={config} />);
    } catch (err) {
      // eslint-disable-next-line no-console
      console.error('TablasWP: Error al inicializar gráfico.', err);
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mountAllTables);
} else {
  mountAllTables();
}
