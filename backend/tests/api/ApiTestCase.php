<?php

use PHPUnit\Framework\TestCase;

/**
 * Base class for the API tests: real HTTP requests to the running backend (Apache + MySQL).
 * The base URL comes from phpunit.xml (API_BASE_URL). When the server is not reachable the tests
 * are SKIPPED, not failed. Every test removes the rows it creates.
 */
abstract class ApiTestCase extends TestCase
{
    protected const PASSWORD = 'Demo1234!';   // password of every sample user
    protected const ADMIN_EMAIL = 'admin@example.com';
    protected const LIAM_EMAIL = 'liam.novak@example.com';   // resident, user_id 2
    protected const SOFIA_EMAIL = 'sofia.marin@example.com'; // resident, user_id 3, building 1
    protected const ANA_EMAIL = 'ana.kovac@example.com';     // manager of building 1 (Maple Court)
    protected const OMAR_EMAIL = 'omar.hadzic@example.com';   // manager of building 2 (Linden Tower)
    protected const MARKO_EMAIL = 'marko.fixit@example.com';  // worker, user_id 8, serves buildings 1 and 2
    protected const MARKO_ID = 8;

    private static array $tokens = [];
    private static ?bool $sampleData = null;

    /** user_ids created through newUser(); removed in tearDown together with their requests and messages. */
    private array $createdUsers = [];

    protected function setUp(): void
    {
        [$status] = $this->request('GET', '/');
        if ($status === 0) {
            $this->markTestSkipped('The API is not reachable at ' . self::baseUrl() . ' (start Apache and MySQL).');
        }
        // Safety guard: these tests write to the database, so run them only on the unchanged sample data.
        self::$sampleData ??= $this->hasSampleData();
        if (!self::$sampleData) {
            $this->markTestSkipped('The database does not contain the sample data of docs/building_management.sql (re-import reset_database.sql, then building_management.sql).');
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdUsers) as $id) {
            // A deleted user's history stays, so remove it first (deleting a request removes its ticket chat)
            foreach (['maintenance-requests' => 'request_id', 'messages' => 'message_id'] as $path => $key) {
                [, $rows] = $this->request('GET', "/$path?user_id=$id", null, $this->admin());
                foreach ((array) $rows as $row) {
                    if (isset($row[$key])) {
                        $this->request('DELETE', "/$path/{$row[$key]}", null, $this->admin());
                    }
                }
            }
            $this->request('DELETE', "/users/$id", null, $this->admin());
        }
    }

    private function hasSampleData(): bool
    {
        [$status, $body] = $this->request('POST', '/auth/login', ['email' => self::LIAM_EMAIL, 'password' => self::PASSWORD]);
        // 200 or 401 is a working login; anything else is a broken backend, not a reason to skip
        if ($status !== 401 && ($status !== 200 || !isset($body['user']))) {
            $this->fail("The login answered $status instead of a user: the backend is broken.");
        }
        return $status === 200 && $body['user']['role'] === 'resident' && $body['user']['home_building_id'] === 1
            && ($body['user']['stairway_id'] ?? null) === 1;
    }

    protected static function baseUrl(): string
    {
        return rtrim(getenv('API_BASE_URL') ?: 'http://localhost/WebProgSEM3/backend', '/');
    }

    /** Sends one request. Returns [status, decoded JSON body]. Status 0 = server not reachable. */
    protected function request(string $method, string $path, $body = null, ?string $token = null, ?string $rawBody = null): array
    {
        $curl = curl_init(self::baseUrl() . $path);
        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if ($body !== null || $rawBody !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, $rawBody ?? json_encode($body));
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        return [$status, is_string($response) ? json_decode($response, true) : null];
    }

    /** Logs in once per user and remembers the token. */
    protected function tokenFor(string $email): string
    {
        if (!isset(self::$tokens[$email])) {
            [$status, $body] = $this->request('POST', '/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
            $this->assertSame(200, $status, "Login as $email failed: " . json_encode($body));
            self::$tokens[$email] = $body['token'];
        }
        return self::$tokens[$email];
    }

    protected function admin(): string
    {
        return $this->tokenFor(self::ADMIN_EMAIL);
    }

    protected function liam(): string
    {
        return $this->tokenFor(self::LIAM_EMAIL);
    }

    protected function sofia(): string
    {
        return $this->tokenFor(self::SOFIA_EMAIL);
    }

    protected function ana(): string
    {
        return $this->tokenFor(self::ANA_EMAIL);
    }

    protected function omar(): string
    {
        return $this->tokenFor(self::OMAR_EMAIL);
    }

    protected function marko(): string
    {
        return $this->tokenFor(self::MARKO_EMAIL);
    }

    /** Creates an account as admin (removed in tearDown). Returns the API answer, including temporary_password. */
    protected function newUser(array $data, ?string $token = null): array
    {
        $data += ['full_name' => 'API Test', 'email' => 'api.' . uniqid() . '@example.com'];
        [$status, $user] = $this->request('POST', '/users', $data, $token ?? $this->admin());
        $this->assertSame(201, $status, 'newUser failed: ' . json_encode($user));
        $this->createdUsers[] = $user['user_id'];
        return $user;
    }

    /** A new resident (stairway A of building 1 or 2) who has already chosen a password. Returns [user, token]. */
    protected function newResident(int $buildingId = 1): array
    {
        return $this->chooseOwnPassword($this->newUser(['role' => 'resident', 'home_building_id' => $buildingId, 'stairway_id' => $buildingId === 1 ? 1 : 3]));
    }

    /** Logs the new user in with the temporary password and replaces it. Returns [user, token]. */
    protected function chooseOwnPassword(array $user): array
    {
        [$loginStatus, $login] = $this->request('POST', '/auth/login', ['email' => $user['email'], 'password' => $user['temporary_password']]);
        $this->assertSame(200, $loginStatus);
        [$status, $changed] = $this->request('PUT', '/auth/me', ['current_password' => $user['temporary_password'], 'password' => 'Chosen1234!'], $login['token']);
        $this->assertSame(200, $status, json_encode($changed));
        return [$user, $changed['token']];
    }
}
