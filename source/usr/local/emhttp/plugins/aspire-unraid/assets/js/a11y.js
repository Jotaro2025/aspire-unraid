/**
 * Aspire Unraid Plugin - Modal Accessibility Enhancer
 * Adds ARIA dialog semantics, focus trapping, focus restoration and accessible
 * names for icon-only controls without touching each modal's open/close code.
 */
(function () {
  'use strict';

  const FOCUSABLE_SELECTOR =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  let lastFocused = null;
  let openModal = null;

  function getFocusable(container) {
    if (!container) return [];
    return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter(
      (el) => el.offsetParent !== null || el === document.activeElement
    );
  }

  function decorateModal(modal) {
    if (!modal || modal.dataset.a11yReady === '1') return;
    const content = modal.querySelector('.aspire-modal-content');
    if (!content) return;
    content.setAttribute('role', 'dialog');
    content.setAttribute('aria-modal', 'true');
    content.setAttribute('tabindex', '-1');
    const heading = content.querySelector('.aspire-modal-header h4, h4, h3');
    const label = heading ? heading.textContent.trim() : (modal.id || 'Dialog');
    if (!content.hasAttribute('aria-label')) {
      content.setAttribute('aria-label', label);
    }
    modal.dataset.a11yReady = '1';
  }

  function handleVisibility(modal) {
    const isOpen = modal.style.display !== 'none' && modal.style.display !== '';
    if (isOpen && openModal !== modal) {
      if (openModal) handleClosed(openModal);
      decorateModal(modal);
      openModal = modal;
      lastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
      modal.setAttribute('aria-hidden', 'false');
      requestAnimationFrame(() => {
        const content = modal.querySelector('.aspire-modal-content');
        if (!content) return;
        const focusables = getFocusable(content);
        if (focusables.length > 0) {
          focusables[0].focus({ preventScroll: true });
        } else {
          content.focus({ preventScroll: true });
        }
      });
    } else if (!isOpen && openModal === modal) {
      handleClosed(modal);
    }
  }

  function handleClosed(modal) {
    modal.setAttribute('aria-hidden', 'true');
    if (openModal === modal) openModal = null;
    if (lastFocused && document.contains(lastFocused)) {
      try {
        lastFocused.focus({ preventScroll: true });
      } catch {}
    }
    lastFocused = null;
  }

  function init() {
    document.querySelectorAll('.aspire-modal').forEach((modal) => {
      decorateModal(modal);
      if (modal.style.display === 'none') {
        modal.setAttribute('aria-hidden', 'true');
      }
      const observer = new MutationObserver(() => handleVisibility(modal));
      observer.observe(modal, { attributes: true, attributeFilter: ['style'] });
      handleVisibility(modal);
    });

    // Give icon-only controls an accessible name derived from their title attribute.
    document.querySelectorAll('button').forEach((btn) => {
      const txt = (btn.textContent || '').trim();
      const title = btn.getAttribute('title');
      if ((!txt || txt === '×' || txt === '?' || txt === '⌘K') && title && !btn.hasAttribute('aria-label')) {
        btn.setAttribute('aria-label', title);
      }
    });

    // Focus trap (Tab / Shift+Tab) for the topmost open modal.
    document.addEventListener(
      'keydown',
      (e) => {
        if (e.key !== 'Tab') return;
        const active = openModal || Array.from(document.querySelectorAll('.aspire-modal')).find((m) => m.style.display !== 'none');
        if (!active) return;
        const content = active.querySelector('.aspire-modal-content');
        const focusables = getFocusable(content);
        if (focusables.length === 0) {
          e.preventDefault();
          content && content.focus();
          return;
        }
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey && (document.activeElement === first || !content.contains(document.activeElement))) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault();
          first.focus();
        }
      },
      true
    );
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
