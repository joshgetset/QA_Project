const tableSectionSelector = '[data-ajax-table-pagination]';
let activeRequest;

const replaceTableSection = (currentSection, nextSection) => {
  const currentTable = currentSection.querySelector('.table-responsive');
  const nextTable = nextSection.querySelector('.table-responsive');
  const currentFooter = currentSection.querySelector('.card-footer');
  const nextFooter = nextSection.querySelector('.card-footer');

  if (currentTable && nextTable) currentTable.replaceWith(nextTable);
  else if (currentTable) currentTable.remove();
  else if (nextTable) currentSection.append(nextTable);

  if (currentFooter && nextFooter) currentFooter.replaceWith(nextFooter);
  else if (currentFooter) currentFooter.remove();
  else if (nextFooter) currentSection.append(nextFooter);
};

const loadTablePage = async (url, { sectionId, updateHistory = false } = {}) => {
  activeRequest?.controller.abort();
  activeRequest?.sections.forEach(section => section.removeAttribute('aria-busy'));
  const request = new AbortController();
  const currentSections = sectionId
    ? [document.getElementById(sectionId)].filter(Boolean)
    : [...document.querySelectorAll(tableSectionSelector)];
  activeRequest = { controller: request, sections: currentSections };
  const viewportAnchors = new Map(currentSections.map(section => {
    const anchor = section.querySelector('.table-responsive') ?? section;
    return [section.id, anchor.getBoundingClientRect().top];
  }));
  currentSections.forEach(section => section.setAttribute('aria-busy', 'true'));

  try {
    const response = await fetch(url, {
      signal: request.signal,
      headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
    });
    if (!response.ok || response.redirected) throw new Error('The table page could not be loaded.');

    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (request.signal.aborted) return;

    for (const currentSection of currentSections) {
      const nextSection = page.getElementById(currentSection.id);
      if (!nextSection) throw new Error('The requested table was not found.');
      replaceTableSection(currentSection, nextSection);
    }

    if (updateHistory && url.href !== window.location.href) history.pushState(null, '', url);

    if (sectionId) {
      const section = document.getElementById(sectionId);
      const anchor = section?.querySelector('.table-responsive') ?? section;
      const previousTop = viewportAnchors.get(sectionId);
      if (anchor && previousTop !== undefined) {
        window.scrollTo(window.scrollX, window.scrollY + anchor.getBoundingClientRect().top - previousTop);
      }
    }
  } catch (error) {
    if (!request.signal.aborted) console.error(error);
  } finally {
    if (!request.signal.aborted) currentSections.forEach(section => section.removeAttribute('aria-busy'));
  }
};

document.addEventListener('click', event => {
  const link = event.target.closest(`${tableSectionSelector} .card-footer a.page-link`);
  if (!link || event.defaultPrevented || event.button !== 0
    || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

  const section = link.closest(tableSectionSelector);
  if (!section?.id) return;
  event.preventDefault();
  loadTablePage(new URL(link.href), { sectionId: section.id, updateHistory: true });
});

window.addEventListener('popstate', () => {
  loadTablePage(new URL(window.location.href));
});
