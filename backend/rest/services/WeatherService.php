<?php

require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/AppConfig.php';
require_once __DIR__ . '/Logger.php';

/**
 * Current weather at the building from the Open-Meteo API (free, no API key).
 * The building does not move, so its coordinates are fixed in config.php
 * (weatherLatitude / weatherLongitude) and each request needs only ONE external call:
 *   forecast API: latitude / longitude -> current temperature, humidity, wind, weather code
 * Only if the coordinates are missing (an older config.php) the city name is looked up
 * first with the geocoding API (a second call).
 *
 * Rules for the external call: 5 second timeout, check the HTTP status and the JSON,
 * log every call (info.log) and every failure (error.log), and answer 503 with a friendly
 * message so the rest of the application keeps working.
 */
class WeatherService
{
    private const GEOCODING_URL = 'https://geocoding-api.open-meteo.com/v1/search';
    private const FORECAST_URL = 'https://api.open-meteo.com/v1/forecast';
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const TIMEOUT_SECONDS = 5;
    private const FRIENDLY_MESSAGE = 'Weather information is currently unavailable.';

    /** WMO weather codes used by Open-Meteo -> description and Font Awesome icon name. */
    private const CODES = [
        0 => ['Clear sky', 'sun'],
        1 => ['Mainly clear', 'cloud-sun'],
        2 => ['Partly cloudy', 'cloud-sun'],
        3 => ['Overcast', 'cloud'],
        45 => ['Fog', 'smog'],
        48 => ['Fog', 'smog'],
        51 => ['Drizzle', 'cloud-rain'],
        53 => ['Drizzle', 'cloud-rain'],
        55 => ['Drizzle', 'cloud-rain'],
        56 => ['Freezing drizzle', 'cloud-rain'],
        57 => ['Freezing drizzle', 'cloud-rain'],
        61 => ['Light rain', 'cloud-rain'],
        63 => ['Rain', 'cloud-rain'],
        65 => ['Heavy rain', 'cloud-showers-heavy'],
        66 => ['Freezing rain', 'cloud-rain'],
        67 => ['Freezing rain', 'cloud-rain'],
        71 => ['Light snow', 'snowflake'],
        73 => ['Snow', 'snowflake'],
        75 => ['Heavy snow', 'snowflake'],
        77 => ['Snow grains', 'snowflake'],
        80 => ['Rain showers', 'cloud-sun-rain'],
        81 => ['Rain showers', 'cloud-sun-rain'],
        82 => ['Heavy rain showers', 'cloud-showers-heavy'],
        85 => ['Snow showers', 'snowflake'],
        86 => ['Snow showers', 'snowflake'],
        95 => ['Thunderstorm', 'cloud-bolt'],
        96 => ['Thunderstorm with hail', 'cloud-bolt'],
        99 => ['Thunderstorm with hail', 'cloud-bolt'],
    ];

    public function getCurrentWeather(): array
    {
        if (!function_exists('curl_init')) {
            Logger::error('EXTERNAL API Open-Meteo: the PHP curl extension is not enabled');
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }

        $city = (string) AppConfig::get('weatherCity', 'Sarajevo');
        $latitude = AppConfig::get('weatherLatitude');
        $longitude = AppConfig::get('weatherLongitude');
        if (is_numeric($latitude) && is_numeric($longitude)) {
            $place = ['name' => $city, 'latitude' => (float) $latitude, 'longitude' => (float) $longitude];
        } else {
            $place = $this->findCity($city);
        }

        $data = $this->request('forecast', self::FORECAST_URL . '?' . http_build_query([
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'current' => 'temperature_2m,apparent_temperature,relative_humidity_2m,wind_speed_10m,weather_code',
            'wind_speed_unit' => 'kmh',
            'timezone' => 'auto',
        ]));

        $current = $data['current'] ?? null;
        if (!is_array($current) || !isset($current['temperature_2m'], $current['relative_humidity_2m'])) {
            Logger::error('EXTERNAL API Open-Meteo forecast: unexpected response (no current data)');
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }

        $code = isset($current['weather_code']) ? (int) $current['weather_code'] : null;
        [$description, $icon] = self::CODES[$code] ?? ['Unknown', 'question'];

        // Only the fields the dashboard card needs, not the raw API response
        return [
            'city' => $place['name'],
            'temperature' => (int) round($current['temperature_2m']),
            'feels_like' => (int) round($current['apparent_temperature'] ?? $current['temperature_2m']),
            'humidity' => (int) $current['relative_humidity_2m'],
            'wind_speed_kmh' => (int) round($current['wind_speed_10m'] ?? 0),
            'description' => $description,
            'icon' => $icon,
        ];
    }

    /** City name -> name, latitude, longitude of the first match. */
    private function findCity(string $city): array
    {
        $data = $this->request('geocoding', self::GEOCODING_URL . '?' . http_build_query([
            'name' => $city,
            'count' => 1,
            'language' => 'en',
            'format' => 'json',
        ]));

        $place = $data['results'][0] ?? null;
        if (!is_array($place) || !isset($place['latitude'], $place['longitude'])) {
            Logger::error('EXTERNAL API Open-Meteo geocoding: no place found for weatherCity "' . $city . '"');
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }
        return [
            'name' => (string) ($place['name'] ?? $city),
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
        ];
    }

    /** One GET request with cURL; all error handling and logging in one place. */
    private function request(string $name, string $url): array
    {
        $start = microtime(true);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        $ms = (int) round((microtime(true) - $start) * 1000);

        if ($body === false) {          // timeout, DNS problem, no internet...
            Logger::error("EXTERNAL API Open-Meteo $name failed: $curlError ({$ms}ms)");
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }
        if ($status !== 200) {
            Logger::error("EXTERNAL API Open-Meteo $name returned HTTP $status ({$ms}ms)");
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            Logger::error("EXTERNAL API Open-Meteo $name returned invalid JSON ({$ms}ms)");
            throw new ApiException(self::FRIENDLY_MESSAGE, 503);
        }

        Logger::info("EXTERNAL API Open-Meteo $name 200 {$ms}ms");
        return $data;
    }
}
