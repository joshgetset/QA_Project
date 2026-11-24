import { Modal } from 'bootstrap';
import { renderAsync } from 'docx-preview';
import { preparePreviewBoxes, renderPreviewBoxes } from './custom/quality-form-preview-boxes';

const modal = document.querySelector('#quality-form-word-edit');
const fonts = new Set([...modal?.querySelectorAll('[data-word-font] option[value]:not([value=""])') || []].map(option => option.value));

function formatting(element, paragraph) {
  const style = element.ownerDocument.defaultView.getComputedStyle(element);
  let underlined = false;
  for (let current = element; current && paragraph.contains(current); current = current.parentElement) {
    underlined ||= current.ownerDocument.defaultView.getComputedStyle(current).textDecorationLine.includes('underline');
  }
  const rgb = style.color.match(/^rgb\((\d+), (\d+), (\d+)\)$/);
  return {
    bold: Number(style.fontWeight) >= 600,
    italic: style.fontStyle !== 'normal',
    underline: underlined,
    size: Math.round(parseFloat(style.fontSize) * 1.5),
    font: style.fontFamily.split(',')[0].trim().replace(/^["']|["']$/g, ''),
    color: rgb?.slice(1).map(value => Number(value).toString(16).padStart(2, '0')).join('')
  };
}

function alignment(paragraph) {
  const value = paragraph.ownerDocument.defaultView.getComputedStyle(paragraph).textAlign;
  return { start: 'left', end: 'right', justify: 'both' }[value] || value;
}

function editableParagraph(node) {
  const element = node?.nodeType === Node.ELEMENT_NODE ? node : node?.parentElement;
  return element?.closest('p[data-qf-paragraph]');
}

function segmentsFor(paragraph, original, originals) {
  const segments = [];
  const add = (text, element) => {
    if (!text) return;
    const source = element.closest('[data-qf-source-run]');
    const run = source ? Number(source.dataset.qfSourceRun) : undefined;
    const origin = source ? Number(source.dataset.qfSourceParagraph) : undefined;
    const initial = (originals.get(origin) || original).runs.get(run) || original.style;
    const style = formatting(element, paragraph);
    const properties = {};
    if (run !== undefined) properties.run = run;
    if (run !== undefined && origin !== original.index) properties.origin = origin;
    for (const [key, value] of Object.entries(style)) {
      if (value !== undefined && value !== initial[key] && (key !== 'font' || fonts.has(value))) properties[key] = value;
    }
    const previous = segments.at(-1);
    if (previous && Object.keys(properties).length === Object.keys(previous).length - 1
      && Object.entries(properties).every(([key, value]) => previous[key] === value)) {
      previous.text += text;
    } else {
      segments.push({ text, ...properties });
    }
  };

  const walk = element => {
    for (const node of element.childNodes) {
      if (node.nodeType === Node.TEXT_NODE) {
        add(node.data, element);
      } else if (node.tagName === 'BR') {
        if (node.nextSibling || node.parentNode !== paragraph) add('\n', element);
      } else if (node.tagName === 'SPAN' && node.dataset.qfTab !== undefined) {
        add('\t', node);
      } else if (node.nodeType === Node.ELEMENT_NODE) {
        walk(node);
      }
    }
  };
  walk(paragraph);
  return segments;
}

async function showDocument(frame, bytes) {
  const doc = frame.contentDocument;
  doc.open();
  doc.write(`<!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'">
    <style>
      body { margin: 0; background: #ececf0; }
      [data-qf-paragraph] { cursor: text; }
      #document:focus { outline: none; }
      font[size="1"] { font-size: 8pt; } font[size="2"] { font-size: 10pt; }
      font[size="3"] { font-size: 12pt; } font[size="4"] { font-size: 14pt; }
      font[size="5"] { font-size: 18pt; } font[size="6"] { font-size: 24pt; }
      font[size="7"] { font-size: 36pt; }
    </style></head><body><div id="document"></div></body></html>`);
  doc.close();
  const body = doc.querySelector('#document');
  const { data, boxes } = await preparePreviewBoxes(bytes);
  await renderAsync(data, body, undefined, {
    className: 'qf-word',
    useBase64URL: true,
    renderAltChunks: false,
    ignoreLastRenderedPageBreak: true,
    renderChanges: false,
    experimental: true
  });
  doc.querySelectorAll('a[href]').forEach(link => link.removeAttribute('href'));

  const paragraphs = new Map();
  for (const marker of doc.querySelectorAll('article span[id^="QamsBody_"]')) {
    const paragraph = marker.closest('p');
    if (!paragraph || !/^QamsBody_\d+$/.test(marker.id)) continue;
    const index = Number(marker.id.slice('QamsBody_'.length));
    const original = { index, style: formatting(paragraph, paragraph), align: alignment(paragraph), runs: new Map() };
    marker.remove();
    for (const runMarker of paragraph.querySelectorAll(`span[id^="QamsRun_${index}_"]`)) {
      const run = Number(runMarker.id.split('_').at(-1));
      const span = runMarker.nextElementSibling;
      if (span?.tagName === 'SPAN') {
        span.dataset.qfSourceRun = run;
        span.dataset.qfSourceParagraph = index;
        original.runs.set(run, formatting(span, paragraph));
      }
      runMarker.remove();
    }
    paragraph.querySelectorAll('span.qf-word-tab-stop').forEach(tab => { tab.dataset.qfTab = ''; });
    paragraph.dataset.qfParagraph = index;
    paragraphs.set(index, original);
    original.segments = JSON.stringify(segmentsFor(paragraph, original, paragraphs));
  }
  renderPreviewBoxes(doc, boxes);
  for (const element of body.querySelectorAll('header, footer, article p:not([data-qf-paragraph]), article img, article svg, article math, article > :not(p, table, [data-word-text-box-anchor])')) {
    element.contentEditable = 'false';
  }
  body.contentEditable = 'true';
  return { doc, body, paragraphs };
}

if (modal) {
  const instance = Modal.getOrCreateInstance(modal);
  const title = modal.querySelector('.modal-title');
  const frame = modal.querySelector('[data-word-page]');
  const toolbar = modal.querySelector('[data-word-toolbar]');
  const status = modal.querySelector('[data-word-status]');
  const save = modal.querySelector('[data-word-save]');
  const hint = 'Click the document to edit. Select text across paragraphs or press Ctrl+A to format the body.';
  let session;

  function changes() {
    const result = [];
    const groups = new Map();
    for (const paragraph of session?.body?.querySelectorAll('p[data-qf-paragraph]') || []) {
      const index = Number(paragraph.dataset.qfParagraph);
      if (!groups.has(index)) groups.set(index, []);
      groups.get(index).push(paragraph);
    }
    for (const [index, original] of session?.paragraphs || []) {
      const group = groups.get(index);
      if (!group) {
        result.push({ index, remove: true });
        continue;
      }
      const [first, ...following] = group.map(paragraph => {
        const change = { segments: segmentsFor(paragraph, original, session.paragraphs) };
        const align = alignment(paragraph);
        if (align !== original.align && ['left', 'center', 'right', 'both'].includes(align)) change.align = align;
        return change;
      });
      if (JSON.stringify(first.segments) !== original.segments || first.align || following.length) {
        result.push({ index, ...first, ...(following.length ? { following } : {}) });
      }
    }
    return result;
  }

  function updateSelection() {
    if (!session?.doc) return;
    const selection = session.doc.getSelection();
    const paragraph = editableParagraph(selection.anchorNode);
    if (!selection.rangeCount || !session.body.contains(selection.anchorNode) || !session.body.contains(selection.focusNode)) return;
    session.range = selection.getRangeAt(0).cloneRange();
    for (const button of toolbar.querySelectorAll('[aria-pressed]')) {
      const command = button.dataset.wordCommand;
      const expected = { justifyLeft: 'left', justifyCenter: 'center', justifyRight: 'right', justifyFull: 'both' }[command];
      const pressed = expected ? Boolean(paragraph && alignment(paragraph) === expected) : session.doc.queryCommandState(command);
      button.setAttribute('aria-pressed', String(pressed));
      button.classList.toggle('active', pressed);
    }
  }

  function command(name, value) {
    const range = session?.range;
    if (!range?.startContainer.isConnected) return;
    const { doc } = session;
    session.body.focus({ preventScroll: true });
    const selection = doc.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    const align = { justifyLeft: 'left', justifyCenter: 'center', justifyRight: 'right', justifyFull: 'justify' }[name];
    if (align) {
      for (const paragraph of session.body.querySelectorAll('p[data-qf-paragraph]')) {
        if (range.intersectsNode(paragraph)) paragraph.style.textAlign = align;
      }
    } else {
      doc.execCommand(name, false, value);
    }
    save.disabled = changes().length === 0;
    updateSelection();
  }

  toolbar.querySelectorAll('[data-word-command]').forEach(button => {
    button.addEventListener('pointerdown', event => event.preventDefault());
    button.addEventListener('click', () => command(button.dataset.wordCommand));
  });
  const fontSize = toolbar.querySelector('[data-word-size]');
  const fontFamily = toolbar.querySelector('[data-word-font]');
  fontFamily?.addEventListener('change', () => {
    if (fontFamily.value) command('fontName', fontFamily.value);
    fontFamily.value = '';
  });
  fontSize.addEventListener('change', () => {
    if (fontSize.value) command('fontSize', fontSize.value);
    fontSize.value = '';
  });
  toolbar.querySelector('[data-word-color]').addEventListener('change', event => command('foreColor', event.target.value));

  function editableRange(range) {
    const first = editableParagraph(range?.startContainer);
    const last = editableParagraph(range?.endContainer);
    if (!first || !last || first.parentElement !== last.parentElement) return false;
    for (let paragraph = first; paragraph; paragraph = paragraph.nextElementSibling) {
      if (!paragraph.matches('p[data-qf-paragraph]')) return false;
      if (paragraph === last) return true;
    }
    return false;
  }

  async function open(button) {
    const current = { button, url: button.dataset.wordEditUrl, abort: new AbortController() };
    session = current;
    title.textContent = 'Edit File · ' + button.dataset.wordEditName;
    status.textContent = 'Opening Word document…';
    toolbar.inert = true;
    save.disabled = true;
    frame.hidden = true;
    instance.show();
    try {
      const response = await fetch(current.url, { signal: current.abort.signal, headers: { Accept: 'application/json' } });
      const revision = response.headers.get('X-Quality-Form-Revision');
      if (!response.ok || revision === null) throw new Error('The Word document could not be opened.');
      const bytes = await response.arrayBuffer();
      if (session !== current) return;
      frame.hidden = false;
      Object.assign(current, await showDocument(frame, bytes), { revision: Number(revision) });
      if (session !== current) return;
      const { doc, body, paragraphs } = current;
      doc.addEventListener('selectionchange', updateSelection);
      doc.addEventListener('input', () => { save.disabled = changes().length === 0; });
      doc.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') {
          event.preventDefault();
          const selection = doc.getSelection();
          const fields = body.querySelectorAll('p[data-qf-paragraph]');
          if (fields.length) selection.setBaseAndExtent(fields[0], 0, fields[fields.length - 1], fields[fields.length - 1].childNodes.length);
        }
        if (event.key === 'Escape') instance.hide();
      });
      doc.addEventListener('paste', event => {
        event.preventDefault();
        const selection = doc.getSelection();
        if (!selection.rangeCount || !editableRange(selection.getRangeAt(0))) return;
        const lines = event.clipboardData.getData('text/plain').split(/\r\n?|\n/);
        lines.forEach((line, index) => {
          if (index) doc.execCommand('insertParagraph');
          if (line) doc.execCommand('insertText', false, line);
        });
      });
      doc.addEventListener('beforeinput', event => {
        if (/^(format|history)/.test(event.inputType)) return;
        const selection = doc.getSelection();
        const range = event.getTargetRanges()[0] || (selection.rangeCount && selection.getRangeAt(0));
        if (!editableRange(range)) event.preventDefault();
      });
      doc.addEventListener('drop', event => event.preventDefault());
      toolbar.inert = paragraphs.size === 0;
      status.textContent = paragraphs.size ? hint : 'This document has no body text or table cells that can be edited here.';
    } catch (error) {
      if (session !== current || error.name === 'AbortError') return;
      frame.hidden = true;
      status.textContent = 'The Word document could not be opened.';
    }
  }

  document.addEventListener('click', event => {
    const button = event.target.closest('[data-word-edit-url]');
    if (button) open(button);
  });
  modal.addEventListener('hide.bs.modal', event => {
    if (session?.saving || (changes().length && !window.confirm('Discard unsaved changes?'))) event.preventDefault();
  });
  modal.addEventListener('hidden.bs.modal', () => {
    const trigger = session?.button.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]');
    session?.abort.abort();
    session = null;
    frame.src = 'about:blank';
    trigger?.focus();
  });

  save.addEventListener('click', async () => {
    const current = session;
    const paragraphs = changes();
    if (!current || !paragraphs.length) return;
    current.saving = true;
    save.disabled = true;
    toolbar.inert = true;
    frame.inert = true;
    status.textContent = 'Saving changes…';
    try {
      const response = await fetch(current.url, {
        method: 'PATCH',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
        },
        body: JSON.stringify({ base_revision: current.revision, paragraphs })
      });
      if (response.status === 409) throw new Error('A newer revision was saved. Copy your changes before reopening the file.');
      if (!response.ok || response.redirected) throw new Error('Changes could not be saved. Your edits are still in the editor.');
      await response.json();
      current.saved = true;
    } catch (error) {
      status.textContent = error.message;
    } finally {
      current.saving = false;
      frame.inert = false;
      if (current.saved) {
        current.paragraphs.clear();
        modal.addEventListener('hidden.bs.modal', () => {
          current.button.closest('tr')?.querySelector('[data-form-preview]')?.click();
        }, { once: true });
        instance.hide();
      } else {
        toolbar.inert = false;
        save.disabled = changes().length === 0;
      }
    }
  });
}
