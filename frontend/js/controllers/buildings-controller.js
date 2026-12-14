// Buildings: everybody sees the buildings they belong to; admins create, edit and delete them;
// admins and the manager of a building manage its workers.
const BuildingsController = {
  editingId: null,   // null = the modal creates a new building
  workersBuilding: null,
  stairwaysBefore: 0, // stairways the edited building has now
  managers: [],      // users with the role manager (admins only)

  init: function () {
    document.getElementById('newBuildingButton').addEventListener('click', function () {
      BuildingsController.openModal(null);
    });
    document.getElementById('buildingForm').addEventListener('submit', BuildingsController.save);
    document.getElementById('stairwayCount').addEventListener('change', function (event) {
      BuildingsController.showStairwayRows(Number(event.target.value), []);
    });
    document.getElementById('workerForm').addEventListener('submit', BuildingsController.addWorker);
    BuildingsController.load();
  },

  load: function () {
    BuildingService.getAll().then(function (buildings) {
      const table = document.getElementById('buildingTable');
      table.replaceChildren();
      buildings.forEach(function (building) {
        const row = Utils.fill(Utils.fromTemplate('buildingRowTemplate'), {
          building_id: building.building_id,
          name: building.name,
          address: building.address || '',
          manager_name: building.manager_name || 'No manager'
        });
        (building.stairways || []).forEach(function (stairway) {
          const line = Utils.fromTemplate('stairwayLineTemplate');
          line.textContent = Utils.stairwayLabel(stairway);
          row.querySelector('[data-role="stairways"]').appendChild(line);
        });
        if (Number(building.is_active) === 0) {
          const badge = document.createElement('span');
          badge.className = 'badge text-bg-secondary ms-2';
          badge.textContent = 'Inactive';
          row.querySelector('[data-field="name"]').after(badge);
        }
        row.querySelector('[data-action="workers"]').addEventListener('click', function () {
          BuildingsController.openWorkers(building);
        });
        row.querySelector('[data-action="edit"]').addEventListener('click', function () {
          BuildingsController.openModal(building);
        });
        row.querySelector('[data-action="delete"]').addEventListener('click', function () {
          BuildingsController.remove(building);
        });
        table.appendChild(row);
      });
      Utils.show(document.getElementById('buildingTableEmpty'), buildings.length === 0);
    }).catch(Utils.showError);
  },

  openModal: function (building) {
    const form = document.getElementById('buildingForm');
    form.reset();
    BuildingsController.editingId = building ? building.building_id : null;
    document.getElementById('buildingModalLabel').textContent = building ? 'Edit building' : 'New building';
    // The manager list comes from /users (admins only; this modal is admin-only anyway)
    UserService.getAll().then(function (users) {
      const managers = users.filter(function (user) { return user.role === Config.MANAGER_ROLE; })
        .map(function (user) { return { value: user.user_id, label: user.full_name }; });
      Utils.fillSelect(form.elements.manager_id, managers, 'No manager');
      if (building) {
        form.elements.name.value = building.name;
        form.elements.address.value = building.address || '';
        form.elements.is_active.checked = Number(building.is_active) !== 0;
        form.elements.manager_id.value = building.manager_id === null ? '' : building.manager_id;
      }
      const stairways = (building && building.stairways) || [];
      const count = stairways.length || 1;
      BuildingsController.stairwaysBefore = stairways.length;
      document.getElementById('stairwayCount').value = count;
      document.getElementById('stairwayRows').replaceChildren();
      BuildingsController.showStairwayRows(count, stairways);
      Utils.openModal('buildingModal');
    }).catch(Utils.showError);
  },

  // Adds or removes rows at the end only (the backend matches stairways by position), so typed values stay
  showStairwayRows: function (count, stairways) {
    const rows = document.getElementById('stairwayRows');
    while (rows.children.length > count) {
      rows.lastElementChild.remove();
    }
    while (rows.children.length < count) {
      const index = rows.children.length;
      const row = Utils.fill(Utils.fromTemplate('stairwayRowTemplate'), { stairway: 'Stairway ' + 'ABCD'[index] });
      if (stairways[index]) {
        row.querySelector('[data-role="floors"]').value = stairways[index].floors;
        row.querySelector('[data-role="apartments"]').value = stairways[index].apartments_per_floor;
      }
      rows.appendChild(row);
    }
  },

  save: function (event) {
    event.preventDefault();
    const data = Utils.formData(event.target);
    data.is_active = event.target.elements.is_active.checked;
    data.manager_id = data.manager_id === '' ? null : Number(data.manager_id);
    data.stairways = Array.from(document.getElementById('stairwayRows').children).map(function (row) {
      return {
        floors: Number(row.querySelector('[data-role="floors"]').value),
        apartments_per_floor: Number(row.querySelector('[data-role="apartments"]').value)
      };
    });
    const id = BuildingsController.editingId;
    const send = function () {
      const request = id ? BuildingService.update(id, data) : BuildingService.create(data);
      request
        .then(function () {
          Utils.closeModal('buildingModal');
          Utils.toast(id ? 'Building updated.' : 'Building created.');
          BuildingsController.load();
        })
        .catch(Utils.showError);
    };
    if (id && data.stairways.length < BuildingsController.stairwaysBefore) {
      Utils.closeModal('buildingModal'); // no modal on top of a modal
      Utils.confirm('Remove stairway', 'Removing a stairway deletes its chat with all messages. Continue?', send);
      return;
    }
    send();
  },

  remove: function (building) {
    Utils.confirm('Delete building', 'Delete ' + building.name + '? Its stairways, channels and maintenance requests are deleted too.', function () {
      BuildingService.remove(building.building_id)
        .then(function () {
          Utils.toast('Building deleted.');
          BuildingsController.load();
        })
        .catch(Utils.showError);
    });
  },

  // ----- workers of one building -----

  openWorkers: function (building) {
    BuildingsController.workersBuilding = building;
    document.getElementById('workersModalLabel').textContent = 'Workers of ' + building.name;
    BuildingsController.loadWorkers().then(function () {
      Utils.openModal('workersModal');
    });
  },

  loadWorkers: function () {
    const building = BuildingsController.workersBuilding;
    return Promise.all([BuildingService.getWorkers(building.building_id), UserService.getAll()]).then(function (results) {
      const workers = results[0];
      const list = document.getElementById('workerList');
      list.replaceChildren();
      workers.forEach(function (worker) {
        const item = Utils.fill(Utils.fromTemplate('workerItemTemplate'), worker);
        item.querySelector('[data-action="remove"]').addEventListener('click', function () {
          BuildingService.removeWorker(building.building_id, worker.user_id)
            .then(function () {
              Utils.toast('Worker removed.');
              BuildingsController.loadWorkers();
            })
            .catch(Utils.showError);
        });
        list.appendChild(item);
      });
      Utils.show(document.getElementById('workerListEmpty'), workers.length === 0);

      // Workers that do not serve this building yet
      const serving = workers.map(function (worker) { return worker.user_id; });
      const candidates = results[1]
        .filter(function (user) { return user.role === Config.WORKER_ROLE && serving.indexOf(user.user_id) === -1; })
        .map(function (user) { return { value: user.user_id, label: user.full_name }; });
      Utils.fillSelect(document.getElementById('workerSelect'), candidates, 'Choose a worker');
    }).catch(Utils.showError);
  },

  addWorker: function (event) {
    event.preventDefault();
    const userId = Number(event.target.elements.user_id.value);
    BuildingService.addWorker(BuildingsController.workersBuilding.building_id, userId)
      .then(function () {
        Utils.toast('Worker added.');
        BuildingsController.loadWorkers();
      })
      .catch(Utils.showError);
  }
};
