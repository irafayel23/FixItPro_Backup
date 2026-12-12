// ============================================================
// FixItPro2 — General JS Utilities (SweetAlert2 edition)
// ============================================================

// ── Universal Smooth Dialog Closing Helper (Impeccable) ─────
window.smoothCloseDialog = function(dialogEl, onClosed) {
  if (!dialogEl || !dialogEl.open) {
    if (typeof onClosed === 'function') onClosed();
    return;
  }
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    try { dialogEl.close(); } catch (_) {}
    if (typeof onClosed === 'function') onClosed();
    return;
  }
  dialogEl.classList.add('dialog-is-closing');
  let finished = false;
  const finalize = () => {
    if (finished) return;
    finished = true;
    dialogEl.classList.remove('dialog-is-closing');
    try { dialogEl.close(); } catch (_) {}
    if (typeof onClosed === 'function') onClosed();
  };
  const timer = setTimeout(finalize, 180);
  dialogEl.addEventListener('animationend', () => {
    clearTimeout(timer);
    finalize();
  }, { once: true });
};

// Customer booking forms and tracking reuse their own pages inside one dialog.
(() => {
  if (window.APP_USER_ROLE !== 'customer' || document.body.classList.contains('tracking-embedded')) return;
  let dialog, frame, opener, loadingTimer, activeReview = false, activeBookingId = null, closing = false;
  const trackingPath = (window.APP_BASE_URL || '') + '/customer/tracking.php';
  const reviewPath = (window.APP_BASE_URL || '') + '/customer/reviews.php';

  function trackingUrl(value) {
    try {
      const url = new URL(value, location.href);
      const parameter = url.pathname === reviewPath || url.searchParams.has('booking_id') ? 'booking_id' : 'id';
      if (url.origin !== location.origin || ![trackingPath, reviewPath].includes(url.pathname)
        || !/^[1-9]\d*$/.test(url.searchParams.get(parameter) || '')) return null;
      return url;
    } catch {
      return null;
    }
  }

  function frameControls() {
    return Array.from(frame?.contentDocument?.querySelectorAll('a[href],button,input,select,textarea,[tabindex]') || [])
      .filter(element => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length && !element.closest('[inert],[hidden]'));
  }

  function closeTracking(immediate = false) {
    if (!dialog?.open || closing) return;
    closing = true;
    releaseTracking(false);
    const finish = () => {
      closing = false;
      if (opener?.isConnected) opener.focus();
    };
    if (immediate === true || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      if (dialog.open) dialog.close();
      finish();
      return;
    }
    window.smoothCloseDialog(dialog, finish);
  }

  function releaseTracking(restoreFocus = true) {
    if (!frame) return;
    clearTimeout(loadingTimer);
    // Stop the existing controllers before detaching the iframe and its timers.
    if (frame.contentDocument) frame.contentWindow.dispatchEvent(new Event('pagehide'));
    frame.remove();
    frame = null;
    document.body.classList.remove('tracking-modal-open');
    if (restoreFocus && opener?.isConnected) opener.focus();
  }

  function openTracking(value, trigger = document.activeElement) {
    const url = trackingUrl(value);
    if (!url || typeof HTMLDialogElement === 'undefined') return false;
    const review = url.pathname === reviewPath;
    const pagePath = url.pathname;
    const bookingId = url.searchParams.get('booking_id') || url.searchParams.get('id');
    const title = review ? 'Rate & Review' : 'Track Worker';
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.id = 'customerTrackingModal';
      dialog.className = 'customer-tracking-modal';
      dialog.setAttribute('aria-labelledby', 'customerTrackingModalTitle');
      dialog.innerHTML = '<header class="tracking-modal-header"><h2 id="customerTrackingModalTitle">Track Worker</h2><button type="button" class="btn btn-ghost tracking-modal-close" aria-label="Close worker tracking">×</button></header><p class="tracking-modal-status" role="status"></p><div class="tracking-modal-frame"></div>';
      document.body.append(dialog);
      const close = dialog.querySelector('.tracking-modal-close');
      close.addEventListener('click', closeTracking);
      close.addEventListener('keydown', event => {
        if (event.key === 'Tab' && event.shiftKey) {
          const controls = frameControls();
          if (controls.length) { event.preventDefault(); controls.at(-1).focus(); }
        }
      });
      dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) closeTracking();
      });
      dialog.addEventListener('cancel', event => { event.preventDefault(); closeTracking(); });
      dialog.addEventListener('close', () => { if (!dialog.open) releaseTracking(); });
    }
    if (dialog.open) return true;
    activeReview = review;
    activeBookingId = Number(bookingId);
    dialog.id = review ? 'customerReviewModal' : 'customerTrackingModal';
    dialog.classList.toggle('customer-review-modal', review);
    dialog.querySelector('.tracking-modal-close').setAttribute('aria-label', review ? 'Close review' : 'Close worker tracking');
    opener = trigger?.closest?.('.swal2-popup') ? document.getElementById('notifBtn') : trigger;
    if (trigger?.closest?.('.swal2-popup')) window.Swal?.close();
    const status = dialog.querySelector('.tracking-modal-status');
    status.hidden = false;
    status.textContent = review ? 'Loading review form…' : 'Loading booking status…';
    const standalone = document.createElement('a');
    standalone.href = url.href;
    standalone.dataset.trackingStandalone = 'true';
    standalone.textContent = review ? 'Open review page' : 'Open tracking page';
    const showLoadError = message => { status.hidden = false; status.replaceChildren(document.createTextNode(message + ' '), standalone); };
    frame = document.createElement('iframe');
    const trackingFrame = frame;
    frame.title = title + ' for booking ' + bookingId;
    url.searchParams.set('modal', '1');
    frame.src = url.href;
    frame.addEventListener('load', () => {
      if (frame !== trackingFrame || !dialog.open) return;
      clearTimeout(loadingTimer);
      const doc = frame.contentDocument;
      if (!doc || frame.contentWindow.location.pathname !== pagePath) {
        showLoadError('Access could not be confirmed. Sign in again if needed.');
        if (doc) frame.contentWindow.dispatchEvent(new Event('pagehide'));
        frame.remove();
        return;
      }
      if (!doc.querySelector('.tracking-embedded-content')) {
        showLoadError('This booking page could not load. Please try opening it again.');
        frame.contentWindow.dispatchEvent(new Event('pagehide'));
        frame.remove();
        return;
      }
      status.hidden = true;
      frame.contentWindow.document.documentElement.dataset.theme = document.documentElement.dataset.theme || 'light';
      doc.addEventListener('keydown', event => {
        if (doc.querySelector('.swal2-popup:not(.swal2-toast),dialog[open]')) return;
        if (event.key === 'Escape') { event.preventDefault(); closeTracking(); }
        if (event.key === 'Tab') {
          const controls = frameControls();
          const boundary = event.shiftKey ? controls[0] : controls.at(-1);
          if (event.target === boundary || !controls.length) {
            event.preventDefault();
            dialog.querySelector('.tracking-modal-close').focus();
          }
        }
      });
    });
    frame.addEventListener('error', () => {
      if (frame === trackingFrame && dialog.open) showLoadError('This booking page could not load. Check your connection and try again.');
    });
    dialog.querySelector('.tracking-modal-frame').replaceChildren(frame);
    dialog.querySelector('h2').textContent = title + ' · Booking #' + bookingId;
    document.body.classList.add('tracking-modal-open');
    dialog.showModal();
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches && typeof dialog.animate === 'function') {
      dialog.animate(
        [{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'translateY(0)' }],
        { duration: 180, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' }
      );
    }
    loadingTimer = setTimeout(() => showLoadError('This booking page is taking longer than expected.'), 12000);
    dialog.querySelector('.tracking-modal-close').focus();
    return true;
  }

  document.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!link || link.hasAttribute('data-tracking-standalone') || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target === '_blank') return;
    if (openTracking(link.href, link)) event.preventDefault();
  });
  window.addEventListener('message', event => {
    if (!activeReview || !dialog?.open || event.origin !== location.origin || event.source !== frame?.contentWindow) return;
    if (event.data?.type === 'fixitpro:review-close') {
      closeTracking();
      return;
    }
    if (event.data?.type !== 'fixitpro:review-confirmed' || event.data.bookingId !== activeBookingId) return;
    document.querySelectorAll('a[href]').forEach(link => {
      const url = trackingUrl(link.href);
      if (!url || url.pathname !== reviewPath || Number(url.searchParams.get('booking_id')) !== activeBookingId) return;
      const reviewed = document.createElement('span');
      reviewed.className = 'badge badge-success';
      reviewed.textContent = 'Reviewed';
      reviewed.tabIndex = -1;
      reviewed.setAttribute('role', 'status');
      link.replaceWith(reviewed);
      if (opener === link) opener = reviewed;
    });
  });
  window.addEventListener('pagehide', () => closeTracking(true));
  window.FixItTrackingModal = { open: openTracking, close: closeTracking };
})();

// Global In-App Chat Modal (Customer & Worker)
(() => {
  if (document.body.classList.contains('tracking-embedded') || document.body.classList.contains('chat-embedded')) return;
  let dialog = null, frame = null, opener = null, activeBookingId = null, closing = false;
  const chatPath = (window.APP_BASE_URL || '') + '/chat.php';

  function chatUrl(value) {
    try {
      const url = new URL(value, location.href);
      if (url.origin !== location.origin) return null;
      if (!url.pathname.endsWith('/chat.php')) return null;
      const bookingId = url.searchParams.get('booking_id');
      if (!bookingId || !/^[1-9]\d*$/.test(bookingId)) return null;
      return url;
    } catch {
      return null;
    }
  }

  function closeChat(immediate = false) {
    if (!dialog?.open || closing) return;
    closing = true;
    releaseChat(false);
    const finish = () => {
      closing = false;
      if (opener?.isConnected) opener.focus();
    };
    if (immediate === true || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      if (dialog.open) dialog.close();
      finish();
      return;
    }
    window.smoothCloseDialog(dialog, finish);
  }

  function releaseChat(restoreFocus = true) {
    if (!frame) return;
    try {
      if (frame.contentDocument) frame.contentWindow.dispatchEvent(new Event('pagehide'));
    } catch (_) {}
    frame.remove();
    frame = null;
    document.body.classList.remove('chat-modal-open');
    if (restoreFocus && opener?.isConnected) opener.focus();
  }

  function openChat(value, trigger = document.activeElement) {
    const url = chatUrl(value);
    if (!url || typeof HTMLDialogElement === 'undefined') return false;
    const bookingId = url.searchParams.get('booking_id');
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.id = 'inAppChatModal';
      dialog.className = 'workflow-dialog in-app-chat-modal';
      dialog.setAttribute('aria-label', 'In-app chat conversation');
      dialog.innerHTML = '<div class="chat-modal-frame"></div>';
      document.body.append(dialog);

      dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
          closeChat();
        }
      });
      dialog.addEventListener('cancel', event => { event.preventDefault(); closeChat(); });
      dialog.addEventListener('close', () => { if (!dialog.open) releaseChat(); });
    }

    if (dialog.open) return true;
    activeBookingId = Number(bookingId);
    opener = trigger;

    const frameContainer = dialog.querySelector('.chat-modal-frame');
    frameContainer.innerHTML = '';
    frame = document.createElement('iframe');
    frame.title = `Chat for booking #${bookingId}`;
    url.searchParams.set('modal', '1');
    frame.src = url.href;

    frameContainer.appendChild(frame);
    document.body.classList.add('chat-modal-open');
    dialog.showModal();
    return true;
  }

  // Intercept any click on chat links across the application
  document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest('a[href]');
    if (!link || link.closest('.chat-workspace') || location.pathname.endsWith('/chat.php')) return;
    const url = chatUrl(link.href);
    if (!url) return;
    event.preventDefault();
    openChat(link.href, link);
  });

  window.addEventListener('message', event => {
    if (event.origin !== location.origin) return;
    if (event.data?.type === 'fixitpro:close-chat') closeChat();
  });

  window.addEventListener('pagehide', () => closeChat(true));
  window.FixItChatModal = { open: openChat, close: closeChat };
})();

// ── Global HTML Escape Helper ───────────────────────────────
function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
  })[character]);
}

// ── SweetAlert2 Dynamic Theme Helper ────────────────────────
function getSwalThemeConfig() {
  const isLight = document.documentElement.getAttribute('data-theme') === 'light';
  return {
    background: isLight ? '#FFFFFF' : '#171E2E',
    color: isLight ? '#0F172A' : '#F1F5F9',
    confirmButtonColor: '#047857',
    cancelButtonColor: isLight ? '#FFFFFF' : '#171E2E',
  };
}

const SwalDark = {
  fire: (opts = {}) => {
    const theme = getSwalThemeConfig();
    const popupClass = 'sw-popup' + (opts.customClass?.popup ? ' ' + opts.customClass.popup : '');
    const confirmClass = 'sw-btn-confirm' + (opts.isDanger ? ' sw-btn-danger' : '') + (opts.customClass?.confirmButton ? ' ' + opts.customClass.confirmButton : '');
    const cancelClass = 'sw-btn-cancel' + (opts.customClass?.cancelButton ? ' ' + opts.customClass.cancelButton : '');
    return Swal.fire({
      background: theme.background,
      color: theme.color,
      confirmButtonColor: opts.isDanger ? '#EF4444' : theme.confirmButtonColor,
      cancelButtonColor: theme.cancelButtonColor,
      showClass: {
        popup: 'swal2-modal-scale-in',
        backdrop: 'swal2-backdrop-smooth-in'
      },
      hideClass: {
        popup: 'swal2-modal-scale-out',
        backdrop: 'swal2-backdrop-smooth-out'
      },
      ...opts,
      customClass: {
        ...(opts.customClass || {}),
        popup: popupClass,
        confirmButton: confirmClass,
        cancelButton: cancelClass,
      }
    });
  }
};
window.FixItSwalDark = SwalDark;

const SwalToast = {
  fire: (opts = {}) => {
    if (typeof Swal === 'undefined') return Promise.resolve();
    const theme = getSwalThemeConfig();
    const isMobile = window.innerWidth <= 768;
    const toastType = String(opts.icon || 'info').toLowerCase();
    return Swal.fire({
      toast: true,
      position: isMobile ? 'top' : 'top-end',
      showConfirmButton: false,
      timer: 4000,
      timerProgressBar: true,
      background: theme.background,
      color: theme.color,
      customClass: {
        popup: `swal2-toast swal2-toast-type-${toastType}`,
      },
      ...opts
    });
  }
};

document.addEventListener('DOMContentLoaded', () => {

  // ── Universal Password Visibility Toggle ──────────────────
  document.querySelectorAll('input[type="password"]').forEach(pwdInput => {
    if (pwdInput.dataset.fxPwToggle === '1' || pwdInput.closest('.password-toggle-wrapper, .fx-pw-wrap')) return;
    const existingToggle = pwdInput.parentElement?.querySelector(':scope > .password-toggle-btn, :scope > .fx-pw-toggle, :scope > button[aria-label*="password" i]');
    if (existingToggle) return;
    pwdInput.dataset.fxPwToggle = '1';

    const wrapper = document.createElement('div');
    wrapper.className = 'password-toggle-wrapper';
    pwdInput.parentNode.insertBefore(wrapper, pwdInput);
    wrapper.appendChild(pwdInput);

    const toggleBtn = document.createElement('button');
    toggleBtn.type = 'button';
    toggleBtn.className = 'password-toggle-btn';
    toggleBtn.setAttribute('aria-label', 'Show password');
    toggleBtn.setAttribute('title', 'Show password');
    if (pwdInput.id) {
      toggleBtn.setAttribute('aria-controls', pwdInput.id);
    }
    toggleBtn.setAttribute('aria-pressed', 'false');
    toggleBtn.innerHTML = `
      <svg class="eye-open" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
        <circle cx="12" cy="12" r="3"></circle>
      </svg>
      <svg class="eye-closed" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
        <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
        <line x1="1" y1="1" x2="23" y2="23"></line>
      </svg>
    `;

    toggleBtn.addEventListener('click', (e) => {
      e.preventDefault();
      const isPassword = pwdInput.type === 'password';
      pwdInput.type = isPassword ? 'text' : 'password';
      toggleBtn.style.color = isPassword ? 'var(--color-primary)' : 'var(--text-muted)';
      const label = isPassword ? 'Hide password' : 'Show password';
      toggleBtn.setAttribute('aria-label', label);
      toggleBtn.setAttribute('title', label);
      toggleBtn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
      const eyeOpen = toggleBtn.querySelector('.eye-open');
      const eyeClosed = toggleBtn.querySelector('.eye-closed');
      if (eyeOpen && eyeClosed) {
        eyeOpen.style.display = isPassword ? 'none' : 'block';
        eyeClosed.style.display = isPassword ? 'block' : 'none';
      }
    });

    wrapper.appendChild(toggleBtn);
  });

  // ── Profile Password Strength & Match Feedback ───────────
  const profileNewPwd = document.getElementById('new_password');
  const profileConfirmPwd = document.getElementById('confirm_password');
  const profilePwdWrap = document.getElementById('pwdMeterWrap');

  if (profileNewPwd && profilePwdWrap) {
    const pwdBar1 = document.getElementById('pwdBar1');
    const pwdBar2 = document.getElementById('pwdBar2');
    const pwdBar3 = document.getElementById('pwdBar3');
    const pwdBar4 = document.getElementById('pwdBar4');
    const pwdStrengthText = document.getElementById('pwdStrengthText');
    const pwdLengthText = document.getElementById('pwdLengthText');
    const pwdMatchFeedback = document.getElementById('pwdMatchFeedback');

    function checkProfilePasswordMatch() {
      if (!profileConfirmPwd || !pwdMatchFeedback) return;
      const confVal = profileConfirmPwd.value;
      const pwdVal = profileNewPwd.value;
      if (!confVal) {
        pwdMatchFeedback.textContent = '';
        pwdMatchFeedback.style.color = 'var(--text-primary)';
        profileConfirmPwd.removeAttribute('aria-invalid');
        return;
      }
      const matches = pwdVal === confVal;
      pwdMatchFeedback.textContent = matches ? '✓ Passwords match' : '✕ Passwords do not match';
      pwdMatchFeedback.style.color = matches ? 'var(--color-success)' : 'var(--color-danger)';
      if (!matches) {
        profileConfirmPwd.setAttribute('aria-invalid', 'true');
      } else {
        profileConfirmPwd.removeAttribute('aria-invalid');
      }
    }

    profileNewPwd.addEventListener('input', () => {
      const val = profileNewPwd.value;
      if (!val) {
        profilePwdWrap.style.display = 'none';
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Use at least 8 characters.';
          pwdStrengthText.style.color = 'inherit';
        }
        checkProfilePasswordMatch();
        return;
      }
      profilePwdWrap.style.display = 'block';
      if (pwdLengthText) pwdLengthText.textContent = `${val.length} chars`;

      let score = 0;
      if (val.length >= 8) score++;
      if (val.length >= 12) score++;
      if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
      if (/\d/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;

      const bars = [pwdBar1, pwdBar2, pwdBar3, pwdBar4];
      bars.forEach(b => { if (b) b.style.background = 'var(--border)'; });

      if (val.length < 8) {
        if (pwdBar1) pwdBar1.style.background = '#EF4444';
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Too short (min 8)';
          pwdStrengthText.style.color = '#EF4444';
        }
      } else if (score <= 1) {
        if (pwdBar1) pwdBar1.style.background = '#EF4444';
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Weak';
          pwdStrengthText.style.color = '#EF4444';
        }
      } else if (score === 2) {
        if (pwdBar1) pwdBar1.style.background = '#F59E0B';
        if (pwdBar2) pwdBar2.style.background = '#F59E0B';
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Fair';
          pwdStrengthText.style.color = '#F59E0B';
        }
      } else if (score === 3) {
        if (pwdBar1) pwdBar1.style.background = '#3B82F6';
        if (pwdBar2) pwdBar2.style.background = '#3B82F6';
        if (pwdBar3) pwdBar3.style.background = '#3B82F6';
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Good';
          pwdStrengthText.style.color = '#3B82F6';
        }
      } else {
        bars.forEach(b => { if (b) b.style.background = '#10B981'; });
        if (pwdStrengthText) {
          pwdStrengthText.textContent = 'Strong';
          pwdStrengthText.style.color = '#10B981';
        }
      }

      checkProfilePasswordMatch();
    });

    if (profileConfirmPwd) {
      profileConfirmPwd.addEventListener('input', checkProfilePasswordMatch);
    }
  }

  // ── Philippine Phone Number Formatting ──────────────────────
  function formatPhilippinePhone(val) {
    if (!val) return '';
    const str = String(val).trim();
    if (str.startsWith('+63')) {
      const raw = str.slice(3).replace(/\D/g, '').slice(0, 10);
      if (!raw) return '+63 ';
      let out = '+63 ' + raw.slice(0, 3);
      if (raw.length > 3) out += ' ' + raw.slice(3, 6);
      if (raw.length > 6) out += ' ' + raw.slice(6, 10);
      return out;
    }
    let raw = str.replace(/\D/g, '');
    if (raw.startsWith('63') && raw.length > 2) {
      return formatPhilippinePhone('+' + raw);
    }
    if (raw.length > 0 && !raw.startsWith('0') && raw.startsWith('9')) {
      raw = '0' + raw;
    }
    raw = raw.slice(0, 11);
    if (!raw) return '';
    let out = raw.slice(0, 4);
    if (raw.length > 4) out += ' ' + raw.slice(4, 7);
    if (raw.length > 7) out += ' ' + raw.slice(7, 11);
    return out;
  }

  function initPhilippinePhoneInputs() {
    const phoneInputs = document.querySelectorAll('input[type="tel"][name="phone"], #phone');
    if (!phoneInputs.length) return;

    phoneInputs.forEach(input => {
      if (input.hasAttribute('pattern')) {
        input.setAttribute('pattern', '(?:09[0-9]{2}[\\s\\-]?[0-9]{3}[\\s\\-]?[0-9]{4}|\\+63[\\s\\-]?9[0-9]{2}[\\s\\-]?[0-9]{3}[\\s\\-]?[0-9]{4}|09[0-9]{9}|\\+639[0-9]{9})');
      }

      if (input.value) {
        input.value = formatPhilippinePhone(input.value);
      }

      input.addEventListener('input', () => {
        const raw = input.value;
        const formatted = formatPhilippinePhone(raw);
        if (input.value !== formatted) {
          input.value = formatted;
        }
      });

      const form = input.closest('form');
      if (form && !form.dataset.phoneNormalized) {
        form.dataset.phoneNormalized = 'true';
        form.addEventListener('submit', () => {
          phoneInputs.forEach(p => {
            if (p.closest('form') === form) {
              p.value = p.value.replace(/[\s\-]/g, '');
            }
          });
        });
      }
    });
  }

  initPhilippinePhoneInputs();

  // ── Light/dark theme toggle ──────────────────────────────
  const themeToggle = document.getElementById('themeToggle');
  const themeIconMoon = document.getElementById('themeIconMoon');
  const themeIconSun = document.getElementById('themeIconSun');
  const root = document.documentElement;
  const syncThemeIcon = () => {
    const isLight = root.getAttribute('data-theme') === 'light';
    if (themeIconSun) themeIconSun.style.display = isLight ? 'none' : 'block';
    if (themeIconMoon) themeIconMoon.style.display = isLight ? 'block' : 'none';
    const tc = document.querySelector('meta[name="theme-color"]');
    if (tc) tc.setAttribute('content', isLight ? '#F8FAFC' : '#0A0D14');
    if (themeToggle) {
      themeToggle.setAttribute('aria-label', isLight ? 'Switch to dark theme' : 'Switch to light theme');
      themeToggle.setAttribute('aria-pressed', isLight ? 'false' : 'true');
    }
  };
  syncThemeIcon();
  themeToggle?.addEventListener('click', () => {
    const isLight = root.getAttribute('data-theme') === 'light';
    if (isLight) {
      root.setAttribute('data-theme', 'dark');
      localStorage.setItem('sw-theme', 'dark');
    } else {
      root.setAttribute('data-theme', 'light');
      localStorage.setItem('sw-theme', 'light');
    }
    syncThemeIcon();
    window.dispatchEvent(new Event('scroll'));
  });

  // ── Mobile Nav Toggle (public pages) ──────────────────────
  const navToggle = document.getElementById('navToggle');
  const navLinks = document.getElementById('navLinks');
  if (navToggle && navLinks) {
    const closePublicMenu = (restoreFocus = false) => {
      if (!navLinks.classList.contains('open')) return;
      navLinks.classList.remove('open');
      navToggle.setAttribute('aria-expanded', 'false');
      if (restoreFocus) navToggle.focus();
    };
    navToggle.addEventListener('click', () => {
      const isOpen = navLinks.classList.toggle('open');
      navToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && navLinks.classList.contains('open')) closePublicMenu(true);
    });
    navLinks.addEventListener('click', event => {
      if (event.target.closest('a')) closePublicMenu();
    });
    window.addEventListener('resize', () => {
      if (window.matchMedia('(min-width: 769px)').matches) closePublicMenu();
    });
  }

  // ── Sidebar Toggle (dashboard) ─────────────────────────────
  const sidebarToggle = document.getElementById('sidebarToggle');
  const sidebarClose = document.getElementById('sidebarClose');
  const sidebar = document.getElementById('sidebar');
  const sidebarOverlay = document.getElementById('sidebarOverlay');

  const openSidebar = () => {
    sidebar?.classList.add('open');
    sidebarOverlay?.classList.add('open');
    sidebarToggle?.setAttribute('aria-expanded', 'true');
    sidebarClose?.focus();
  };
  const closeSidebar = () => {
    sidebar?.classList.remove('open');
    sidebarOverlay?.classList.remove('open');
    sidebarToggle?.setAttribute('aria-expanded', 'false');
  };

  const mobileMenuBtn = document.getElementById('mobileMenuBtn');
  const desktopSidebar = window.matchMedia('(min-width: 993px)');
  const syncSidebarMode = () => {
    const compact = desktopSidebar.matches && localStorage.getItem('fixitpro-sidebar') === 'compact';
    document.body.classList.toggle('sidebar-compact', compact);
    sidebarToggle?.setAttribute('aria-expanded', String(desktopSidebar.matches ? !compact : sidebar?.classList.contains('open')));
    sidebarToggle?.setAttribute('aria-label', desktopSidebar.matches ? (compact ? 'Expand navigation' : 'Collapse navigation') : 'Open navigation');
    sidebar?.querySelectorAll('a.nav-item').forEach(link => {
      if (compact) link.setAttribute('title', link.textContent.trim());
      else link.removeAttribute('title');
    });
  };
  sidebarToggle?.addEventListener('click', () => {
    if (desktopSidebar.matches) {
      localStorage.setItem('fixitpro-sidebar', document.body.classList.contains('sidebar-compact') ? 'expanded' : 'compact');
      syncSidebarMode();
      window.dispatchEvent(new Event('resize'));
    } else openSidebar();
  });
  desktopSidebar.addEventListener('change', () => {
    closeSidebar();
    syncSidebarMode();
  });
  document.addEventListener('fixitpro:page-mounted', () => {
    closeSidebar();
    syncSidebarMode();
    syncThemeIcon();
  });
  syncSidebarMode();
  sidebarClose?.addEventListener('click', closeSidebar);
  sidebarOverlay?.addEventListener('click', closeSidebar);
  sidebar?.addEventListener('click', (e) => {
    if (!desktopSidebar.matches && e.target.closest('a[href]')) closeSidebar();
  });
  mobileMenuBtn?.addEventListener('click', openSidebar);
  window.addEventListener('pageshow', () => {
    closeSidebar();
    syncSidebarMode();
    syncThemeIcon();
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sidebar?.classList.contains('open')) {
      closeSidebar();
      (mobileMenuBtn || sidebarToggle)?.focus();
    }
  });

  // ── Universal Click-to-Open for Date & Time Pickers ─────────
  document.addEventListener('click', (event) => {
    const input = event.target.closest('input[type="date"], input[type="time"]');
    if (input && typeof input.showPicker === 'function' && !input.disabled && !input.readOnly) {
      try { input.showPicker(); } catch (err) {}
    }
  });

  // ── Universal Workflow Dialog Backdrop Click Dismissal ──────
  document.addEventListener('click', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.open && event.detail > 0) {
      if (event.target.classList.contains('workflow-dialog') || event.target.hasAttribute('data-backdrop-close')) {
        const bounds = event.target.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
          if (typeof window.smoothCloseDialog === 'function') {
            window.smoothCloseDialog(event.target);
          } else {
            event.target.close();
          }
        }
      }
    }
  });

  // ── Scroll-activated navbar ────────────────────────────────
  const nav = document.getElementById('mainNav');
  if (nav) {
    window.addEventListener('scroll', () => {
      const isLight = root.getAttribute('data-theme') === 'light';
      nav.style.background = isLight
        ? (window.scrollY > 40 ? 'rgba(255,255,255,0.98)' : 'rgba(255,255,255,0.92)')
        : (window.scrollY > 40 ? 'rgba(7,11,20,0.98)' : 'rgba(7,11,20,0.85)');
    }, { passive: true });
  }

  // Keep the landing-page section links in sync with the visible section.
  const landingSections = ['services', 'how-it-works', 'about'].map(id => ({
    section: document.getElementById(id),
    link: navLinks?.querySelector(`a[href$="#${id}"]`)
  }));
  if (nav && landingSections.every(({ section, link }) => section && link)) {
    let sectionUpdateQueued = false;
    const updateActiveSection = () => {
      sectionUpdateQueued = false;
      const marker = window.scrollY + nav.getBoundingClientRect().height + 16;
      let activeLink = null;
      for (const { section, link } of landingSections) {
        if (section.getBoundingClientRect().top + window.scrollY <= marker) activeLink = link;
      }
      for (const { link } of landingSections) {
        if (link === activeLink) link.setAttribute('aria-current', 'location');
        else link.removeAttribute('aria-current');
      }
    };
    const queueActiveSectionUpdate = () => {
      if (sectionUpdateQueued) return;
      sectionUpdateQueued = true;
      requestAnimationFrame(updateActiveSection);
    };
    window.addEventListener('scroll', queueActiveSectionUpdate, { passive: true });
    window.addEventListener('resize', queueActiveSectionUpdate);
    window.addEventListener('hashchange', queueActiveSectionUpdate);
    window.addEventListener('pageshow', queueActiveSectionUpdate);
    window.addEventListener('load', queueActiveSectionUpdate);
    queueActiveSectionUpdate();
  }

  // ── Animate on scroll ──────────────────────────────────────
  const observer = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) { entry.target.classList.add('animate-up'); observer.unobserve(entry.target); }
    });
  }, { threshold: 0.1 });
  document.querySelectorAll('[data-animate]').forEach(el => observer.observe(el));

  // ── Counters (stats section) ───────────────────────────────
  function animateCounter(el) {
    const target = parseInt(el.dataset.count, 10);
    const start = performance.now();
    const step = (now) => {
      const p = Math.min((now - start) / 1500, 1);
      const e = 1 - Math.pow(1 - p, 3);
      el.textContent = Math.floor(e * target).toLocaleString() + (el.dataset.suffix || '');
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }
  const cObs = new IntersectionObserver((entries) => {
    entries.forEach(entry => { if (entry.isIntersecting) { animateCounter(entry.target); cObs.unobserve(entry.target); } });
  }, { threshold: 0.5 });
  document.querySelectorAll('[data-count]').forEach(el => cObs.observe(el));

  // ── Delegated Form loading state (runs after target-phase validation) ──
  if (!window.__fixitDataLoadingBound) {
    window.__fixitDataLoadingBound = true;
    document.addEventListener('submit', (e) => {
      const form = e.target;
      if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-loading')) return;
      if (e.defaultPrevented) return;
      if (form.dataset.loadingActive === '1') {
        e.preventDefault();
        return;
      }
      const formId = form.getAttribute('id');
      const externalBtn = formId && typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
        ? document.querySelector(`[type="submit"][form="${CSS.escape(formId)}"]`)
        : null;
      const btn = e.submitter || form.querySelector('[type=submit]') || externalBtn;
      form.dataset.loadingActive = '1';
      if (btn && !btn.disabled) {
        btn.dataset.originalText = btn.tagName === 'INPUT' ? btn.value : btn.textContent;
        btn.dataset.loadingManaged = '1';
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        const label = btn.dataset.loadingText || 'Please wait…';
        if (btn.tagName === 'INPUT') btn.value = label;
        else btn.textContent = label;
        if (btn.name) {
          const hid = document.createElement('input');
          hid.type = 'hidden';
          hid.name = btn.name;
          hid.value = btn.value;
          hid.dataset.loadingInjected = '1';
          form.appendChild(hid);
        }
      }
    });
    window.addEventListener('pageshow', () => {
      document.querySelectorAll('form[data-loading-active="1"]').forEach(form => {
        delete form.dataset.loadingActive;
        form.querySelectorAll('input[data-loading-injected="1"]').forEach(n => n.remove());
        const formId = form.getAttribute('id');
        const buttons = new Set(form.querySelectorAll('[data-loading-managed="1"]'));
        if (formId && typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
          document.querySelectorAll(`[form="${CSS.escape(formId)}"][data-loading-managed="1"]`).forEach(b => buttons.add(b));
        }
        buttons.forEach(btn => {
          delete btn.dataset.loadingManaged;
          btn.removeAttribute('aria-busy');
          btn.disabled = false;
          if (btn.dataset.originalText !== undefined) {
            if (btn.tagName === 'INPUT') btn.value = btn.dataset.originalText;
            else btn.textContent = btn.dataset.originalText;
          }
        });
      });
    });
  }

  function submitConfirmedControl(el, isForm, submitter) {
    if (isForm) {
      el.dataset.confirmBypass = '1';
      if (typeof el.requestSubmit === 'function') {
        el.requestSubmit(submitter || undefined);
      } else {
        el.submit();
      }
      return;
    }
    if (el.form) {
      if (typeof el.form.requestSubmit === 'function') {
        el.form.requestSubmit(el);
      } else {
        if (el.name) {
          const hid = document.createElement('input');
          hid.type = 'hidden';
          hid.name = el.name;
          hid.value = el.value;
          el.form.appendChild(hid);
        }
        el.form.submit();
      }
      return;
    }
    if (el.type === 'submit') {
      el.dataset.confirmBypass = '1';
      el.click();
    }
  }

  // Shared controls are remounted after a compatible dashboard page swap.
  function mountDashboardCommon(root = document) {
  // ── data-confirm → SweetAlert2 double confirm flow ───────
  root.querySelectorAll('[data-confirm]').forEach(el => {
    if (el.dataset.confirmBound === '1') return;
    el.dataset.confirmBound = '1';
    const isForm = el.tagName.toLowerCase() === 'form';
    const eventType = isForm ? 'submit' : 'click';
    
    el.addEventListener(eventType, async (e) => {
      if (el.dataset.confirmBypass === '1') {
        delete el.dataset.confirmBypass;
        return;
      }
      if (isForm && !el.checkValidity()) {
        el.reportValidity();
        return;
      }
      if (!isForm && el.form && !el.form.checkValidity()) {
        el.form.reportValidity();
        return;
      }

      e.preventDefault();
      const submitter = isForm ? (e.submitter || null) : null;

      const href = el.getAttribute('href');
      const msg = el.dataset.confirm || 'Are you sure?';
      const isDanger = el.classList.contains('btn-danger') || el.dataset.confirmDanger === 'true';

      const firstConfirm = await SwalDark.fire({
        title: isDanger ? 'Confirm action' : 'Please confirm',
        text: msg,
        icon: isDanger ? 'warning' : 'question',
        showCancelButton: true,
        confirmButtonText: 'Continue',
        cancelButtonText: 'Cancel',
        confirmButtonColor: isDanger ? '#EF4444' : '#047857',
        isDanger,
        reverseButtons: true,
      });

      if (!firstConfirm.isConfirmed) return;

      const secondConfirm = await SwalDark.fire({
        title: 'Final confirmation',
        text: 'This action cannot be undone. Do you want to continue?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, proceed',
        cancelButtonText: 'Go back',
        confirmButtonColor: isDanger ? '#EF4444' : '#047857',
        isDanger,
        reverseButtons: true,
      });

      if (!secondConfirm.isConfirmed) return;

      if (href) {
        window.location.href = href;
        return;
      }

      submitConfirmedControl(el, isForm, submitter);
    });
  });

  root.querySelectorAll('[data-confirm-danger]').forEach(el => {
    if (el.dataset.confirmDangerBound === '1') return;
    el.dataset.confirmDangerBound = '1';
    el.addEventListener('click', async (event) => {
      if (el.dataset.confirmBypass === '1') {
        delete el.dataset.confirmBypass;
        return;
      }
      if (el.form && !el.form.checkValidity()) {
        el.form.reportValidity();
        return;
      }

      event.preventDefault();

      const msg = el.getAttribute('data-confirm-danger') || 'This action cannot be undone.';
      const confirmWord = el.getAttribute('data-confirm-word') || 'CONFIRM';
      const confirmed = await window.SW.confirmDangerous({
        title: 'Destructive action',
        text: msg,
        confirmWord,
        confirmButtonText: 'Confirm',
      });

      if (!confirmed) return;

      const href = el.getAttribute('href');
      if (href) {
        window.location.href = href;
        return;
      }

      submitConfirmedControl(el, false, null);
    });
  });

  // ── Status badge colours ───────────────────────────────────
  root.querySelectorAll('[data-status]').forEach(el => {
    const map = {
      pending: 'badge-warning',
      reschedule_requested: 'badge-warning',
      accepted: 'badge-primary',
      arrived: 'badge-info',
      in_progress: 'badge-primary',
      completed: 'badge-success',
      cancelled: 'badge-danger',
      declined: 'badge-danger',
    };
    el.classList.add('badge', map[el.dataset.status] || 'badge-neutral');
  });
  }
  window.FixItAppMountCommon = mountDashboardCommon;
  mountDashboardCommon();

});

// ── Standardized FixItPro Toast Notification System ──────────
const FixItToast = {
  container: null,
  activeToasts: new Map(),

  getContainer() {
    if (!this.container || !document.body.contains(this.container)) {
      let existing = document.getElementById('fixit-toast-container');
      if (existing) {
        this.container = existing;
      } else {
        this.container = document.createElement('div');
        this.container.id = 'fixit-toast-container';
        this.container.className = 'fixit-toast-container';
        this.container.setAttribute('role', 'region');
        this.container.setAttribute('aria-label', 'Notifications');
        document.body.appendChild(this.container);
      }
    }
    return this.container;
  },

  getIconSvg(type) {
    if (type === 'warning') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
    }
    if (type === 'error' || type === 'danger') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>';
    }
    if (type === 'success') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
    }
    return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>';
  },

  show(options = {}) {
    let title = typeof options === 'string' ? options : (options.title || '');
    let message = options.message || options.text || '';
    let type = (options.type || 'warning').toLowerCase();
    let duration = typeof options.duration === 'number' ? options.duration : 4500;

    if (!message && title && !options.message) {
      message = title;
      title = type === 'warning' ? 'Notice' : (type === 'success' ? 'Success' : 'Notification');
    }

    const toastKey = `${title}::${message}`;

    // Prevent duplicate toasts when user repeatedly clicks submit
    if (this.activeToasts.has(toastKey)) {
      const existing = this.activeToasts.get(toastKey);
      if (existing && existing.element && document.body.contains(existing.element)) {
        existing.element.classList.remove('fixit-toast-shake');
        void existing.element.offsetWidth; // trigger reflow
        existing.element.classList.add('fixit-toast-shake');
        clearTimeout(existing.timer);
        existing.timer = setTimeout(() => this.dismiss(existing.element, toastKey), duration);
        return existing.element;
      }
    }

    const container = this.getContainer();
    const toast = document.createElement('div');
    toast.className = `fixit-toast fixit-toast-${type}`;
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', 'assertive');
    toast.setAttribute('aria-atomic', 'true');

    const iconHtml = this.getIconSvg(type);
    const safeTitle = String(title).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    const safeMessage = String(message).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));

    toast.innerHTML = `
      <div class="fixit-toast-icon" aria-hidden="true">${iconHtml}</div>
      <div class="fixit-toast-content">
        <div class="fixit-toast-title">${safeTitle}</div>
        <div class="fixit-toast-message">${safeMessage}</div>
      </div>
      <button type="button" class="fixit-toast-close" aria-label="Close notification">&times;</button>
      <div class="fixit-toast-progress" aria-hidden="true">
        <div class="fixit-toast-progress-bar" style="transition: width ${duration}ms linear; width: 100%;"></div>
      </div>
    `;

    const closeBtn = toast.querySelector('.fixit-toast-close');
    if (closeBtn) {
      closeBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        this.dismiss(toast, toastKey);
      });
    }

    container.appendChild(toast);

    const progressBar = toast.querySelector('.fixit-toast-progress-bar');
    if (progressBar) {
      requestAnimationFrame(() => {
        progressBar.style.width = '0%';
      });
    }

    const timer = setTimeout(() => {
      this.dismiss(toast, toastKey);
    }, duration);

    this.activeToasts.set(toastKey, { element: toast, timer });
    return toast;
  },

  dismiss(toast, key) {
    if (!toast || !toast.parentNode) return;
    this.activeToasts.delete(key);
    toast.style.animation = 'fixitToastSlideOut 0.28s cubic-bezier(0.4, 0, 1, 1) forwards';
    setTimeout(() => {
      if (toast.parentNode) {
        toast.parentNode.removeChild(toast);
      }
    }, 280);
  },

  warning(title, message, duration) {
    return this.show({ title, message, type: 'warning', duration });
  },

  success(title, message, duration) {
    return this.show({ title, message, type: 'success', duration });
  },

  error(title, message, duration) {
    return this.show({ title, message, type: 'error', duration });
  },

  info(title, message, duration) {
    return this.show({ title, message, type: 'info', duration });
  }
};

window.FixItToast = FixItToast;

// ── Utility Exports ────────────────────────────────────────
window.SW = {
  toast(message, type = 'info', title = '') {
    if (window.FixItToast) {
      window.FixItToast.show({ title, message, type });
    } else {
      SwalToast.fire({ icon: type, title: message });
    }
  },

  confirm(message, opts = {}) {
    return SwalDark.fire({
      title: opts.title || 'Confirm',
      text: message,
      icon: opts.icon || 'question',
      showCancelButton: true,
      confirmButtonText: opts.confirmText || 'Yes',
      cancelButtonText: opts.cancelText || 'Cancel',
      reverseButtons: true,
      ...opts,
    });
  },

  async confirmDangerous(options = {}) {
    const {
      title = 'Destructive action',
      text = 'This action cannot be undone.',
      confirmWord = 'CONFIRM',
      confirmButtonText = 'Confirm',
      cancelButtonText = 'Cancel',
      icon = 'warning',
    } = options;

    const first = await SwalDark.fire({
      title,
      text,
      icon,
      showCancelButton: true,
      confirmButtonText: 'I understand',
      cancelButtonText,
      confirmButtonColor: '#EF4444',
      isDanger: true,
      reverseButtons: true,
    });

    if (!first.isConfirmed) {
      return false;
    }

    const second = await SwalDark.fire({
      title: 'Type to confirm',
      text: `Type "${confirmWord}" exactly to continue.`,
      icon: 'warning',
      input: 'text',
      inputPlaceholder: confirmWord,
      inputAttributes: {
        autocomplete: 'off',
        spellcheck: 'false',
      },
      showCancelButton: true,
      confirmButtonText,
      cancelButtonText,
      confirmButtonColor: '#EF4444',
      isDanger: true,
      reverseButtons: true,
      preConfirm: (value) => {
        const typed = (value || '').trim();
        if (!typed) {
          Swal.showValidationMessage('Please type the confirmation word.');
          return false;
        }
        if (typed.toUpperCase() !== confirmWord.toUpperCase()) {
          Swal.showValidationMessage(`Type "${confirmWord}" exactly to continue.`);
          return false;
        }
        return true;
      },
    });

    return second.isConfirmed === true;
  },

  async fetch(url, data = {}) {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data),
    });
    return res.json();
  },
};

  // -- Form Validation Feedback -------------------------------
  function initFormValidation() {
    document.querySelectorAll('form').forEach(form => {
      if (form.dataset.validationBound) return;
      form.dataset.validationBound = 'true';

      form.addEventListener('submit', (e) => {
        let isValid = true;
        form.querySelectorAll('[required]').forEach(input => {
          if (input.disabled || input.type === 'hidden' || input.offsetParent === null) return;
          if (input.type === 'radio' || input.type === 'checkbox') {
            if (!input.checkValidity()) isValid = false;
            return;
          }
          if (!input.value.trim()) {
            isValid = false;
            input.classList.add('is-invalid');
            
            let feedback = input.nextElementSibling;
            if (!feedback || !feedback.classList.contains('invalid-feedback')) {
               feedback = document.createElement('div');
               feedback.className = 'invalid-feedback';
               feedback.textContent = 'This field is required.';
               input.parentNode.insertBefore(feedback, input.nextSibling);
            }
          } else {
            input.classList.remove('is-invalid');
            let feedback = input.nextElementSibling;
            if (feedback && feedback.classList.contains('invalid-feedback')) {
               feedback.remove();
            }
          }
        });
        
        if (!isValid) {
          e.preventDefault();
          const formId = form.getAttribute('id');
          const externalBtn = formId && typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? document.querySelector(`[type="submit"][form="${CSS.escape(formId)}"]`)
            : null;
          const btn = form.querySelector('[type=submit]') || externalBtn;
          if (btn && btn.dataset.originalText) {
            btn.disabled = false;
            btn.textContent = btn.dataset.originalText;
          }
        }
      });

      form.querySelectorAll('input, textarea, select').forEach(input => {
        const clearInvalid = () => {
          input.classList.remove('is-invalid');
          let feedback = input.nextElementSibling;
          if (feedback && feedback.classList.contains('invalid-feedback')) {
             feedback.remove();
          }
        };
        input.addEventListener('input', clearInvalid);
        input.addEventListener('change', clearInvalid);
      });
    });
  }

  // The persistent shell calls this after replacing a script-free page's main content.
  window.FixItAppMountForms = initFormValidation;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initFormValidation);
  } else {
    initFormValidation();
  }

  // ── Complaint & Dispute Dialog ──────────────────────────────
  window.fileComplaint = async function(bookingId, title = 'Booking', specificQuote = false) {
    const { value: formValues } = await SwalDark.fire({
      title: 'Report Issue / File Dispute',
      customClass: { popup: 'complaint-popup' },
      html: `
        <div style="text-align:left;font-size:0.875rem;margin-bottom:1rem;color:var(--text-secondary);">
          Submitting a dispute for <strong>${escapeHtml(title)}</strong> (Booking #${bookingId}). Our admin support team will review the case and evidence.
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label for="swal-dispute-type" style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Dispute Category *</label>
          <select id="swal-dispute-type" class="form-control" style="width:100%;font-size:0.875rem;" onchange="
            const val = this.value;
            const evBox = document.getElementById('swal-dispute-ev-box');
            const scNote = document.getElementById('swal-dispute-ghost-note');
            const noShowNote = document.getElementById('swal-dispute-no-show-note');
            if (evBox) evBox.style.display = (val === 'scam' || val === 'other') ? 'block' : 'none';
            if (scNote) scNote.style.display = (val === 'ghosting') ? 'block' : 'none';
            if (noShowNote) noShowNote.style.display = (val === 'worker_no_show') ? 'block' : 'none';
          ">
            ${specificQuote
              ? '<option value="other">Service Issue / Other Dispute</option><option value="scam">Scam / Fraudulent Pricing (Evidence Required)</option>'
              : '<option value="other">Service Issue / Other Dispute</option><option value="ghosting">Customer No-Show (worker arrival verified)</option><option value="worker_no_show">Worker No-Show (accepted booking, 30+ minutes late)</option><option value="scam">Scam / Fraudulent Pricing (Evidence Required)</option>'}
          </select>
        </div>
        <div id="swal-dispute-ghost-note" style="display:none;text-align:left;margin-bottom:0.75rem;background:rgba(239,68,68,0.1);padding:6px 10px;border-radius:6px;font-size:0.78rem;color:#EF4444;align-items:center;gap:6px;">
          <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          <span>Customer no-show reports require the worker to have a verified arrival within the geofence.</span>
        </div>
        <div id="swal-dispute-no-show-note" style="display:none;text-align:left;margin-bottom:0.75rem;background:rgba(239,68,68,0.1);padding:6px 10px;border-radius:6px;font-size:0.78rem;color:#EF4444;">
          Worker no-show reports are available to the customer only for an accepted booking at least 30 minutes past the scheduled time with no recorded arrival. Filing cancels the booking but is only an allegation; an administrator decides the outcome.
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label for="swal-dispute-subject" style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Subject / Summary *</label>
          <input type="text" id="swal-dispute-subject" class="form-control" placeholder="Brief summary of dispute" style="width:100%;font-size:0.875rem;">
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label for="swal-dispute-desc" style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Detailed Explanation *</label>
          <textarea id="swal-dispute-desc" class="form-control" rows="3" placeholder="Please describe what happened in detail (min 10 chars, min 20 for scam)..." style="width:100%;font-size:0.875rem;"></textarea>
        </div>
        <div id="swal-dispute-ev-box" style="text-align:left;">
          <label for="swal-dispute-file" style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Evidence Document or Photo (JPG, PNG, PDF)</label>
          <input type="file" id="swal-dispute-file" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf" style="width:100%;font-size:0.8rem;padding:4px;">
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: 'Submit Dispute',
      confirmButtonColor: '#EF4444',
      isDanger: true,
      cancelButtonText: 'Cancel',
      preConfirm: () => {
        const type = document.getElementById('swal-dispute-type').value;
        const subject = document.getElementById('swal-dispute-subject').value.trim();
        const desc = document.getElementById('swal-dispute-desc').value.trim();
        const fileInput = document.getElementById('swal-dispute-file');
        const file = fileInput && fileInput.files ? fileInput.files[0] : null;

        if (!subject || subject.length < 3) {
          Swal.showValidationMessage('Please enter a valid subject (minimum 3 characters)');
          return false;
        }
        if (type === 'scam' && desc.length < 20) {
          Swal.showValidationMessage('Scam reports require a detailed explanation of at least 20 characters');
          return false;
        }
        if (desc.length < 10) {
          Swal.showValidationMessage('Please describe the issue in at least 10 characters');
          return false;
        }
        if (type === 'scam' && !file) {
          Swal.showValidationMessage('Supporting evidence is required for scam/fraud dispute reports');
          return false;
        }
        return { type, subject, desc, file };
      }
    });

    if (formValues) {
      try {
        const formData = new FormData();
        formData.append('booking_id', bookingId);
        formData.append('complaint_type', formValues.type);
        formData.append('subject', formValues.subject);
        formData.append('description', formValues.desc);
        formData.append('csrf_token', window.APP_CSRF_TOKEN || '');
        if (formValues.file) {
          formData.append('evidence', formValues.file);
        }

        const res = await fetch(`${window.APP_BASE_URL || ''}/api/complaints.php`, {
          method: 'POST',
          body: formData
        });

        const data = await res.json();
        if (res.ok && data.success) {
          await SwalDark.fire({
            icon: 'success',
            title: 'Dispute Submitted',
            text: data.message || 'Your dispute has been logged and is under admin review.',
            confirmButtonText: 'OK'
          });
          window.location.reload();
        } else {
          throw new Error(data.error || 'Failed to submit complaint');
        }
      } catch (err) {
        SwalDark.fire({
          icon: 'error',
          title: 'Submission Failed',
          text: err.message || 'Could not submit dispute at this time.'
        });
      }
    }
  };

  document.addEventListener('submit', async (event) => {
    const form = event.target.closest('form[data-complaint-reply]');
    if (!form) return;
    event.preventDefault();

    const submitButton = form.querySelector('button[type="submit"]');
    const errorBox = form.querySelector('[data-reply-error]');
    const replyField = form.querySelector('[name="reply"]');
    if (replyField && replyField.value.trim().length < 5) {
      if (errorBox) {
        errorBox.textContent = 'Please provide at least 5 characters in your statement.';
        errorBox.hidden = false;
      }
      replyField.focus();
      return;
    }
    if (submitButton) submitButton.disabled = true;
    if (errorBox) {
      errorBox.hidden = true;
      errorBox.textContent = '';
    }

    try {
      const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form) });
      const result = await response.json();
      if (!response.ok || !result.success) {
        throw new Error(result.error || 'The reply could not be submitted.');
      }
      const submittedText = replyField ? replyField.value.trim() : '';
      const confirmation = document.createElement('div');
      confirmation.className = 'alert alert-success';
      const heading = document.createElement('strong');
      heading.textContent = result.message || 'Your statement was submitted for administrator review.';
      confirmation.appendChild(heading);
      if (submittedText) {
        const body = document.createElement('p');
        body.style.cssText = 'white-space:pre-wrap;margin:.35rem 0 0;font-size:.85rem;';
        body.textContent = submittedText;
        confirmation.appendChild(body);
      }
      form.replaceWith(confirmation);
    } catch (error) {
      if (errorBox) {
        errorBox.textContent = error.message || 'The reply could not be submitted. Please retry.';
        errorBox.hidden = false;
      }
      if (submitButton) submitButton.disabled = false;
    }
  });

  // ── Booking Cancellation Modal Dialogs ─────────────────────
  (function initCancellationModals() {
    if (typeof HTMLDialogElement === 'undefined') return;

    const syncScrollLock = () => {
      document.body.classList.toggle(
        'cancellation-modal-open',
        Boolean(document.querySelector('dialog.booking-cancellation-dialog[open]'))
      );
    };

    const finalizeClose = (dialog) => {
      syncScrollLock();
      const opener = dialog._cancellationOpener;
      dialog._cancellationOpener = null;
      if (opener && opener.isConnected) opener.focus();
    };

    const closeDialog = (dialog) => {
      if (!dialog?.open || dialog.classList.contains('dialog-is-closing')) return;
      if (typeof window.smoothCloseDialog === 'function') {
        window.smoothCloseDialog(dialog, () => finalizeClose(dialog));
      } else {
        dialog.close();
        finalizeClose(dialog);
      }
    };

    document.addEventListener('click', (event) => {
      const opener = event.target.closest('[data-cancellation-modal-open]');
      if (opener) {
        const dialogId = opener.getAttribute('data-cancellation-modal-open');
        const dialog = dialogId ? document.getElementById(dialogId) : null;
        if (dialog && typeof dialog.showModal === 'function') {
          dialog._cancellationOpener = opener;
          dialog.querySelectorAll('[data-payment-error]').forEach((box) => {
            box.textContent = '';
            box.hidden = true;
          });
          if (!dialog.open) dialog.showModal();
          syncScrollLock();
          const firstField = dialog.querySelector('select, textarea, input:not([type="hidden"])');
          const fallbackBtn = dialog.querySelector('.booking-cancellation-submit, .booking-cancellation-dialog-close');
          (firstField || fallbackBtn)?.focus();
        }
        return;
      }

      const closeBtn = event.target.closest('[data-cancellation-dialog-close]');
      if (closeBtn) {
        closeDialog(closeBtn.closest('dialog.booking-cancellation-dialog'));
        return;
      }

      if (event.target instanceof HTMLDialogElement && event.target.classList.contains('booking-cancellation-dialog') && event.detail > 0) {
        const bounds = event.target.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
          closeDialog(event.target);
        }
      }
    });

    document.addEventListener('close', (event) => {
      const dialog = event.target;
      if (!(dialog instanceof HTMLDialogElement) || !dialog.classList.contains('booking-cancellation-dialog')) return;
      finalizeClose(dialog);
    }, true);

    window.addEventListener('pagehide', () => {
      document.body.classList.remove('cancellation-modal-open');
    });
  })();

  // ── Cash Payment Acknowledgment Forms ──────────────────────
  (function initPaymentAcknowledgmentForms() {
    const FLASH_KEY = 'fixitpro_payment_flash';
    const flushFlash = () => {
      try {
        const msg = sessionStorage.getItem(FLASH_KEY);
        if (msg) {
          sessionStorage.removeItem(FLASH_KEY);
          if (typeof Swal !== 'undefined' && typeof SwalToast !== 'undefined') {
            SwalToast.fire({ icon: 'success', title: msg });
          }
        }
      } catch (_) {}
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', flushFlash, { once: true });
    } else {
      flushFlash();
    }

    document.addEventListener('submit', async (event) => {
      const form = event.target.closest('form[data-payment-form]');
      if (!form) return;
      event.preventDefault();

      const dialog = form.closest('dialog');
      const scope = dialog || form;
      const errorBox = scope.querySelector('[data-payment-error]');
      const submitBtn = event.submitter || form.querySelector('button[type="submit"]');
      const allButtons = Array.from(scope.querySelectorAll('button[type="submit"]'));

      if (errorBox) {
        errorBox.textContent = '';
        errorBox.hidden = true;
      }
      if (form.dataset.submitting === '1') return;
      form.dataset.submitting = '1';
      form.setAttribute('aria-busy', 'true');
      const originalLabel = submitBtn ? submitBtn.textContent : '';
      allButtons.forEach((btn) => { btn.disabled = true; });
      if (submitBtn) submitBtn.textContent = 'Saving...';

      try {
        const formData = event.submitter ? new FormData(form, event.submitter) : new FormData(form);
        formData.set('ajax', '1');
        const actionUrl = form.getAttribute('action') || window.location.href;
        const response = await fetch(actionUrl, {
          method: 'POST',
          body: formData,
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
          }
        });
        let data = {};
        try {
          data = await response.json();
        } catch (_) {
          data = {};
        }

        if (!response.ok || !data.success) {
          throw new Error(data.error || 'Could not process the cash payment request.');
        }

        try {
          if (data.message) sessionStorage.setItem(FLASH_KEY, data.message);
        } catch (_) {}

        const redirectField = form.querySelector('input[name="redirect_to"]');
        const rawTarget = redirectField && redirectField.value ? (window.APP_BASE_URL || '') + redirectField.value : '';
        if (rawTarget) {
          const targetUrl = new URL(rawTarget, window.location.origin);
          const sameDoc = targetUrl.pathname === window.location.pathname && targetUrl.search === window.location.search;
          if (sameDoc) {
            if (targetUrl.hash && targetUrl.hash !== window.location.hash) {
              window.location.hash = targetUrl.hash;
            }
            window.location.reload();
          } else {
            window.location.assign(targetUrl.href);
          }
        } else {
          window.location.reload();
        }
      } catch (err) {
        if (errorBox) {
          errorBox.textContent = err.message || 'Could not save cash payment details.';
          errorBox.hidden = false;
        }
        form.dataset.submitting = '0';
        form.removeAttribute('aria-busy');
        allButtons.forEach((btn) => { btn.disabled = false; });
        if (submitBtn && originalLabel) submitBtn.textContent = originalLabel;
      }
    });
  })();

  // Instant MPA navigation feedback: top progress bar + immediate sidebar active highlight + bfcache reset
  (() => {
    const progressBar = document.getElementById('shellNavProgress');
    const resetProgress = () => {
      if (!progressBar) return;
      progressBar.classList.remove('is-loading', 'is-done');
    };

    window.addEventListener('pageshow', () => {
      resetProgress();
    });

    document.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const link = event.target?.closest?.('a[href]');
      if (!link) return;
      if (link.hasAttribute('download')) return;
      const target = (link.getAttribute('target') || '').toLowerCase();
      if (target && target !== '_self') return;

      const rawHref = (link.getAttribute('href') || '').trim();
      if (!rawHref || rawHref.startsWith('#') || /^(mailto:|tel:|javascript:)/i.test(rawHref)) {
        return;
      }

      let dest;
      try {
        dest = new URL(link.href, window.location.href);
      } catch (_) {
        return;
      }
      if (dest.origin !== window.location.origin) return;
      if (dest.pathname === window.location.pathname && dest.search === window.location.search && dest.hash) {
        return;
      }

      const sidebar = document.getElementById('sidebar');
      if (sidebar && sidebar.contains(link) && link.classList.contains('nav-item')) {
        sidebar.querySelectorAll('.nav-item.active').forEach((item) => {
          item.classList.remove('active');
          item.removeAttribute('aria-current');
        });
        link.classList.add('active');
        link.setAttribute('aria-current', 'page');
      }

      if (progressBar) {
        progressBar.classList.remove('is-done');
        progressBar.classList.add('is-loading');
      }
    });
  })();

  // Dual-Mode Zero-Reload Tab Engine: Mode A ([data-tab-target]) & Mode B ([data-async-tab])
  (() => {
    const progressBar = document.getElementById('shellNavProgress');
    let activeController = null;

    function triggerPanelEnter(el) {
      if (!el) return;
      el.classList.remove('tab-panel-entering');
      void el.offsetWidth;
      el.classList.add('tab-panel-entering');
    }

    function setTabBarActive(clickedTab) {
      const container = clickedTab.closest('[role="tablist"], .tabs-nav, .context-navigation, .admin-section-nav, .worker-report-jumps, .identity-review-summary, .admin-metrics-grid, .customer-account-tabs');
      if (!container) return;
      container.querySelectorAll('[data-tab-target], [data-async-tab]').forEach((tab) => {
        const isCurrent = tab === clickedTab;
        tab.classList.toggle('is-active', isCurrent);
        tab.classList.toggle('is-selected', isCurrent && tab.classList.contains('identity-review-count'));
        if (tab.classList.contains('btn-primary') || tab.classList.contains('btn-ghost')) {
          tab.classList.toggle('btn-primary', isCurrent);
          tab.classList.toggle('btn-ghost', !isCurrent);
        }
        tab.setAttribute('aria-selected', String(isCurrent));
        if (isCurrent) tab.setAttribute('aria-current', 'page');
        else tab.removeAttribute('aria-current');
      });
    }

    // Mode A — Instant DOM Panel Toggle ([data-tab-target])
    function activateDomTab(tab, updateUrl = true) {
      const targetSelector = tab.getAttribute('data-tab-target');
      if (!targetSelector) return false;
      const targetPanel = document.querySelector(targetSelector);
      if (!targetPanel) return false;
      const group = tab.getAttribute('data-tab-group') || '';
      const panels = group
        ? document.querySelectorAll(`[role="tabpanel"][data-tab-group="${CSS.escape(group)}"]`)
        : document.querySelectorAll('[role="tabpanel"]');
      panels.forEach((panel) => {
        const active = panel === targetPanel;
        panel.hidden = !active;
        if (active) triggerPanelEnter(panel);
      });
      setTabBarActive(tab);
      if (updateUrl) {
        const param = tab.getAttribute('data-tab-param');
        const val = tab.getAttribute('data-tab-value');
        const href = tab.getAttribute('href') || '';
        const nextUrl = new URL(window.location.href);
        if (param && val !== null) {
          nextUrl.searchParams.set(param, val);
        } else if (href.startsWith('#')) {
          nextUrl.hash = href;
        }
        window.history.replaceState({ domTab: targetSelector }, '', nextUrl.href);
      }
      return true;
    }

    // Mode B — Progressive Async Fetch-Swap ([data-async-tab])
    function syncStylesheets(incomingDoc, baseUrl) {
      const existing = new Set(
        Array.from(document.querySelectorAll('link[rel="stylesheet"][href]'), (l) => new URL(l.href, window.location.href).pathname)
      );
      incomingDoc.querySelectorAll('link[rel="stylesheet"][href]').forEach((link) => {
        try {
          const u = new URL(link.getAttribute('href'), baseUrl);
          if (u.origin === window.location.origin && !existing.has(u.pathname)) {
            const clone = document.createElement('link');
            clone.rel = 'stylesheet';
            clone.href = u.href;
            document.head.appendChild(clone);
            existing.add(u.pathname);
          }
        } catch (_) {}
      });
    }

    function executeSwappedScripts(container) {
      container.querySelectorAll('script').forEach((oldScript) => {
        const type = (oldScript.getAttribute('type') || '').trim().toLowerCase();
        if (type && type !== 'text/javascript' && type !== 'application/javascript' && type !== 'module') return;
        const fresh = document.createElement('script');
        Array.from(oldScript.attributes).forEach((attr) => fresh.setAttribute(attr.name, attr.value));
        fresh.textContent = oldScript.textContent;
        oldScript.replaceWith(fresh);
      });
    }

    async function loadAsyncTab(url, clickedTab, pushHistory = true) {
      if (activeController) {
        activeController.abort();
      }
      const controller = new AbortController();
      activeController = controller;

      const currentViewport = document.querySelector('[data-tab-viewport]') || document.querySelector('main#main-content');
      if (clickedTab) setTabBarActive(clickedTab);
      if (currentViewport) currentViewport.classList.add('is-tab-loading');
      if (progressBar) {
        progressBar.classList.remove('is-done');
        progressBar.classList.add('is-loading');
      }

      try {
        const res = await fetch(url, {
          headers: { 'X-Requested-With': 'fetch-tab' },
          credentials: 'same-origin',
          signal: controller.signal,
        });
        if (!res.ok) {
          window.location.href = url;
          return;
        }
        const html = await res.text();
        if (controller.signal.aborted) return;

        const parsed = new DOMParser().parseFromString(html, 'text/html');
        const nextViewport = parsed.querySelector('[data-tab-viewport]') || parsed.querySelector('main#main-content');
        if (!nextViewport || !currentViewport) {
          window.location.href = url;
          return;
        }

        syncStylesheets(parsed, res.url || url);
        if (parsed.title) document.title = parsed.title;

        currentViewport.innerHTML = nextViewport.innerHTML;
        currentViewport.classList.remove('is-tab-loading');
        executeSwappedScripts(currentViewport);
        triggerPanelEnter(currentViewport);

        if (pushHistory) {
          window.history.pushState({ asyncTab: true, url: res.url || url }, '', res.url || url);
        }
        window.dispatchEvent(new CustomEvent('fixitpro:tab-swapped', { detail: { url: res.url || url, viewport: currentViewport } }));
      } catch (err) {
        if (err && err.name === 'AbortError') return;
        window.location.href = url;
      } finally {
        if (activeController === controller) {
          activeController = null;
          if (currentViewport) currentViewport.classList.remove('is-tab-loading');
          if (progressBar) {
            progressBar.classList.remove('is-loading');
            progressBar.classList.add('is-done');
          }
        }
      }
    }

    document.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }

      const domTab = event.target?.closest?.('[data-tab-target]');
      if (domTab) {
        if (activateDomTab(domTab, true)) {
          event.preventDefault();
          event.stopImmediatePropagation();
        }
        return;
      }

      const asyncTab = event.target?.closest?.('a[data-async-tab]');
      if (!asyncTab) return;
      if (asyncTab.hasAttribute('download')) return;
      const target = (asyncTab.getAttribute('target') || '').toLowerCase();
      if (target && target !== '_self') return;

      let dest;
      try {
        dest = new URL(asyncTab.href, window.location.href);
      } catch (_) {
        return;
      }
      if (dest.origin !== window.location.origin) return;

      event.preventDefault();
      event.stopImmediatePropagation();
      loadAsyncTab(dest.href, asyncTab, true);
    }, true);

    window.addEventListener('popstate', (event) => {
      if (event.state && event.state.asyncTab) {
        loadAsyncTab(window.location.href, null, false);
      } else if (event.state && event.state.domTab) {
        const match = document.querySelector(`[data-tab-target="${CSS.escape(event.state.domTab)}"]`);
        if (match) activateDomTab(match, false);
      }
    });
  })();

  // ── Progressive Searchable Combobox for Long <select> Lists ──
  (() => {
    const CHECK_SVG = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
    let openPanelClose = null;

    function enhanceSelect(select) {
      if (!select || select.dataset.fxCombobox === '1') return;
      if (select.multiple || select.disabled || select.classList.contains('sr-only') || select.hasAttribute('data-no-combobox') || select.closest('.fx-combobox')) return;
      const optionCount = select.options ? select.options.length : 0;
      if (optionCount < 10 && !select.hasAttribute('data-searchable-select')) return;

      select.dataset.fxCombobox = '1';
      const wrapper = document.createElement('div');
      wrapper.className = 'fx-combobox';
      select.parentNode.insertBefore(wrapper, select);
      wrapper.appendChild(select);
      select.classList.add('fx-combobox-native');
      select.setAttribute('tabindex', '-1');
      select.setAttribute('aria-hidden', 'true');

      const listId = (select.id || 'fxCombo_' + Math.random().toString(36).slice(2, 8)) + '_listbox';
      const trigger = document.createElement('button');
      trigger.type = 'button';
      trigger.className = 'fx-combobox-trigger';
      trigger.setAttribute('aria-haspopup', 'listbox');
      trigger.setAttribute('aria-expanded', 'false');
      trigger.setAttribute('aria-controls', listId);
      const triggerLabel = document.createElement('span');
      triggerLabel.className = 'fx-combobox-trigger-label';
      trigger.appendChild(triggerLabel);

      const panel = document.createElement('div');
      panel.className = 'fx-combobox-panel';
      panel.hidden = true;

      const searchInput = document.createElement('input');
      searchInput.type = 'search';
      searchInput.className = 'fx-combobox-search';
      searchInput.placeholder = 'Search options...';
      searchInput.setAttribute('aria-label', 'Filter options');
      searchInput.autocomplete = 'off';

      const list = document.createElement('ul');
      list.id = listId;
      list.className = 'fx-combobox-list';
      list.setAttribute('role', 'listbox');

      panel.appendChild(searchInput);
      panel.appendChild(list);
      wrapper.appendChild(trigger);
      wrapper.appendChild(panel);

      let activeIndex = -1;
      let visibleItems = [];

      function syncTrigger() {
        const selectedOpt = select.options[select.selectedIndex] || select.options[0];
        const text = selectedOpt ? selectedOpt.textContent.trim() : 'Select an option';
        triggerLabel.textContent = text;
        trigger.classList.toggle('is-placeholder', !select.value);
      }

      function renderOptions(query = '') {
        const q = query.trim().toLowerCase();
        list.innerHTML = '';
        visibleItems = [];
        Array.from(select.options).forEach((opt, idx) => {
          if (opt.disabled && !opt.value) return;
          const label = opt.textContent.trim();
          if (q && !label.toLowerCase().includes(q)) return;
          const li = document.createElement('li');
          li.className = 'fx-combobox-option';
          li.setAttribute('role', 'option');
          li.dataset.index = String(idx);
          const isSelected = opt.value === select.value;
          li.setAttribute('aria-selected', String(isSelected));
          const span = document.createElement('span');
          span.textContent = label;
          li.appendChild(span);
          if (isSelected) {
            const check = document.createElement('span');
            check.className = 'fx-combobox-check';
            check.innerHTML = CHECK_SVG;
            li.appendChild(check);
          }
          li.addEventListener('click', () => {
            select.selectedIndex = idx;
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));
            syncTrigger();
            closePanel(true);
          });
          list.appendChild(li);
          visibleItems.push(li);
        });
        if (!visibleItems.length) {
          const empty = document.createElement('li');
          empty.className = 'fx-combobox-empty';
          empty.textContent = 'No matching options';
          list.appendChild(empty);
          activeIndex = -1;
        } else {
          const selIdx = visibleItems.findIndex(el => el.getAttribute('aria-selected') === 'true');
          setActive(selIdx >= 0 ? selIdx : 0);
        }
      }

      function setActive(index) {
        visibleItems.forEach((el, i) => el.classList.toggle('is-active', i === index));
        activeIndex = index;
        if (visibleItems[index]) {
          visibleItems[index].scrollIntoView({ block: 'nearest' });
        }
      }

      function openPanel() {
        if (openPanelClose && openPanelClose !== closePanel) openPanelClose(false);
        panel.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        searchInput.value = '';
        renderOptions('');
        openPanelClose = closePanel;
        requestAnimationFrame(() => searchInput.focus());
      }

      function closePanel(restoreFocus = false) {
        if (panel.hidden) return;
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (openPanelClose === closePanel) openPanelClose = null;
        if (restoreFocus) trigger.focus();
      }

      trigger.addEventListener('click', () => {
        if (panel.hidden) openPanel(); else closePanel(false);
      });

      trigger.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          openPanel();
        }
      });

      searchInput.addEventListener('input', () => renderOptions(searchInput.value));
      searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
          e.preventDefault();
          closePanel(true);
        } else if (e.key === 'ArrowDown') {
          e.preventDefault();
          if (visibleItems.length) setActive((activeIndex + 1) % visibleItems.length);
        } else if (e.key === 'ArrowUp') {
          e.preventDefault();
          if (visibleItems.length) setActive((activeIndex - 1 + visibleItems.length) % visibleItems.length);
        } else if (e.key === 'Enter') {
          e.preventDefault();
          if (visibleItems[activeIndex]) visibleItems[activeIndex].click();
        }
      });

      select.addEventListener('change', syncTrigger);
      if (typeof MutationObserver !== 'undefined') {
        const mo = new MutationObserver(() => {
          syncTrigger();
          if (!panel.hidden) renderOptions(searchInput.value);
        });
        mo.observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled'] });
      }
      document.addEventListener('click', (e) => {
        if (!panel.hidden && !wrapper.contains(e.target)) closePanel(false);
      });

      if (select.id) {
        const lbl = document.querySelector(`label[for="${CSS.escape(select.id)}"]`);
        if (lbl) lbl.addEventListener('click', (e) => { e.preventDefault(); trigger.focus(); openPanel(); });
      }

      syncTrigger();
    }

    function initSearchableSelects(root = document) {
      root.querySelectorAll('select.form-control, select.form-select').forEach(enhanceSelect);
    }

    function initPopoverMenus() {
      document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-popover-trigger]');
        if (trigger) {
          const popover = trigger.closest('.fx-popover');
          const menu = popover?.querySelector('.fx-popover-menu');
          if (!menu) return;
          const willOpen = menu.hidden;
          document.querySelectorAll('.fx-popover-menu:not([hidden])').forEach(m => {
            m.hidden = true;
            m.closest('.fx-popover')?.querySelector('[data-popover-trigger]')?.setAttribute('aria-expanded', 'false');
          });
          menu.hidden = !willOpen;
          trigger.setAttribute('aria-expanded', String(willOpen));
          return;
        }
        if (!e.target.closest('.fx-popover-menu')) {
          document.querySelectorAll('.fx-popover-menu:not([hidden])').forEach(m => {
            m.hidden = true;
            m.closest('.fx-popover')?.querySelector('[data-popover-trigger]')?.setAttribute('aria-expanded', 'false');
          });
        }
      });
      document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.fx-popover-menu:not([hidden])').forEach(m => {
          m.hidden = true;
          const t = m.closest('.fx-popover')?.querySelector('[data-popover-trigger]');
          if (t) { t.setAttribute('aria-expanded', 'false'); t.focus(); }
        });
      });
    }

    window.FixItInitComboboxes = initSearchableSelects;
    function initMotionChoreography(root = document) {
      if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
      const groups = root.querySelectorAll('.kpi-grid, .admin-metric-strip, .recent-bookings-list, .worker-job-list');
      groups.forEach(group => {
        Array.from(group.children).slice(0, 8).forEach((child, idx) => {
          if (child.dataset.fxStaggered) return;
          child.dataset.fxStaggered = '1';
          child.style.setProperty('--stagger-index', String(idx));
          child.classList.add('fx-stagger-item');
        });
      });
      root.querySelectorAll('.live-quote-estimator-range').forEach(rangeEl => {
        if (rangeEl.dataset.fxPriceObserved) return;
        rangeEl.dataset.fxPriceObserved = '1';
        const obs = new MutationObserver(() => {
          rangeEl.classList.remove('fx-price-bump');
          void rangeEl.offsetWidth;
          rangeEl.classList.add('fx-price-bump');
        });
        obs.observe(rangeEl, { childList: true, characterData: true, subtree: true });
      });
    }

    function initResponsiveTables(root = document) {
      root.querySelectorAll('.dashboard-main table').forEach((table) => {
        if (table.closest('.table-container, .table-responsive, .p6-table-scroll')) return;
        const wrap = document.createElement('div');
        wrap.className = 'p6-table-scroll';
        table.parentNode.insertBefore(wrap, table);
        wrap.appendChild(table);
      });
    }

    const EYE_OPEN_SVG = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_OFF_SVG = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';

    function initPasswordToggles(root = document) {
      root.querySelectorAll('input[type="password"]').forEach((input) => {
        if (input.dataset.fxPwToggle === '1' || input.closest('.fx-pw-wrap, .password-toggle-wrapper')) return;
        const parent = input.parentElement;
        if (!parent || parent.querySelector('button[aria-label*="password" i], .password-toggle, .toggle-password, .password-toggle-btn, .fx-pw-toggle')) return;
        input.dataset.fxPwToggle = '1';
        const wrap = document.createElement('div');
        wrap.className = 'fx-pw-wrap';
        parent.insertBefore(wrap, input);
        wrap.appendChild(input);
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'fx-pw-toggle';
        btn.setAttribute('aria-label', 'Show password');
        btn.setAttribute('aria-pressed', 'false');
        btn.innerHTML = EYE_OPEN_SVG;
        btn.addEventListener('click', () => {
          const showing = input.type === 'text';
          input.type = showing ? 'password' : 'text';
          btn.setAttribute('aria-pressed', String(!showing));
          btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
          btn.innerHTML = showing ? EYE_OPEN_SVG : EYE_OFF_SVG;
        });
        wrap.appendChild(btn);
      });
    }

    function initDiscoveryChoiceSummary(root = document) {
      const form = root.querySelector('#specificDiscoveryForm');
      const svcChip = root.querySelector('#fxSummaryServiceChip span');
      const locChip = root.querySelector('#fxSummaryLocationChip span');
      if (!form || !svcChip || !locChip) return;
      const sync = () => {
        const checked = Array.from(form.querySelectorAll('input[name="service_ids[]"]:checked, input[name="services[]"]:checked'));
        if (checked.length === 1) {
          const lbl = checked[0].closest('label')?.textContent?.trim() || '1 service selected';
          svcChip.textContent = lbl.length > 34 ? lbl.slice(0, 32) + '…' : lbl;
        } else if (checked.length > 1) {
          svcChip.textContent = `${checked.length} services selected`;
        } else {
          svcChip.textContent = 'Select a service';
        }
        const brgy = form.querySelector('select[name="barangay"], #discoveryBarangaySelect');
        const brgyVal = brgy && brgy.value ? brgy.value.trim() : '';
        locChip.textContent = brgyVal ? `${brgyVal}, Bacolod` : 'Bacolod City';
      };
      form.addEventListener('change', sync);
      sync();
    }

    window.FixItInitResponsiveTables = initResponsiveTables;
    window.FixItInitPasswordToggles = initPasswordToggles;

    const bootEnhancements = () => {
      initSearchableSelects();
      initPopoverMenus();
      initMotionChoreography();
      initResponsiveTables();
      initPasswordToggles();
      initDiscoveryChoiceSummary();
    };

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', bootEnhancements);
    } else {
      bootEnhancements();
    }
  })();
