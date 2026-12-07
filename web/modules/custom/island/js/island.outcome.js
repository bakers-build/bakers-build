/**
 * @file
 * The client half of a save's outcome: focus after a swap, a failed request.
 *
 * An answer marks the element focus belongs on with `data-island-focus` (an
 * element id); the swap replaced whatever had focus. A POST that never got an
 * answer (5xx, network error, timeout, abort) says so at the form that sent
 * it, as an error bar the page's messages place provides as a template.
 * Autosaving forms answer at their field instead (bb_core/form_save).
 */
((Drupal, once) => {
  const FAILURE = '[data-island-failure]';

  /**
   * Shows the failure at the form, once, until its next input or request.
   *
   * @param {HTMLFormElement} form
   *   The form whose request failed.
   */
  const fail = (form) => {
    form.querySelectorAll(FAILURE).forEach((bar) => bar.remove());
    const template = document.getElementById('island-failure');
    const bar = template ? template.content.firstElementChild.cloneNode(true) : document.createElement('p');
    if (!template) {
      bar.setAttribute('role', 'alert');
      bar.textContent = Drupal.t('Not saved. Try again.');
    }
    bar.removeAttribute('id');
    bar.setAttribute('data-island-failure', '');
    form.prepend(bar);
  };

  ['htmx:responseError', 'htmx:sendError', 'htmx:timeout', 'htmx:sendAbort'].forEach((name) => {
    document.addEventListener(name, (event) => {
      const form = event.detail?.elt?.closest?.('form');
      if (form && !form.matches('[data-form-autosave]') && event.detail.requestConfig?.verb === 'post') {
        fail(form);
      }
    });
  });

  // A new attempt makes the failure stale.
  ['input', 'change', 'htmx:beforeRequest'].forEach((name) => {
    document.addEventListener(name, (event) => {
      event.target.closest?.('form')?.querySelectorAll(FAILURE).forEach((bar) => bar.remove());
    });
  });

  // An answer that swaps nothing in names its focus target in HX-Trigger:
  // {"island:focus": {"id": "…"}}.
  document.addEventListener('island:focus', (event) => {
    document.getElementById(event.detail?.id)?.focus();
  });

  Drupal.behaviors.islandOutcome = {
    attach(context) {
      const selector = '[data-island-focus]';
      const marked = [...(context.matches?.(selector) ? [context] : []), ...(context.querySelectorAll?.(selector) ?? [])];
      marked.forEach((element) => {
        // Consumed rather than once()-keyed: a swap may keep the element and
        // only change the attribute.
        const id = element.dataset.islandFocus;
        element.removeAttribute('data-island-focus');
        document.getElementById(id)?.focus();
      });
    },
  };
})(Drupal, once);
