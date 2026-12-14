<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Authentication: 401 rules, login, no public registration, temporary passwords and /auth/me. */
class AuthApiTest extends ApiTestCase
{
    public function test_a_protected_route_without_token_is_401(): void
    {
        [$status, $body] = $this->request('GET', '/channels');

        $this->assertSame(401, $status);
        $this->assertSame('Missing authentication token', $body['error']);
    }

    public function test_a_fake_token_is_401(): void
    {
        [$status, $body] = $this->request('GET', '/channels', null, 'abc.def.ghi');

        $this->assertSame(401, $status);
        $this->assertSame('Invalid authentication token', $body['error']);
    }

    public function test_login_with_a_wrong_password_is_401(): void
    {
        [$status, $body] = $this->request('POST', '/auth/login', ['email' => self::ADMIN_EMAIL, 'password' => 'wrong']);

        $this->assertSame(401, $status);
        $this->assertSame('Invalid email or password', $body['error']);
    }

    public function test_login_returns_the_user_and_a_token_but_no_hash(): void
    {
        [$status, $body] = $this->request('POST', '/auth/login', ['email' => self::ADMIN_EMAIL, 'password' => self::PASSWORD]);

        $this->assertSame(200, $status);
        $this->assertSame('admin', $body['user']['role']);
        $this->assertArrayNotHasKey('password_hash', $body['user']);
        $this->assertCount(3, explode('.', $body['token'])); // header.payload.signature
    }

    public function test_me_returns_the_logged_in_user(): void
    {
        [$status, $body] = $this->request('GET', '/auth/me', null, $this->liam());

        $this->assertSame(200, $status);
        $this->assertSame(self::LIAM_EMAIL, $body['email']);
        $this->assertSame('resident', $body['role']);
        $this->assertSame(1, $body['home_building_id']);
        $this->assertSame(1, $body['stairway_id']);
    }

    public function test_there_is_no_public_registration(): void
    {
        [$status] = $this->request('POST', '/auth/register', ['full_name' => 'X', 'email' => 'x@example.com', 'password' => 'Secret123']);

        $this->assertSame(404, $status);
    }

    public function test_a_new_account_must_change_the_temporary_password_first(): void
    {
        $user = $this->newUser(['role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 1]);
        $temporary = $user['temporary_password'];
        $this->assertSame(12, strlen($temporary));
        $this->assertArrayNotHasKey('password_hash', $user);

        [, $login] = $this->request('POST', '/auth/login', ['email' => $user['email'], 'password' => $temporary]);
        $token = $login['token'];

        // everything except /auth/me is blocked
        [$blocked, $blockedBody] = $this->request('GET', '/channels', null, $token);
        $this->assertSame(403, $blocked);
        $this->assertSame('You must change your temporary password first', $blockedBody['error']);
        [$meStatus] = $this->request('GET', '/auth/me', null, $token);
        $this->assertSame(200, $meStatus);

        // the new password must differ from the temporary one
        [$sameStatus, $sameBody] = $this->request('PUT', '/auth/me', ['current_password' => $temporary, 'password' => $temporary], $token);
        $this->assertSame(400, $sameStatus);
        $this->assertArrayHasKey('password', $sameBody['details']);

        [$changeStatus, $changed] = $this->request('PUT', '/auth/me', ['current_password' => $temporary, 'password' => 'Chosen1234!'], $token);
        $this->assertSame(200, $changeStatus);
        [$openStatus] = $this->request('GET', '/channels', null, $changed['token']);
        $this->assertSame(200, $openStatus);

        // the temporary password no longer works
        [$oldStatus] = $this->request('POST', '/auth/login', ['email' => $user['email'], 'password' => $temporary]);
        $this->assertSame(401, $oldStatus);
    }

    public function test_the_token_of_a_deleted_user_stops_working_at_once(): void
    {
        $user = $this->newUser(['role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 1]);
        [, $login] = $this->request('POST', '/auth/login', ['email' => $user['email'], 'password' => $user['temporary_password']]);
        $token = $login['token'];

        [$beforeStatus] = $this->request('GET', '/auth/me', null, $token);
        $this->assertSame(200, $beforeStatus);
        [$deleteStatus] = $this->request('DELETE', '/users/' . $user['user_id'], null, $this->admin());
        $this->assertSame(200, $deleteStatus);

        // The token itself is still valid for 1 hour, but AuthMiddleware checks the database
        [$afterStatus, $afterBody] = $this->request('GET', '/auth/me', null, $token);
        $this->assertSame(401, $afterStatus);
        $this->assertSame('Your account no longer exists', $afterBody['error']);
    }

    public function test_a_password_change_ends_the_old_login(): void
    {
        [, $old] = $this->newResident();

        [$status, $changed] = $this->request('PUT', '/auth/me', ['current_password' => 'Chosen1234!', 'password' => 'Another1234!'], $old);
        $this->assertSame(200, $status);

        $this->assertSame(401, $this->request('GET', '/auth/me', null, $old)[0]);
        $this->assertSame(200, $this->request('GET', '/auth/me', null, $changed['token'])[0]);
    }

    public function test_the_messages_of_a_deleted_user_stay(): void
    {
        [$user, $token] = $this->newResident();
        [$status, $message] = $this->request('POST', '/messages', ['channel_id' => 2, 'message_text' => 'API history'], $token);
        $this->assertSame(201, $status);

        try {
            $this->assertSame(200, $this->request('DELETE', '/users/' . $user['user_id'], null, $this->admin())[0]);
            [, $messages] = $this->request('GET', '/channels/2/messages', null, $this->admin());
            $kept = array_values(array_filter($messages, fn ($m) => $m['message_id'] === $message['message_id']));
            $this->assertSame('Deleted user', $kept[0]['full_name'] ?? null);
        } finally {
            $this->request('DELETE', '/messages/' . $message['message_id'], null, $this->admin());
        }
    }
}
