import '../css/custom/quality-form-editor.css';
import './ajax-table-pagination.js';
import { Modal } from 'bootstrap';
import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';
import { preparePreviewBoxes, renderPreviewBoxes } from './custom/quality-form-preview-boxes';
import '../css/custom/quality-form-footer.css';
import footerStyles from '../css/custom/quality-form-footer.css?raw';
import '@fontsource/poppins/latin-400.css';
import '@fontsource/poppins/latin-400-italic.css';
import '@fontsource/poppins/latin-700.css';
import '@fontsource/poppins/latin-700-italic.css';
import poppinsRegular from '@fontsource/poppins/files/poppins-latin-400-normal.woff2?inline';
import poppinsItalic from '@fontsource/poppins/files/poppins-latin-400-italic.woff2?inline';
import poppinsBold from '@fontsource/poppins/files/poppins-latin-700-normal.woff2?inline';
import poppinsBoldItalic from '@fontsource/poppins/files/poppins-latin-700-italic.woff2?inline';

const scheduledBanners = new WeakSet();
const dismissBanners = root => {
  for (const banner of root.querySelectorAll('[data-dismiss-banner]')) {
    if (scheduledBanners.has(banner)) continue;
    scheduledBanners.add(banner);
    setTimeout(() => banner.remove(), banner.classList.contains('alert-success') ? 5000 : 10000);
  }
};
dismissBanners(document);

const downloadRequestModal = document.querySelector('#quality-form-download-request');
downloadRequestModal?.addEventListener('show.bs.modal', event => {
  const trigger = event.relatedTarget;
  if (!(trigger instanceof HTMLElement)) return;
  downloadRequestModal.querySelector('[data-request-document-id-field]').value = trigger.dataset.requestDocumentId || '';
  downloadRequestModal.querySelector('[data-request-document-name-field]').textContent = trigger.dataset.requestDocumentName || '';
});
downloadRequestModal?.querySelector('form').addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.currentTarget;
  const submitButton = form.querySelector('[type="submit"]');
  if (submitButton.disabled) return;
  submitButton.disabled = true;

  const formData = new FormData(form);
  const filename = form.querySelector('[data-request-document-name-field]').textContent.trim();
  const modal = Modal.getOrCreateInstance(downloadRequestModal);
  const hidden = new Promise(resolve => {
    downloadRequestModal.addEventListener('hidden.bs.modal', resolve, { once: true });
  });
  modal.hide();
  await hidden;

  const confirmation = await Swal.fire({
    icon: 'question',
    title: 'Send this download request?',
    text: `Confirm that “${filename}” is the file you want to download.`,
    showCancelButton: true,
    confirmButtonText: 'Send request',
    cancelButtonText: 'Go back',
    returnFocus: false,
  });

  if (confirmation.isConfirmed) {
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: formData,
      });
      const result = await response.json().catch(() => null);
      if (!response.ok || response.redirected || !result?.message) {
        const message = response.status === 422
          ? Object.values(result?.errors ?? {}).flat()[0]
          : [403, 409].includes(response.status) ? result?.message : null;
        throw new Error(message || 'The request could not be sent. Please try again.');
      }

      await Swal.fire({ icon: 'success', title: 'Request sent', text: result.message, returnFocus: false });
      window.location.reload();
      return;
    } catch (error) {
      await Swal.fire({
        icon: 'error',
        title: 'Request failed',
        text: error instanceof TypeError ? 'Could not reach the server. Please try again.' : error.message,
        returnFocus: false,
      });
    }
  }

  submitButton.disabled = false;
  modal.show();
});
if (downloadRequestModal?.hasAttribute('data-reopen')) {
  const documentId = downloadRequestModal.querySelector('[data-request-document-id-field]').value;
  const documentRow = [...document.querySelectorAll('[data-preview-document-id]')]
    .find(row => row.dataset.previewDocumentId === documentId);
  downloadRequestModal.querySelector('[data-request-document-name-field]').textContent = documentRow?.dataset.previewName || 'Selected form';
  Modal.getOrCreateInstance(downloadRequestModal).show();
}

document.querySelectorAll('#quality-forms-office-filter, #quality-forms-status-filter').forEach(filter => {
  filter.addEventListener('change', () => filter.form.requestSubmit());
});

const search = document.querySelector('#quality-forms-search');
const results = document.querySelector('#quality-forms-results');
const feedback = document.querySelector('#quality-forms-search-feedback');
const wordDownloadFeedback = document.querySelector('#quality-forms-word-download-feedback');
const updateDownloadCountDisplay = row => {
  if (!row) return;
  const fileCount = (Number.parseInt(row.dataset.previewDownloads || '0', 10) || 0) + 1;
  row.dataset.previewDownloads = String(fileCount);

  const total = document.querySelector('[data-quality-forms-download-count]');
  if (total) {
    const currentTotal = Number.parseInt(total.textContent.replace(/\D/g, ''), 10) || 0;
    total.textContent = new Intl.NumberFormat().format(currentTotal + 1);
  }
};

if (results) {
  results.addEventListener('click', event => {
    const link = event.target.closest('[data-form-download]');
    if (!link) return;
    updateDownloadCountDisplay(link.closest('[data-form-preview-row]'));
  });
}

if (results && wordDownloadFeedback) {
  let exporting = false;
  results.addEventListener('click', async event => {
    const button = event.target.closest('[data-form-download-word]');
    if (!button) return;
    event.preventDefault();
    if (exporting) return;
    const row = button.closest('[data-form-preview-row]');
    exporting = true;
    wordDownloadFeedback.hidden = false;
    wordDownloadFeedback.textContent = 'Preparing Word download…';

    try {
      const response = await fetch(button.href, { headers: { Accept: 'application/json' } });
      if (!response.ok || response.redirected) {
        const error = await response.json().catch(() => null);
        throw new Error(error?.message || 'The PDF could not be converted to Word.');
      }
      const downloadUrl = URL.createObjectURL(await response.blob());
      const link = document.createElement('a');
      link.href = downloadUrl;
      link.download = row.dataset.previewName.replace(/\.pdf$/i, '.docx');
      link.click();
      updateDownloadCountDisplay(row);
      setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000);
      wordDownloadFeedback.hidden = true;
    } catch (error) {
      wordDownloadFeedback.textContent = error.message || 'The PDF could not be converted to Word.';
    } finally {
      exporting = false;
    }
  });
}

if (search && results && feedback) {
  let timer;
  let pendingSearch;

  const updateResults = async () => {
    const request = new AbortController();
    pendingSearch = request;
    const url = new URL(search.form.action);
    url.search = new URLSearchParams(new FormData(search.form));
    results.setAttribute('aria-busy', 'true');
    feedback.hidden = true;

    try {
      const response = await fetch(url, { signal: request.signal });
      if (!response.ok || response.redirected) throw new Error('Search unavailable');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const updated = page.querySelector('#quality-forms-results');
      if (!updated) throw new Error('Search results missing');
      if (request.signal.aborted) return;

      results.replaceChildren(...updated.childNodes);
      window.history.replaceState(window.history.state, '', url);
    } catch {
      if (request.signal.aborted) return;
      feedback.textContent = 'Search results could not be updated. Press Enter to retry.';
      feedback.hidden = false;
    } finally {
      if (pendingSearch === request) results.removeAttribute('aria-busy');
    }
  };

  search.addEventListener('input', event => {
    clearTimeout(timer);
    pendingSearch?.abort();
    if (!event.isComposing) timer = setTimeout(updateResults, 250);
  });
}

const positionBrandingDrawings = (sections, alignDocumentFooter = false) => {
  for (const section of sections) {
    const tables = new Set();
    for (const drawing of section.querySelectorAll('div')) {
      if (alignDocumentFooter && !drawing.closest('.qams-footer-code-row')) continue;
      const image = drawing.firstElementChild;
      if (image?.tagName !== 'IMG') continue;
      const { width, height } = image.style;
      if (!width || !height) continue;
      const widthValue = Number.parseFloat(width);
      const heightValue = Number.parseFloat(height);
      // A moved logo leaves a transparent image in its original slot.
      // Use the Word drawing's proportions instead of the spacer's intrinsic size.
      if (widthValue > 0 && heightValue > 0) {
        image.style.aspectRatio = `${widthValue} / ${heightValue}`;
      }
      if (drawing.style.width !== '0px' || drawing.style.height !== '0px') continue;
      const table = drawing.closest('table');
      if (table && section.tagName === 'HEADER') continue;

      // The DOCX renderer gives wrap-none drawings a zero-sized box.
      const left = drawing.style.left || '0px';
      const top = `max(0px, ${drawing.style.top || '0px'})`;
      drawing.style.width = width;
      drawing.style.height = 'auto';
      drawing.style.maxWidth = '100%';
      drawing.style.verticalAlign = 'top';
      image.style.display = 'block';
      image.style.maxWidth = '100%';
      image.style.height = 'auto';

      if (table) {
        drawing.style.position = 'static';
        drawing.style.marginTop = drawing.closest('.qams-footer-code-row') ? '0' : top;
        if (alignDocumentFooter) drawing.style.marginInline = 'auto';
        tables.add(table);
      } else {
        const paragraph = drawing.closest('p');
        const points = length => Number.parseFloat(length) * (length.endsWith('px') ? 0.75 : 1);
        const x = clamp(points(left) / Math.max(1, 468 - points(width)) * 100);
        const y = clamp(points(drawing.style.top || '0px') / Math.max(1, 100.8 - points(height)) * 100);
        section.style.position = 'relative';
        section.append(drawing);
        // Discard the empty anchor paragraph so the overlay does not add a line.
        if (paragraph?.parentElement === section && !paragraph.textContent.trim() && !paragraph.querySelector('img')) paragraph.remove();
        drawing.style.position = 'absolute';
        drawing.style.width = `min(${width}, 100%)`;
        drawing.style.height = `min(${height}, 100%)`;
        drawing.style.left = `${x}%`;
        drawing.style.top = `${y}%`;
        drawing.style.transform = `translate(-${x}%, -${y}%)`;
        image.style.width = '100%';
        image.style.height = '100%';
        image.style.objectFit = 'contain';
      }
    }

    for (const table of tables) {
      table.style.maxWidth = '100%';
      const columns = [...table.querySelectorAll(':scope > colgroup > col')];
      const widths = columns.map(column => Number.parseFloat(column.style.width));
      if (columns.length && widths.every(width => width > 0)) {
        const total = widths.reduce((sum, width) => sum + width, 0);
        table.style.tableLayout = 'fixed';
        columns.forEach((column, index) => { column.style.width = `${widths[index] / total * 100}%`; });
      }
    }
  }
};

const normalizeInlineDrawings = row => {
  for (const drawing of row?.querySelectorAll(':scope > td > p div') ?? []) {
    if (!drawing.firstElementChild?.matches('img')) continue;
    // A block inside a paragraph makes the browser split it into extra lines.
    const inline = drawing.ownerDocument.createElement('span');
    for (const { name, value } of drawing.attributes) inline.setAttribute(name, value);
    inline.style.verticalAlign = 'bottom';
    inline.append(...drawing.childNodes);
    drawing.replaceWith(inline);
  }
};

const addUploadedImagesMissingFromPreview = async (rendered, form) => {
  if (!form) return;
  for (const editor of form.querySelectorAll('[data-quality-image-editor]')) {
    const part = editor.dataset.qualityImageEditor;
    const file = editor.querySelector('[data-image-input]')?.files?.[0];
    const removed = editor.querySelector('[data-image-removed]')?.value === '1';
    if (!['header', 'footer'].includes(part)) continue;
    const dataUrl = file
      ? await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(file);
      })
      : editor.dataset.previewImage;
    if (!dataUrl) continue;
    const imageData = String(dataUrl).split(',')[1];
    const matches = [...rendered.querySelectorAll('img')].filter(image => image.src.includes(imageData));
    if (removed) {
      matches.forEach(image => image.remove());
      continue;
    }
    const section = rendered.querySelector(`section.qams-docx > ${part}`);
    if (!section) continue;
    let image = matches[0];
    const bitmap = await createImageBitmap(file ?? await (await fetch(dataUrl)).blob());
    const x = Number(editor.querySelector('[data-image-x]')?.value ?? 50);
    const y = Number(editor.querySelector('[data-image-y]')?.value ?? 0);
    const scale = Number(editor.querySelector('[data-image-scale]')?.value ?? 100) / 100;
    const aspect = bitmap.width / bitmap.height;
    const width = Math.min(1.65, 0.65 * aspect) * 96 * scale;
    image ??= rendered.createElement('img');
    image.src = dataUrl;
    image.alt = 'Uploaded image';
    image.classList.add('qams-uploaded-branding-preview');
    image.style.cssText = `position:absolute;z-index:10;width:${width}px;height:${width / aspect}px;max-width:none;object-fit:contain;left:${x}%;top:${y}%;transform:translate(-${x}%,-${y}%);`;
    section.style.position = 'relative';
    section.append(image);
    bitmap.close();
  }
};

const wordPreview = async (blob, { fitWidth = false, branding = false, honorTypography = false, title = '', form = null } = {}) => {
  const { renderAsync } = await import('docx-preview');
  const rendered = document.implementation.createHTMLDocument();
  const { data, boxes } = await preparePreviewBoxes(blob, { deduplicatePageBreaks: true });
  await renderAsync(data, rendered.body, rendered.head, {
    className: 'qams-docx',
    useBase64URL: true,
    renderHeaders: true,
    renderFooters: true,
    renderAltChunks: false,
    ignoreLastRenderedPageBreak: false
  });
  renderPreviewBoxes(rendered, boxes);
  try {
    await addUploadedImagesMissingFromPreview(rendered, form);
  } catch {
    // The DOCX preview remains usable if the browser cannot decode a local upload.
  }

  const footers = [...rendered.querySelectorAll('section.qams-docx > footer')];
  footers.forEach(alignFooter);
  if (branding) {
    positionBrandingDrawings(rendered.querySelectorAll('section.qams-docx > :is(header, footer)'));
  } else {
    positionBrandingDrawings(footers.filter(footer => footer.querySelector('.qams-footer-code-row')), true);
  }
  for (const footer of footers) {
    for (const row of footer.querySelectorAll('.qams-footer-code-row')) normalizeInlineDrawings(row);
  }
  if (fitWidth) {
    for (const element of rendered.querySelectorAll('section.qams-docx [style]')) {
      if (/Cambria Math|Segoe UI Symbol|\bSymbol\b|Wingdings|Webdings|Marlett/i.test(element.style.fontFamily)) {
        element.classList.add('qams-special-font');
      }
    }
  }
  for (const paragraph of branding ? rendered.querySelectorAll('section.qams-docx > header p') : []) {
    if (/^\s*Excellence\s*\|\s*Service\s*\|/i.test(paragraph.textContent)) {
      paragraph.classList.add('quality-form-motto');
      normalizeInlineDrawings(paragraph.closest('tr')?.previousElementSibling);
    }
  }
  for (const link of rendered.querySelectorAll('a[href]')) {
    link.removeAttribute('href');
  }
  const policy = rendered.createElement('meta');
  policy.httpEquiv = 'Content-Security-Policy';
  policy.content = "default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";
  rendered.head.prepend(policy);
  rendered.title = title;
  const style = rendered.createElement('style');
  const paper = rendered.querySelector('section.qams-docx');
  const dimensions = [paper?.style.width, paper?.style.minHeight];
  const printSize = dimensions.every(value => /^\d+(?:\.\d+)?(?:pt|px|in|cm|mm)$/.test(value)) ? dimensions.join(' ') : '';
  const pageWidths = [...rendered.querySelectorAll('section.qams-docx')].map(page => {
    const width = page.style.width.match(/^([\d.]+)(px|pt|in|cm|mm)$/);
    return width ? Number(width[1]) * { px: 1, pt: 4 / 3, in: 96, cm: 96 / 2.54, mm: 96 / 25.4 }[width[2]] : 0;
  });
  const widestPage = Math.max(0, ...pageWidths);
  style.textContent = `
    @font-face { font-family: Poppins; font-weight: 400; src: url("${poppinsRegular}") format("woff2"); }
    @font-face { font-family: Poppins; font-weight: 400; font-style: italic; src: url("${poppinsItalic}") format("woff2"); }
    @font-face { font-family: Poppins; font-weight: 700; src: url("${poppinsBold}") format("woff2"); }
    @font-face { font-family: Poppins; font-weight: 700; font-style: italic; src: url("${poppinsBoldItalic}") format("woff2"); }
    body { margin:0; background:#edf0f4; }
    .qams-docx-wrapper { align-items:safe center; min-height:100vh; }
    .qams-docx > header { container-type:inline-size; }
    ${honorTypography ? '' : `.qams-docx > :is(header, footer),
    .qams-docx > :is(header, footer) :is(p, span, td):not(math *, .qams-special-font, .qams-special-font *) {
      font-family: Poppins, sans-serif !important;
    }
    .quality-form-motto,.quality-form-motto span { font-size:min(10pt,1.55cqw)!important; white-space:nowrap!important; }`}
    ${footerStyles}
    ${fitWidth && widestPage > 0 ? `
      .qams-docx-wrapper { padding: 12px 8px; }
      section.qams-docx { zoom: min(1, calc((100vw - 32px) / ${widestPage}px)); }
    ` : ''}
    @media print {
      @page { margin: 0; ${printSize ? `size: ${printSize};` : ''} }
      .qams-docx-wrapper { display: block; background: white; padding: 0; min-height: 0; }
      .qams-docx-wrapper > section.qams-docx { margin: 0; box-shadow: none; zoom: 1; }
      .qams-docx-wrapper > section.qams-docx:not(:last-child) { break-after: page; }
    }
  `;
  rendered.head.append(style);

  const frame = document.createElement('iframe');
  frame.title = 'Full Word form preview';
  frame.className = 'quality-form-word-preview';
  frame.setAttribute('sandbox', fitWidth ? 'allow-same-origin allow-modals' : '');
  frame.srcdoc = '<!doctype html>' + rendered.documentElement.outerHTML;
  return frame;
};

const alignFooter = footer => {
  for (const row of footer.querySelectorAll('tr')) {
    if (row.cells.length !== 3) continue;
    const [details, firstLogo, secondLogo] = row.cells;
    const blankDetails = !details.textContent.trim() && !details.querySelector('img')
      && firstLogo.querySelector('img') && secondLogo.querySelector('img');
    if (!blankDetails && !/\bDoc\.?\s*Code\b/i.test(details.textContent)) continue;
    row.classList.add('qams-footer-code-row');
    row.closest('table').classList.add('qams-footer-layout');
    for (const paragraph of row.querySelectorAll(':scope > td > p')) {
      if (!paragraph.textContent.trim()) {
        if (!paragraph.querySelector('img, svg, input, canvas')) paragraph.remove();
        else if (paragraph.parentElement !== details) paragraph.classList.add('qams-footer-logo-paragraph');
      } else if (paragraph.parentElement === details && !paragraph.style.fontSize) {
        const firstRun = [...paragraph.querySelectorAll('span[style]')].find(span => span.style.fontSize && span.textContent.trim());
        if (firstRun) paragraph.style.fontSize = firstRun.style.fontSize;
      }
    }
  }
};

const clamp = value => Math.min(100, Math.max(0, value));

const place = (element, left, top) => {
  const x = clamp(left);
  const y = clamp(top);
  element.style.left = `${x}%`;
  element.style.top = `${y}%`;
  element.style.transform = `translate(-${x}%, -${y}%)`;
  return { x, y };
};

const bindMovement = (element, stage, position, move, clear) => {
  let drag;
  element.addEventListener('pointerdown', event => {
    if (event.button !== 0 || !event.isPrimary) return;
    element.focus({ preventScroll: true });
    stage.setPointerCapture(event.pointerId);
    drag = { pointer: event.pointerId, x: event.clientX, y: event.clientY };
  });
  stage.addEventListener('pointermove', event => {
    if (drag?.pointer !== event.pointerId) return;
    const dx = event.clientX - drag.x;
    const dy = event.clientY - drag.y;
    if (!drag.start) {
      if (Math.hypot(dx, dy) < 4) return;
      drag.start = position();
    }
    const width = Math.max(1, stage.clientWidth - element.offsetWidth);
    const height = Math.max(1, stage.clientHeight - element.offsetHeight);
    move(drag.start.x + dx / width * 100, drag.start.y + dy / height * 100);
  });
  stage.addEventListener('lostpointercapture', event => {
    if (drag?.pointer === event.pointerId) drag = null;
  });
  element.addEventListener('keydown', event => {
    if (event.key === 'Delete' || event.key === 'Backspace') {
      event.preventDefault();
      clear();
      return;
    }
    const direction = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
    if (!direction) return;
    event.preventDefault();
    const start = position();
    const step = event.shiftKey ? 10 : 2;
    move(start.x + direction[0] * step, start.y + direction[1] * step);
  });
};

const imageEditorHandlers = new WeakMap();

const initializeImageEditor = editor => {
  if (imageEditorHandlers.has(editor)) return;
  const stage = editor.querySelector('[data-image-stage]');
  const customize = editor.querySelector('[data-customize-part]');
  const preserveTypography = editor.querySelector('input[type="checkbox"][name$="[preserve_typography]"]');
  const markCustomized = () => {
    if (customize) customize.checked = true;
  };
  editor.addEventListener('input', event => {
    if (event.target !== customize) markCustomized();
    if (/\[(font|size|style|color)\]$/.test(event.target.name ?? '') && preserveTypography) {
      preserveTypography.checked = false;
    }
  });
  editor.addEventListener('change', event => {
    if (/\[(font|size|style|color)\]$/.test(event.target.name ?? '') && preserveTypography) {
      preserveTypography.checked = false;
    }
  });
  if (editor.dataset.qualityImageEditor === 'footer') alignFooter(stage);
  const footerFields = new Set();
  for (const field of stage.querySelectorAll('[data-footer-field]')) {
    const key = field.dataset.footerField;
    if (!editor.hasAttribute('data-file-header-footer') || footerFields.has(key)) continue;
    footerFields.add(key);
    field.readOnly = false;
    field.addEventListener('input', () => {
      if (field.value === field.defaultValue) field.removeAttribute('name');
      else field.name = `footer_fields[${key}]`;
    });
  }
  const control = editor.querySelector('[data-positioned-image]');
  const image = control.querySelector('img');
  const input = editor.querySelector('[data-image-input]');
  const remove = editor.querySelector('[data-remove-image]');
  const x = editor.querySelector('[data-image-x]');
  const y = editor.querySelector('[data-image-y]');
  const removed = editor.querySelector('[data-image-removed]');
  const imageSizeControls = editor.querySelector('[data-image-size-controls]');
  const imageScale = editor.querySelector('[data-image-scale]');
  const imageScaleValue = editor.querySelector('[data-image-scale-value]');
  let objectUrl;

  const move = (left, top) => {
    const position = place(control, left, top);
    x.value = position.x;
    y.value = position.y;
  };

  const show = () => {
    if (!image.naturalWidth || removed.value === '1') return;
    const aspect = image.naturalWidth / image.naturalHeight;
    control.style.width = `${Math.min(1.65, 0.65 * aspect) / 6.5 * Number(imageScale.value)}%`;
    imageScaleValue.textContent = `${imageScale.value}%`;
    control.classList.remove('d-none');
    control.classList.add('is-selected');
    remove.classList.remove('d-none');
    imageSizeControls.hidden = false;
    move(Number(x.value), Number(y.value));
    if (image.dataset.selectAfterLoad === 'true') {
      image.dataset.selectAfterLoad = 'false';
      control.classList.add('is-selected');
      control.focus({ preventScroll: true });
    }
  };

  const clear = () => {
    markCustomized();
    input.value = '';
    input.setCustomValidity('');
    image.removeAttribute('src');
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = null;
    removed.value = '1';
    control.classList.add('d-none');
    control.classList.remove('is-selected');
    remove.classList.add('d-none');
    imageSizeControls.hidden = true;
    input.focus({ preventScroll: true });
  };

  image.addEventListener('load', show);
  image.addEventListener('error', () => {
    control.classList.add('d-none');
    remove.classList.add('d-none');
    imageSizeControls.hidden = true;
  });
  imageScale.addEventListener('input', show);
  if (image.complete) show();
  input.addEventListener('change', () => {
    const [file] = input.files;
    if (!file) return;
    input.setCustomValidity(file.size > 2 * 1024 * 1024
      ? 'Choose a PNG or JPEG up to 2 MB.'
      : '');
    if (!input.reportValidity()) return;
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = URL.createObjectURL(file);
    removed.value = '0';
    image.dataset.selectAfterLoad = 'true';
    control.classList.add('is-selected');
    image.src = objectUrl;
  });
  control.addEventListener('focus', () => control.classList.add('is-selected'));
  editor.addEventListener('pointerdown', event => {
    if (event.target.closest('[data-positioned-image], [data-image-size-controls]')) return;
    control.classList.remove('is-selected');
  });
  remove.addEventListener('click', clear);

  bindMovement(control, stage, () => ({ x: Number(x.value), y: Number(y.value) }), (left, top) => {
    markCustomized();
    move(left, top);
  }, clear);

  const embeddedField = editor.querySelector('[data-embedded-edits]');
  const embeddedControls = editor.querySelector('[data-embedded-controls]');
  const embeddedScale = editor.querySelector('[data-embedded-scale]');
  const embeddedScaleValue = editor.querySelector('[data-embedded-scale-value]');
  const removeEmbedded = editor.querySelector('[data-remove-embedded]');
  const embedded = [...stage.querySelectorAll('[data-embedded-image]')];
  const placeholders = new Map();
  const resizeLogo = new Map();
  let edits;
  try {
    edits = JSON.parse(embeddedField.value) ?? {};
  } catch {
    edits = {};
  }
  let selected;
  const select = logo => {
    selected?.classList.remove('is-selected');
    selected = logo;
    selected?.classList.add('is-selected');
    embeddedControls.hidden = !selected;
    imageSizeControls.hidden = Boolean(selected) || !image.naturalWidth || removed.value === '1';
    control.classList.toggle('is-selected', !selected && image.naturalWidth > 0 && removed.value !== '1');
    if (selected) {
      const edit = edits[selected.dataset.embeddedImage];
      embeddedScale.value = edit?.positioned ? edit.scale ?? 100 : 100;
      embeddedScaleValue.textContent = `${embeddedScale.value}%`;
    }
  };
  imageEditorHandlers.set(editor, {
    pointerdown(event) {
      if (editor.contains(event.target) && event.target.closest('[data-embedded-image], [data-embedded-controls]')) return;
      selected?.blur();
      select(null);
    },
    focusin(event) {
      if (selected && event.target !== selected && !embeddedControls.contains(event.target)) select(null);
    }
  });
  editor.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || (!selected && document.activeElement !== control)) return;
    event.preventDefault();
    select(null);
    stage.focus({ preventScroll: true });
  });
  const deleteLogo = logo => {
    if (!logo) return;
    markCustomized();
    edits[logo.dataset.embeddedImage] = { removed: true };
    embeddedField.value = JSON.stringify(edits);
    for (const image of embedded) {
      if (image.dataset.embeddedImage === logo.dataset.embeddedImage) {
        placeholders.get(image)?.remove();
        placeholders.delete(image);
        image.remove();
      }
    }
    select(null);
    const next = embedded.find(image => image.isConnected) ?? input;
    next.focus({ preventScroll: true });
  };

  removeEmbedded.addEventListener('click', () => deleteLogo(selected));
  embeddedScale.addEventListener('input', () => resizeLogo.get(selected)?.(Number(embeddedScale.value)));
  embedded.forEach((logo, index) => {
    const key = logo.dataset.embeddedImage;
    logo.classList.add('quality-form-embedded-image');
    logo.tabIndex = 0;
    logo.setAttribute('role', 'button');
    logo.setAttribute('aria-label', `Move embedded logo ${index + 1}`);
    const scaleLogo = scale => {
      const placeholder = placeholders.get(logo);
      if (!placeholder) return;
      const original = placeholder.getBoundingClientRect();
      logo.style.width = `${original.width * scale / 100}px`;
      logo.style.height = `${original.height * scale / 100}px`;
      logo.style.maxHeight = 'none';
    };
    const position = (selectImage = true) => {
      if (selectImage) select(logo);
      if (logo.classList.contains('is-positioned') && edits[key]?.positioned) {
        return { x: Number(edits[key].x), y: Number(edits[key].y) };
      }
      const original = logo.getBoundingClientRect();
      const bounds = stage.getBoundingClientRect();
      if (!logo.classList.contains('is-positioned')) {
        const focused = document.activeElement === logo;
        // Preserve the space reserved for the logo in the original Word layout.
        const placeholder = logo.cloneNode();
        placeholder.removeAttribute('data-embedded-image');
        placeholder.removeAttribute('tabindex');
        placeholder.removeAttribute('role');
        placeholder.removeAttribute('aria-label');
        placeholder.setAttribute('aria-hidden', 'true');
        placeholder.classList.remove('quality-form-embedded-image', 'is-selected');
        placeholder.classList.add('quality-form-image-placeholder');
        logo.replaceWith(placeholder);
        placeholders.set(logo, placeholder);
        stage.append(logo);
        logo.classList.add('is-positioned');
        logo.style.width = `${(original.width / stage.clientWidth) * 100}%`;
        if (focused) logo.focus({ preventScroll: true });
      }
      // place() uses translate(-x%, -y%) to map the percentage onto the
      // available space (stage size minus image size). Convert the original
      // in-stage pixel position to a stage percentage before applying it.
      const left = (original.left - bounds.left - stage.clientLeft)
        / Math.max(1, stage.clientWidth - logo.offsetWidth) * 100;
      const top = (original.top - bounds.top - stage.clientTop)
        / Math.max(1, stage.clientHeight - logo.offsetHeight) * 100;
      return place(logo, left, top);
    };
    const moveLogo = (left, top, scale = Number(edits[key]?.positioned ? edits[key].scale ?? 100 : 100)) => {
      markCustomized();
      scaleLogo(scale);
      const baseWidth = Number(logo.dataset.wordWidth);
      const baseHeight = Number(logo.dataset.wordHeight);
      edits[key] = {
        ...place(logo, left, top),
        scale,
        positioned: true,
        ...(baseWidth > 0 && baseHeight > 0 ? { base_width: baseWidth, base_height: baseHeight } : {})
      };
      embeddedField.value = JSON.stringify(edits);
      if (logo === selected) {
        embeddedScale.value = scale;
        embeddedScaleValue.textContent = `${scale}%`;
      }
    };
    resizeLogo.set(logo, scale => {
      const { x, y } = position();
      moveLogo(x, y, scale);
    });
    const restore = () => {
      if (edits[key]?.removed) {
        logo.remove();
      } else if (edits[key]?.positioned) {
        const originalPosition = position(false);
        const baseWidth = Number(logo.dataset.wordWidth);
        const baseHeight = Number(logo.dataset.wordHeight);
        if (!(Number(edits[key].base_width) > 0 && Number(edits[key].base_height) > 0)
          && baseWidth > 0 && baseHeight > 0) {
          edits[key].base_width = baseWidth;
          edits[key].base_height = baseHeight;
          embeddedField.value = JSON.stringify(edits);
        }
        scaleLogo(Number(edits[key].scale ?? 100));
        if (Number.isFinite(Number(edits[key].x)) && Number.isFinite(Number(edits[key].y))) {
          place(logo, edits[key].x, edits[key].y);
        } else {
          place(logo, originalPosition.x, originalPosition.y);
        }
        select(null);
      }
    };
    if (logo.complete) restore();
    else logo.addEventListener('load', restore, { once: true });
    logo.addEventListener('focus', () => {
      select(logo);
    });
    bindMovement(logo, stage, position, moveLogo, () => deleteLogo(logo));
  });
};

const settingsSlot = document.querySelector('#quality-form-settings-slot');
const qualityFormScopes = [...document.querySelectorAll('[data-quality-form-scope]')];
const qualityFormPicker = document.querySelector('#quality-form-file-picker');
const qualityFormSelect = qualityFormPicker?.querySelector('[name="document"]');
const qualityFormSelectHelp = document.querySelector('#quality-form-select-help');

const setQualityFormMode = mode => {
  for (const link of qualityFormScopes) {
    const active = link.dataset.qualityFormScope === mode;
    link.classList.toggle('btn-primary', active);
    link.classList.toggle('btn-outline-primary', !active);
    link.setAttribute('aria-pressed', String(active));
  }
  if (qualityFormSelect) {
    qualityFormSelect.disabled = mode !== 'file' || qualityFormSelect.options.length <= 1;
  }
};

if (settingsSlot) {
  for (const eventType of ['pointerdown', 'focusin']) {
    document.addEventListener(eventType, event => {
      for (const editor of settingsSlot.querySelectorAll('[data-quality-image-editor]')) {
        imageEditorHandlers.get(editor)?.[eventType](event);
      }
    });
  }
  settingsSlot.querySelectorAll('[data-quality-image-editor]').forEach(initializeImageEditor);

  const initialForm = settingsSlot.querySelector('[data-quality-settings-form]');
  let currentMode = initialForm?.dataset.qualitySettingsForm
    ?? (new URLSearchParams(window.location.search).get('mode') === 'file' ? 'file' : 'all');
  const editorCache = new Map();
  const editorKey = (mode, documentId = '') => `${mode}:${mode === 'file' ? documentId : ''}`;
  const cacheCurrentEditor = () => {
    const editor = settingsSlot.querySelector('[data-quality-settings-editor]');
    const form = editor?.querySelector('[data-quality-settings-form]');
    if (editor && form) editorCache.set(editorKey(form.dataset.qualitySettingsForm, form.dataset.settingsDocument), editor);
  };
  cacheCurrentEditor();
  setQualityFormMode(currentMode);

  const updateUrl = (mode, documentId = '') => {
    const url = new URL(window.location.href);
    url.searchParams.delete('editor');
    if (mode === 'file') {
      url.searchParams.set('mode', 'file');
      if (documentId) url.searchParams.set('document', documentId);
      else url.searchParams.delete('document');
    } else {
      url.searchParams.delete('mode');
      url.searchParams.delete('document');
    }
    window.history.replaceState(window.history.state, '', url);
  };

  const showFilePickerPrompt = () => {
    settingsSlot.replaceChildren();
    if (qualityFormSelectHelp) {
      qualityFormSelectHelp.textContent = qualityFormSelect?.options.length > 1
        ? 'Select a form to preview and edit its header and footer.'
        : 'Import a DOCX form to edit its header and footer.';
    }
  };

  const loadEditor = async (mode, documentId = '', force = false) => {
    if (mode === 'file' && !documentId) {
      currentMode = mode;
      setQualityFormMode(mode);
      showFilePickerPrompt();
      updateUrl(mode);
      return true;
    }

    const key = editorKey(mode, documentId);
    let editor = !force ? editorCache.get(key) : null;
    if (!editor) {
      const url = new URL(qualityFormPicker?.action ?? window.location.href);
      url.search = '';
      url.searchParams.set('mode', mode);
      if (mode === 'file') url.searchParams.set('document', documentId);
      url.searchParams.set('editor', '1');
      settingsSlot.setAttribute('aria-busy', 'true');
      if (qualityFormSelectHelp) qualityFormSelectHelp.textContent = 'Loading header and footer preview…';
      try {
        const response = await fetch(url, { headers: { Accept: 'text/html' } });
        if (!response.ok || response.redirected) throw new Error('The selected editor could not be loaded.');
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        editor = page.querySelector('[data-quality-settings-editor]');
        const form = editor?.querySelector('[data-quality-settings-form]');
        if (!editor || form?.dataset.qualitySettingsForm !== mode
          || (mode === 'file' && form.dataset.settingsDocument !== String(documentId))) {
          throw new Error('The selected editor could not be loaded.');
        }
        editorCache.set(key, editor);
      } catch (error) {
        if (qualityFormSelectHelp) qualityFormSelectHelp.textContent = error.message || 'Could not load the selected form.';
        settingsSlot.removeAttribute('aria-busy');
        return false;
      }
      settingsSlot.removeAttribute('aria-busy');
    }

    settingsSlot.replaceChildren(editor);
    editor.querySelectorAll('[data-quality-image-editor]').forEach(initializeImageEditor);
    dismissBanners(editor);
    currentMode = mode;
    setQualityFormMode(mode);
    if (qualityFormSelectHelp) qualityFormSelectHelp.textContent = mode === 'file'
      ? 'Select another form to edit its header and footer.'
      : 'The first DOCX in the Quality Forms list supplies the preview. Saving Edit All applies your settings across current and future forms.';
    updateUrl(mode, documentId);
    return true;
  };

  qualityFormScopes.forEach(link => link.addEventListener('click', event => {
    event.preventDefault();
    const mode = link.dataset.qualityFormScope;
    void loadEditor(mode, mode === 'file' ? qualityFormSelect?.value ?? '' : '');
  }));

  qualityFormPicker?.addEventListener('submit', event => {
    event.preventDefault();
    void loadEditor('file', qualityFormSelect?.value ?? '');
  });
  qualityFormSelect?.addEventListener('change', () => {
    if (qualityFormSelect.value) void loadEditor('file', qualityFormSelect.value);
  });

  let savingSettings = false;
  settingsSlot.addEventListener('submit', async event => {
    const form = event.target.closest('[data-quality-settings-form]');
    if (!form) return;
    event.preventDefault();
    if (savingSettings || !form.reportValidity()) return;

    const mode = form.dataset.qualitySettingsForm;
    const documentId = form.dataset.settingsDocument ?? '';
    const confirmation = await Swal.fire({
      icon: 'question',
      title: mode === 'file' ? 'Update this form’s header and footer?' : 'Update headers and footers for all forms?',
      text: mode === 'file'
        ? 'The saved changes will apply to the selected form.'
        : 'The saved changes will apply to all current and future quality forms.',
      showCancelButton: true,
      confirmButtonText: 'Save changes',
      cancelButtonText: 'Cancel',
      buttonsStyling: false,
      customClass: { confirmButton: 'btn btn-primary me-2', cancelButton: 'btn btn-outline-secondary' }
    });
    if (!confirmation.isConfirmed) return;

    savingSettings = true;
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok) {
        const validationMessage = Object.values(result.errors ?? {}).flat()[0];
        throw new Error(validationMessage || result.message || 'The header and footer changes could not be saved.');
      }

      editorCache.delete(editorKey(mode, documentId));
      await Swal.fire({
        icon: 'success',
        title: 'Changes saved',
        text: result.message || 'The header and footer changes were saved.',
        timer: 1100,
        timerProgressBar: true,
        showConfirmButton: false,
        allowOutsideClick: false,
        allowEscapeKey: false,
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' }
      });
      window.location.reload();
    } catch (error) {
      await Swal.fire({
        icon: 'error',
        title: 'Could not save changes',
        text: error.message || 'The header and footer changes could not be saved.',
        confirmButtonText: 'Close',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' }
      });
    } finally {
      savingSettings = false;
    }
  });
}

const listPreview = document.querySelector('#quality-form-list-preview');
if (listPreview) {
  const metadataOnly = listPreview.dataset.metadataOnly === 'true';
  listPreview.classList.add(metadataOnly ? 'qams-qf-metadata-only-modal' : 'qams-qf-google-modal');
  document.body.append(listPreview);
  const previewModal = Modal.getOrCreateInstance(listPreview, {
    backdrop: metadataOnly,
    keyboard: metadataOnly
  });
  if (metadataOnly) {
    listPreview.addEventListener('show.bs.modal', () => document.body.classList.add('qams-qf-metadata-modal-open'));
    listPreview.addEventListener('hidden.bs.modal', () => document.body.classList.remove('qams-qf-metadata-modal-open'));
  }
  const previewDialog = listPreview.querySelector('.modal-dialog');
  if (metadataOnly) {
    previewDialog?.classList.remove('modal-xl', 'modal-fullscreen-sm-down');
  } else {
    previewDialog?.classList.remove('modal-dialog-centered', 'modal-dialog-scrollable');
  }
  const content = listPreview.querySelector('[data-preview-content]');
  const filename = listPreview.querySelector('[data-preview-name]');
  const metadataPanel = listPreview.querySelector('.qams-quality-file-metadata');
  content.classList.remove('col-12', 'col-lg-8', 'order-2');
  content.classList.add('qams-quality-file-preview');
  metadataPanel.querySelector('h6')?.remove();
  let metadataModal;
  let metadataModalInstance;
  if (metadataOnly) {
    listPreview.querySelector('.modal-title').textContent = 'File details';
    const modalBody = listPreview.querySelector('.modal-body');
    modalBody.classList.remove('p-0', 'overflow-hidden');
    modalBody.classList.add('qams-qf-metadata-only-body');
    metadataPanel.closest('.row')?.classList.remove('row', 'g-0', 'h-100');
    metadataPanel.classList.remove('col-12', 'col-lg-4', 'order-1', 'p-3');
    content.classList.add('d-none');
    content.setAttribute('aria-hidden', 'true');
  } else {
    metadataModal = document.createElement('div');
    metadataModal.className = 'modal fade qams-qf-details-modal';
    metadataModal.tabIndex = -1;
    metadataModal.setAttribute('role', 'dialog');
    metadataModal.setAttribute('aria-labelledby', 'quality-form-file-details-title');
    metadataModal.setAttribute('aria-hidden', 'true');
    metadataModal.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="quality-form-file-details-title">File details</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div></div>';
    metadataModal.querySelector('.modal-dialog')?.classList.remove('modal-dialog-centered', 'modal-dialog-scrollable');
    metadataPanel.classList.remove('col-12', 'col-lg-4', 'order-1', 'p-3');
    metadataPanel.classList.add('modal-body', 'qams-quality-file-metadata');
    metadataModal.querySelector('.modal-content').append(metadataPanel);
    document.body.append(metadataModal);
    metadataModalInstance = Modal.getOrCreateInstance(metadataModal, {
      backdrop: false,
      keyboard: false
    });
  }
  const metadataRoot = metadataOnly ? listPreview : metadataModal;
  const metadata = Object.fromEntries([...metadataRoot.querySelectorAll('[data-preview-meta]')]
    .map(element => [element.dataset.previewMeta, element]));
  let syncingModalClose = false;
  let sharedBackdrop;
  const showPreviewPair = trigger => {
    if (metadataOnly) {
      previewModal.show(trigger);
      return;
    }

    if (!sharedBackdrop) {
      sharedBackdrop = document.createElement('div');
      sharedBackdrop.className = 'modal-backdrop fade show qams-qf-shared-backdrop';
      sharedBackdrop.addEventListener('click', () => previewModal.hide());
      document.body.append(sharedBackdrop);
    }
    previewModal.show(trigger);
    metadataModalInstance.show(trigger);
  };
  listPreview.addEventListener('hidden.bs.modal', () => {
    if (metadataModal?.classList.contains('show')) metadataModalInstance.hide();
    sharedBackdrop?.remove();
    sharedBackdrop = null;
  });
  metadataModal?.addEventListener('hidden.bs.modal', () => {
    if (!syncingModalClose && listPreview.classList.contains('show')) {
      syncingModalClose = true;
      previewModal.hide();
    }
    syncingModalClose = false;
  });
  let active;
  let previewRequest;

  const releasePreview = () => {
    previewRequest?.abort();
    previewRequest = null;
  };

  listPreview.addEventListener('hide.bs.modal', () => {
    releasePreview();
    content.replaceChildren();
  });
  listPreview.addEventListener('hidden.bs.modal', () => {
    const focusTarget = active?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]') ?? active;
    focusTarget?.focus();
    active = null;
  });

  results?.addEventListener('keydown', event => {
    if (!event.target.matches('[data-form-preview-row]') || !['Enter', ' '].includes(event.key)) return;
    event.preventDefault();
    if (!event.repeat) event.target.click();
  });

  document.addEventListener('click', async event => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    const button = target.closest('[data-form-preview]');
    if (!button) return;
    if (button.matches('[data-form-preview-row]') && target.closest('button, a, input, select, textarea, label, .dropdown')) return;

    releasePreview();
    const wordPreviewUrl = button.dataset.wordPreviewUrl;
    active = button;
    if (!metadataOnly) filename.textContent = button.dataset.previewName;
    for (const [key, element] of Object.entries(metadata)) {
      element.textContent = key === 'name' ? button.dataset.previewName
        : key === 'size' ? formatBytes(Number(button.dataset.previewSize))
          : button.dataset[`preview${key.split('-').map(part => part[0].toUpperCase() + part.slice(1)).join('')}`] || '—';
    }
    if (metadataOnly) {
      previewModal.show(button);
      return;
    }

    const status = document.createElement('p');
    status.className = 'p-4 mb-0';
    const request = new AbortController();
    previewRequest = request;
    status.textContent = 'Preparing the latest Word preview…';
    content.replaceChildren(status);
    showPreviewPair(button);
    try {
      const response = await fetch(wordPreviewUrl, {
        signal: request.signal,
        headers: { Accept: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' },
        cache: 'no-store'
      });
      if (!response.ok) throw new Error('The updated Word preview could not be loaded. Please try again.');
      const blob = await response.blob();
      const brandedFrame = await wordPreview(blob, {
        fitWidth: true,
        branding: true,
        title: button.dataset.previewName
      });
      if (!request.signal.aborted) content.replaceChildren(brandedFrame);
    } catch (failure) {
      if (!request.signal.aborted) status.textContent = failure.message || 'The Word preview could not be prepared. Please try again.';
    }
  });
}

function formatBytes(bytes) {
  if (!Number.isFinite(bytes) || bytes < 0) return '—';
  if (bytes < 1024) return `${bytes} B`;
  const units = ['KB', 'MB', 'GB'];
  let value = bytes / 1024;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit++;
  }
  return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
}

const preview = document.querySelector('#quality-form-preview');
if (preview) {
  document.body.append(preview);
  const filename = preview.querySelector('[data-preview-name]');
  const content = preview.querySelector('[data-preview-content]');
  const title = preview.querySelector('.modal-title');
  const defaultTitle = title.textContent;
  let pending;

  preview.addEventListener('show.bs.modal', async event => {
    const trigger = event.relatedTarget;
    if (!trigger?.dataset.previewUrl) return;
    const form = trigger.hasAttribute('data-preview-draft') ? trigger.form : null;
    if (form && !form.reportValidity()) {
      event.preventDefault();
      return;
    }
    pending?.abort();
    const request = new AbortController();
    pending = request;
    title.textContent = defaultTitle;
    filename.textContent = trigger.dataset.previewName;
    content.textContent = 'Loading preview…';

    try {
      const options = { signal: request.signal };
      if (form) {
        options.method = 'POST';
        options.body = new FormData(form);
        options.headers = { Accept: 'application/json' };
      }
      const response = await fetch(trigger.dataset.previewUrl, options);
      if (form && response.status === 422 && response.headers.get('Content-Type')?.includes('application/json')) {
        const { message } = await response.json();
        if (!request.signal.aborted) content.textContent = message || 'Check your settings and try again.';
        return;
      }
      if (!response.ok || response.redirected) throw new Error('Preview unavailable');
      const file = await response.blob();
      if (request.signal.aborted) return;
      const frame = await wordPreview(file, { fitWidth: Boolean(form), branding: Boolean(form), honorTypography: Boolean(form), form });
      if (request.signal.aborted) return;
      const label = document.createElement('p');
      label.className = 'small text-body-secondary mb-2';
      label.textContent = (form ? 'Unpublished changes. ' : '') + 'Word may paginate the form differently.';
      content.replaceChildren(label, frame);
    } catch {
      if (!request.signal.aborted) content.textContent = 'The preview could not be loaded. Close the preview and try again.';
    }
  });

  preview.addEventListener('hidden.bs.modal', () => {
    pending?.abort();
    content.replaceChildren();
  });
}

const importer = document.querySelector('#quality-forms-import');
if (importer && preview) {
  document.body.append(importer);
  const importModal = Modal.getOrCreateInstance(importer);
  const previewModal = Modal.getOrCreateInstance(preview);
  const input = importer.querySelector('input[type="file"]');
  const list = importer.querySelector('[data-import-files]');
  const empty = importer.querySelector('[data-import-empty]');
  const count = importer.querySelector('[data-import-count]');
  const error = importer.querySelector('[data-import-error]');
  const submit = importer.querySelector('[data-import-submit]');
  const previewContent = preview.querySelector('[data-preview-content]');
  const progress = document.querySelector('#quality-forms-import-progress');
  document.body.append(progress);
  const progressModal = Modal.getOrCreateInstance(progress);
  const message = progress.querySelector('[data-progress-message]');
  const progressList = progress.querySelector('[data-progress-files]');
  const bar = progress.querySelector('.progress-bar');
  const percentage = progress.querySelector('[data-progress-percent]');
  let selected = [];
  let previewing;
  let importing = false;

  input.form.addEventListener('submit', async event => {
    event.preventDefault();
    if (importing) return;
    importing = true;
    submit.disabled = true;
    const form = event.currentTarget;
    const items = new Map();
    const statuses = {
      waiting: ['Waiting', 'secondary'],
      uploading: ['Uploading to Google Drive', 'primary'],
      imported: ['Saved in Google Drive', 'success'],
      duplicates: ['Already imported', 'secondary'],
      skipped: ['Skipped', 'warning'],
      failed: ['Google Drive upload failed', 'danger']
    };
    let resultSummary;
    const summaryTotals = { imported: 0, duplicates: 0, skipped: 0, failed: 0 };
    let destination;

    const showFile = ({ id, name, status }) => {
      let badge = items.get(id);
      if (!badge) {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex justify-content-between align-items-center gap-2';
        const label = document.createElement('span');
        label.className = 'text-break';
        label.textContent = name;
        badge = document.createElement('span');
        row.append(label, badge);
        progressList.append(row);
        items.set(id, badge);
      }
      const [text, color] = statuses[status] || ['Processing', 'secondary'];
      badge.className = `badge bg-label-${color} flex-shrink-0`;
      badge.textContent = text;
    };
    progressList.replaceChildren();
    bar.className = 'progress-bar progress-bar-striped progress-bar-animated';
    bar.style.width = '0%';
    bar.parentElement.setAttribute('aria-valuemax', String(selected.length));
    bar.parentElement.removeAttribute('aria-valuenow');
    message.textContent = `Uploading ${selected.length} file${selected.length === 1 ? '' : 's'} to Google Drive…`;
    percentage.hidden = false;
    percentage.textContent = `0 / ${selected.length}`;
    selected.forEach((file, id) => showFile({ id, name: file.name, status: 'waiting' }));
    await new Promise(resolve => {
      importer.addEventListener('hidden.bs.modal', resolve, { once: true });
      importModal.hide();
    });
    progressModal.show();

    const batchSize = Math.max(1, Number.parseInt(input.dataset.batchSize || '20', 10) || 20);
    const isZip = selected.length === 1 && /\.zip$/i.test(selected[0].name);
    const batches = isZip ? [selected] : Array.from({ length: Math.ceil(selected.length / batchSize) }, (_, index) =>
      selected.slice(index * batchSize, (index + 1) * batchSize));
    try {
      for (let batchIndex = 0; batchIndex < batches.length; batchIndex++) {
        const batch = batches[batchIndex];
        const offset = batchIndex * batchSize;
        const data = new FormData(form);
        data.delete('files[]');
        batch.forEach(file => data.append('files[]', file, file.name));
        let batchComplete = false;

        const response = await fetch(form.action, {
          method: 'POST',
          headers: { Accept: 'application/x-ndjson, application/json', 'X-Quality-Forms-Progress': '1' },
          body: data
        });
        if (!response.ok) {
          const body = await response.text();
          let failureMessage;
          try { failureMessage = JSON.parse(body)?.message; } catch { /* non-JSON response */ }
          throw new Error(failureMessage || 'Google Drive could not accept the import. No local copy was saved.');
        }

        const reader = response.body?.getReader();
        if (!reader) throw new Error('Import progress could not be read. Please try again.');
        const decoder = new TextDecoder();
        let buffer = '';
        const handleEvent = event => {
          if (event.type === 'total') {
            const total = Math.max(1, Number(event.total) || 1);
            if (isZip) bar.parentElement.setAttribute('aria-valuemax', String(total));
            percentage.textContent = `0 / ${bar.parentElement.getAttribute('aria-valuemax')}`;
          } else if (event.type === 'file') {
            showFile({ ...event, id: offset + Number(event.id) });
            const processed = [...items.values()].filter(badge => ['Saved in Google Drive', 'Already imported', 'Skipped', 'Google Drive upload failed'].includes(badge.textContent)).length;
            const total = Math.max(1, Number(bar.parentElement.getAttribute('aria-valuemax')) || selected.length);
            const percent = Math.min(100, Math.round(processed / total * 100));
            bar.style.width = `${percent}%`;
            bar.parentElement.setAttribute('aria-valuenow', String(processed));
            percentage.textContent = `${processed} / ${total}`;
          } else if (event.type === 'complete') {
            for (const key of Object.keys(summaryTotals)) summaryTotals[key] += Number(event.summary?.[key]) || 0;
            destination = event.url || destination;
            batchComplete = true;
            message.textContent = `Uploaded batch ${batchIndex + 1} of ${batches.length} to Google Drive.`;
          } else if (event.type === 'error') {
            throw new Error(event.message || 'Google Drive import failed. No local copy was saved.');
          }
        };
        while (true) {
          const { value, done: streamDone } = await reader.read();
          buffer += decoder.decode(value || new Uint8Array(), { stream: !streamDone });
          const lines = buffer.split('\n');
          buffer = lines.pop() || '';
          for (const line of lines) if (line.trim()) handleEvent(JSON.parse(line));
          if (streamDone) break;
        }
        if (buffer.trim()) handleEvent(JSON.parse(buffer));
        if (!batchComplete) throw new Error('Google Drive did not confirm this upload batch. No local copy was saved.');
      }
      resultSummary = { summary: summaryTotals, url: destination };
      if (!resultSummary.url) throw new Error('Google Drive did not confirm the import. No local copy was saved.');
    } catch (failure) {
      resultSummary = {
        error: failure.message || 'Google Drive import failed. No local copy was saved.',
        partialSummary: { ...summaryTotals }
      };
      message.textContent = resultSummary.error;
    } finally {
      bar.classList.remove('progress-bar-animated');
    }

    await new Promise(resolve => {
      progress.addEventListener('hidden.bs.modal', resolve, { once: true });
      progressModal.hide();
    });
    if (resultSummary?.summary) {
      const summary = resultSummary.summary;
      const failed = Number(summary.failed) || 0;
      const imported = Number(summary.imported) || 0;
      const duplicates = Number(summary.duplicates) || 0;
      const skipped = Number(summary.skipped) || 0;
      await Swal.fire({
        icon: failed > 0 ? 'warning' : 'success',
        title: failed > 0 ? 'Some files were not imported' : 'Import complete',
        text: `${imported} saved to Google Drive, ${duplicates} duplicate${duplicates === 1 ? '' : 's'}, ${skipped} skipped, ${failed} failed.${failed > 0 ? ' No local fallback was used.' : ''}`,
        confirmButtonText: 'View forms',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' },
        returnFocus: false
      });
      window.location.assign(resultSummary.url);
    } else {
      const partial = resultSummary?.partialSummary;
      const partialMessage = partial && partial.imported > 0
        ? ` ${partial.imported} earlier file${partial.imported === 1 ? ' was' : 's were'} saved to Google Drive before this failure.`
        : '';
      await Swal.fire({
        icon: 'error',
        title: 'Google Drive import failed',
        text: `${resultSummary?.error || 'The files could not be imported to Google Drive. No local copy was saved.'}${partialMessage}`,
        confirmButtonText: 'Try again',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' },
        returnFocus: false
      });
      importing = false;
      submit.disabled = !selected.length;
      importModal.show();
    }
  });

  const redraw = () => {
    const transfer = new DataTransfer();
    const items = selected.map(file => {
      transfer.items.add(file);
      const item = document.createElement('li');
      item.className = 'list-group-item d-flex align-items-center justify-content-between gap-2';
      const name = document.createElement('span');
      name.className = 'text-break';
      name.textContent = file.name;
      const actions = document.createElement('div');
      actions.className = 'd-flex gap-2 flex-shrink-0';
      actions.innerHTML = '<button type="button" class="btn btn-sm btn-icon btn-outline-primary" aria-label="Preview file" title="Preview file"><i class="icon-base ri ri-eye-line" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-icon btn-outline-danger" aria-label="Remove file" title="Remove file"><i class="icon-base ri ri-delete-bin-line" aria-hidden="true"></i></button>';
      const [inspect, remove] = actions.children;
      inspect.addEventListener('click', () => {
        previewing = { file, trigger: inspect };
        importModal.hide();
      });
      remove.addEventListener('click', () => {
        selected = selected.filter(candidate => candidate !== file);
        error.textContent = '';
        redraw();
        (list.querySelector('button') ?? input).focus();
      });
      item.append(name, actions);
      return item;
    });
    input.files = transfer.files;
    empty.hidden = selected.length !== 0;
    count.textContent = selected.length ? `(${selected.length})` : '';
    submit.disabled = !selected.length;
    list.replaceChildren(...items);
  };

  input.addEventListener('change', () => {
    const files = [...input.files];
    const combined = [...selected];
    for (const file of files) {
      if (!combined.some(candidate => candidate.name === file.name && candidate.size === file.size && candidate.lastModified === file.lastModified)) {
        combined.push(file);
      }
    }
    if (combined.some(file => !/\.(docx?|pdf|zip)$/i.test(file.name))) {
      error.textContent = 'Choose Word or PDF files, or a ZIP archive.';
    } else if (combined.some(file => file.size > Number(input.dataset.uploadLimit))) {
      error.textContent = 'A selected file exceeds the upload limit.';
    } else if (combined.some(file => /\.zip$/i.test(file.name)) && combined.length > 1) {
      error.textContent = 'Remove the other selected files before adding a ZIP archive.';
    } else if (combined.length > Number(input.dataset.maxFiles || 100)) {
      error.textContent = `Select up to ${Number(input.dataset.maxFiles || 100)} Word or PDF files.`;
    } else {
      error.textContent = '';
      selected = combined;
    }
    redraw();
  });

  importer.addEventListener('hidden.bs.modal', async () => {
    if (!previewing) return;
    const current = previewing;
    const file = current.file;
    preview.querySelector('.modal-title').textContent = 'Preview selected file';
    preview.querySelector('[data-preview-name]').textContent = file.name;
    previewContent.textContent = 'Loading preview…';
    previewModal.show();

    try {
      let markup;
      if (/\.docx$/i.test(file.name)) {
        markup = await wordPreview(file);
      } else if (/\.pdf$/i.test(file.name)) {
        current.pdfUrl = URL.createObjectURL(file.slice(0, file.size, 'application/pdf'));
        markup = document.createElement('iframe');
        markup.className = 'quality-form-word-preview w-100 border-0';
        markup.title = file.name;
        markup.style.height = 'min(75vh, 900px)';
        markup.src = current.pdfUrl;
      } else if (/\.zip$/i.test(file.name)) {
        const { default: JSZip } = await import('jszip');
        const archive = await JSZip.loadAsync(file);
        const names = Object.values(archive.files).filter(entry => !entry.dir && /\.(docx?|pdf)$/i.test(entry.name)).map(entry => entry.name);
        markup = document.createElement(names.length ? 'ul' : 'p');
        if (names.length) {
          for (const name of names.slice(0, 2000)) {
            const item = document.createElement('li');
            item.textContent = name;
            markup.append(item);
          }
        } else {
          markup.textContent = 'No Word or PDF files found in this archive.';
        }
      } else {
        markup = document.createElement('p');
        markup.textContent = 'Legacy .doc files can be imported. Save this file as .docx to preview it in QAMS.';
      }
      if (previewing === current) previewContent.replaceChildren(markup);
    } catch {
      if (previewing === current) previewContent.textContent = 'This file could not be previewed.';
    }
  });

  preview.addEventListener('hidden.bs.modal', () => {
    if (!previewing) return;
    const { trigger, pdfUrl } = previewing;
    if (pdfUrl) URL.revokeObjectURL(pdfUrl);
    previewing = null;
    importer.addEventListener('shown.bs.modal', () => trigger.focus(), { once: true });
    importModal.show();
  });

  if (importer.hasAttribute('data-reopen')) importModal.show();
}
