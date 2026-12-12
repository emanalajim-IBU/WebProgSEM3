// Users (admins and managers): list, add, edit and delete accounts.
// Admins handle everybody. Managers see their buildings' people and create, edit and delete residents
// of their own buildings (the backend enforces this again). New accounts get a temporary password.
const UsersController = {
  editingId: null,  // null = the modal creates a new user
  buildings: [],

  init: function () {
    document.getElementById('newUserButton').addEventListener('click', function () {
      UsersController.openModal(null);
    });
    document.getElementById('userForm').addEventListener('submit', UsersController.save);
    document.getElementById('userRole').addEventListener('change', UsersController.showBuildingForRole);
    document.getElementById('userBuilding').addEventListener('change', UsersController.fillStairways);
    BuildingService.getAll().then(function (buildings) {
      UsersController.buildings = buildings;
      UsersController.load();
    }).catch(Utils.showError);
  },

  buildingName: function (id) {
    const building = UsersController.buildings.find(function (b) { return b.building_id === id; });
    return building ? building.name : '-';
  },

  // Admins may touch everybody; managers only residents
  canChange: function (user) {
    return Auth.isAdmin() || (Auth.isManager() && user.role === Config.RESIDENT_ROLE);
  },

  load: function () {
    UserService.getAll().then(function (users) {
      const table = document.getElementById('userTable');
      table.replaceChildren();
      users.forEach(function (user) {
        const row = Utils.fill(Utils.fromTemplate('userRowTemplate'), {
          user_id: user.user_id,
          full_name: user.full_name,
          email: user.email,
          role: user.role,
          building_name: user.home_building_id === null ? '-' : UsersController.buildingName(user.home_building_id)
        });
        row.querySelector('[data-field="role"]').classList.add(user.role === Config.ADMIN_ROLE ? 'text-bg-primary' : 'text-bg-secondary');
        const editButton = row.querySelector('[data-action="edit"]');
        const deleteButton = row.querySelector('[data-action="delete"]');
        if (!UsersController.canChange(user)) {
          editButton.remove();
          deleteButton.remove();
        } else {
          editButton.addEventListener('click', function () { UsersController.openModal(user); });
          if (Auth.isOwner(user.user_id)) {
            deleteButton.remove(); // nobody deletes their own account
          } else {
            deleteButton.addEventListener('click', function () { UsersController.remove(user); });
          }
        }
        table.appendChild(row);
      });
    }).catch(Utils.showError);
  },

  // Residents need a home building and stairway; for the other roles both are optional (a worker may live in a building too)
  showBuildingForRole: function () {
    const required = document.getElementById('userRole').value === Config.RESIDENT_ROLE;
    document.getElementById('userBuilding').required = required;
    document.getElementById('userStairway').required = required;
  },

  // Only the stairways of the chosen building can be picked
  fillStairways: function () {
    const buildingId = Number(document.getElementById('userBuilding').value);
    const building = UsersController.buildings.find(function (b) { return b.building_id === buildingId; });
    const stairways = (building && building.stairways) || [];
    Utils.fillSelect(document.getElementById('userStairway'),
      stairways.map(function (s) { return { value: s.stairway_id, label: Utils.stairwayLabel(s) }; }),
      'Choose a stairway');
  },

  openModal: function (user) {
    const form = document.getElementById('userForm');
    form.reset();
    UsersController.editingId = user ? user.user_id : null;
    document.getElementById('userModalLabel').textContent = user ? 'Edit user' : 'Add user';

    // Managers only work with residents of their own buildings (the building list is already limited to those)
    Utils.show(document.getElementById('userRoleGroup'), Auth.isAdmin());
    Utils.fillSelect(form.elements.home_building_id,
      // no new people in a deactivated building, but keep the one the user already has
      UsersController.buildings.filter(function (b) { return Number(b.is_active) !== 0 || (user && user.home_building_id === b.building_id); })
        .map(function (b) { return { value: b.building_id, label: b.name }; }),
      Auth.isAdmin() ? 'No building' : 'Choose a building');
    form.elements.role.value = Config.RESIDENT_ROLE;

    // No password = a random temporary password is generated and shown once
    document.getElementById('userPasswordHint').textContent = user
      ? 'Leave empty to keep the current password. A password you set here is temporary: the user must change it at the next login.'
      : 'Leave empty to generate a random temporary password. The user must change it at the first login.';
    if (user) {
      form.elements.full_name.value = user.full_name;
      form.elements.email.value = user.email;
      form.elements.role.value = user.role;
      form.elements.home_building_id.value = user.home_building_id === null ? '' : user.home_building_id;
    }
    UsersController.fillStairways();
    if (user && user.stairway_id) {
      form.elements.stairway_id.value = user.stairway_id;
    }
    UsersController.showBuildingForRole();
    Utils.openModal('userModal');
  },

  save: function (event) {
    event.preventDefault();
    const data = Utils.formData(event.target);
    if (data.password === '') {
      delete data.password;
    }
    data.home_building_id = data.home_building_id === '' ? null : Number(data.home_building_id);
    data.stairway_id = data.stairway_id === '' ? null : Number(data.stairway_id);
    if (!Auth.isAdmin()) {
      data.role = Config.RESIDENT_ROLE;
    }
    const id = UsersController.editingId;
    const request = id ? UserService.update(id, data) : UserService.create(data);
    request
      .then(function (saved) {
        Utils.closeModal('userModal');
        Utils.toast(id ? 'User updated.' : 'User created.');
        UsersController.load();
        if (saved.temporary_password) {
          UsersController.showTemporaryPassword(saved);
        }
      })
      .catch(Utils.showError);
  },

  // Shown once: the backend never returns the password again
  showTemporaryPassword: function (user) {
    const modal = document.getElementById('tempPasswordModal');
    Utils.fill(modal, { tempName: user.full_name, tempEmail: user.email, tempPassword: user.temporary_password });
    Utils.openModal('tempPasswordModal');
  },

  remove: function (user) {
    Utils.confirm('Delete user', 'Delete ' + user.full_name + '? Their messages, announcements and requests stay and show as "Deleted user".', function () {
      UserService.remove(user.user_id)
        .then(function () {
          Utils.toast('User deleted.');
          UsersController.load();
        })
        .catch(Utils.showError);
    });
  }
};
