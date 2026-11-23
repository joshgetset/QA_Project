import '../css/custom/quality-form-editor.css';
import { Modal } from 'bootstrap';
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

document.querySelector('#quality-forms-office-filter')?.addEventListener('change', event => {
  event.currentTarget.form.requestSubmit();
});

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
        drawing.style.marginTop = alignDocumentFooter ? '0' : top;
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

const wordPreview = async (blob, { fitWidth = false, branding = false, title = '' } = {}) => {
  const { renderAsync } = await import('docx-preview');
  const rendered = document.implementation.createHTMLDocument();
  const { data, boxes } = await preparePreviewBoxes(blob, { deduplicatePageBreaks: true });
  await renderAsync(data, rendered.body, rendered.head, {
    className: 'qams-docx',
    useBase64URL: true,
    renderAltChunks: false,
    ignoreLastRenderedPageBreak: false
  });
  renderPreviewBoxes(rendered, boxes);

  const footers = [...rendered.querySelectorAll('section.qams-docx > footer')];
  footers.forEach(alignFooter);
  if (branding) {
    positionBrandingDrawings(rendered.querySelectorAll('section.qams-docx > :is(header, footer)'));
  } else {
    positionBrandingDrawings(footers.filter(footer => footer.querySelector('.qams-footer-code-row')), true);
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
    .qams-docx > :is(header, footer),
    .qams-docx > :is(header, footer) :is(p, span, td):not(math *, .qams-special-font, .qams-special-font *) {
      font-family: Poppins, sans-serif !important;
    }
    .quality-form-motto,.quality-form-motto span { font-size:min(10pt,1.55cqw)!important; white-space:nowrap!important; }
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
    if (row.cells.length !== 3 || !/\bDoc\.?\s*Code\b/i.test(row.cells[0].textContent)) continue;
    row.classList.add('qams-footer-code-row');
    row.closest('table').classList.add('qams-footer-layout');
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

document.querySelectorAll('[data-quality-image-editor]').forEach(editor => {
  const stage = editor.querySelector('[data-image-stage]');
  if (editor.dataset.qualityImageEditor === 'footer') alignFooter(stage);
  const footerFields = new Set();
  for (const field of stage.querySelectorAll('[data-footer-field]')) {
    const key = field.dataset.footerField;
    if (footerFields.has(key)) continue;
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
  let objectUrl;

  const move = (left, top) => {
    const position = place(control, left, top);
    x.value = position.x;
    y.value = position.y;
  };

  const show = () => {
    if (!image.naturalWidth || removed.value === '1') return;
    const aspect = image.naturalWidth / image.naturalHeight;
    control.style.width = `${Math.min(1.65, 0.65 * aspect) / 6.5 * 100}%`;
    move(Number(x.value), Number(y.value));
    control.classList.remove('d-none');
    remove.classList.remove('d-none');
  };

  const clear = () => {
    input.value = '';
    input.setCustomValidity('');
    image.removeAttribute('src');
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = null;
    removed.value = '1';
    control.classList.add('d-none');
    remove.classList.add('d-none');
    input.focus({ preventScroll: true });
  };

  image.addEventListener('load', show);
  image.addEventListener('error', () => {
    control.classList.add('d-none');
    remove.classList.add('d-none');
  });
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
    image.src = objectUrl;
  });
  remove.addEventListener('click', clear);

  bindMovement(control, stage, () => ({ x: Number(x.value), y: Number(y.value) }), move, clear);

  const embeddedField = editor.querySelector('[data-embedded-edits]');
  const removeEmbedded = editor.querySelector('[data-remove-embedded]');
  const embedded = [...stage.querySelectorAll('[data-embedded-image]')];
  const placeholders = new Map();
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
    removeEmbedded.classList.toggle('d-none', !selected);
  };
  document.addEventListener('pointerdown', event => {
    if (editor.contains(event.target) && event.target.closest('[data-embedded-image], [data-remove-embedded]')) return;
    selected?.blur();
    select(null);
  });
  document.addEventListener('focusin', event => {
    if (selected && event.target !== selected && event.target !== removeEmbedded) select(null);
  });
  editor.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || (!selected && document.activeElement !== control)) return;
    event.preventDefault();
    select(null);
    stage.focus({ preventScroll: true });
  });
  const deleteLogo = logo => {
    if (!logo) return;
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
  embedded.forEach((logo, index) => {
    const key = logo.dataset.embeddedImage;
    logo.classList.add('quality-form-embedded-image');
    logo.tabIndex = 0;
    logo.setAttribute('role', 'button');
    logo.setAttribute('aria-label', `Move embedded logo ${index + 1}`);
    const position = () => {
      select(logo);
      if (logo.classList.contains('is-positioned') && edits[key]) {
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
      const left = (original.left - bounds.left - stage.clientLeft) / Math.max(1, stage.clientWidth - logo.offsetWidth) * 100;
      const top = (original.top - bounds.top - stage.clientTop) / Math.max(1, stage.clientHeight - logo.offsetHeight) * 100;
      return place(logo, left, top);
    };
    const moveLogo = (left, top) => {
      edits[key] = place(logo, left, top);
      embeddedField.value = JSON.stringify(edits);
    };
    const restore = () => {
      if (edits[key]?.removed) {
        logo.remove();
      } else if (edits[key]) {
        position();
        place(logo, edits[key].x, edits[key].y);
        select(null);
      }
    };
    if (logo.complete) restore();
    else logo.addEventListener('load', restore, { once: true });
    logo.addEventListener('focus', () => select(logo));
    bindMovement(logo, stage, position, moveLogo, () => deleteLogo(logo));
  });
});

const listPreview = document.querySelector('#quality-form-list-preview');
if (listPreview) {
  document.body.append(listPreview);
  const previewModal = Modal.getOrCreateInstance(listPreview);
  const content = listPreview.querySelector('[data-preview-content]');
  const filename = listPreview.querySelector('[data-preview-name]');
  const pdf = listPreview.querySelector('[data-preview-pdf]');
  let active;
  let pending;
  let pdfUrl;

  const reportPreviewFont = (frame, event) => {
    const url = active?.dataset.previewFontUrl;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const doc = frame.contentDocument;
    if (!url || !csrf || !doc) return;

    const sample = [...doc.querySelectorAll('section.qams-docx > article span')].find(element =>
      /[a-z]/i.test(element.textContent) && !element.closest('math, .qams-special-font')
    ) ?? doc.querySelector('section.qams-docx');
    const family = sample ? frame.contentWindow.getComputedStyle(sample).fontFamily : null;

    fetch(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify({ event, source: 'saved_typography', computed_font_family: family }),
      keepalive: true
    }).catch(() => {});
  };

  pdf?.addEventListener('click', () => {
    if (pdfUrl) {
      const download = document.createElement('a');
      download.href = pdfUrl;
      download.download = active.dataset.previewName.replace(/\.docx$/i, '.pdf');
      download.click();
      return;
    }
    const frame = content.querySelector('iframe');
    if (frame) {
      reportPreviewFont(frame, 'pdf_requested');
      frame.contentWindow.print();
    }
  });

  listPreview.addEventListener('hide.bs.modal', () => pending?.abort());
  listPreview.addEventListener('hidden.bs.modal', () => {
    content.replaceChildren();
    if (pdfUrl) {
      URL.revokeObjectURL(pdfUrl);
      pdfUrl = null;
    }
    active?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]')?.focus();
    active = null;
  });

  document.querySelectorAll('[data-form-preview]').forEach(button => {
    button.addEventListener('click', async () => {
      pending?.abort();
      if (pdfUrl) {
        URL.revokeObjectURL(pdfUrl);
        pdfUrl = null;
      }
      const request = new AbortController();
      pending = request;
      active = button;
      filename.textContent = button.dataset.previewName;
      if (pdf) pdf.hidden = true;
      content.textContent = 'Loading preview…';
      previewModal.show(button);

      try {
        const url = new URL(button.dataset.previewUrl, window.location.href);
        url.searchParams.set('layout', '1');
        const response = await fetch(url, { signal: request.signal });
        if (!response.ok || response.redirected) throw new Error('Preview unavailable');
        const file = await response.blob();
        if (request.signal.aborted) return;
        if (file.type === 'application/pdf') {
          pdfUrl = URL.createObjectURL(file);
          const frame = document.createElement('iframe');
          frame.className = 'quality-form-word-preview w-100 border-0';
          frame.title = button.dataset.previewName;
          frame.style.height = 'min(75vh, 900px)';
          frame.src = pdfUrl;
          content.replaceChildren(frame);
          if (pdf) pdf.hidden = false;
          return;
        }
        const frame = await wordPreview(file, {
          fitWidth: true,
          title: button.dataset.previewName.replace(/\.docx$/i, '')
        });
        if (!request.signal.aborted) {
          frame.addEventListener('load', async () => {
            await frame.contentDocument?.fonts?.ready;
            if (request.signal.aborted) return;
            reportPreviewFont(frame, 'preview_loaded');
            if (pdf) pdf.hidden = false;
          }, { once: true });
          const message = document.createElement('p');
          message.className = 'small text-body-secondary mb-2';
          message.textContent = 'Browser preview. Open the downloaded Word file to check exact spacing and shapes.';
          content.replaceChildren(message, frame);
        }
      } catch {
        if (!request.signal.aborted) content.textContent = 'The preview could not be loaded. Select the form to try again.';
      }
    });
  });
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
      const frame = await wordPreview(await response.blob(), { branding: Boolean(form) });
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
  let selected = [];
  let previewing;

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
    if (combined.some(file => !/\.(docx?|zip)$/i.test(file.name))) {
      error.textContent = 'Choose Word files or a ZIP archive.';
    } else if (combined.some(file => file.size > Number(input.dataset.uploadLimit))) {
      error.textContent = 'A selected file exceeds the upload limit.';
    } else if (combined.some(file => /\.zip$/i.test(file.name)) && combined.length > 1) {
      error.textContent = 'Remove the other selected files before adding a ZIP archive.';
    } else if (combined.length > 20) {
      error.textContent = 'Select up to 20 Word files.';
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
      } else if (/\.zip$/i.test(file.name)) {
        const { default: JSZip } = await import('jszip');
        const archive = await JSZip.loadAsync(file);
        const names = Object.values(archive.files).filter(entry => !entry.dir && /\.docx?$/i.test(entry.name)).map(entry => entry.name);
        markup = document.createElement(names.length ? 'ul' : 'p');
        if (names.length) {
          for (const name of names.slice(0, 2000)) {
            const item = document.createElement('li');
            item.textContent = name;
            markup.append(item);
          }
        } else {
          markup.textContent = 'No Word documents found in this archive.';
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
    const { trigger } = previewing;
    previewing = null;
    importer.addEventListener('shown.bs.modal', () => trigger.focus(), { once: true });
    importModal.show();
  });

  if (importer.hasAttribute('data-reopen')) importModal.show();
}
