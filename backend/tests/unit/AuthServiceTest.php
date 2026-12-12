<?php

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** AuthService: login and profile, with a mocked UserDao (no database). */
class AuthServiceTest extends TestCase
{
    private const SECRET = 'unit-test-secret-that-is-longer-than-32-characters';

    private UserDao&MockObject $userDao;
    private TokenService $tokens;
    private AuthService $auth;
    private ?string $throttleFolder = null;

    protected function setUp(): void
    {
        $this->userDao = $this->createMock(UserDao::class);
        $this->tokens = new TokenService(self::SECRET, 3600);
        $this->auth = new AuthService($this->userDao, null, $this->tokens, new LoginThrottle($this->freshThrottleFolder()));
    }

    public function test_login_with_the_right_password_returns_a_token_without_the_hash(): void
    {
        $this->userDao->method('getByEmailForLogin')->with('admin@example.com')->willReturn([
            'user_id' => 1, 'full_name' => 'Eman Alajim', 'email' => 'admin@example.com',
            'password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT), 'role' => 'admin',
        ]);

        $result = $this->auth->login(['email' => ' ADMIN@example.com ', 'password' => 'Demo1234!']);

        $this->assertArrayNotHasKey('password_hash', $result['user']);
        $this->assertSame(1, $this->tokens->decode($result['token'])['user_id']);
        $this->assertSame('admin', $this->tokens->decode($result['token'])['role']);
    }

    public function test_login_with_a_wrong_password_is_401(): void
    {
        $this->userDao->method('getByEmailForLogin')->willReturn([
            'user_id' => 1, 'full_name' => 'Eman Alajim', 'email' => 'admin@example.com',
            'password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT), 'role' => 'admin',
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('Invalid email or password');
        $this->auth->login(['email' => 'admin@example.com', 'password' => 'wrong']);
    }

    public function test_login_with_an_unknown_email_gives_the_same_401_message(): void
    {
        $this->userDao->method('getByEmailForLogin')->willReturn(null);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('Invalid email or password');
        $this->auth->login(['email' => 'nobody@example.com', 'password' => 'whatever']);
    }

    public function test_login_without_password_is_400(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->auth->login(['email' => 'admin@example.com']);
    }

    public function test_a_new_password_needs_the_correct_current_password(): void
    {
        $this->userDao->method('getById')->willReturn(['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1]);
        $this->userDao->method('getByEmailForLogin')->willReturn([
            'user_id' => 2, 'email' => 'liam.novak@example.com', 'password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT),
        ]);
        $this->userDao->expects($this->never())->method('update');

        try {
            $this->auth->updateMe(2, ['current_password' => 'wrong', 'password' => 'NewPass123', 'confirm_password' => 'NewPass123']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('current_password', $e->getDetails());
        }
    }

    public function test_a_new_email_needs_the_current_password(): void
    {
        $this->userDao->method('getById')->willReturn(['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1]);
        $this->userDao->expects($this->never())->method('update');

        try {
            $this->auth->updateMe(2, ['email' => 'thief@example.com']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('current_password', $e->getDetails());
        }
    }

    public function test_guessing_the_current_password_is_blocked_after_5_tries(): void
    {
        $this->userDao->method('getById')->willReturn(['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1]);
        $this->userDao->method('getByEmailForLogin')->willReturn(['password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT)]);
        $guess = ['current_password' => 'wrong', 'password' => 'NewPass123'];

        for ($i = 0; $i < LoginThrottle::MAX_FAILURES_PER_EMAIL; $i++) {
            try {
                $this->auth->updateMe(2, $guess);
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
            }
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(429);
        $this->auth->updateMe(2, $guess);
    }

    public function test_after_5_failed_logins_even_the_correct_password_is_429(): void
    {
        $this->userDao->method('getByEmailForLogin')->willReturn([
            'user_id' => 1, 'full_name' => 'Eman Alajim', 'email' => 'admin@example.com',
            'password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT), 'role' => 'admin',
        ]);
        $auth = new AuthService($this->userDao, null, $this->tokens, new LoginThrottle($this->freshThrottleFolder()));

        for ($i = 0; $i < LoginThrottle::MAX_FAILURES_PER_EMAIL; $i++) {
            try {
                $auth->login(['email' => 'admin@example.com', 'password' => 'wrong'], '10.0.0.1');
            } catch (ApiException $e) {
                $this->assertSame(401, $e->getStatus());
            }
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(429);
        $auth->login(['email' => 'admin@example.com', 'password' => 'Demo1234!'], '10.0.0.1');
    }

    public function test_a_successful_login_resets_the_failed_login_counter(): void
    {
        $this->userDao->method('getByEmailForLogin')->willReturn([
            'user_id' => 1, 'full_name' => 'Eman Alajim', 'email' => 'admin@example.com',
            'password_hash' => password_hash('Demo1234!', PASSWORD_DEFAULT), 'role' => 'admin',
        ]);
        $auth = new AuthService($this->userDao, null, $this->tokens, new LoginThrottle($this->freshThrottleFolder()));

        // 4 failures, 1 success, 4 failures again: never 5 in a row, so never blocked
        foreach ([4, 4] as $failures) {
            for ($i = 0; $i < $failures; $i++) {
                try {
                    $auth->login(['email' => 'admin@example.com', 'password' => 'wrong'], '10.0.0.1');
                } catch (ApiException $e) {
                    $this->assertSame(401, $e->getStatus());
                }
            }
            $result = $auth->login(['email' => 'admin@example.com', 'password' => 'Demo1234!'], '10.0.0.1');
            $this->assertSame(1, $result['user']['user_id']);
        }
    }

    /** An empty folder for one test, so counters from other tests or runs never interfere. */
    private function freshThrottleFolder(): string
    {
        $this->throttleFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-throttle-test-' . uniqid();
        mkdir($this->throttleFolder, 0777, true);
        return $this->throttleFolder;
    }

    protected function tearDown(): void
    {
        if ($this->throttleFolder !== null) {
            array_map('unlink', glob($this->throttleFolder . DIRECTORY_SEPARATOR . '*.json') ?: []);
            rmdir($this->throttleFolder);
        }
    }

    public function test_the_login_answer_tells_the_client_when_the_password_must_be_changed(): void
    {
        $this->userDao->method('getByEmailForLogin')->willReturn([
            'user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident',
            'home_building_id' => 1, 'must_change_password' => 1, 'password_hash' => password_hash('Temp1234x', PASSWORD_DEFAULT),
        ]);

        $result = $this->auth->login(['email' => 'liam.novak@example.com', 'password' => 'Temp1234x']);

        $this->assertSame(1, $result['user']['must_change_password']);
        $this->assertArrayNotHasKey('password_hash', $result['user']);
    }

    public function test_changing_the_password_ends_the_temporary_state(): void
    {
        $liam = ['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1, 'must_change_password' => 1];
        $this->userDao->method('getById')->willReturn($liam);
        $this->userDao->method('getByEmailForLogin')->willReturn($liam + ['password_hash' => password_hash('Temp1234x', PASSWORD_DEFAULT)]);
        $updates = [];
        $this->userDao->method('update')->willReturnCallback(function (int $id, array $data) use (&$updates) {
            $updates[] = $data;
            return 1;
        });

        $this->auth->updateMe(2, ['current_password' => 'Temp1234x', 'password' => 'BrandNew987']);

        $this->assertTrue(password_verify('BrandNew987', $updates[0]['password_hash']));
        $this->assertArrayNotHasKey('must_change_password', $updates[0]);   // own change: not temporary again
        $this->assertSame(['must_change_password' => 0], $updates[1]);
    }

    public function test_the_new_password_must_differ_from_the_temporary_one(): void
    {
        $liam = ['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1, 'must_change_password' => 1];
        $this->userDao->method('getById')->willReturn($liam);
        $this->userDao->method('getByEmailForLogin')->willReturn($liam + ['password_hash' => password_hash('Temp1234x', PASSWORD_DEFAULT)]);
        $this->userDao->expects($this->never())->method('update');

        try {
            $this->auth->updateMe(2, ['current_password' => 'Temp1234x', 'password' => 'Temp1234x']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('password', $e->getDetails());
        }
    }

    public function test_a_user_cannot_change_their_own_role_through_the_profile(): void
    {
        $this->userDao->method('getById')->willReturn(['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1]);
        $this->userDao->method('getByEmail')->willReturn(null);
        $this->userDao->expects($this->once())->method('update')
            ->with(2, ['full_name' => 'Liam N.']); // "role" never reaches the DAO

        $this->auth->updateMe(2, ['full_name' => 'Liam N.', 'role' => 'admin', 'stairway_id' => 2, 'home_building_id' => 2]);
    }

    public function test_a_token_from_before_a_password_change_is_401(): void
    {
        $this->userDao->method('getById')->willReturn(['user_id' => 2, 'role' => 'resident']);
        $this->userDao->method('getPasswordStamp')->willReturn('new-stamp');

        $this->assertSame(2, $this->auth->userForToken(['user_id' => 2, 'password_stamp' => 'new-stamp'])['user_id']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        $this->auth->userForToken(['user_id' => 2, 'password_stamp' => 'old-stamp']);
    }

    public function test_an_address_that_is_not_ascii_never_reaches_the_database_or_a_counter(): void
    {
        $this->userDao->expects($this->never())->method('getByEmailForLogin');

        foreach (['ána@example.com', 'me:5'] as $email) {
            for ($i = 0; $i < 7; $i++) {
                try {
                    $this->auth->login(['email' => $email, 'password' => 'wrong']);
                    $this->fail('expected 401');
                } catch (ApiException $e) {
                    $this->assertSame(401, $e->getCode());   // never 429: nothing is counted
                }
            }
        }
    }
}
