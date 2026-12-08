/**
 * @file
 * Escape on the Members face's in-place confirmation is its Cancel.
 */
(() => {
  // Cancel is a submit of the form, so Escape presses it.
  document.addEventListener('keydown', (event) => {
    const cancel = event.key === 'Escape' && document.querySelector('[data-members-confirm][open] [name^="cancel_remove_"]');
    if (cancel) {
      event.preventDefault();
      cancel.click();
    }
  });
})();
