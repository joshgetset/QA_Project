const dashboard = document.querySelector('[data-qams-dashboard]');

if (dashboard) {
  const initializePanel = async (panel, system) => {
    if (system === 'system-17') {
      await import('./ces-analytics.js');
    } else if (system === 'human-resources') {
      const module = await import('./hrmis-analytics.js');
      module.initHrmisAnalytics(panel);
    } else if (system === 'system-13') {
      const module = await import('./gad-analytics.js');
      module.initGadAnalytics(panel);
    }
  };

  const filterControls = [...dashboard.querySelectorAll('[data-dashboard-filter]')];
  const currentFilters = () => Object.fromEntries(filterControls.map(control => [control.dataset.dashboardFilter, control.value]));
  const panelUrl = (panel, overrides = {}) => {
    const url = new URL(panel.dataset.panelUrl, window.location.origin);
    const filters = { ...currentFilters(), ...overrides };
    Object.entries(filters).forEach(([key, value]) => {
      if (value) url.searchParams.set(key, value);
      else url.searchParams.delete(key);
    });
    return url.href;
  };

  const panelRequests = new WeakMap();
  const loadPanel = async (panel, url = panel.dataset.panelUrl) => {
    if (!url) return;
    const scrollPosition = window.scrollY;
    panelRequests.get(panel)?.abort();
    const request = new AbortController();
    panelRequests.set(panel, request);
    panel.dataset.loading = 'true';
    panel.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, {
        headers: { Accept: 'text/html' },
        credentials: 'same-origin',
        signal: request.signal
      });
      if (!response.ok) throw new Error(`Request failed (${response.status}).`);
      panel.innerHTML = await response.text();
      await initializePanel(panel, panel.dataset.analyticsPanel);
      requestAnimationFrame(() => window.scrollTo({ top: scrollPosition, behavior: 'instant' }));
      const filteredMetric = panel.querySelector('[data-filtered-metric]');
      const summaryKey = {
        'human-resources': 'human-resources',
        'system-13': 'system-13'
      }[panel.dataset.analyticsPanel];
      if (filteredMetric || summaryKey) {
        dashboard.dispatchEvent(new CustomEvent('qams:filtered-metric', {
          detail: {
            key: filteredMetric?.dataset.filteredMetric || summaryKey,
            value: filteredMetric?.dataset.value ?? null
          }
        }));
      }
      panel.dataset.loaded = 'true';
    } catch (error) {
      if (error.name === 'AbortError') return;
      panel.innerHTML = '<p class="alert alert-secondary mb-0" role="status">Analytics are temporarily unavailable.</p>';
      console.error(`Unable to load ${panel.dataset.analyticsPanel} analytics.`, error);
    } finally {
      if (panelRequests.get(panel) === request) {
        panelRequests.delete(panel);
        delete panel.dataset.loading;
        panel.setAttribute('aria-busy', 'false');
      }
    }
  };

  dashboard.addEventListener('submit', event => {
    const form = event.target.closest('[data-analytics-panel-form]');
    if (!form) return;
    event.preventDefault();
    const panel = form.closest('[data-analytics-panel]');
    const url = new URL(form.action, window.location.origin);
    new FormData(form).forEach((value, key) => {
      if (value !== '') url.searchParams.set(key, value);
      else url.searchParams.delete(key);
    });
    Object.entries(currentFilters()).forEach(([key, value]) => {
      if (value) url.searchParams.set(key, value);
      else url.searchParams.delete(key);
    });
    loadPanel(panel, url.href);
  });

  const panels = [...dashboard.querySelectorAll('[data-analytics-panel]')];
  filterControls.forEach(control => control.addEventListener('change', () => {
    const filters = currentFilters();
    panels.forEach(panel => {
      if (panel.dataset.analyticsPanel === 'system-17' && panel.dataset.loaded === 'true') {
        panel.querySelector('[data-ces-analytics]')?.dispatchEvent(
          new CustomEvent('qams:dashboard-filters-changed', { detail: filters })
        );
        return;
      }
      loadPanel(panel, panelUrl(panel));
    });
  }));

  dashboard.addEventListener('qams:dashboard-year-options', event => {
    const select = dashboard.querySelector('[data-dashboard-filter="year"]');
    if (!select) return;
    const selected = select.value;
    const options = (event.detail || []).map(option => new Option(option.label, option.value));
    select.replaceChildren(new Option('Latest Available Year', ''), ...options);
    select.value = options.some(option => option.value === selected) ? selected : '';
    if (select.value !== selected) select.dispatchEvent(new Event('change', { bubbles: true }));
  });

  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      loadPanel(entry.target, panelUrl(entry.target));
      observer.unobserve(entry.target);
    }), { rootMargin: '350px 0px' });
    panels.forEach(panel => observer.observe(panel));
  } else {
    panels.forEach(panel => loadPanel(panel, panelUrl(panel)));
  }
}
