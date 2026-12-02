import { Modal } from 'bootstrap';
import { SystemDashboardChart } from './system-dashboard-chart.js';

export const initGadAnalytics = (root = document) => {
  const dashboard = root.matches?.('[data-gad-analytics]')
    ? root
    : root.querySelector('[data-gad-analytics]');
  if (!dashboard || dashboard.dataset.initialized === 'true') return;
  dashboard.dataset.initialized = 'true';
  const updateBrowserHistory = dashboard.dataset.dashboardPanel !== 'true';

  let proposalRequest;
  const loadProposalPage = async (url, { updateHistory = false, focusTable = false } = {}) => {
    proposalRequest?.abort();
    const request = new AbortController();
    proposalRequest = request;
    const current = dashboard.querySelector('#gad-proposals');
    current.setAttribute('aria-busy', 'true');

    try {
      const response = await fetch(url, { signal: request.signal });
      if (!response.ok || response.redirected) throw new Error('Proposal page unavailable');

      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (request.signal.aborted) return;
      const next = page.querySelector('#gad-proposals');
      if (!next) throw new Error('Proposal table unavailable');

      const scrollRegion = current.querySelector('.table-responsive');
      const rows = next.querySelector('tbody');
      const pagination = current.querySelector('.card-footer');
      const nextPagination = next.querySelector('.card-footer');
      rows.classList.add('qams-gad-proposal-page-enter');
      current.querySelector('tbody').replaceWith(rows);
      pagination.replaceChildren(...nextPagination.childNodes);
      pagination.hidden = nextPagination.hidden;
      for (const link of dashboard.querySelectorAll('#gad-accomplishments .card-footer a.page-link')) {
        const href = new URL(link.href);
        if (url.searchParams.has('proposal_page')) {
          href.searchParams.set('proposal_page', url.searchParams.get('proposal_page'));
        } else {
          href.searchParams.delete('proposal_page');
        }
        link.href = href.href;
      }
      if (updateHistory && updateBrowserHistory && url.href !== location.href) history.pushState(null, '', url);
      if (focusTable) scrollRegion.focus({ preventScroll: true });
    } catch {
      if (!request.signal.aborted) {
        if (updateHistory && updateBrowserHistory) location.assign(url);
        else location.reload();
      }
    } finally {
      if (!request.signal.aborted) current.removeAttribute('aria-busy');
    }
  };

  dashboard.addEventListener('click', event => {
    const link = event.target.closest('#gad-proposals .card-footer a.page-link');
    if (!link || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

    event.preventDefault();
    loadProposalPage(new URL(link.href), { updateHistory: updateBrowserHistory, focusTable: event.detail === 0 });
  });

  if (updateBrowserHistory) {
    window.addEventListener('popstate', () => loadProposalPage(new URL(location.href)));
  }

  dashboard.querySelector('#gad-proposal-status')?.addEventListener('change', event => {
    if (updateBrowserHistory) {
      sessionStorage.setItem('gad.proposals.scroll', String(window.scrollY));
    }
    event.currentTarget.form?.requestSubmit();
  });

  if (updateBrowserHistory) {
    const savedScroll = sessionStorage.getItem('gad.proposals.scroll');
    if (savedScroll !== null) {
      sessionStorage.removeItem('gad.proposals.scroll');
      requestAnimationFrame(() => window.scrollTo({ top: Number(savedScroll) || 0, behavior: 'instant' }));
    }
  }

  const preview = dashboard.querySelector('#gad-pdf-preview');
  const picker = dashboard.querySelector('#gad-document-picker');
  const metadataModal = document.createElement('div');
  metadataModal.className = 'modal fade qams-qf-details-modal';
  metadataModal.tabIndex = -1;
  metadataModal.setAttribute('role', 'dialog');
  metadataModal.setAttribute('aria-labelledby', 'gad-pdf-metadata-title');
  metadataModal.setAttribute('aria-hidden', 'true');
  metadataModal.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="gad-pdf-metadata-title">Document details</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close document details"></button></div><div class="modal-body qams-quality-file-metadata p-3" data-gad-metadata-list></div></div></div>';
  metadataModal.querySelector('.modal-dialog')?.classList.remove('modal-dialog-centered', 'modal-dialog-scrollable');
  // Keep the dialog and Bootstrap's backdrop in the same stacking context.
  preview.classList.add('qams-qf-google-modal');
  preview.querySelector('.modal-dialog')?.classList.remove('modal-dialog-centered', 'modal-dialog-scrollable');
  document.body.append(picker, preview, metadataModal);
  const pickerModal = Modal.getOrCreateInstance(picker);
  const previewModal = Modal.getOrCreateInstance(preview, { backdrop: false, keyboard: false });
  const metadataModalInstance = Modal.getOrCreateInstance(metadataModal, { backdrop: false, focus: false, keyboard: false });
  const metadataTitle = metadataModal.querySelector('.modal-title');
  const metadataList = metadataModal.querySelector('[data-gad-metadata-list]');
  const previewTitle = preview.querySelector('.modal-title');
  const previewFrame = preview.querySelector('iframe');
  const drivePanel = preview.querySelector('[data-gad-drive-panel]');
  const driveStatus = preview.querySelector('[data-gad-drive-status]');
  const driveAuthorize = preview.querySelector('[data-gad-drive-authorize]');
  const documentButtons = [...picker.querySelectorAll('[data-gad-document]')];
  const driveScope = 'https://www.googleapis.com/auth/drive.readonly';
  const universityDomain = 'southernleytestateu.edu.ph';
  const driveStorageKey = 'qams.gad.drive';
  const driveSession = preview.dataset.driveSession;
  const readDriveToken = () => {
    try {
      const stored = JSON.parse(sessionStorage.getItem(driveStorageKey));
      if (stored?.session === driveSession && typeof stored.value === 'string' && stored.expiresAt > Date.now()) {
        return stored;
      }
      sessionStorage.removeItem(driveStorageKey);
    } catch {
      // The preview can still reuse authorization in memory if tab storage is unavailable.
    }
    return null;
  };
  const rowSelector = 'tr[data-gad-documents], tr[data-gad-pdf]';
  let triggeringRow = null;
  let selectedDocument = null;
  let driveFile = null;
  let driveSdk = null;
  let driveToken = readDriveToken();
  let previewRequest = null;
  let objectUrl = null;
  let syncingModalClose = false;
  let sharedBackdrop = null;

  const showPreviewPair = () => {
    if (!sharedBackdrop) {
      sharedBackdrop = document.createElement('div');
      sharedBackdrop.className = 'modal-backdrop fade show qams-qf-shared-backdrop';
      sharedBackdrop.addEventListener('click', () => previewModal.hide());
      document.body.append(sharedBackdrop);
    }
    previewModal.show(triggeringRow);
    metadataModalInstance.show(triggeringRow);
  };

  const showMetadata = (row, documentName) => {
    const data = row.dataset;
    const proposal = row.hasAttribute('data-gad-documents');
    metadataTitle.textContent = `${data.gadMetaKind || 'Document'} details`;
    const fields = proposal
      ? [
          ['Document', documentName],
          ['GAD reference', data.gadReference],
          ['Proposal title', data.gadMetaTitle],
          ['Proposed date', data.gadMetaProposedOn],
          ['Budget', data.gadMetaBudget],
          ['GAD attribution', data.gadMetaAttribution],
          ['Department', data.gadMetaDepartment],
          ['Beneficiaries', data.gadMetaBeneficiaries],
          ['Status', data.gadMetaStatus]
        ]
      : [
          ['Document', documentName],
          ['GAD reference', data.gadMetaReference],
          ['Proposal title', data.gadMetaTitle],
          ['Actual end date', data.gadMetaEndedOn],
          ['Participants', data.gadMetaParticipants],
          ['Actual budget use', data.gadMetaActualBudget],
          ['GAD attribution', data.gadMetaAttribution],
          ['Review status', data.gadMetaStatus]
        ];
    const details = document.createElement('dl');
    details.className = 'mb-0';
    for (const [label, value] of fields) {
      const term = document.createElement('dt');
      term.className = 'small text-body-secondary';
      term.textContent = label;
      const description = document.createElement('dd');
      description.className = 'text-break mb-3';
      description.textContent = value || '—';
      details.append(term, description);
    }
    metadataList.replaceChildren(details);
  };

  const saveDriveToken = token => {
    driveToken = token;
    try {
      if (token) sessionStorage.setItem(driveStorageKey, JSON.stringify(token));
      else sessionStorage.removeItem(driveStorageKey);
    } catch {
      // Keep using the in-memory token when browser storage is unavailable.
    }
  };

  const showFrame = src => {
    previewFrame.src = src;
    previewFrame.hidden = false;
    drivePanel.hidden = true;
  };

  const loadDriveSdk = () => {
    if (window.google?.accounts?.oauth2) return Promise.resolve(window.google.accounts.oauth2);
    driveSdk ??= new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = 'https://accounts.google.com/gsi/client';
      script.onload = () => resolve(window.google.accounts.oauth2);
      script.onerror = () => {
        script.remove();
        reject(new Error('Google sign-in could not load.'));
      };
      document.head.append(script);
    }).catch(error => {
      driveSdk = null;
      throw error;
    });
    return driveSdk;
  };

  const offerDriveAuthorization = async file => {
    try {
      await loadDriveSdk();
      if (driveFile !== file) return;
      driveAuthorize.disabled = false;
      driveAuthorize.classList.remove('d-none');
    } catch (error) {
      if (driveFile === file) driveStatus.textContent = error.message;
    }
  };

  const fetchDrivePdf = async (file, token) => {
    const request = new AbortController();
    previewRequest = request;
    driveAuthorize.disabled = true;
    driveAuthorize.classList.add('d-none');
    driveStatus.textContent = 'Loading PDF…';
    try {
      const headers = { Authorization: `Bearer ${token}` };
      if (file.resourceKey) headers['X-Goog-Drive-Resource-Keys'] = `${file.id}/${file.resourceKey}`;
      const endpoint = `https://www.googleapis.com/drive/v3/files/${file.id}?supportsAllDrives=true`;
      const options = { headers, signal: request.signal };
      const response = await fetch(`${endpoint}&alt=media`, options);
      if (!response.ok) {
        const body = await response.json().catch(() => null);
        const reasons = [
          ...(body?.error?.errors ?? []).map(error => error.reason),
          ...(body?.error?.details ?? []).map(detail => detail.reason)
        ];

        if (reasons.some(reason => ['accessNotConfigured', 'SERVICE_DISABLED'].includes(reason))) {
          throw new Error('The Google Drive API is disabled for QAMS. Ask your QAMS administrator to enable it in the Google Cloud project for the QAMS OAuth client.');
        }
        if (reasons.includes('domainPolicy')) {
          throw new Error('Your Google Workspace policy blocks QAMS from accessing Drive. Ask your Workspace administrator to review QAMS app access.');
        }
        if (response.status === 401) {
          if (driveToken?.value === token) saveDriveToken(null);
          if (!request.signal.aborted) offerDriveAuthorization(file);
          throw new Error('Google Drive authorization expired or lacks the required access. Authorize Drive again.');
        }
        if (response.status === 404) {
          throw new Error(`Google Drive could not find this PDF for the selected account. Try your @${universityDomain} account or ask the file owner to verify the stored link and sharing settings.`);
        }
        if (response.status === 403) {
          const metadata = await fetch(`${endpoint}&fields=capabilities(canDownload)`, options);
          if (metadata.ok && (await metadata.json()).capabilities?.canDownload === false) {
            throw new Error('Your account can view the file in Drive, but downloading is disabled. Ask the file owner to allow downloads for viewers so QAMS can preview the PDF.');
          }
          throw new Error(`Google Drive denied the PDF request (403). Confirm the selected @${universityDomain} account can open the file and ask your administrator to check QAMS Drive API access if it can.`);
        }
        throw new Error(`Google Drive could not provide the PDF (HTTP ${response.status}). Try again or report this code to your QAMS administrator.`);
      }
      const pdf = await response.blob();
      if (pdf.type !== 'application/pdf') throw new Error('Google Drive did not return a PDF.');
      if (request.signal.aborted) return;
      objectUrl = URL.createObjectURL(pdf);
      showFrame(objectUrl);
    } catch (error) {
      if (!request.signal.aborted) driveStatus.textContent = error.message;
    }
  };

  const openPdf = ({ url, title }) => {
    const source = new URL(url);
    const fileMatch = source.origin === 'https://drive.google.com'
      && source.pathname.match(/^\/file\/d\/([\w-]+)(?:\/(?:view|preview))?\/?$/);
    previewTitle.textContent = title;
    previewFrame.title = title;
    showMetadata(triggeringRow, title);
    if (fileMatch) {
      const file = { id: fileMatch[1], resourceKey: source.searchParams.get('resourcekey') };
      driveFile = file;
      drivePanel.hidden = false;
      driveAuthorize.disabled = true;
      driveAuthorize.classList.add('d-none');
      if (!preview.dataset.googleClientId) {
        driveStatus.textContent = 'Google Drive preview requires a configured Google OAuth client.';
      } else if (driveToken?.expiresAt > Date.now()) {
        fetchDrivePdf(file, driveToken.value);
      } else {
        driveStatus.textContent = `Authorize Google Drive with your @${universityDomain} account.`;
        offerDriveAuthorization(file);
      }
    } else {
      showFrame(source.href);
    }
    showPreviewPair();
  };

  driveAuthorize.addEventListener('click', () => {
    const file = driveFile;
    const oauth = window.google?.accounts?.oauth2;
    if (!file || !oauth) return;
    driveAuthorize.disabled = true;
    const authorizationFailed = () => {
      if (driveFile !== file) return;
      driveStatus.textContent = 'Google Drive authorization did not complete. Try again.';
      driveAuthorize.disabled = false;
    };
    oauth.initTokenClient({
      client_id: preview.dataset.googleClientId,
      scope: driveScope,
      hd: universityDomain,
      login_hint: preview.dataset.googleLoginHint || undefined,
      include_granted_scopes: false,
      callback: response => {
        if (!response.access_token || !oauth.hasGrantedAllScopes(response, driveScope)) {
          authorizationFailed();
          return;
        }
        saveDriveToken({
          session: driveSession,
          value: response.access_token,
          expiresAt: Date.now() + Number(response.expires_in) * 1000 - 30_000
        });
        if (driveFile === file) fetchDrivePdf(file, driveToken.value);
      },
      error_callback: authorizationFailed
    }).requestAccessToken({ prompt: '' });
  });

  const openRow = row => {
    triggeringRow = row;
    if (row.hasAttribute('data-gad-documents')) {
      picker.querySelector('.modal-title').textContent = `Proposal documents · ${row.dataset.gadReference}`;
      for (const button of documentButtons) {
        button.classList.toggle('d-none', !row.dataset[button.dataset.gadDocument]);
      }
      pickerModal.show();
    } else {
      openPdf({ url: row.dataset.gadPdf, title: row.dataset.gadPdfTitle });
    }
  };

  for (const button of documentButtons) {
    button.addEventListener('click', () => {
      selectedDocument = {
        url: triggeringRow.dataset[button.dataset.gadDocument],
        title: `${button.textContent.trim()} · ${triggeringRow.dataset.gadReference}`
      };
      pickerModal.hide();
    });
  }
  picker.addEventListener('shown.bs.modal', () => documentButtons.find(button => !button.classList.contains('d-none'))?.focus());
  picker.addEventListener('hidden.bs.modal', () => {
    if (selectedDocument) {
      const document = selectedDocument;
      selectedDocument = null;
      openPdf(document);
    } else {
      triggeringRow?.focus();
      triggeringRow = null;
    }
  });

  dashboard.addEventListener('click', event => {
    const row = event.target.closest(rowSelector);
    if (row) openRow(row);
  });
  dashboard.addEventListener('keydown', event => {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    if (!event.target.matches(rowSelector)) return;
    event.preventDefault();
    if (!event.repeat) openRow(event.target);
  });
  preview.addEventListener('shown.bs.modal', () => preview.querySelector('.btn-close').focus());
  metadataModal.addEventListener('shown.bs.modal', () => metadataModal.querySelector('.btn-close').focus());
  metadataModal.addEventListener('hidden.bs.modal', () => {
    if (!syncingModalClose && preview.classList.contains('show')) {
      syncingModalClose = true;
      previewModal.hide();
      syncingModalClose = false;
    }
  });
  preview.addEventListener('hidden.bs.modal', () => {
    if (metadataModal.classList.contains('show')) {
      syncingModalClose = true;
      metadataModalInstance.hide();
      syncingModalClose = false;
    }
    sharedBackdrop?.remove();
    sharedBackdrop = null;
    previewRequest?.abort();
    previewRequest = null;
    driveFile = null;
    previewFrame.removeAttribute('src');
    previewFrame.hidden = true;
    drivePanel.hidden = true;
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = null;
    if (triggeringRow?.hasAttribute('data-gad-documents')) {
      pickerModal.show();
    } else {
      triggeringRow?.focus();
      triggeringRow = null;
    }
  });

  const filters = dashboard.querySelector('[data-gad-filters]');
  const campus = filters.elements.namedItem('campus');
  const department = filters.elements.namedItem('department');
  filters.addEventListener('change', event => {
    if (!(event.target instanceof HTMLSelectElement)) return;
    if (event.target === campus) {
      department.value = '';
      department.disabled = true;
    }
    filters.requestSubmit();
  });

  const { months, monthCounts, campuses, campusCounts } = JSON.parse(dashboard.dataset.chartData);
  const styles = getComputedStyle(dashboard);
  const color = name => styles.getPropertyValue(name).trim();
  const colors = {
    submitted: color('--bs-primary'),
    approved: color('--bs-indigo'),
    ongoing: color('--qams-sky-blue'),
    overdue: color('--bs-danger'),
    completed: color('--qams-forest-green')
  };
  const number = new Intl.NumberFormat();
  const axisCount = new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 });
  const renderChart = (container, labels, buckets, statuses, horizontal = false) => {
    const maxCount = Math.max(0, ...buckets.flatMap(bucket => statuses.map(status => bucket[status])));
    const minimumBarValue = horizontal ? 0 : maxCount * 0.06;
    const actualCount = (value, { seriesIndex, dataPointIndex } = {}) =>
      buckets[dataPointIndex]?.[statuses[seriesIndex]] ?? value;

    const chart = new SystemDashboardChart(container, {
      chart: {
        type: 'bar',
        height: horizontal ? Math.max(340, labels.length * 104) : 360,
        fontFamily: styles.fontFamily,
        foreColor: color('--bs-body-color'),
        toolbar: { show: false },
        parentHeightOffset: 0
      },
      colors: statuses.map(status => colors[status]),
      series: statuses.map(status => ({
        name: status.charAt(0).toUpperCase() + status.slice(1),
        data: buckets.map(bucket => {
          const count = bucket[status];
          return count > 0 ? Math.max(count, minimumBarValue) : 0;
        })
      })),
      plotOptions: {
        bar: {
          horizontal,
          borderRadius: 2,
          ...(horizontal ? { barHeight: '94%' } : { columnWidth: `${statuses.length * 32}%` }),
          dataLabels: { position: 'top' }
        }
      },
      stroke: {
        show: !horizontal,
        width: 1,
        colors: [color('--bs-paper-bg')]
      },
      xaxis: {
        categories: labels,
        ...(!horizontal && { tickPlacement: 'between' })
      },
      ...(!horizontal && {
        yaxis: {
          min: 0,
          ...(maxCount < 4 && { max: Math.max(1, maxCount), tickAmount: Math.max(1, maxCount) }),
          labels: { formatter: value => axisCount.format(value) }
        }
      }),
      dataLabels: {
        enabled: true,
        ...(horizontal ? { textAnchor: 'start', offsetX: 8 } : { offsetY: -18 }),
        formatter: (value, point) => {
          const count = actualCount(value, point);
          return count > 0 ? number.format(count) : '';
        },
        style: { colors: [color('--bs-heading-color')], fontSize: '11px', fontWeight: 700 },
        background: { enabled: false }
      },
      tooltip: { y: { formatter: (value, point) => number.format(actualCount(value, point)) } },
      legend: { position: 'bottom' },
      grid: {
        borderColor: color('--bs-border-color'),
        xaxis: { lines: { show: true } },
        padding: horizontal ? { right: 48 } : { top: 20 }
      }
    });
    chart.render();
  };

  dashboard.querySelectorAll('[data-gad-monthly-chart]').forEach(plot => {
    renderChart(plot, months, monthCounts, plot.dataset.gadMonthlyChart.split(' '));
  });
  renderChart(dashboard.querySelector('[data-gad-campus-chart]'), campuses, campusCounts, Object.keys(colors), true);
};

initGadAnalytics();
