// BuildingService: buildings and their workers. Writes to /buildings are admin-only on the backend;
// the workers of a building are managed by admins and by that building's manager.
const BuildingService = {
  getAll: function () {
    return RestClient.get('buildings');
  },
  getById: function (id) {
    return RestClient.get('buildings/' + id);
  },
  create: function (building) {
    return RestClient.post('buildings', building);
  },
  update: function (id, changes) {
    return RestClient.put('buildings/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('buildings/' + id);
  },
  getWorkers: function (id) {
    return RestClient.get('buildings/' + id + '/workers');
  },
  addWorker: function (id, userId) {
    return RestClient.post('buildings/' + id + '/workers', { user_id: userId });
  },
  removeWorker: function (id, userId) {
    return RestClient.delete('buildings/' + id + '/workers/' + userId);
  }
};
