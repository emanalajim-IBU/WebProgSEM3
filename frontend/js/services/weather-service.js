// WeatherService: current weather at the building (backend calls Open-Meteo).
const WeatherService = {
  getCurrent: function () {
    return RestClient.get('weather');
  }
};
