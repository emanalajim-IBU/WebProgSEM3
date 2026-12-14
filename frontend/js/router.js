// Hash-based SPA router: loads views/<name>.html into the page without a reload,
// then calls the view's controller (views/ = HTML only, controllers/ = behaviour).
//
//   VIEW        views/*.html           HTML only, no JavaScript, no AJAX
//   CONTROLLER  js/controllers/*.js    DOM + events, asks services for data
//   SERVICE     js/services/*.js       the ONLY code that talks to the backend (via RestClient)
(function () {
  'use strict';

  const defaultRoute = '/dashboard';
  // public: no login needed; staffOnly: only for admins and managers (the backend checks again)
  const routes = {
    '/login':         { view: 'login',         layout: 'auth', title: 'Login',         controller: LoginController,         public: true },
    '/dashboard':     { view: 'dashboard',     layout: 'app',  title: 'Dashboard',     controller: DashboardController },
    '/channels':      { view: 'channels',      layout: 'app',  title: 'Chat channels', controller: ChannelsController },
    '/announcements': { view: 'announcements', layout: 'app',  title: 'Announcements', controller: AnnouncementsController },
    '/maintenance':   { view: 'maintenance',   layout: 'app',  title: 'Maintenance',   controller: MaintenanceController },
    '/buildings':     { view: 'buildings',     layout: 'app',  title: 'Buildings',     controller: BuildingsController },
    '/users':         { view: 'users',         layout: 'app',  title: 'Users',         controller: UsersController, staffOnly: true },
    '/profile':       { view: 'profile',       layout: 'app',  title: 'Profile',       controller: ProfileController }
  };
  const notFound = { view: 'not-found', layout: 'app', title: 'Page not found' };

  const authView = document.getElementById('authView');
  const shell = document.getElementById('shell');
  const appView = document.getElementById('appView');
  let renderCount = 0;

  function currentPath() {
    return window.location.hash.replace(/^#/, '') || defaultRoute;
  }

  function setActiveLink(path) {
    document.querySelectorAll('#sidebar [data-route]').forEach(function (link) {
      const active = link.dataset.route === path;
      link.classList.toggle('active', active);
      if (active) {
        link.setAttribute('aria-current', 'page');
      } else {
        link.removeAttribute('aria-current');
      }
    });
  }

  // Returns the hash to go to instead, or null when the user may open this route
  function redirectFor(route) {
    if (route.public) {
      return Auth.isLoggedIn() ? '#/dashboard' : null; // logged in -> no login page
    }
    if (!Auth.isLoggedIn()) {
      return '#/login';
    }
    if (route.staffOnly && !Auth.isStaff()) {
      Utils.toast('This page is only available to administrators and managers.', 'danger');
      return '#/dashboard';
    }
    return null;
  }

  async function render() {
    const path = currentPath();
    const route = routes[path] || notFound;

    const redirect = redirectFor(route);
    if (redirect !== null) {
      window.location.hash = redirect; // triggers hashchange -> render() again
      return;
    }

    const thisRender = ++renderCount;
    const target = route.layout === 'auth' ? authView : appView;

    let html;
    let loaded = true;
    try {
      const response = await fetch('views/' + route.view + '.html', { cache: 'no-cache' }); // revalidate, so edited views show up
      if (!response.ok) {
        throw new Error('HTTP ' + response.status);
      }
      html = await response.text();
    } catch (error) {
      loaded = false;
      html = '<div class="alert alert-danger m-3">Could not load this page. ' +
        'Open the app through XAMPP (http://localhost/...) instead of opening the file directly.</div>';
    }
    if (thisRender !== renderCount) {
      return; // a newer navigation started meanwhile
    }

    Utils.closeAllModals();
    Utils.renderCurrentUser();
    authView.classList.toggle('d-none', route.layout !== 'auth');
    shell.classList.toggle('d-none', route.layout === 'auth');
    authView.replaceChildren();
    appView.replaceChildren();
    target.innerHTML = html; // our own view file, never data from the API
    document.title = route.title + ' | Building Management System';
    setActiveLink(path);
    window.scrollTo(0, 0);
    Utils.hideIcons(document.body);
    // After a page change move the focus to the new page (not on the first load)
    if (thisRender > 1) {
      const start = target.querySelector(route.layout === 'auth' ? 'input' : 'h1');
      if (start) {
        if (start.tagName === 'H1') {
          start.tabIndex = -1;
        }
        start.focus({ preventScroll: true });
      }
    }

    if (loaded && route.controller) {
      route.controller.init();
    }
  }

  window.addEventListener('hashchange', render);
  window.addEventListener('DOMContentLoaded', render);
})();
