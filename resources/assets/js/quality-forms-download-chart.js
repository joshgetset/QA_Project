import { ApexCharts } from '../vendor/libs/apex-charts/apexcharts.js';

const chartElement = document.querySelector('#qf-download-chart');
const dataElement = document.querySelector('#qf-download-chart-data');

if (chartElement && dataElement) {
  const forms = JSON.parse(dataElement.textContent || '[]');
  const chartColor = getComputedStyle(document.documentElement).getPropertyValue('--bs-primary').trim() || '#696cff';
  const palette = [chartColor, '#03c3ec', '#71dd37', '#ffab00', '#ff3e1d'];
  const mutedColor = getComputedStyle(document.documentElement).getPropertyValue('--bs-secondary-color').trim() || '#a8a8b3';
  const borderColor = getComputedStyle(document.documentElement).getPropertyValue('--bs-border-color').trim() || '#e6e6e8';
  const fontFamily = window.config?.fontFamily || 'Public Sans, sans-serif';

  const chart = new ApexCharts(chartElement, {
    chart: {
      type: 'bar',
      height: 205,
      parentHeightOffset: 0,
      toolbar: { show: false },
      animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches }
    },
    series: [{ name: 'Downloads', data: forms.map(form => form.downloads) }],
    colors: palette,
    plotOptions: {
      bar: {
        borderRadius: 8,
        borderRadiusApplication: 'end',
        columnWidth: '35%',
        distributed: true,
        colors: {
          backgroundBarColors: forms.map(() => '#f0f2f8'),
          backgroundBarOpacity: 1,
          backgroundBarRadius: 8
        }
      }
    },
    dataLabels: { enabled: false },
    legend: { show: false },
    grid: {
      borderColor,
      strokeDashArray: 6,
      padding: { left: 0, right: 0, bottom: -8 }
    },
    xaxis: {
      categories: forms.map(form => form.name),
      axisBorder: { show: false },
      axisTicks: { show: false },
      labels: { show: false },
      tooltip: { enabled: false }
    },
    yaxis: {
      min: 0,
      forceNiceScale: true,
      labels: {
        style: { colors: mutedColor, fontFamily, fontSize: '11px' },
        formatter: value => Math.round(value).toLocaleString()
      }
    },
    tooltip: {
      theme: 'light',
      x: { formatter: (_, { dataPointIndex }) => forms[dataPointIndex]?.name || '' },
      y: {
        formatter: (value, { dataPointIndex }) =>
          `${Number(value).toLocaleString()} downloads · ${forms[dataPointIndex]?.office || 'Unassigned'}`
      }
    },
    states: {
      hover: { filter: { type: 'none' } },
      active: { filter: { type: 'none' } }
    }
  });

  chart.render();
}
