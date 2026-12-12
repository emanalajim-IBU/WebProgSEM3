// Chat channels: channel list on the left, messages of the selected channel on the right.
// Admins create/edit/delete channels; everybody writes messages and edits/deletes their own.
const ChannelsController = {
  channels: [],
  buildings: [],
  selectedChannel: null,
  editingChannelId: null, // null = the modal creates a new channel
  editingMessageId: null,
  collapsed: new Set(JSON.parse(localStorage.getItem('bms_collapsed') || '[]')), // closed groups, like Discord

  init: function () {
    ChannelsController.selectedChannel = null;

    document.getElementById('newChannelButton').addEventListener('click', function () {
      ChannelsController.openChannelModal(null);
    });
    document.getElementById('editChannelButton').addEventListener('click', function () {
      ChannelsController.openChannelModal(ChannelsController.selectedChannel);
    });
    document.getElementById('deleteChannelButton').addEventListener('click', ChannelsController.deleteChannel);
    document.getElementById('channelForm').addEventListener('submit', ChannelsController.saveChannel);
    document.getElementById('channelBuildingSelect').addEventListener('change', function (event) {
      const type = document.getElementById('channelTypeSelect');
      type.value = event.target.value === '' ? 'private' : 'public';
      type.disabled = event.target.value === '';
    });
    document.getElementById('messageForm').addEventListener('submit', ChannelsController.sendMessage);
    document.getElementById('messageEditForm').addEventListener('submit', ChannelsController.saveMessage);

    BuildingService.getAll().then(function (buildings) {
      ChannelsController.buildings = buildings;
      ChannelsController.loadChannels();
    }).catch(Utils.showError);
  },

  groupName: function (channel) {
    if (channel.building_id === null) {
      return 'Management';
    }
    const building = ChannelsController.buildings.find(function (b) { return b.building_id === channel.building_id; });
    if (!building) {
      return 'Building ' + channel.building_id;
    }
    return building.name + (Number(building.is_active) === 0 ? ' (inactive)' : '');
  },

  // Order inside a building: general, stairways, extra channels, ticket chats
  kind: function (channel) {
    if (channel.request_id !== null) {
      return 'ticket';
    }
    if (Number(channel.is_general) === 1) {
      return 'general';
    }
    return channel.stairway_id ? 'stairway' : 'extra';
  },

  // Only admins; general and stairway chats follow their building, ticket chats their request
  canEditChannel: function (channel) {
    return Auth.isAdmin() && ChannelsController.kind(channel) === 'extra';
  },

  loadChannels: function () {
    ChannelService.getAll().then(function (channels) {
      // Like Discord categories: management first, then one group per building
      const order = ['general', 'stairway', 'extra', 'ticket'];
      channels.sort(function (a, b) {
        return (a.building_id || 0) - (b.building_id || 0) ||
          order.indexOf(ChannelsController.kind(a)) - order.indexOf(ChannelsController.kind(b)) ||
          a.channel_id - b.channel_id;
      });
      ChannelsController.channels = channels;
      const list = document.getElementById('channelList');
      list.replaceChildren();

      let lastGroup = null;
      channels.forEach(function (channel) {
        const group = ChannelsController.groupName(channel);
        if (group !== lastGroup) {
          const header = Utils.fill(Utils.fromTemplate('channelGroupTemplate'), { group_name: group });
          header.addEventListener('click', function () {
            ChannelsController.toggleGroup(group);
          });
          header.dataset.group = group;
          list.appendChild(header);
          lastGroup = group;
        }
        const item = Utils.fill(Utils.fromTemplate('channelItemTemplate'), { name: channel.name, type: channel.request_id !== null ? 'ticket' : channel.type });
        if (channel.request_id !== null) {
          item.querySelector('[data-role="icon"]').className = 'fa-solid fa-ticket me-2';
        } else if (ChannelsController.kind(channel) === 'stairway') {
          item.querySelector('[data-role="icon"]').className = 'fa-solid fa-stairs me-2';
        } else if (channel.type === 'private') {
          item.querySelector('[data-role="icon"]').className = 'fa-solid fa-lock me-2';
        }
        item.addEventListener('click', function () {
          ChannelsController.selectChannel(channel);
        });
        item.dataset.channelId = channel.channel_id;
        item.dataset.group = group;
        list.appendChild(item);
      });
      Utils.show(document.getElementById('channelListEmpty'), channels.length === 0);

      // Keep the current channel selected after a reload, otherwise open the first one
      const current = ChannelsController.selectedChannel;
      const stillThere = current && channels.find(function (c) { return c.channel_id === current.channel_id; });
      if (stillThere) {
        ChannelsController.selectChannel(stillThere);
      } else if (channels.length > 0) {
        ChannelsController.selectChannel(channels[0]);
      } else {
        ChannelsController.selectChannel(null);
      }
    }).catch(Utils.showError);
  },

  toggleGroup: function (group) {
    const closed = ChannelsController.collapsed;
    if (!closed.delete(group)) {
      closed.add(group);
    }
    localStorage.setItem('bms_collapsed', JSON.stringify(Array.from(closed)));
    ChannelsController.showGroups();
  },

  // The open chat stays visible in a closed group, so you can see where you are
  showGroups: function () {
    document.querySelectorAll('#channelList [data-group]').forEach(function (element) {
      const closed = ChannelsController.collapsed.has(element.dataset.group);
      if (element.dataset.channelId) {
        element.classList.toggle('d-none', closed && !element.classList.contains('active'));
      } else {
        element.setAttribute('aria-expanded', String(!closed));
        element.querySelector('[data-role="chevron"]').classList.toggle('fa-chevron-right', closed);
        element.querySelector('[data-role="chevron"]').classList.toggle('fa-chevron-down', !closed);
      }
    });
  },

  selectChannel: function (channel) {
    ChannelsController.selectedChannel = channel;
    document.querySelectorAll('#channelList [data-channel-id]').forEach(function (item) {
      const selected = channel !== null && Number(item.dataset.channelId) === channel.channel_id;
      item.classList.toggle('active', selected);
      item.setAttribute('aria-current', String(selected));
    });
    ChannelsController.showGroups();

    const typeBadge = document.getElementById('channelType');
    document.getElementById('channelTitle').textContent = channel ? channel.name : 'Select a channel';
    typeBadge.textContent = channel ? (channel.request_id !== null ? 'ticket chat' : channel.type) : '';
    Utils.show(typeBadge, channel !== null);
    Utils.show(document.getElementById('channelActions'), channel !== null && ChannelsController.canEditChannel(channel));
    document.querySelectorAll('#messageForm input, #messageForm button').forEach(function (field) {
      field.disabled = channel === null || channel.building_active === 0;
    });

    document.getElementById('messageList').replaceChildren();
    if (channel) {
      ChannelsController.loadMessages();
    }
  },

  loadMessages: function () {
    const channel = ChannelsController.selectedChannel;
    MessageService.getByChannel(channel.channel_id).then(function (messages) {
      if (ChannelsController.selectedChannel !== channel) {
        return; // the user clicked another channel meanwhile
      }
      const list = document.getElementById('messageList');
      list.replaceChildren();
      messages.forEach(function (message) {
        const item = Utils.fill(Utils.fromTemplate('messageTemplate'), {
          initials: Utils.initials(message.full_name),
          full_name: message.full_name,
          message_text: message.message_text
        });
        // Edit: the author or an admin. Delete: also managers (moderation). The backend checks this again.
        const canEdit = Auth.isOwner(message.user_id) || Auth.isAdmin();
        if (canEdit || Auth.managesBuilding(ChannelsController.buildings, channel.building_id)) {
          Utils.show(item.querySelector('[data-role="actions"]'), true);
          Utils.show(item.querySelector('[data-action="edit"]'), canEdit);
          item.querySelector('[data-action="edit"]').addEventListener('click', function () {
            ChannelsController.openMessageModal(message);
          });
          item.querySelector('[data-action="delete"]').addEventListener('click', function () {
            ChannelsController.deleteMessage(message);
          });
        }
        list.appendChild(item);
      });
      list.scrollTop = list.scrollHeight; // newest message at the bottom
    }).catch(Utils.showError);
  },

  sendMessage: function (event) {
    event.preventDefault();
    const form = event.target;
    const text = form.elements.message_text.value.trim();
    if (!text || !ChannelsController.selectedChannel) {
      return;
    }
    MessageService.create({ channel_id: ChannelsController.selectedChannel.channel_id, message_text: text })
      .then(function () {
        form.reset();
        ChannelsController.loadMessages();
      })
      .catch(Utils.showError);
  },

  openMessageModal: function (message) {
    ChannelsController.editingMessageId = message.message_id;
    document.getElementById('messageEditText').value = message.message_text;
    Utils.openModal('messageModal');
  },

  saveMessage: function (event) {
    event.preventDefault();
    MessageService.update(ChannelsController.editingMessageId, Utils.formData(event.target))
      .then(function () {
        Utils.closeModal('messageModal');
        Utils.toast('Message updated.');
        ChannelsController.loadMessages();
      })
      .catch(Utils.showError);
  },

  deleteMessage: function (message) {
    Utils.confirm('Delete message', 'Are you sure you want to delete this message?', function () {
      MessageService.remove(message.message_id)
        .then(function () {
          Utils.toast('Message deleted.');
          ChannelsController.loadMessages();
        })
        .catch(Utils.showError);
    });
  },

  openChannelModal: function (channel) {
    const form = document.getElementById('channelForm');
    form.reset();
    ChannelsController.editingChannelId = channel ? channel.channel_id : null;
    document.getElementById('channelModalLabel').textContent = channel ? 'Edit channel' : 'New channel';
    const options = ChannelsController.buildings.map(function (b) { return { value: b.building_id, label: b.name }; });
    options.unshift({ value: '', label: 'Management (admin and managers)' });
    Utils.fillSelect(form.elements.building_id, options);
    form.elements.building_id.disabled = channel !== null; // fixed after creation
    if (channel) {
      form.elements.name.value = channel.name;
      form.elements.type.value = channel.type;
      form.elements.building_id.value = channel.building_id === null ? '' : channel.building_id;
    }
    // A channel without a building is a management chat: always private
    form.elements.type.disabled = form.elements.building_id.value === '';
    if (form.elements.type.disabled) {
      form.elements.type.value = 'private';
    }
    Utils.openModal('channelModal');
  },

  saveChannel: function (event) {
    event.preventDefault();
    const data = Utils.formData(event.target);
    const id = ChannelsController.editingChannelId;
    if (event.target.elements.type.disabled) {
      data.type = 'private'; // disabled fields are not part of the form data
    }
    if (id) {
      delete data.building_id; // not sent when editing (the field is disabled)
    } else {
      data.building_id = data.building_id === '' ? null : Number(data.building_id);
    }
    const request = id ? ChannelService.update(id, data) : ChannelService.create(data);
    request
      .then(function (channel) {
        Utils.closeModal('channelModal');
        Utils.toast(id ? 'Channel updated.' : 'Channel created.');
        ChannelsController.selectedChannel = channel;
        ChannelsController.loadChannels();
      })
      .catch(Utils.showError);
  },

  deleteChannel: function () {
    const channel = ChannelsController.selectedChannel;
    Utils.confirm('Delete channel', 'Delete "' + channel.name + '" and all of its messages?', function () {
      ChannelService.remove(channel.channel_id)
        .then(function () {
          Utils.toast('Channel deleted.');
          ChannelsController.selectedChannel = null;
          ChannelsController.loadChannels();
        })
        .catch(Utils.showError);
    });
  }
};
