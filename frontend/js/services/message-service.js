// MessageService: chat messages. The author is set by the backend from the token.
const MessageService = {
  getByChannel: function (channelId) {
    return RestClient.get('channels/' + channelId + '/messages');
  },
  create: function (message) {
    return RestClient.post('messages', message);
  },
  update: function (id, changes) {
    return RestClient.put('messages/' + id, changes);
  },
  remove: function (id) {
    return RestClient.delete('messages/' + id);
  }
};
