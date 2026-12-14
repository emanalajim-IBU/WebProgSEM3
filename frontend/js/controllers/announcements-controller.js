// Announcements: everybody reads them; the buttons (class admin-only) are only shown to admins.
const AnnouncementsController = {
  editingId: null, // null = the modal creates a new announcement

  init: function () {
    document.getElementById('newAnnouncementButton').addEventListener('click', function () {
      AnnouncementsController.openModal(null);
    });
    document.getElementById('announcementForm').addEventListener('submit', AnnouncementsController.save);
    AnnouncementsController.load();
  },

  load: function () {
    AnnouncementService.getAll().then(function (announcements) {
      const list = document.getElementById('announcementList');
      list.replaceChildren();
      announcements.forEach(function (announcement) {
        const card = Utils.fill(Utils.fromTemplate('announcementTemplate'), {
          title: announcement.title,
          content: announcement.content,
          full_name: announcement.full_name
        });
        card.querySelector('[data-action="edit"]').addEventListener('click', function () {
          AnnouncementsController.openModal(announcement);
        });
        card.querySelector('[data-action="delete"]').addEventListener('click', function () {
          AnnouncementsController.remove(announcement);
        });
        list.appendChild(card);
      });
      Utils.show(document.getElementById('announcementListEmpty'), announcements.length === 0);
    }).catch(Utils.showError);
  },

  openModal: function (announcement) {
    const form = document.getElementById('announcementForm');
    form.reset();
    AnnouncementsController.editingId = announcement ? announcement.announcement_id : null;
    document.getElementById('announcementModalLabel').textContent = announcement ? 'Edit announcement' : 'New announcement';
    if (announcement) {
      form.elements.title.value = announcement.title;
      form.elements.content.value = announcement.content;
    }
    Utils.openModal('announcementModal');
  },

  save: function (event) {
    event.preventDefault();
    const data = Utils.formData(event.target);
    const id = AnnouncementsController.editingId;
    const request = id ? AnnouncementService.update(id, data) : AnnouncementService.create(data);
    request
      .then(function () {
        Utils.closeModal('announcementModal');
        Utils.toast(id ? 'Announcement updated.' : 'Announcement published.');
        AnnouncementsController.load();
      })
      .catch(Utils.showError);
  },

  remove: function (announcement) {
    Utils.confirm('Delete announcement', 'Delete "' + announcement.title + '"?', function () {
      AnnouncementService.remove(announcement.announcement_id)
        .then(function () {
          Utils.toast('Announcement deleted.');
          AnnouncementsController.load();
        })
        .catch(Utils.showError);
    });
  }
};
