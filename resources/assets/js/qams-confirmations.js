import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';

const primaryColor = getComputedStyle(document.documentElement).getPropertyValue('--bs-primary').trim();

const confirmationOptions = {
  icon: 'question',
  iconColor: primaryColor,
  showCancelButton: true,
  confirmButtonColor: primaryColor,
  cancelButtonColor: '#6c757d',
  scrollbarPadding: getComputedStyle(document.documentElement).scrollbarGutter !== 'stable',
  reverseButtons: true,
  focusCancel: true
};

document.querySelectorAll('[data-confirm-pillar]').forEach(form => {
  const select = form.querySelector('[data-current-value]');

  if (!(select instanceof HTMLSelectElement)) {
    throw new Error('The pillar selector is missing its current value.');
  }

  let confirmationOpen = false;

  select.addEventListener('change', async () => {
    const previousValue = select.dataset.currentValue;
    const nextValue = select.value;

    if (confirmationOpen || !previousValue || nextValue === previousValue) return;

    confirmationOpen = true;
    select.blur();
    await new Promise(resolve => requestAnimationFrame(resolve));
    let result;

    try {
      result = await Swal.fire({
        ...confirmationOptions,
        title: 'Change pillar?',
        text: `Switch to the ${nextValue} pillar?`,
        confirmButtonText: 'Change pillar',
        cancelButtonText: 'Cancel'
      });
    } finally {
      confirmationOpen = false;
    }

    if (result.isConfirmed) {
      select.dataset.currentValue = nextValue;
      form.requestSubmit();
      return;
    }

    select.value = previousValue;
  });
});

const openConfirmations = new WeakSet();

document.addEventListener('submit', async event => {
  const form = event.target;
  if (!form.matches('[data-confirm-logout], [data-confirm-quality-form-delete], [data-confirm-quality-forms-delete-all]')) return;
  const documentName = form.dataset.confirmQualityFormDelete;
  const deleteAll = form.hasAttribute('data-confirm-quality-forms-delete-all');
  const deleting = documentName !== undefined || deleteAll;
  const formCount = Number.parseInt(form.dataset.qualityFormCount || '0', 10);

  event.preventDefault();
  if (openConfirmations.has(form)) return;
  openConfirmations.add(form);
  let result;

  try {
    result = await Swal.fire({
      ...confirmationOptions,
      ...(deleting && {
        icon: 'warning',
        iconColor: getComputedStyle(document.documentElement).getPropertyValue('--bs-danger').trim(),
        confirmButtonColor: getComputedStyle(document.documentElement).getPropertyValue('--bs-danger').trim()
      }),
      title: deleteAll ? 'Delete all Quality Forms?' : deleting ? 'Delete form?' : 'Log out?',
      text: deleteAll
        ? `This permanently removes ${formCount.toLocaleString()} Quality Form record(s) from the databases and moves their Google Drive files to trash.`
        : deleting ? 'This also moves the Google Drive file to trash.' : 'You will need to sign in again to continue.',
      confirmButtonText: deleteAll ? 'Delete all forms' : deleting ? 'Delete form' : 'Log out',
      cancelButtonText: 'Cancel'
    });
  } finally {
    openConfirmations.delete(form);
  }

  if (result.isConfirmed) {
    if (!deleting) {
      HTMLFormElement.prototype.submit.call(form);
      return;
    }

    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      });
      const outcome = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(outcome.message || 'The form could not be deleted.');
      await Swal.fire({
        icon: 'success',
        title: deleteAll ? 'Quality Forms deleted' : 'Form deleted',
        text: outcome.message || (deleteAll
          ? 'The forms were removed from Google Drive and the databases.'
          : 'The form was deleted from Google Drive and the active library.'),
        confirmButtonText: 'Continue',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' }
      });
      window.location.assign(outcome.redirect || window.location.href);
    } catch (error) {
      await Swal.fire({
        icon: 'error',
        title: deleteAll ? 'Bulk deletion failed' : 'Deletion failed',
        text: error.message || 'The form could not be deleted from Google Drive and the library.',
        confirmButtonText: 'Close',
        buttonsStyling: false,
        customClass: { confirmButton: 'btn btn-primary' }
      });
    }
  }
});
