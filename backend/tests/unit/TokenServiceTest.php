<?php

use PHPUnit\Framework\TestCase;

/** TokenService: creating and checking JWTs. No database needed. */
class TokenServiceTest extends TestCase
{
    private const SECRET = 'unit-test-secret-that-is-longer-than-32-characters';
    private const USER = ['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident'];

    public function test_a_created_token_can_be_decoded_back_to_the_user(): void
    {
        $tokens = new TokenService(self::SECRET, 3600);

        $user = $tokens->decode($tokens->create(self::USER));

        $this->assertSame(2, $user['user_id']);
        $this->assertSame('resident', $user['role']);
        $this->assertSame('liam.novak@example.com', $user['email']);
    }

    public function test_the_token_payload_never_contains_the_password_hash(): void
    {
        $token = (new TokenService(self::SECRET))->create(self::USER + ['password_hash' => '$2y$10$secret']);

        $payload = base64_decode(strtr(explode('.', $token)[1], '-_', '+/'));

        $this->assertStringNotContainsString('password', $payload);
    }

    public function test_an_expired_token_is_rejected_with_401(): void
    {
        $token = (new TokenService(self::SECRET, -10))->create(self::USER); // expired 10 s ago

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('Your session has expired');
        (new TokenService(self::SECRET))->decode($token);
    }

    public function test_a_changed_payload_is_rejected_with_401(): void
    {
        $token = (new TokenService(self::SECRET))->create(self::USER);
        // Attacker changes the role in the payload but cannot create a new signature
        [$header, , $signature] = explode('.', $token);
        $fakePayload = rtrim(strtr(base64_encode(json_encode(['user' => ['user_id' => 2, 'role' => 'admin'], 'exp' => time() + 3600])), '+/', '-_'), '=');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        (new TokenService(self::SECRET))->decode("$header.$fakePayload.$signature");
    }

    public function test_a_token_signed_with_another_secret_is_rejected(): void
    {
        $token = (new TokenService('another-secret-that-is-also-longer-than-32-chars'))->create(self::USER);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(401);
        (new TokenService(self::SECRET))->decode($token);
    }

    public function test_the_placeholder_secret_of_config_example_is_refused(): void
    {
        // a copied config.example.php must not work until the student sets a real secret
        $example = require __DIR__ . '/../../config/config.example.php';

        $this->expectException(ApiException::class);
        (new TokenService($example['jwtSecret'], 3600))->create(['user_id' => 1, 'full_name' => 'A', 'email' => 'a@b.c', 'role' => 'admin']);
    }

    public function test_a_short_secret_is_a_server_error(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(500);
        (new TokenService('too-short'))->create(self::USER);
    }
}
