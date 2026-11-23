import JSZip from 'jszip';

const wp = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
const wps = 'http://schemas.microsoft.com/office/word/2010/wordprocessingShape';
const drawing = 'http://schemas.openxmlformats.org/drawingml/2006/main';
const markup = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
const first = (node, ns, name) => node?.getElementsByTagNameNS(ns, name)[0];
const points = value => value === null || value === undefined ? NaN : Number(value) / 12700;

function removeDuplicatePageBreaks(xml, word) {
  const body = first(xml, word, 'body');
  let manualBreak = false;
  let changed = false;
  for (const paragraph of body?.children || []) {
    if (paragraph.namespaceURI !== word || paragraph.localName !== 'p') {
      manualBreak = false;
      continue;
    }
    for (const child of paragraph.children) {
      if (child.namespaceURI !== word || child.localName !== 'r') {
        if (child.localName !== 'pPr' || first(child, word, 'sectPr')) manualBreak = false;
        continue;
      }
      for (const element of [...child.children]) {
        if (element.namespaceURI === word && element.localName === 'rPr') continue;
        if (element.namespaceURI === word && element.localName === 'lastRenderedPageBreak' && manualBreak) {
          // Word recorded a page it had already started with the explicit break.
          element.remove();
          changed = true;
          continue;
        }
        manualBreak = element.namespaceURI === word && element.localName === 'br' && element.getAttributeNS(word, 'type') === 'page';
      }
    }
  }
  return changed;
}

function prepareTableIndents(xml, word) {
  let changed = false;
  for (const properties of xml.getElementsByTagNameNS(word, 'tblPr')) {
    const indent = first(properties, word, 'tblInd');
    const offset = indent?.getAttributeNS(word, 'w');
    const alignment = first(properties, word, 'jc')?.getAttributeNS(word, 'val');
    if (indent?.getAttributeNS(word, 'type') !== 'dxa' || !/^-?\d+$/.test(offset)
      || (alignment && !['left', 'start'].includes(alignment)) || first(properties, word, 'tblpPr')) continue;
    // The browser renderer reads paragraph-style indentation attributes on table indents.
    indent.setAttributeNS(word, 'w:start', offset);
    changed = true;
  }
  return changed;
}

export async function preparePreviewBoxes(blob, { deduplicatePageBreaks = false } = {}) {
  const archive = await JSZip.loadAsync(blob);
  const part = archive.file('word/document.xml');
  if (!part) return { data: blob, boxes: [] };
  const xml = new DOMParser().parseFromString(await part.async('string'), 'application/xml');
  const word = xml.documentElement.namespaceURI;
  const breaksChanged = deduplicatePageBreaks && removeDuplicatePageBreaks(xml, word);
  const indentsChanged = prepareTableIndents(xml, word);
  const boxes = [];
  const markerPrefix = 'QamsPreviewBox_' + crypto.getRandomValues(new Uint32Array(1))[0] + '_';
  for (const alternate of [...xml.getElementsByTagNameNS(markup, 'AlternateContent')]) {
    const anchor = first(first(alternate, markup, 'Choice'), wp, 'anchor');
    const shape = first(anchor, wps, 'wsp');
    const properties = first(shape, wps, 'spPr');
    const textbox = first(shape, wps, 'txbx');
    const horizontal = first(anchor, wp, 'positionH');
    const vertical = first(anchor, wp, 'positionV');
    if (!textbox || textbox.textContent.trim() || textbox.querySelector('*|drawing, *|pict, *|tbl')
      || !first(properties, drawing, 'noFill') || first(properties, drawing, 'prstGeom')?.getAttribute('prst') !== 'rect'
      || first(properties, drawing, 'xfrm')?.hasAttribute('rot')
      || horizontal?.getAttribute('relativeFrom') !== 'column' || vertical?.getAttribute('relativeFrom') !== 'paragraph'
      || !(first(anchor, wp, 'wrapSquare') || first(anchor, wp, 'wrapTopAndBottom'))) continue;

    const run = alternate.parentElement;
    const paragraph = run?.parentElement;
    if (run?.localName !== 'r' || paragraph?.localName !== 'p'
      || [...paragraph.children].some(child => child !== run && child.localName !== 'pPr')
      || [...run.children].some(child => child !== alternate && child.localName !== 'rPr')) continue;

    const extent = first(anchor, wp, 'extent');
    const line = first(properties, drawing, 'ln');
    const color = first(first(line, drawing, 'solidFill'), drawing, 'srgbClr')?.getAttribute('val');
    const width = points(extent?.getAttribute('cx'));
    const height = points(extent?.getAttribute('cy'));
    const left = points(first(horizontal, wp, 'posOffset')?.textContent);
    const top = points(first(vertical, wp, 'posOffset')?.textContent);
    const border = points(line?.getAttribute('w'));
    const bottom = points(anchor.getAttribute('distB')) || 0;
    if (!/^[0-9a-f]{6}$/i.test(color) || ![width, height, border].every(value => value > 0 && value <= 1440)
      || ![left, top, bottom].every(value => Number.isFinite(value) && Math.abs(value) <= 1440)) continue;

    const marker = markerPrefix + boxes.length;
    const text = xml.createElementNS(word, 'w:t');
    text.textContent = marker;
    alternate.replaceWith(text);
    boxes.push({ marker, width, height, left, top, bottom, border, color });
  }

  if (!boxes.length && !breaksChanged && !indentsChanged) return { data: blob, boxes };
  archive.file(part.name, new XMLSerializer().serializeToString(xml));
  return { data: await archive.generateAsync({ type: 'uint8array' }), boxes };
}

export function renderPreviewBoxes(rendered, boxes) {
  if (!boxes.length) return;
  const walker = rendered.createTreeWalker(rendered.body, NodeFilter.SHOW_TEXT);
  const markers = new Map(boxes.map(box => [box.marker, box]));
  const anchors = [];
  for (let text = walker.nextNode(); text; text = walker.nextNode()) {
    const box = markers.get(text.data);
    const paragraph = text.parentElement?.closest('p');
    if (box && paragraph) anchors.push([text, paragraph, box]);
  }
  for (const [text, paragraph, box] of anchors) {
    text.remove();
    const wrapper = rendered.createElement('div');
    wrapper.dataset.wordTextBoxAnchor = '';
    wrapper.style.position = 'relative';
    wrapper.style.minHeight = `${Math.max(0, box.top + box.height + box.bottom)}pt`;
    paragraph.before(wrapper);
    let next = paragraph.nextElementSibling;
    wrapper.append(paragraph);
    // Word often reserves the drawing's space with empty paragraphs.
    while (next?.tagName === 'P' && !next.textContent.trim() && !next.querySelector('img, svg, canvas, [id], br')) {
      const following = next.nextElementSibling;
      wrapper.append(next);
      next = following;
    }
    const outline = rendered.createElement('div');
    outline.dataset.wordTextBox = '';
    outline.contentEditable = 'false';
    outline.setAttribute('aria-hidden', 'true');
    Object.assign(outline.style, {
      position: 'absolute',
      boxSizing: 'border-box',
      left: `${box.left}pt`,
      top: `${box.top}pt`,
      width: `${box.width}pt`,
      height: `${box.height}pt`,
      border: `${box.border}pt solid #${box.color}`,
      pointerEvents: 'none'
    });
    wrapper.append(outline);
  }
}
