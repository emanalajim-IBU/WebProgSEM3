<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Error answers are always JSON {"error": ...} with the right status code. */
class ErrorsApiTest extends ApiTestCase
{
    public function test_an_unknown_route_is_404_json(): void
    {
        [$status, $body] = $this->request('GET', '/does-not-exist');

        $this->assertSame(404, $status);
        $this->assertSame('Route not found', $body['error']);
    }

    public function test_an_unknown_id_is_404_json(): void
    {
        [$status, $body] = $this->request('GET', '/announcements/99999', null, $this->liam());

        $this->assertSame(404, $status);
        $this->assertSame('Announcement not found', $body['error']);
    }

    public function test_invalid_json_is_400(): void
    {
        [$status, $body] = $this->request('POST', '/maintenance-requests', null, $this->liam(), '{not json');

        $this->assertSame(400, $status);
        $this->assertSame('Request body must be a valid JSON object', $body['error']);
    }

    public function test_the_public_root_route_works_without_token(): void
    {
        [$status, $body] = $this->request('GET', '/');

        $this->assertSame(200, $status);
        $this->assertSame('Building Management System API', $body['name']);
    }

    public function test_weather_is_200_with_data_or_503_with_a_friendly_message(): void
    {
        [$status, $body] = $this->request('GET', '/weather', null, $this->liam());

        $this->assertContains($status, [200, 503]);
        if ($status === 200) {
            foreach (['city', 'temperature', 'humidity', 'wind_speed_kmh', 'description', 'icon'] as $field) {
                $this->assertArrayHasKey($field, $body);
            }
        } else {
            $this->assertSame('Weather information is currently unavailable.', $body['error']);
        }
    }
}
