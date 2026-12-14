// UserService: all requests for users. /users is for admins and managers on the backend,
// except the summary (numbers only, for the dashboard).
const UserService = {
  getAll: function () {
    return RestClient.get('users');
  },
  getSummary: function () {
    return RestClient.get('users/summary');
  },
  create: function (user) {
    return RestClient.post('users', user);
  },
  update: function (id, changes) {
    return RestClient.put('users/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('users/' + id);
  }
};
