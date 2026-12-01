import { animateNumber } from './system-number-animation.js';

const dashboard = document.querySelector('[data-qams-dashboard]');

if (dashboard) {
  const refreshButton = dashboard.querySelector('[data-refresh-systems]');
  const alert = dashboard.querySelector('[data-refresh-alert]');
  const checkedAt = dashboard.querySelector('[data-dashboard-checked-at]');
  const endpoint = dashboard.dataset.systemsUrl;
  const backToTop = dashboard.querySelector('[data-back-to-top]');
  const filterControls = [...dashboard.querySelectorAll('[data-dashboard-filter]')];
  const hasScopedFilters = () => filterControls.some(control => control.value !== '');
  const filteredSystemKeys = new Set(['system-17', 'human-resources', 'system-13', 'research-management', 'sustainability-planning']);
  const numberFormat = new Intl.NumberFormat();
  let isRefreshing = false;

  const formattedTime = value => {
    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? '' : date.toLocaleTimeString();
  };

  const updateSummary = systems => {
    const demoCount = systems.filter(system => system.source === 'demo').length;
    const unavailableCount = systems.filter(system => system.source === 'unavailable').length;
    const demoSummary = dashboard.querySelector('[data-demo-summary]');
    const unavailableSummary = dashboard.querySelector('[data-unavailable-summary]');

    if (demoSummary) demoSummary.hidden = demoCount === 0;
    if (unavailableSummary) unavailableSummary.hidden = unavailableCount === 0;

    systems.forEach(system => {
      if (hasScopedFilters() && filteredSystemKeys.has(system.key)) return;
      const summaryValue = dashboard.querySelector(`[data-summary-value-for="${CSS.escape(system.key)}"]`);
      if (!summaryValue) return;

      const metrics = Array.isArray(system.metrics) ? system.metrics : [];
      const expectedLabel = summaryValue.dataset.summaryMetricLabel;
      let metric = metrics[0];
      if (expectedLabel) {
        metric = metrics.find(({ label }) => label.trim().toLowerCase() === expectedLabel.toLowerCase());
      } else if (system.key === 'system-17') {
        metric = metrics.find(({ label }) => /^total enrolled students \(ay \d{4}-\d{4}\)$/i.test(label.trim()));
      }

      animateNumber(summaryValue, metric?.value ?? '—');
      const link = summaryValue.closest('a');
      if (link) link.title = system.source_label;
    });
  };

  const refreshSystems = async () => {
    if (isRefreshing) return;

    isRefreshing = true;
    refreshButton.disabled = true;
    alert.hidden = true;

    try {
      const response = await fetch(endpoint, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin'
      });

      if (!response.ok) throw new Error(`Dashboard refresh failed with status ${response.status}.`);

      const result = await response.json();

      if (!Array.isArray(result.systems)) throw new Error('The systems API returned an invalid response.');

      const universityPersonnel = Number.isInteger(result.university_personnel)
        ? new Intl.NumberFormat().format(result.university_personnel)
        : null;
      updateSummary(result.systems);
      const personnel = dashboard.querySelector('[data-university-personnel]');
      if (personnel && !hasScopedFilters()) {
        animateNumber(personnel, universityPersonnel ?? '—');
        const link = personnel.closest('a');
        if (link) link.title = universityPersonnel === null ? 'Unavailable' : 'Warehouse snapshot';
      }
      checkedAt.textContent = `Last checked ${formattedTime(result.checked_at)}`;
    } catch (error) {
      const reason = error instanceof Error ? ` ${error.message}` : '';
      alert.textContent = `Unable to refresh system data.${reason} Your last displayed values are unchanged; try again shortly.`;
      alert.hidden = false;
      console.error('Unable to refresh QAMS system data.', error);
    } finally {
      isRefreshing = false;
      refreshButton.disabled = false;
    }
  };

  dashboard.addEventListener('qams:filtered-metric', event => {
    const { key, value } = event.detail || {};
    const target = key === 'human-resources'
      ? dashboard.querySelector('[data-university-personnel]')
      : dashboard.querySelector(`[data-summary-value-for="${CSS.escape(key || '')}"]`);
    if (!target) return;

    const numericValue = value === null || value === '' ? null : Number(value);
    const displayValue = numericValue === null || !Number.isFinite(numericValue)
      ? (value === null || value === '' ? '—' : String(value))
      : numberFormat.format(numericValue);
    animateNumber(target, displayValue);
  });

  filterControls.forEach(control => control.addEventListener('change', () => {
    if (hasScopedFilters()) {
      ['system-17', 'system-13'].forEach(key => {
        const target = dashboard.querySelector(`[data-summary-value-for="${key}"]`);
        if (target) animateNumber(target, 'Loading...');
      });
      const personnel = dashboard.querySelector('[data-university-personnel]');
      if (personnel) animateNumber(personnel, 'Loading...');
      ['research-management', 'sustainability-planning'].forEach(key => {
        const target = dashboard.querySelector(`[data-summary-value-for="${key}"]`);
        if (target) animateNumber(target, '—');
      });
    } else {
      refreshSystems();
    }
  }));

  const updateBackToTopVisibility = () => {
    if (backToTop) backToTop.hidden = window.scrollY < 320;
  };
  window.addEventListener('scroll', updateBackToTopVisibility, { passive: true });
  updateBackToTopVisibility();
  backToTop?.addEventListener('click', event => {
    event.preventDefault();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  });

  refreshButton.addEventListener('click', refreshSystems);

  refreshSystems();
}
