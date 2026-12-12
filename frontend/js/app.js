// UI behaviour shared by all views: sidebar toggle, logout and the live password check.
(function () {
  'use strict';

  const mobileQuery = window.matchMedia('(max-width: 767.98px)');

  // aria-expanded tells screen readers whether the menu is open (desktop: full width, phone: shown)
  function syncMenuState() {
    const toggled = document.body.classList.contains('sidebar-toggled');
    const open = mobileQuery.matches ? toggled : !toggled;
    document.querySelectorAll('#sidebarToggle, #sidebarOpen').forEach(function (button) {
      button.setAttribute('aria-expanded', String(open));
    });
  }

  // Phone only: Escape closes the menu and returns to the button that opens it
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && mobileQuery.matches && document.body.classList.contains('sidebar-toggled')) {
      document.body.classList.remove('sidebar-toggled');
      syncMenuState();
      document.getElementById('sidebarOpen').focus();
    }
  });

  document.addEventListener('click', function (event) {
    if (event.target.closest('#sidebarToggle, #sidebarOpen')) {
      document.body.classList.toggle('sidebar-toggled');
      syncMenuState();
      if (mobileQuery.matches && document.body.classList.contains('sidebar-toggled')) {
        setTimeout(function () { document.getElementById('sidebarToggle').focus(); }, 50);
      }
    } else if (event.target.closest('#sidebarBackdrop')) {
      document.body.classList.remove('sidebar-toggled');
      syncMenuState();
    } else if (event.target.closest('#skipLink')) {
      // a button, not a link: the address after # is used by the router
      document.getElementById('appView').focus();
    } else if (event.target.closest('[data-action="logout"]')) {
      event.preventDefault();
      Auth.logout();
    }
  });

  // Reset the sidebar state when the screen crosses the mobile breakpoint
  mobileQuery.addEventListener('change', function () {
    document.body.classList.remove('sidebar-toggled');
    syncMenuState();
  });

  // Close the sidebar after navigating on a phone
  window.addEventListener('hashchange', function () {
    if (mobileQuery.matches) {
      document.body.classList.remove('sidebar-toggled');
      syncMenuState();
    }
  });

  // Live password confirmation while typing (profile form, see Utils.passwordsMismatch)
  document.addEventListener('input', function (event) {
    if (event.target.form && event.target.type === 'password') {
      Utils.passwordsMismatch(event.target.form);
    }
  });
})();
