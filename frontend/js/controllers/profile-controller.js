// Profile: change the own name/email and password (PUT /auth/me).
// The backend answers with a NEW token, because the old one still holds the old name and email.
const ProfileController = {
  init: function () {
    const profileForm = document.getElementById('profileForm');
    const passwordForm = document.getElementById('passwordForm');

    let mustChange = false;
    let savedEmail = '';
    // The password field only appears when the email is being changed
    const askPassword = function () {
      const changed = profileForm.elements.email.value.trim().toLowerCase() !== savedEmail.toLowerCase();
      Utils.show(document.getElementById('emailPasswordGroup'), changed);
      profileForm.elements.current_password.required = changed;
    };
    profileForm.elements.email.addEventListener('input', askPassword);
    const showSummary = function (user) {
      document.getElementById('profileAvatar').textContent = Utils.initials(user.full_name);
      document.getElementById('profileDisplayName').textContent = user.full_name;
      document.getElementById('profileDisplayEmail').textContent = user.email;
    };
    AuthService.me().then(function (user) {
      profileForm.elements.full_name.value = user.full_name;
      profileForm.elements.email.value = user.email;
      document.getElementById('profileRole').textContent = user.role;
      showSummary(user);
      savedEmail = user.email;
      mustChange = user.must_change_password === 1;
      Utils.show(document.getElementById('tempPasswordBanner'), mustChange);
      if (user.home_building_id !== null) {
        BuildingService.getById(user.home_building_id).then(function (building) {
          document.getElementById('profileBuilding').textContent = building.name;
          const stairway = (building.stairways || []).find(function (s) { return s.stairway_id === user.stairway_id; });
          document.getElementById('profileStairway').textContent = stairway ? Utils.stairwayLabel(stairway) : '';
          Utils.show(document.getElementById('profileBuildingGroup'), true);
        }).catch(function () { /* the building name is optional here */ });
      }
    }).catch(Utils.showError);

    profileForm.addEventListener('submit', function (event) {
      event.preventDefault();
      AuthService.updateMe(Utils.formData(profileForm))
        .then(function (response) {
          Auth.saveToken(response.token);
          Utils.renderCurrentUser();
          showSummary(response.user);
          savedEmail = response.user.email;
          profileForm.elements.current_password.value = '';
          askPassword();
          Utils.toast('Your profile was saved.');
        })
        .catch(Utils.showError);
    });

    passwordForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (Utils.passwordsMismatch(passwordForm)) {
        passwordForm.reportValidity();
        return;
      }
      AuthService.updateMe(Utils.formData(passwordForm))
        .then(function (response) {
          Auth.saveToken(response.token);
          passwordForm.reset();
          Utils.toast('Your password was changed.');
          if (mustChange) {
            mustChange = false;
            window.location.hash = '#/dashboard';
          }
        })
        .catch(Utils.showError);
    });
  }
};
