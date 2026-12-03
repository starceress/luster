(function () {
  function wireDropdowns() {
    document.querySelectorAll('.fl-category-dropdown select:not([data-fl-wired])').forEach(function (s) {
      s.setAttribute('data-fl-wired', '1');
      s.addEventListener('change', function () { s.form.submit(); });
    });
  }

  function wireDeleteMembershipConfirm() {
    document.querySelectorAll('form.fl-form-update:not([data-fl-delete-wired]), form.fl-collective-update-form:not([data-fl-delete-wired])').forEach(function (form) {
      var box = form.querySelector('input[name="delete_membership"]');
      if (!box) { return; }
      form.setAttribute('data-fl-delete-wired', '1');

      // Deleting a membership ignores every other box on the form, so the browser's
      // own checks on those boxes (a half-typed URL, a required answer) mustn't
      // stop it. Unticking puts the checks back, and so does the Clear button.
      var matchDeleteBox = function () { form.noValidate = box.checked; };
      matchDeleteBox();
      box.addEventListener('change', matchDeleteBox);
      form.addEventListener('reset', function () { window.setTimeout(matchDeleteBox, 0); });

      if (!form.classList.contains('fl-form-update')) { return; }
      form.addEventListener('submit', function (e) {
        if (box.checked && !window.confirm('Are you sure you want to permanently delete your membership? This cannot be undone.')) {
          e.preventDefault();
        }
      });
    });
  }

  function wireToggleForms() {
    document.querySelectorAll('[data-fl-toggle]:not([data-fl-wired-toggle])').forEach(function (btn) {
      btn.setAttribute('data-fl-wired-toggle', '1');
      var activate = function (e) {
        e.preventDefault();
        var target = document.getElementById(btn.getAttribute('data-fl-toggle'));
        if (!target) { return; }
        var willShow = target.hidden;
        target.hidden = !willShow;
        btn.setAttribute('aria-expanded', willShow ? 'true' : 'false');
        // The form this toggle reveals (e.g. affiliate apply, code donation)
        // may sit well below the toggle itself on the host page, so bring it
        // into view instead of leaving the visitor to notice and scroll on
        // their own.
        if (willShow) {
          target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      };
      btn.addEventListener('click', activate);
      // Link-style toggles are <a> with no href (so there's no real navigation
      // to prevent), which means they also don't get native Enter/Space
      // activation the way a <button> does — wire it by hand.
      if (btn.tagName === 'A') {
        btn.addEventListener('keydown', function (e) {
          if (e.key === 'Enter' || e.key === ' ') {
            activate(e);
          }
        });
      }
    });
  }

  function wireAll() {
    wireDropdowns();
    wireDeleteMembershipConfirm();
    wireToggleForms();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', wireAll);
  } else {
    wireAll();
  }
})();
