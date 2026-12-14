// AnnouncementService: app-wide announcements (writes are admin-only on the backend).
const AnnouncementService = {
  getAll: function () {
    return RestClient.get('announcements');
  },
  create: function (announcement) {
    return RestClient.post('announcements', announcement);
  },
  update: function (id, changes) {
    return RestClient.put('announcements/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('announcements/' + id);
  }
};
