// Maintenance requests. What each role sees and can do (the backend checks every rule again):
//   resident  own requests; edit the title or cancel while "new"; delete while new/cancelled
//   manager   requests of their buildings; set category, priority, status and assign a worker
//   worker    requests assigned to them; start work (in_progress) and finish (done)
//   admin     everything
const MaintenanceController = {
  editing: null, // null = the modal creates a new request
  me: null,        // the logged-in user from /auth/me (home_building_id is not in the token)
  buildings: [],   // the buildings the user lives in, serves or manages

  init: function () {
    document.getElementById('newRequestButton').addEventListener('click', function () {
      MaintenanceController.openModal(null);
    });
    document.getElementById('requestForm').addEventListener('submit', MaintenanceController.save);
    document.getElementById('requestStatusFilter').addEventListener('change', MaintenanceController.load);
    document.getElementById('requestBuildingFilter').addEventListener('change', MaintenanceController.load);
    // Residents, and managers who live in a building, can submit requests
    Promise.all([AuthService.me(), BuildingService.getAll()]).then(function (results) {
      MaintenanceController.me = results[0];
      MaintenanceController.buildings = results[1];
      const canCreate = Auth.isResident() || (Auth.isManager() && results[0].home_building_id !== null);
      Utils.show(document.getElementById('newRequestButton'), canCreate);
      MaintenanceController.loadBuildingFilter();
      MaintenanceController.load();
    }).catch(Utils.showError);
  },

  // Admin, or the manager of the building the request belongs to (a manager's own request elsewhere is a resident's)
  manages: function (request) {
    return Auth.isAdmin() || MaintenanceController.buildings.some(function (building) {
      return building.building_id === request.building_id && building.manager_id === Number(Auth.getUser().user_id);
    });
  },

  // Only admins with several buildings need the building filter (managers see just their own)
  loadBuildingFilter: function () {
    if (!Auth.isAdmin()) {
      return;
    }
    BuildingService.getAll().then(function (buildings) {
      const select = document.getElementById('requestBuildingFilter');
      Utils.fillSelect(select, buildings.map(function (b) { return { value: b.building_id, label: b.name }; }), 'All buildings');
      Utils.show(select, buildings.length > 1);
    }).catch(Utils.showError);
  },

  // The filters are sent to the API as ?status=...&building_id=...
  load: function () {
    const filters = {};
    const status = document.getElementById('requestStatusFilter').value;
    const building = document.getElementById('requestBuildingFilter').value;
    if (status) {
      filters.status = status;
    }
    if (building) {
      filters.building_id = building;
    }

    MaintenanceRequestService.getAll(filters).then(function (requests) {
      const table = document.getElementById('requestTable');
      table.replaceChildren();
      requests.forEach(function (request) {
        table.appendChild(MaintenanceController.buildRow(request));
      });
      Utils.show(document.getElementById('requestTableEmpty'), requests.length === 0);
    }).catch(Utils.showError);
  },

  buildRow: function (request) {
    const row = Utils.fill(Utils.fromTemplate('requestRowTemplate'), {
      request_id: request.request_id,
      title: request.title,
      building_name: request.building_name,
      category_label: Utils.label(Utils.CATEGORY, request.category),
      full_name: request.full_name,
      worker_label: request.worker_name || '-'
    });
    Utils.setStatusBadge(row.querySelector('[data-role="status"]'), request.status);
    const priority = row.querySelector('[data-role="priority"]');
    priority.textContent = Utils.label(Utils.PRIORITY, request.priority);
    priority.className = 'badge ' + (request.priority === 'urgent' ? 'text-bg-danger' : 'text-bg-light');

    const isNew = request.status === 'new';
    const closed = request.status === 'done' || request.status === 'cancelled';
    const mine = Auth.isOwner(request.user_id);
    const manages = MaintenanceController.manages(request);
    const assignedToMe = Auth.isWorker() && Auth.isOwner(request.assigned_to);
    const buttons = {
      edit: (manages && !closed) || (mine && isNew),
      cancel: mine && isNew,
      start: assignedToMe && request.status === 'assigned',
      finish: assignedToMe && request.status === 'in_progress',
      delete: manages || (mine && (isNew || request.status === 'cancelled'))
    };
    let any = false;
    Object.keys(buttons).forEach(function (action) {
      const button = row.querySelector('[data-action="' + action + '"]');
      Utils.show(button, buttons[action]);
      any = any || buttons[action];
    });
    Utils.show(row.querySelector('[data-role="actions"]'), any);

    const on = function (action, handler) {
      row.querySelector('[data-action="' + action + '"]').addEventListener('click', handler);
    };
    on('edit', function () { MaintenanceController.openModal(request); });
    on('cancel', function () { MaintenanceController.setStatus(request, 'cancelled', 'Request cancelled.'); });
    on('start', function () { MaintenanceController.setStatus(request, 'in_progress', 'Work started.'); });
    on('finish', function () { MaintenanceController.setStatus(request, 'done', 'Request marked as done.'); });
    on('delete', function () { MaintenanceController.remove(request); });
    return row;
  },

  setStatus: function (request, status, message) {
    MaintenanceRequestService.update(request.request_id, { status: status })
      .then(function () {
        Utils.toast(message);
        MaintenanceController.load();
      })
      .catch(Utils.showError);
  },

  openModal: function (request) {
    const form = document.getElementById('requestForm');
    form.reset();
    MaintenanceController.editing = request;
    document.getElementById('requestModalLabel').textContent = request ? 'Edit request' : 'New maintenance request';
    const manage = request !== null && MaintenanceController.manages(request);
    // Residents choose category and priority when they submit; afterwards only the management changes them
    Utils.show(document.getElementById('requestCategoryGroup'), request === null || manage);
    Utils.show(document.getElementById('requestPriorityGroup'), request === null || manage);
    Utils.show(document.getElementById('requestStatusGroup'), manage);
    Utils.show(document.getElementById('requestWorkerGroup'), manage);
    if (request) {
      form.elements.title.value = request.title;
      form.elements.category.value = request.category;
      form.elements.priority.value = request.priority;
      form.elements.status.value = request.status;
    }
    if (manage) {
      MaintenanceController.loadWorkers(request).then(function () { Utils.openModal('requestModal'); });
    } else {
      Utils.openModal('requestModal');
    }
  },

  // Workers of the request's building (admins and managers may read them)
  loadWorkers: function (request) {
    return BuildingService.getWorkers(request.building_id).then(function (workers) {
      const select = document.getElementById('requestWorker');
      const options = workers.map(function (w) { return { value: w.user_id, label: w.full_name }; });
      // a worker who no longer serves the building must stay selected, or saving would remove them
      if (request.assigned_to !== null && !workers.some(function (w) { return w.user_id === request.assigned_to; })) {
        options.push({ value: request.assigned_to, label: request.worker_name + ' (not in this building)' });
      }
      Utils.fillSelect(select, options, 'Nobody');
      select.value = request.assigned_to === null ? '' : request.assigned_to;
    }).catch(Utils.showError);
  },

  save: function (event) {
    event.preventDefault();
    const form = event.target;
    const current = MaintenanceController.editing;
    let data = Utils.formData(form);
    if (current === null) {
      data = { title: data.title, category: data.category, priority: data.priority };
    } else if (MaintenanceController.manages(current)) {
      // send only what changed, so an unchanged field can never cause a rule error
      const changes = {};
      ['title', 'category', 'priority', 'status'].forEach(function (key) {
        if (data[key] !== current[key]) {
          changes[key] = data[key];
        }
      });
      const worker = data.assigned_to === '' ? null : Number(data.assigned_to);
      if (worker !== current.assigned_to) {
        changes.assigned_to = worker;
      }
      data = changes;
    } else {
      data = { title: data.title };
    }
    if (current && Object.keys(data).length === 0) {
      Utils.closeModal('requestModal'); // nothing changed
      return;
    }
    const request = current ? MaintenanceRequestService.update(current.request_id, data) : MaintenanceRequestService.create(data);
    request
      .then(function () {
        Utils.closeModal('requestModal');
        Utils.toast(current ? 'Request updated.' : 'Request submitted.');
        MaintenanceController.load();
      })
      .catch(Utils.showError);
  },

  remove: function (request) {
    Utils.confirm('Delete request', 'Delete the request "' + request.title + '"?', function () {
      MaintenanceRequestService.remove(request.request_id)
        .then(function () {
          Utils.toast('Request deleted.');
          MaintenanceController.load();
        })
        .catch(Utils.showError);
    });
  }
};
