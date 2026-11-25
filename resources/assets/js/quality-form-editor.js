import '../css/custom/quality-form-editor.css';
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

document.querySelectorAll('#quality-forms-office-filter, #quality-forms-status-filter').forEach(filter => {
  filter.addEventListener('change', () => filter.form.requestSubmit());
});

const search = document.querySelector('#quality-forms-search');
const results = document.querySelector('#quality-forms-results');
const feedback = document.querySelector('#quality-forms-search-feedback');
const wordDownloadFeedback = document.querySelector('#quality-forms-word-download-feedback');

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

const wordPreview = async (blob, { fitWidth = false, branding = false, honorTypography = false, title = '' } = {}) => {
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
    remove.classList.remove('d-none');
    imageSizeControls.hidden = false;
    move(Number(x.value), Number(y.value));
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
    image.src = objectUrl;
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
    if (selected) {
      embeddedScale.value = edits[selected.dataset.embeddedImage]?.scale ?? 100;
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
      logo.style.width = `${placeholder.getBoundingClientRect().width / stage.clientWidth * scale}%`;
      logo.style.height = 'auto';
      logo.style.maxHeight = '100%';
    };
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
    const moveLogo = (left, top, scale = Number(edits[key]?.scale ?? 100)) => {
      markCustomized();
      scaleLogo(scale);
      edits[key] = { ...place(logo, left, top), scale };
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
      } else if (edits[key]) {
        position();
        scaleLogo(Number(edits[key].scale ?? 100));
        place(logo, edits[key].x, edits[key].y);
        select(null);
      }
    };
    if (logo.complete) restore();
    else logo.addEventListener('load', restore, { once: true });
    logo.addEventListener('focus', () => select(logo));
    bindMovement(logo, stage, position, moveLogo, () => deleteLogo(logo));
  });
};

const settingsSlot = document.querySelector('#quality-form-settings-slot');
if (settingsSlot) {
  const picker = document.querySelector('#quality-form-file-picker');
  const fileSelect = picker.querySelector('[name="document"]');
  const scopeInputs = [...document.querySelectorAll('[name="quality-form-scope"]')];
  const fileHelp = document.querySelector('#quality-form-file-help');
  const selectHelp = document.querySelector('#quality-form-select-help');
  const status = document.querySelector('#quality-form-editor-status');
  const initial = settingsSlot.firstElementChild;
  const initialMode = initial.querySelector('[data-quality-settings-form]').dataset.qualitySettingsForm;
  let sharedEditor = initialMode === 'all' ? initial : null;
  let fileEditor = initialMode === 'file' ? initial : null;
  let pendingEditor;
  const documentId = panel => panel?.querySelector('[data-quality-settings-form]').dataset.settingsDocument;

  for (const eventType of ['pointerdown', 'focusin']) {
    document.addEventListener(eventType, event => {
      for (const editor of settingsSlot.querySelectorAll('[data-quality-image-editor]')) {
        imageEditorHandlers.get(editor)?.[eventType](event);
      }
    });
  }
  settingsSlot.querySelectorAll('[data-quality-image-editor]').forEach(initializeImageEditor);

  const updateEditor = async () => {
    pendingEditor?.abort();
    const request = new AbortController();
    pendingEditor = request;
    const fileMode = scopeInputs.find(input => input.checked)?.value === 'file';
    const id = fileMode ? fileSelect.value : '';
    picker.hidden = !fileMode;
    fileHelp.hidden = !id;
    selectHelp.hidden = Boolean(id);
    status.hidden = true;

    const url = new URL(picker.action);
    if (fileMode) url.searchParams.set('mode', 'file');
    if (id) url.searchParams.set('document', id);

    let editor = id ? (documentId(fileEditor) === id ? fileEditor : null) : sharedEditor;
    settingsSlot.toggleAttribute('aria-busy', !editor);
    settingsSlot.inert = !editor || (fileMode && !id);
    try {
      if (!editor) {
        status.textContent = 'Loading header and footer settings…';
        status.hidden = false;
        const fragmentUrl = new URL(url);
        if (!id) fragmentUrl.searchParams.delete('mode');
        fragmentUrl.searchParams.set('editor', '1');
        const response = await fetch(fragmentUrl, { signal: request.signal });
        if (!response.ok || response.redirected) throw new Error('Editor unavailable');
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (request.signal.aborted) return;
        editor = page.querySelector('[data-quality-settings-editor]');
        if (!editor || (id && documentId(editor) !== id)) throw new Error('Editor unavailable');

        if (id) {
          for (const image of fileEditor?.querySelectorAll('img[src^="blob:"]') ?? []) {
            URL.revokeObjectURL(image.src);
          }
          fileEditor = editor;
        } else {
          sharedEditor = editor;
        }
      }

      if (settingsSlot.firstElementChild !== editor) {
        settingsSlot.replaceChildren(editor);
        editor.querySelectorAll('[data-quality-image-editor]').forEach(initializeImageEditor);
        dismissBanners(editor);
      }
      settingsSlot.inert = fileMode && !id;
      window.history.replaceState(window.history.state, '', url);
      status.hidden = true;
    } catch {
      if (request.signal.aborted) return;
      if (id) fileSelect.value = '';
      fileHelp.hidden = true;
      selectHelp.hidden = false;
      status.textContent = 'Could not load these settings. Select the scope or form again to retry.';
      status.hidden = false;
    } finally {
      if (pendingEditor === request) settingsSlot.removeAttribute('aria-busy');
    }
  };

  scopeInputs.forEach(input => input.addEventListener('change', updateEditor));
  fileSelect.addEventListener('change', updateEditor);
  picker.addEventListener('submit', event => {
    event.preventDefault();
    updateEditor();
  });
}

const listPreview = document.querySelector('#quality-form-list-preview');
if (listPreview) {
  document.body.append(listPreview);
  const previewModal = Modal.getOrCreateInstance(listPreview);
  const content = listPreview.querySelector('[data-preview-content]');
  const filename = listPreview.querySelector('[data-preview-name]');
  const googleLink = listPreview.querySelector('[data-preview-google-link]');
  const metadata = Object.fromEntries([...listPreview.querySelectorAll('[data-preview-meta]')]
    .map(element => [element.dataset.previewMeta, element]));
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
    const googlePreviewUrl = button.dataset.googlePreviewUrl;
    const statusUrl = button.dataset.brandedGoogleStatusUrl;
    active = button;
    filename.textContent = button.dataset.previewName;
    if (googleLink) {
      const originalGoogleUrl = button.dataset.originalGoogleUrl;
      googleLink.hidden = !originalGoogleUrl;
      if (originalGoogleUrl) googleLink.href = originalGoogleUrl;
    }
    for (const [key, element] of Object.entries(metadata)) {
      element.textContent = key === 'name' ? button.dataset.previewName
        : key === 'size' ? formatBytes(Number(button.dataset.previewSize))
          : button.dataset[`preview${key.split('-').map(part => part[0].toUpperCase() + part.slice(1)).join('')}`] || '—';
    }
    const status = document.createElement('p');
    status.className = 'p-4 mb-0';
    status.textContent = googlePreviewUrl ? 'Loading Google Drive preview…' : 'Loading PDF preview…';
    const frame = document.createElement('iframe');
    frame.className = 'qams-pdf-preview w-100 border-0';
    frame.title = button.dataset.previewName;
    if (statusUrl && !googlePreviewUrl) {
      const request = new AbortController();
      previewRequest = request;
      status.textContent = 'Applying saved header and footer changes to the Google Drive file…';
      content.replaceChildren(status);
      previewModal.show(button);
      try {
        for (let attempt = 0; attempt < 40; attempt++) {
          if (attempt > 0) await new Promise(resolve => setTimeout(resolve, 1500));
          if (request.signal.aborted) return;
          const statusResponse = await fetch(statusUrl, { signal: request.signal, headers: { Accept: 'application/json' } });
          if (statusResponse.status !== 202 && !statusResponse.ok) continue;
          const drivePreview = await statusResponse.json();
          if (drivePreview.ready && drivePreview.url) {
            frame.src = drivePreview.url;
            frame.title = `${button.dataset.previewName} Google Drive preview`;
            content.replaceChildren(frame);
            return;
          }
        }
      } catch (failure) {
        if (!request.signal.aborted) status.textContent = failure.message || 'The Google Drive file is still being updated. Reopen the preview shortly.';
      }
      if (!request.signal.aborted) status.textContent = 'The Google Drive file is still being updated. Reopen the preview shortly.';
      return;
    }
    if (googlePreviewUrl) {
      frame.src = googlePreviewUrl;
      frame.title = `${button.dataset.previewName} Google Drive preview`;
      content.replaceChildren(frame);
      previewModal.show(button);
      return;
    }
    frame.addEventListener('load', () => {
      if (!frame.isConnected) return;
      status.remove();
      frame.hidden = false;
    }, { once: true });
    frame.hidden = true;
    frame.src = button.dataset.previewUrl;
    content.replaceChildren(status, frame);
    previewModal.show(button);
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
  const layoutControls = preview.querySelector('[data-preview-layout-controls]');
  const renderPdf = preview.querySelector('[data-preview-render-pdf]');
  const layoutStatus = preview.querySelector('[data-preview-layout-status]');
  let pending;
  let draftPdfUrl;
  let blankDraft;

  renderPdf?.addEventListener('click', async () => {
    if (!blankDraft || pending.signal.aborted) return;
    const request = pending;
    const url = new URL(blankDraft.url);
    url.searchParams.set('layout', 'pdf');
    renderPdf.disabled = true;
    layoutStatus.textContent = 'Rendering PDF layout…';
    try {
      const response = await fetch(url, {
        method: 'POST', body: blankDraft.data, signal: request.signal, headers: { Accept: 'application/json' }
      });
      if (!response.ok || response.redirected) throw new Error('PDF layout unavailable');
      const pdf = await response.blob();
      if (request.signal.aborted) return;
      if (pdf.type !== 'application/pdf') throw new Error('PDF layout unavailable');
      draftPdfUrl = URL.createObjectURL(pdf);
      const frame = document.createElement('iframe');
      frame.className = 'quality-form-word-preview';
      frame.title = 'Draft header and footer on a blank form';
      frame.src = draftPdfUrl;
      content.replaceChildren(frame);
      layoutControls.hidden = true;
    } catch {
      if (!request.signal.aborted) layoutStatus.textContent = 'The PDF layout could not be rendered. Try again.';
    } finally {
      if (!request.signal.aborted) renderPdf.disabled = false;
    }
  });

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
    blankDraft = null;
    if (layoutControls) layoutControls.hidden = true;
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
      const frame = await wordPreview(file, { fitWidth: Boolean(form), branding: Boolean(form), honorTypography: Boolean(form) });
      if (request.signal.aborted) return;
      const label = document.createElement('p');
      label.className = 'small text-body-secondary mb-2';
      label.textContent = (form ? 'Unpublished changes. ' : '') + 'Word may paginate the form differently.';
      content.replaceChildren(label, frame);
      if (form && trigger.hasAttribute('data-preview-layout') && layoutControls) {
        blankDraft = { url: trigger.dataset.previewUrl, data: options.body };
        layoutStatus.textContent = '';
        renderPdf.disabled = false;
        layoutControls.hidden = false;
      }
    } catch {
      if (!request.signal.aborted) content.textContent = 'The preview could not be loaded. Close the preview and try again.';
    }
  });

  preview.addEventListener('hidden.bs.modal', () => {
    pending?.abort();
    blankDraft = null;
    if (layoutControls) layoutControls.hidden = true;
    content.replaceChildren();
    if (draftPdfUrl) {
      URL.revokeObjectURL(draftPdfUrl);
      draftPdfUrl = null;
    }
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
  const done = progress.querySelector('[data-progress-done]');
  let selected = [];
  let previewing;
  let importing = false;

  input.form.addEventListener('submit', async event => {
    event.preventDefault();
    if (importing) return;
    importing = true;
    submit.disabled = true;
    const form = event.currentTarget;
    const data = new FormData(form);
    const items = new Map();
    const statuses = {
      waiting: ['Waiting', 'secondary'],
      uploading: ['Importing', 'primary'],
      imported: ['Imported', 'success'],
      duplicates: ['Duplicate', 'secondary'],
      skipped: ['Skipped', 'warning'],
      failed: ['Failed', 'danger']
    };
    let total;
    let processed = 0;
    let destination;
    let result;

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
      const [text, color] = statuses[status];
      badge.className = `badge bg-label-${color} flex-shrink-0`;
      badge.textContent = text;
    };
    const updateBar = percent => {
      bar.classList.remove('w-100');
      bar.style.width = `${percent}%`;
      bar.parentElement.setAttribute('aria-valuenow', percent);
      percentage.textContent = `${percent}%`;
      percentage.hidden = false;
    };

    progressList.replaceChildren();
    bar.className = 'progress-bar progress-bar-striped progress-bar-animated w-100';
    bar.style.removeProperty('width');
    bar.parentElement.removeAttribute('aria-valuenow');
    message.textContent = 'Uploading your selection to QAMS…';
    percentage.hidden = true;
    done.parentElement.hidden = true;
    if (!selected.some(file => /\.zip$/i.test(file.name))) {
      selected.forEach((file, id) => showFile({ id, name: file.name, status: 'waiting' }));
    }
    await new Promise(resolve => {
      importer.addEventListener('hidden.bs.modal', resolve, { once: true });
      importModal.hide();
    });
    progressModal.show();

    let complete = false;
    const receive = event => {
      if (event.type === 'total') {
        total = event.total;
        bar.classList.remove('progress-bar-striped', 'progress-bar-animated');
        updateBar(0);
        message.textContent = `0 of ${total} files processed`;
      } else if (event.type === 'file') {
        showFile(event);
        if (event.status !== 'uploading') processed++;
        if (total) updateBar(Math.round(processed / total * 100));
        message.textContent = `${processed} of ${total} files processed`;
      } else if (event.type === 'complete') {
        result = event.summary;
        updateBar(100);
        destination = event.url;
        complete = true;
      } else if (event.type === 'error') {
        throw new Error(event.message);
      }
    };

    try {
      const response = await fetch(form.action, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-Quality-Forms-Progress': '1' },
        body: data
      });
      if (!response.ok || !response.body || !response.headers.get('Content-Type')?.startsWith('application/x-ndjson')) {
        const problem = await response.json().catch(() => null);
        throw new Error(problem?.message || 'The import could not start.');
      }
      const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
      let pending = '';
      try {
        for (;;) {
          const { value, done: finished } = await reader.read();
          if (finished) break;
          const lines = (pending + value).split('\n');
          pending = lines.pop();
          for (const line of lines) if (line.trim()) receive(JSON.parse(line));
        }
      } finally {
        await reader.cancel();
      }
      if (!complete) throw new Error('The import connection ended early. Check the list for files already imported.');
    } catch (failure) {
      message.textContent = failure.message || 'The import could not finish.';
    } finally {
      bar.classList.remove('progress-bar-animated');
    }

    if (complete) {
      await new Promise(resolve => {
        progress.addEventListener('hidden.bs.modal', resolve, { once: true });
        progressModal.hide();
      });
      const { imported, duplicates, skipped, failed } = result;
      const hasIssues = Boolean(skipped || failed);
      const details = [`${imported} imported`];
      if (duplicates) details.push(`${duplicates} duplicates`);
      if (skipped) details.push(`${skipped} skipped`);
      if (failed) details.push(`${failed} failed`);
      await Swal.fire({
        icon: hasIssues ? 'warning' : imported ? 'success' : 'info',
        title: hasIssues ? 'Import complete with issues' : imported ? 'Import complete' : 'No new forms imported',
        text: details.join(' · '),
        confirmButtonText: 'View forms',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' },
        returnFocus: false
      });
      window.location.assign(destination);
    } else {
      done.parentElement.hidden = false;
      done.focus();
      done.onclick = () => {
        importing = false;
        submit.disabled = !selected.length;
        progress.addEventListener('hidden.bs.modal', () => importModal.show(), { once: true });
        progressModal.hide();
      };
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
    } else if (combined.length > 20) {
      error.textContent = 'Select up to 20 Word or PDF files.';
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
