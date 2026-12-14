// AuthService: login and the own profile.
// SERVICES are the only files that talk to the backend (through RestClient).
// They know URLs and HTTP methods, but nothing about HTML.
const AuthService = {
  login: function (credentials) {
    return RestClient.post('auth/login', credentials);
  },
  me: function () {
    return RestClient.get('auth/me');
  },
  updateMe: function (changes) {
    return RestClient.put('auth/me', changes);
  }
};
