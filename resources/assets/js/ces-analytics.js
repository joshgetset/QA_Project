import { SystemDashboardChart } from './system-dashboard-chart.js';
import { animateNumber } from './system-number-animation.js';

const analyticsView = document.querySelector('[data-ces-analytics]');

if (analyticsView) {
  const statusElement = analyticsView.querySelector('[data-ces-analytics-status]');
  const numberFormat = new Intl.NumberFormat();
  const overviewView = analyticsView.querySelector('[data-ces-demographic-overview]');
  const overviewTitle = analyticsView.querySelector('[data-ces-overview-title]');
  const overviewChartElement = analyticsView.querySelector('[data-ces-overview-chart]');
  const financialChartElement = analyticsView.querySelector('[data-ces-financial-chart]');
  const financialLegend = analyticsView.querySelector('[data-ces-financial-legend]');
  const financialContent = analyticsView.querySelector('[data-ces-financial-content]');
  const financialLoading = analyticsView.querySelector('[data-ces-financial-loading]');
  const studentGenderPlot = analyticsView.querySelector('[data-ces-student-gender-chart]');
  const studentGenderStatus = analyticsView.querySelector('[data-ces-student-gender-status]');
  const trendPlot = analyticsView.querySelector('[data-ces-enrollment-trend-chart]');
  const trendStatus = analyticsView.querySelector('[data-ces-enrollment-trend-status]');
  const selectors = [...analyticsView.querySelectorAll('[data-ces-filter]')];
  const allOptions = {
    campus: 'All Campuses',
    college: 'All Faculties',
    program: 'All Programs',
    year: 'Latest Academic Year',
    semester: 'Latest Semester'
  };
  let overviewChart;
  let overviewMetrics = [];
  let financialChart;
  let studentGenderChart;
  let enrollmentTrendChart;
  let requestController;
  let enrolledStudents = 0;
  const selectedFilters = () =>
    selectors.reduce((filters, select) => {
      filters[select.dataset.cesFilter] = select.value;
      return filters;
    }, {});

  const populateFilters = payload => {
    selectors.forEach(select => {
      const key = select.dataset.cesFilter;
      const selectedValue = payload.selected[key] || '';
      const options = [new Option(allOptions[key], ''), ...(payload.filters[key] || []).map(
        option => new Option(option.label, option.value)
      )];

      select.replaceChildren(...options);
      select.value = selectedValue;
    });
  };

  const setStatus = (message, type) => {
    statusElement.textContent = message;
    statusElement.className = `alert alert-${type}`;
    statusElement.hidden = false;
  };

  const clearStatus = () => {
    statusElement.textContent = '';
    statusElement.hidden = true;
  };

  const renderSummary = metrics => {
    metrics.forEach(metric => {
      const element = analyticsView.querySelector(`[data-ces-summary="${metric.key}"]`);
      animateNumber(element, metric.value === null ? 'N/A' : numberFormat.format(metric.value));
    });
    const enrolledMetric = metrics.find(metric => metric.key === 'total-enrolled-students');
    enrolledStudents = enrolledMetric ? enrolledMetric.value : 0;
    analyticsView.closest('[data-qams-dashboard]')?.dispatchEvent(
      new CustomEvent('qams:filtered-metric', {
        detail: { key: 'system-17', value: enrolledMetric?.value ?? null }
      })
    );
  };

  const renderDemographics = metrics => {
    overviewMetrics = metrics.filter(metric => !metric.financial);
    animateNumber(
      overviewTitle,
      `Student counts per group — ${numberFormat.format(enrolledStudents)} enrolled students`
    );
    if (overviewChart) {
      overviewChart.destroy();
      overviewChart = undefined;
    }
    requestAnimationFrame(renderOverviewChart);
  };
  const renderFinancialChart = ({ metrics, aidBreakdown }) => {
    const aid = metrics.find(metric => metric.key === 'financial-aid-recipients');
    const income = metrics.find(metric => metric.key === 'household-income');
    const colors = [
      'success', 'cyan', 'indigo', 'pink', 'danger', 'warning', 'primary-text-emphasis', 'primary', 'teal', 'dark',
      'purple'
    ];
    const aidSeries = aidBreakdown
      .filter(entry => entry.total > 0)
      .sort((first, second) => second.total - first.total)
      .map((entry, index) => ({ ...entry, color: colors[index % colors.length] }));
    const minimumSegment = aid.total * Math.min(0.02, 0.5 / Math.max(1, aidSeries.length));
    const addedWidth = aidSeries.reduce((sum, entry) => sum + Math.max(0, minimumSegment - entry.total), 0);
    const flexibleWidth = aidSeries.reduce((sum, entry) => sum + Math.max(0, entry.total - minimumSegment), 0);
    const theme = getComputedStyle(financialChartElement);
    const themeColor = name => theme.getPropertyValue('--bs-' + name).trim();
    const incomeSeries = { name: 'Reported Annual Income', total: income.available ? income.total : 0, color: 'info' };
    const financialSeries = [...aidSeries, incomeSeries];
    const legendEntries = financialSeries.filter(entry => entry.total > 0);
    financialLegend.replaceChildren(...legendEntries.map(entry => {
      const item = document.createElement('li');
      const swatch = document.createElement('span');
      item.className = 'd-flex align-items-center gap-1';
      swatch.className = 'qams-ces-financial-swatch rounded-1';
      swatch.style.backgroundColor = themeColor(entry.color);
      swatch.setAttribute('aria-hidden', 'true');
      item.append(swatch, entry.name);
      return item;
    }));
    financialLegend.hidden = legendEntries.length === 0;
    const categories = [aid, income].map(metric => metric.label + (metric.available ? '' : ' (N/A)'));
    const series = [
      ...aidSeries.map(entry => ({
        name: entry.name,
        data: [
          entry.total < minimumSegment
            ? minimumSegment
            : entry.total - (addedWidth * (entry.total - minimumSegment)) / (flexibleWidth || 1),
          0
        ]
      })),
      { name: incomeSeries.name, data: [0, incomeSeries.total] }
    ];

    financialLoading.hidden = true;
    financialContent.hidden = false;

    if (financialChart) financialChart.destroy();
    financialChartElement.setAttribute('aria-label', [aid, income].map(metric =>
      metric.label + ': ' + (metric.available ? numberFormat.format(metric.total) : 'N/A')
    ).join('. '));

    financialChart = new SystemDashboardChart(financialChartElement, {
      chart: {
        type: 'bar',
        height: 190,
        stacked: true,
        fontFamily: window.config.fontFamily,
        foreColor: themeColor('body-color'),
        toolbar: { show: false },
        animations: { speed: 350 },
        parentHeightOffset: 0
      },
      series,
      colors: financialSeries.map(entry => themeColor(entry.color)),
      plotOptions: {
        bar: {
          horizontal: true,
          barHeight: '55%',
          borderRadius: 3,
          borderRadiusApplication: 'end',
          dataLabels: {
            total: {
              enabled: true,
              offsetX: 8,
              formatter: (_total, { dataPointIndex }) => {
                const metric = [aid, income][dataPointIndex];
                return metric.available ? numberFormat.format(metric.total) : '';
              },
              style: { color: themeColor('heading-color'), fontSize: '13px', fontWeight: 700 }
            }
          }
        }
      },
      fill: { opacity: 1 },
      states: {
        hover: { filter: { type: 'darken' } },
        active: { filter: { type: 'none' } }
      },
      dataLabels: { enabled: false },
      legend: { show: false },
      tooltip: {
        shared: false,
        intersect: true,
        custom: ({ seriesIndex, dataPointIndex }) => {
          const entry = financialSeries[seriesIndex];
          const metric = [aid, income][dataPointIndex];
          if (!entry?.total || !metric) return '';

          const tooltip = document.createElement('div');
          const title = document.createElement('div');
          const row = document.createElement('div');
          const marker = document.createElement('span');
          const text = document.createElement('div');
          const label = document.createElement('span');
          const value = document.createElement('span');

          title.className = 'apexcharts-tooltip-title';
          title.textContent = metric.label;
          row.className = 'apexcharts-tooltip-series-group apexcharts-active d-flex';
          marker.className = 'apexcharts-tooltip-marker';
          marker.style.backgroundColor = themeColor(entry.color);
          marker.setAttribute('aria-hidden', 'true');
          text.className = 'apexcharts-tooltip-text apexcharts-tooltip-y-group';
          label.className = 'apexcharts-tooltip-text-y-label';
          label.textContent = entry.name + ':';
          value.className = 'apexcharts-tooltip-text-y-value';
          value.textContent = numberFormat.format(entry.total) + ' students';

          text.append(label, value);
          row.append(marker, text);
          tooltip.append(title, row);
          return tooltip.outerHTML;
        }
      },
      grid: {
        borderColor: themeColor('border-color'),
        strokeDashArray: 4,
        xaxis: { lines: { show: true } },
        padding: { left: 8, right: 52 }
      },
      xaxis: {
        categories,
        min: 0,
        max: aid.total > 0 || (income.available && income.total > 0) ? undefined : 4,
        tickAmount: 4,
        labels: { formatter: value => numberFormat.format(value) },
        axisBorder: { show: false },
        axisTicks: { show: false }
      },
      yaxis: { labels: { maxWidth: 250 } },
      responsive: [{
        breakpoint: 575,
        options: {
          yaxis: {
            labels: {
              maxWidth: 108,
              formatter: value => value === categories[0] ? 'Financial Aid' : (income.available ? 'Annual Income' : 'Income (N/A)')
            }
          }
        }
      }]
    });
    financialChart.render();
  };

  const renderStudentGender = gender => {
    const entries = [
      { label: 'Male', total: gender?.male ?? 0, color: '#696cff' },
      { label: 'Female', total: gender?.female ?? 0, color: '#ff6f91' },
      { label: 'Unknown Gender', total: gender?.unknown_gender ?? 0, color: window.config.colors.secondary }
    ].filter(entry => entry.total > 0);

    studentGenderChart?.destroy();
    studentGenderChart = undefined;
    studentGenderPlot.hidden = entries.length === 0;
    studentGenderStatus.hidden = entries.length > 0;
    if (entries.length === 0) {
      studentGenderStatus.textContent = gender === null ? 'Student gender data is unavailable.' : 'No students recorded.';
      return;
    }

    studentGenderPlot.setAttribute('role', 'img');
    studentGenderPlot.setAttribute('aria-label', entries.map(entry =>
      `${entry.label}: ${numberFormat.format(entry.total)}`
    ).join(', '));
    studentGenderChart = new SystemDashboardChart(studentGenderPlot, {
      chart: { type: 'donut', height: 300, parentHeightOffset: 0, fontFamily: window.config.fontFamily, toolbar: { show: false } },
      series: entries.map(entry => entry.total),
      labels: entries.map(entry => entry.label),
      colors: entries.map(entry => entry.color),
      stroke: { width: 0 },
      plotOptions: { pie: { customScale: 0.9, donut: { size: '58%' } } },
      dataLabels: {
        formatter: value => `${numberFormat.format(Math.round(value * 10) / 10)}%`,
        dropShadow: { enabled: false }
      },
      legend: {
        position: 'bottom',
        onItemClick: { toggleDataSeries: false },
        formatter: (label, { seriesIndex }) => `${label} ${numberFormat.format(entries[seriesIndex].total)}`
      },
      tooltip: { y: { formatter: value => `${numberFormat.format(value)} students` } }
    });
    studentGenderChart.render();
  };

  const renderEnrollmentTrend = (periods, semester) => {
    enrollmentTrendChart?.destroy();
    enrollmentTrendChart = undefined;
    trendPlot.hidden = periods.length === 0;
    if (periods.length === 0) {
      trendStatus.textContent = 'No enrollment history is available for these filters.';
      return;
    }

    const term = { '1': 'Semester 1', '2': 'Semester 2', '9': 'Summer' }[semester] ?? 'Selected semester';
    const partialCoverage = periods.some(period => period.partial);
    trendStatus.textContent = partialCoverage
      ? `${term} by academic year. * Incomplete campus coverage.`
      : `${term} by academic year.`;
    trendPlot.setAttribute('role', 'img');
    trendPlot.setAttribute('aria-label', periods.map(period =>
      `${period.label}: ${numberFormat.format(period.total)} students${period.partial ? ', incomplete campus coverage' : ''}`
    ).join('; '));
    enrollmentTrendChart = new SystemDashboardChart(trendPlot, {
      chart: { type: 'area', height: 275, parentHeightOffset: 0, fontFamily: window.config.fontFamily, toolbar: { show: false }, zoom: { enabled: false } },
      series: [{ name: 'Enrolled students', data: periods.map(period => period.total) }],
      colors: [window.config.colors.primary],
      stroke: { curve: 'straight', width: 3 },
      fill: { type: 'gradient', gradient: { opacityFrom: 0.25, opacityTo: 0.04 } },
      markers: { size: 4 },
      dataLabels: { enabled: false },
      grid: { borderColor: window.config.colors.borderColor, strokeDashArray: 4 },
      xaxis: {
        categories: periods.map(period => period.label + (period.partial ? '*' : '')),
        axisTicks: { show: false }
      },
      yaxis: { min: 0, forceNiceScale: true, labels: { formatter: value => numberFormat.format(value) } },
      tooltip: { y: { formatter: value => `${numberFormat.format(value)} students` } }
    });
    enrollmentTrendChart.render();
  };

  const renderAnalytics = payload => {
    populateFilters(payload);
    if (analyticsView.dataset.dashboardPanel === 'true') {
      analyticsView.closest('[data-qams-dashboard]')?.dispatchEvent(
        new CustomEvent('qams:dashboard-year-options', { detail: payload.filters.year || [] })
      );
    }
    renderSummary(payload.summary);
    renderStudentGender(payload.student_gender ?? null);
    renderEnrollmentTrend(payload.enrollment_trend ?? [], payload.selected.semester);
    renderDemographics(payload.demographics);
    renderFinancialChart({
      metrics: payload.demographics,
      aidBreakdown: payload.financial_aid_breakdown || []
    });
    clearStatus();
  };

  const refreshAnalytics = async () => {
    if (requestController) requestController.abort();
    requestController = new AbortController();
    clearStatus();

    const filters = selectedFilters();
    const query = Object.keys(filters)
      .filter(key => filters[key] !== '')
      .map(key => `${encodeURIComponent(key)}=${encodeURIComponent(filters[key])}`)
      .join('&');
    const url = new URL(analyticsView.dataset.cesAnalyticsUrl, window.location.origin);
    url.search = query;

    try {
      const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal: requestController.signal
      });
      const payload = await response.json();

      if (!response.ok) {
        throw new Error(payload.message || 'CES analytics could not be loaded.');
      }

      renderAnalytics(payload);
    } catch (error) {
      if (error.name === 'AbortError') return;

      analyticsView.closest('[data-qams-dashboard]')?.dispatchEvent(
        new CustomEvent('qams:filtered-metric', { detail: { key: 'system-17', value: null } })
      );
      financialLoading.hidden = true;
      if (!studentGenderChart) studentGenderStatus.textContent = 'Student gender data is unavailable.';
      if (!enrollmentTrendChart) trendStatus.textContent = 'Enrollment history is unavailable.';
      setStatus(error.message || 'CES warehouse analytics could not be loaded.', 'danger');
    }
  };

  const renderOverviewChart = () => {
    if (overviewChart || overviewView.hidden || overviewMetrics.length === 0) return;

    const male = overviewMetrics.map(metric => metric.available ? Number(metric.male || 0) : 0);
    const female = overviewMetrics.map(metric => metric.available ? Number(metric.female || 0) : 0);
    const noBreakdown = overviewMetrics.map((metric, index) =>
      metric.available ? Math.max(0, Number(metric.total) - male[index] - female[index]) : 0
    );
    const series = [{ name: 'Male', data: male }, { name: 'Female', data: female }];
    const colors = ['#696cff', '#ff6f91'];
    if (noBreakdown.some(total => total > 0)) {
      series.push({ name: 'Without gender breakdown', data: noBreakdown });
      colors.push(window.config.colors.success);
    }

    overviewChart = new SystemDashboardChart(overviewChartElement, {
      chart: {
        type: 'bar',
        height: Math.max(280, overviewMetrics.length * 38 + 72),
        stacked: true,
        toolbar: { show: false },
        animations: {
          enabled: true,
          easing: 'easeinout',
          speed: 450,
          dynamicAnimation: { enabled: true, speed: 350 }
        },
        parentHeightOffset: 0
      },
      series,
      colors,
      plotOptions: {
        bar: {
          horizontal: true,
          barHeight: '55%',
          borderRadius: 3,
          borderRadiusApplication: 'end',
          dataLabels: {
            total: {
              enabled: true,
              offsetX: 8,
              formatter: total => numberFormat.format(total),
              style: { color: window.config.colors.headingColor, fontSize: '13px', fontWeight: 700 }
            }
          }
        }
      },
      dataLabels: { enabled: false },
      legend: { position: 'bottom', horizontalAlign: 'center', markers: { radius: 12 } },
      tooltip: { y: { formatter: value => `${numberFormat.format(value)} students` } },
      grid: {
        borderColor: window.config.colors.borderColor,
        strokeDashArray: 4,
        xaxis: { lines: { show: true } },
        padding: { left: 8, right: 52 }
      },
      xaxis: {
        categories: overviewMetrics.map(metric => metric.label),
        min: 0,
        tickAmount: 4,
        labels: { formatter: value => numberFormat.format(value), style: { colors: '#7a8699' } },
        axisBorder: { show: false },
        axisTicks: { show: false }
      },
      yaxis: { labels: { maxWidth: 190, style: { colors: '#566a7f' } } }
    });
    overviewChart.render();
  };

  selectors.forEach(select => {
    select.addEventListener('change', () => {
      if (select.dataset.cesFilter === 'campus') {
        analyticsView.querySelector('[data-ces-filter="college"]').value = '';
        analyticsView.querySelector('[data-ces-filter="program"]').value = '';
        analyticsView.querySelector('[data-ces-filter="year"]').value = '';
        analyticsView.querySelector('[data-ces-filter="semester"]').value = '';
      } else if (select.dataset.cesFilter === 'college') {
        analyticsView.querySelector('[data-ces-filter="program"]').value = '';
      } else if (select.dataset.cesFilter === 'year') {
        analyticsView.querySelector('[data-ces-filter="semester"]').value = '';
      }

      refreshAnalytics();
    });
  });

  if (analyticsView.dataset.dashboardPanel === 'true') {
    analyticsView.querySelector('[data-ces-filter="campus"]').value = analyticsView.dataset.dashboardCampus || '';
    analyticsView.querySelector('[data-ces-filter="year"]').value = analyticsView.dataset.dashboardYear || '';
    analyticsView.addEventListener('qams:dashboard-filters-changed', event => {
      const { campus = '', year = '' } = event.detail || {};
      analyticsView.querySelector('[data-ces-filter="campus"]').value = campus;
      analyticsView.querySelector('[data-ces-filter="year"]').value = year;
      analyticsView.querySelector('[data-ces-filter="college"]').value = '';
      analyticsView.querySelector('[data-ces-filter="program"]').value = '';
      analyticsView.querySelector('[data-ces-filter="semester"]').value = '';
      refreshAnalytics();
    });
  }

  refreshAnalytics();
}
