// Small UI helpers used by every controller.
// Data from the API is always put into the page with textContent (never innerHTML),
// so a message like "<script>..." is shown as text and cannot run (XSS protection).
const Utils = {
  // Bootstrap toast in the bottom-right corner. type: success | danger | warning | info
  toast: function (message, type) {
    const container = document.getElementById('toastContainer');
    const toastEl = document.getElementById('toastTemplate').content.firstElementChild.cloneNode(true);
    toastEl.classList.add('text-bg-' + (type || 'success'));
    if (type === 'danger') {
      toastEl.setAttribute('role', 'alert'); // errors are read out at once
      toastEl.setAttribute('aria-live', 'assertive');
    }
    toastEl.querySelector('.toast-body').textContent = message;
    container.appendChild(toastEl);
    while (container.children.length > 3) { // at most 3 popups, the oldest goes first
      const oldest = container.firstElementChild;
      bootstrap.Toast.getInstance(oldest)?.dispose();
      oldest.remove();
    }
    toastEl.addEventListener('hidden.bs.toast', function () { toastEl.remove(); });
    bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 3500 }).show();
  },

  // Shows an ApiError (unless RestClient already did) including the field errors
  showError: function (error) {
    if (error && error.handled) {
      return;
    }
    const details = error && error.details ? Object.values(error.details) : [];
    const text = (error && error.message ? error.message : 'Something went wrong.') +
      (details.length ? ': ' + details.join(', ') : '');
    Utils.toast(text, 'danger');
  },

  // Form fields -> plain object { name: value } (only fields with a name)
  formData: function (form) {
    const data = {};
    new FormData(form).forEach(function (value, key) {
      data[key] = typeof value === 'string' ? value.trim() : value;
    });
    return data;
  },

  // Password confirmation: compares the last two password fields of a form
  // (profile: new + confirm). Returns true if they differ.
  passwordsMismatch: function (form) {
    const fields = form.querySelectorAll('input[type="password"]');
    if (fields.length < 2) {
      return false;
    }
    const confirm = fields[fields.length - 1];
    const first = fields[fields.length - 2];
    const mismatch = confirm.value !== first.value;
    confirm.setCustomValidity(mismatch ? 'Passwords do not match.' : '');
    return mismatch;
  },

  // A copy of the first element inside <template id="...">
  fromTemplate: function (templateId) {
    const element = document.getElementById(templateId).content.firstElementChild.cloneNode(true);
    Utils.hideIcons(element);
    return element;
  },

  // Icons are decoration: the button or link around them carries the name, so screen readers skip them
  hideIcons: function (root) {
    root.querySelectorAll('i.fa-solid').forEach(function (icon) {
      icon.setAttribute('aria-hidden', 'true');
    });
  },

  // Fills every [data-field="key"] inside element with values[key] as TEXT
  fill: function (element, values) {
    Object.keys(values).forEach(function (key) {
      element.querySelectorAll('[data-field="' + key + '"]').forEach(function (target) {
        target.textContent = values[key];
      });
    });
    return element;
  },

  // "Liam Novak" -> "LN"
  initials: function (name) {
    return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2)
      .map(function (part) { return part.charAt(0).toUpperCase(); }).join('');
  },

  // Maintenance status -> label and Bootstrap badge class (only fixed values, never user input)
  STATUS: {
    new: { label: 'New', badge: 'text-bg-warning' },
    in_review: { label: 'In review', badge: 'text-bg-info' },
    assigned: { label: 'Assigned', badge: 'text-bg-primary' },
    in_progress: { label: 'In progress', badge: 'text-bg-info' },
    done: { label: 'Done', badge: 'text-bg-success' },
    cancelled: { label: 'Cancelled', badge: 'text-bg-secondary' }
  },

  CATEGORY: {
    plumbing: 'Plumbing', electrical: 'Electrical', heating: 'Heating',
    elevator: 'Elevator', common_area: 'Common area', other: 'Other'
  },

  PRIORITY: { low: 'Low', normal: 'Normal', urgent: 'Urgent' },

  // Label for a fixed value (status, category, priority), or the raw value if unknown
  label: function (map, key) {
    return map[key] || key;
  },

  // { name: 'A', floors: 6, apartments_per_floor: 3 } -> one line of text
  stairwayLabel: function (stairway) {
    return 'Stairway ' + stairway.name + ' (floors: ' + stairway.floors + ', apartments per floor: ' + stairway.apartments_per_floor + ')';
  },

  // Fills a <select> with options (text via textContent). items: [{ value, label }]
  fillSelect: function (select, items, placeholder) {
    select.replaceChildren();
    if (placeholder !== undefined) {
      const first = document.createElement('option');
      first.value = '';
      first.textContent = placeholder;
      select.appendChild(first);
    }
    items.forEach(function (item) {
      const option = document.createElement('option');
      option.value = item.value;
      option.textContent = item.label;
      select.appendChild(option);
    });
  },

  setStatusBadge: function (badgeEl, status) {
    const info = Utils.STATUS[status] || { label: status, badge: 'text-bg-secondary' };
    badgeEl.className = 'badge ' + info.badge;
    badgeEl.textContent = info.label;
  },

  // Shows or hides an element (Bootstrap d-none)
  show: function (element, visible) {
    element.classList.toggle('d-none', !visible);
  },

  // Opens a Bootstrap modal by id and returns its instance
  openModal: function (modalId) {
    const element = document.getElementById(modalId);
    const modal = bootstrap.Modal.getOrCreateInstance(element);
    const opener = document.activeElement;
    // keyboard users start in the first field and get back to the button they came from
    element.addEventListener('shown.bs.modal', function () {
      const first = element.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea, .modal-footer .btn');
      if (first) {
        first.focus();
      }
    }, { once: true });
    element.addEventListener('hidden.bs.modal', function () {
      if (opener && opener.isConnected) {
        opener.focus();
      }
    }, { once: true });
    modal.show();
    return modal;
  },

  closeModal: function (modalId) {
    const modal = bootstrap.Modal.getInstance(document.getElementById(modalId));
    if (modal) {
      modal.hide();
    }
  },

  // Before a view is replaced: close open modals so no dark backdrop stays behind
  closeAllModals: function () {
    document.querySelectorAll('.modal.show').forEach(function (modalEl) {
      const modal = bootstrap.Modal.getInstance(modalEl);
      if (modal) {
        modal.hide();
      }
    });
    document.querySelectorAll('.modal-backdrop').forEach(function (backdrop) { backdrop.remove(); });
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
  },

  // Shared "Are you sure?" dialog (index.html). onConfirm runs when "Delete" is clicked.
  confirm: function (title, message, onConfirm) {
    document.getElementById('confirmModalLabel').textContent = title;
    document.getElementById('confirmModalText').textContent = message;
    const button = document.getElementById('confirmModalButton');
    button.onclick = function () {
      Utils.closeModal('confirmModal');
      onConfirm();
    };
    Utils.openModal('confirmModal');
  },

  // Topbar name and role classes on <body> (role-admin shows .admin-only, is-staff shows .staff-only,
  // role-resident / role-worker show .resident-only / .worker-only)
  renderCurrentUser: function () {
    const user = Auth.getUser();
    document.body.classList.toggle('role-admin', Auth.isAdmin());
    document.body.classList.toggle('role-manager', Auth.isManager());
    document.body.classList.toggle('role-worker', Auth.isWorker());
    document.body.classList.toggle('role-resident', Auth.isResident());
    document.body.classList.toggle('is-staff', Auth.isStaff());
    document.getElementById('topbarUserName').textContent = user ? user.full_name : '';
    document.getElementById('topbarUserRole').textContent = user ? user.role : '';
  }
};
