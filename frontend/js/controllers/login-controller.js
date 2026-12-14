// Login page: the first AJAX call.
//   submit -> AuthService.login -> POST /auth/login -> token saved -> dashboard
const LoginController = {
  init: function () {
    const form = document.getElementById('loginForm');
    const errorBox = document.getElementById('loginError');

    form.addEventListener('submit', function (event) {
      event.preventDefault(); // no page reload
      Utils.show(errorBox, false);

      AuthService.login(Utils.formData(form))
        .then(function (response) {
          Auth.saveToken(response.token);
          Utils.toast('Welcome back, ' + response.user.full_name + '!');
          // A temporary password must be replaced first (the profile page has the form)
          window.location.hash = response.user.must_change_password ? '#/profile' : '#/dashboard';
        })
        .catch(function (error) {
          errorBox.textContent = error.message; // "Invalid email or password"
          Utils.show(errorBox, true);
        });
    });
  }
};
