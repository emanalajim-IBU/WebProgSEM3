// Colour modes: light and dark. Loaded in <head> so the page never flashes the wrong colours.
// The button #themeToggle switches between them; the choice is kept in localStorage.
(function () {
  'use strict';

  const modes = {
    light: { label: 'Light mode', icon: 'fa-sun' },
    dark: { label: 'Dark mode', icon: 'fa-moon' }
  };

  function apply(name) {
    document.documentElement.dataset.bsTheme = name === 'dark' ? 'dark' : 'light';
    document.documentElement.dataset.theme = name;
    const icon = document.querySelector('#themeToggle i');
    if (icon) {
      icon.className = 'fa-solid ' + modes[name].icon;
      icon.parentElement.setAttribute('aria-label', 'Change colour mode (now: ' + name + ')');
    }
  }

  let current = localStorage.getItem('bms_theme');
  if (!modes[current]) {
    current = 'light';
  }
  apply(current);
  document.addEventListener('DOMContentLoaded', function () { apply(current); });

  document.addEventListener('click', function (event) {
    if (event.target.closest('#themeToggle')) {
      const names = Object.keys(modes);
      current = names[(names.indexOf(current) + 1) % names.length];
      localStorage.setItem('bms_theme', current);
      apply(current);
      Utils.toast(modes[current].label, 'success');
    }
  });
})();
