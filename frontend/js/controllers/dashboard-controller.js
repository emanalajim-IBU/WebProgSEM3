// Dashboard: numbers, latest announcements, recent requests and the live weather card.
const DashboardController = {
  init: function () {
    DashboardController.loadNumbersAndLists();
    DashboardController.loadWeather();
  },

  loadNumbersAndLists: function () {
    Promise.all([
      MaintenanceRequestService.getAll(),
      AnnouncementService.getAll(),
      ChannelService.getAll(),
      UserService.getSummary()
    ]).then(function (results) {
      const requests = results[0];
      const announcements = results[1];
      const channels = results[2];
      const userSummary = results[3];

      document.getElementById('statOpenRequests').textContent =
        requests.filter(function (request) { return request.status !== 'done' && request.status !== 'cancelled'; }).length;
      document.getElementById('statAnnouncements').textContent = announcements.length;
      document.getElementById('statChannels').textContent = channels.length;
      document.getElementById('statResidents').textContent = userSummary.residents;

      // Announcements come newest first from the API
      const list = document.getElementById('latestAnnouncements');
      announcements.slice(0, 3).forEach(function (announcement) {
        list.appendChild(Utils.fill(Utils.fromTemplate('announcementItemTemplate'), announcement));
      });
      Utils.show(document.getElementById('latestAnnouncementsEmpty'), announcements.length === 0);

      // Newest requests = highest ids
      const table = document.getElementById('recentRequests');
      requests.slice().sort(function (a, b) { return b.request_id - a.request_id; }).slice(0, 3)
        .forEach(function (request) {
          const row = Utils.fill(Utils.fromTemplate('requestRowTemplate'), request);
          Utils.setStatusBadge(row.querySelector('[data-role="status"]'), request.status);
          table.appendChild(row);
        });
      Utils.show(document.getElementById('recentRequestsEmpty'), requests.length === 0);
    }).catch(Utils.showError);
  },

  // A weather failure must not break the dashboard: the card shows the friendly message instead
  loadWeather: function () {
    WeatherService.getCurrent()
      .then(function (weather) {
        document.getElementById('weatherTemperature').textContent = weather.temperature;
        document.getElementById('weatherDescription').textContent = weather.description;
        document.getElementById('weatherFeelsLike').textContent = weather.feels_like;
        document.getElementById('weatherHumidity').textContent = weather.humidity;
        document.getElementById('weatherWind').textContent = weather.wind_speed_kmh;
        document.getElementById('weatherCity').textContent = weather.city;
        // Only letters and dashes are allowed in the icon name before it becomes a CSS class
        const icon = /^[a-z-]+$/.test(weather.icon) ? weather.icon : 'cloud';
        document.getElementById('weatherIcon').className = 'fa-solid fa-' + icon + ' fa-3x text-warning mb-2';
        Utils.show(document.getElementById('weatherData'), true);
      })
      .catch(function (error) {
        document.getElementById('weatherErrorText').textContent = error.message;
        Utils.show(document.getElementById('weatherError'), true);
      })
      .finally(function () {
        Utils.show(document.getElementById('weatherLoading'), false);
      });
  }
};
