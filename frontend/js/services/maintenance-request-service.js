// MaintenanceRequestService: maintenance requests. The requester is set by the backend from the token.
const MaintenanceRequestService = {
  // filters: { status: 'new' }, { building_id: 1 } or { user_id: 2 }; the backend returns only what the user may see
  getAll: function (filters) {
    const query = new URLSearchParams(filters || {}).toString();
    return RestClient.get('maintenance-requests' + (query ? '?' + query : ''));
  },
  create: function (request) {
    return RestClient.post('maintenance-requests', request);
  },
  update: function (id, changes) {
    return RestClient.put('maintenance-requests/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('maintenance-requests/' + id);
  }
};
