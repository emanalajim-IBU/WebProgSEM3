// ChannelService: chat channels (the backend returns only those the user may read; writes are admin-only).
const ChannelService = {
  getAll: function () {
    return RestClient.get('channels');
  },
  create: function (channel) {
    return RestClient.post('channels', channel);
  },
  update: function (id, changes) {
    return RestClient.put('channels/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('channels/' + id);
  }
};
