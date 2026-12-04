<?php

declare(strict_types=1);

namespace Tests\Auth\OAuth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Src\Auth\OAuth\DiscordOAuthProvider;
use Src\Auth\OAuth\FacebookOAuthProvider;
use Src\Auth\OAuth\GoogleOAuthProvider;
use Src\Auth\OAuth\LinkedInOAuthProvider;
use Src\Auth\OAuth\MicrosoftOAuthProvider;
use Src\Auth\OAuth\OAuthException;
use Src\Auth\OAuth\OAuthProviderFactory;

final class OAuthProvidersTest extends TestCase
{
    public function testDiscordAuthUrlTokenExchangeAndVerifiedVsUnverifiedEmail(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode([
                'access_token' => 'disc_access_123',
                'token_type'   => 'Bearer',
                'expires_in'   => 3600,
                'scope'        => 'identify email',
            ])),
            new Response(200, [], (string) json_encode([
                'id'          => '9988776655',
                'username'    => 'alex_dev',
                'global_name' => 'Alex Morgan',
                'email'       => 'Alex@Example.co.uk',
                'verified'    => true,
                'avatar'      => 'a_animatedhash',
            ])),
            new Response(200, [], (string) json_encode([
                'id'       => '11223344',
                'username' => 'unverified_user',
                'email'    => 'victim@example.co.uk',
                'verified' => false,
                'avatar'   => 'statichash',
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $discord = new DiscordOAuthProvider(
            clientId: 'disc_client',
            clientSecret: 'disc_secret',
            redirectUri: 'https://app.test/auth/callback/discord',
            httpClient: $client
        );

        $authUrl = $discord->getAuthorizationUrl('state_xyz', 'challenge_abc');
        $this->assertStringStartsWith('https://discord.com/oauth2/authorize?', $authUrl);
        $this->assertStringContainsString('scope=identify+email', $authUrl);
        $this->assertStringContainsString('prompt=none', $authUrl);
        $this->assertStringContainsString('code_challenge=challenge_abc', $authUrl);
        $this->assertStringContainsString('code_challenge_method=S256', $authUrl);

        $tokens = $discord->exchangeCode('auth_code_1', 'verifier_abc');
        $this->assertSame('disc_access_123', $tokens->accessToken);

        $verifiedProfile = $discord->fetchUserProfile($tokens);
        $this->assertSame('discord', $verifiedProfile->provider);
        $this->assertSame('9988776655', $verifiedProfile->providerAccountId);
        $this->assertSame('alex@example.co.uk', $verifiedProfile->email);
        $this->assertTrue($verifiedProfile->emailVerified);
        $this->assertSame('Alex Morgan', $verifiedProfile->displayName);
        $this->assertSame('Alex', $verifiedProfile->firstName);
        $this->assertSame('Morgan', $verifiedProfile->lastName);
        $this->assertSame('https://cdn.discordapp.com/avatars/9988776655/a_animatedhash.gif', $verifiedProfile->avatarUrl);

        $unverifiedProfile = $discord->fetchUserProfile($tokens);
        $this->assertFalse($unverifiedProfile->emailVerified);
        $this->assertSame('https://cdn.discordapp.com/avatars/11223344/statichash.png', $unverifiedProfile->avatarUrl);
    }

    public function testLinkedInUsesModernOidcUserInfoAndEnforcesEmailVerified(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode([
                'access_token' => 'li_token_123',
                'expires_in'   => 5184000,
            ])),
            new Response(200, [], (string) json_encode([
                'sub'            => 'li_sub_777',
                'name'           => 'Jordan Taylor',
                'given_name'     => 'Jordan',
                'family_name'    => 'Taylor',
                'email'          => 'Jordan.Taylor@Company.co.uk',
                'email_verified' => true,
                'picture'        => 'https://media.licdn.com/photo.jpg',
            ])),
            new Response(200, [], (string) json_encode([
                'sub'            => 'li_sub_888',
                'name'           => 'Unverified LinkedIn',
                'email'          => 'unverified@company.co.uk',
                'email_verified' => false,
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $linkedin = new LinkedInOAuthProvider(
            clientId: 'li_client',
            clientSecret: 'li_secret',
            redirectUri: 'https://app.test/auth/callback/linkedin',
            httpClient: $client
        );

        $authUrl = $linkedin->getAuthorizationUrl('li_state', codeChallenge: 'ignored_chal', nonce: 'li_nonce');
        $this->assertStringStartsWith('https://www.linkedin.com/oauth/v2/authorization?', $authUrl);
        $this->assertStringContainsString('scope=openid+profile+email', $authUrl);
        $this->assertStringNotContainsString('code_challenge', $authUrl);
        $this->assertStringNotContainsString('r_liteprofile', $authUrl);
        $this->assertStringNotContainsString('r_emailaddress', $authUrl);

        $tokens = $linkedin->exchangeCode('li_code_1', 'ignored_verifier');
        $this->assertSame('https://www.linkedin.com/oauth/v2/accessToken', (string) $history[0]['request']->getUri());
        $this->assertStringNotContainsString('code_verifier', (string) $history[0]['request']->getBody());

        $profile = $linkedin->fetchUserProfile($tokens);
        $this->assertSame('https://api.linkedin.com/v2/userinfo', (string) $history[1]['request']->getUri());
        $this->assertSame('linkedin', $profile->provider);
        $this->assertSame('li_sub_777', $profile->providerAccountId);
        $this->assertSame('jordan.taylor@company.co.uk', $profile->email);
        $this->assertTrue($profile->emailVerified);
        $this->assertSame('https://media.licdn.com/photo.jpg', $profile->avatarUrl);

        $unverified = $linkedin->fetchUserProfile($tokens);
        $this->assertFalse($unverified->emailVerified);
    }

    public function testMicrosoftEntraV2IdTokenVerificationAndGuestRejection(): void
    {
        $rsa = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($rsa);
        openssl_pkey_export($rsa, $privatePem);
        $details = openssl_pkey_get_details($rsa);
        $this->assertIsArray($details);
        $publicPem = (string) $details['key'];

        $kid = 'ms-test-key-1';
        $jwksKeys = [$kid => new Key($publicPem, 'RS256')];
        $tenantUuid = '12345678-1234-1234-1234-1234567890ab';
        $msaTenantUuid = '9188040d-6c67-4c5b-b112-36a304b66dad';
        $now = time();

        // 1. Organisational Entra v2.0 token where email_verified is omitted (must succeed)
        $orgIdToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'                => 'ms_client_1',
            'tid'                => $tenantUuid,
            'sub'                => 'ms_org_sub_1',
            'nonce'              => 'nonce_1',
            'name'               => 'Priya Patel',
            'email'              => 'priya@enterprise.co.uk',
            'preferred_username' => 'priya@enterprise.co.uk',
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $privatePem, 'RS256', $kid);

        // 2. Personal MSA token with omitted email_verified
        $msaIdToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$msaTenantUuid}/v2.0",
            'aud'                => 'ms_client_1',
            'tid'                => $msaTenantUuid,
            'sub'                => 'ms_msa_sub_2',
            'nonce'              => 'nonce_2',
            'name'               => 'Sam Green',
            'preferred_username' => 'sam@outlook.com',
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $privatePem, 'RS256', $kid);

        // 3. Unverified external guest (#EXT# or xms_edov=false) must NOT mark emailVerified = true
        $guestIdToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'                => 'ms_client_1',
            'tid'                => $tenantUuid,
            'sub'                => 'ms_guest_sub_3',
            'nonce'              => 'nonce_3',
            'name'               => 'External Guest',
            'email'              => 'victim@example.co.uk',
            'preferred_username' => 'victim_example.co.uk#EXT#@host.onmicrosoft.com',
            'xms_edov'           => false,
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $privatePem, 'RS256', $kid);

        // 4. Cross-domain spoofed email in multi-tenant Entra v2.0 without email_verified/xms_edov must NOT mark verified
        $spoofedTenantToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'                => 'ms_client_1',
            'tid'                => $tenantUuid,
            'sub'                => 'ms_spoof_sub_4',
            'nonce'              => 'nonce_spoof',
            'name'               => 'Spoofer',
            'email'              => 'victim@gmail.com',
            'preferred_username' => 'attacker@eviltenant.onmicrosoft.com',
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $privatePem, 'RS256', $kid);

        // 5. Wrong audience token must throw OAuthException
        $badAudToken = JWT::encode([
            'iss'   => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'   => 'wrong_client_id',
            'tid'   => $tenantUuid,
            'sub'   => 'ms_bad_aud',
            'nonce' => 'nonce_4',
            'email' => 'bad@example.co.uk',
            'iat'   => $now - 10,
            'nbf'   => $now - 10,
            'exp'   => $now + 3600,
        ], $privatePem, 'RS256', $kid);

        $mock = new MockHandler([
            new Response(200, [], (string) json_encode(['access_token' => 'ms_at_1', 'id_token' => $orgIdToken])),
            new Response(200, [], (string) json_encode(['access_token' => 'ms_at_2', 'id_token' => $msaIdToken])),
            new Response(200, [], (string) json_encode(['access_token' => 'ms_at_3', 'id_token' => $guestIdToken])),
            new Response(200, [], (string) json_encode(['access_token' => 'ms_at_s', 'id_token' => $spoofedTenantToken])),
            new Response(200, [], (string) json_encode(['access_token' => 'ms_at_4', 'id_token' => $badAudToken])),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $ms = new MicrosoftOAuthProvider(
            clientId: 'ms_client_1',
            clientSecret: 'ms_secret_1',
            redirectUri: 'https://app.test/auth/callback/microsoft',
            httpClient: $client,
            tenantId: 'common',
            jwksOverride: $jwksKeys
        );

        $authUrl = $ms->getAuthorizationUrl('ms_state', 'pkce_chal', 'nonce_1');
        $this->assertStringStartsWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?', $authUrl);
        $this->assertStringContainsString('scope=openid+profile+email', $authUrl);
        $this->assertStringContainsString('nonce=nonce_1', $authUrl);

        $orgProfile = $ms->fetchUserProfile($ms->exchangeCode('c1', 'v1'), 'nonce_1');
        $this->assertSame('microsoft', $orgProfile->provider);
        $this->assertSame('ms_org_sub_1', $orgProfile->providerAccountId);
        $this->assertSame('priya@enterprise.co.uk', $orgProfile->email);
        $this->assertTrue($orgProfile->emailVerified);

        $msaProfile = $ms->fetchUserProfile($ms->exchangeCode('c2', 'v2'), 'nonce_2');
        $this->assertSame('sam@outlook.com', $msaProfile->email);
        $this->assertTrue($msaProfile->emailVerified);

        $guestProfile = $ms->fetchUserProfile($ms->exchangeCode('c3', 'v3'), 'nonce_3');
        $this->assertFalse($guestProfile->emailVerified);

        $spoofProfile = $ms->fetchUserProfile($ms->exchangeCode('cs', 'vs'), 'nonce_spoof');
        $this->assertFalse($spoofProfile->emailVerified);

        $this->expectException(OAuthException::class);
        $ms->fetchUserProfile($ms->exchangeCode('c4', 'v4'), 'nonce_4');
    }

    public function testFacebookAndGoogleProvidersAndFactoryNormalization(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode(['access_token' => 'fb_at_1'])),
            new Response(200, [], (string) json_encode([
                'id'         => 'fb_123',
                'name'       => 'Chloe Reed',
                'first_name' => 'Chloe',
                'last_name'  => 'Reed',
                'email'      => 'chloe@example.co.uk',
                'picture'    => ['data' => ['url' => 'https://graph.facebook.com/avatar.jpg']],
            ])),
            new Response(200, [], (string) json_encode(['access_token' => 'gg_at_1'])),
            new Response(200, [], (string) json_encode([
                'sub'            => 'gg_999',
                'name'           => 'Olutobi Ade',
                'given_name'     => 'Olutobi',
                'family_name'    => 'Ade',
                'email'          => 'olutobi@example.co.uk',
                'email_verified' => true,
                'picture'        => 'https://lh3.googleusercontent.com/a.png',
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $fb = new FacebookOAuthProvider('fb_id', 'fb_secret', 'https://app.test/auth/callback/facebook', $client);
        $fbTokens = $fb->exchangeCode('fb_code');
        $fbProfile = $fb->fetchUserProfile($fbTokens);
        $this->assertSame('facebook', $fbProfile->provider);
        $this->assertTrue($fbProfile->emailVerified);
        $this->assertStringContainsString('appsecret_proof=' . hash_hmac('sha256', 'fb_at_1', 'fb_secret'), (string) $history[1]['request']->getUri());

        $google = new GoogleOAuthProvider('gg_id', 'gg_secret', 'https://app.test/auth/callback/google', $client);
        $ggTokens = $google->exchangeCode('gg_code', 'gg_verifier');
        $ggProfile = $google->fetchUserProfile($ggTokens);
        $this->assertSame('google', $ggProfile->provider);
        $this->assertTrue($ggProfile->emailVerified);
        $this->assertSame('gg_999', $ggProfile->providerAccountId);

        $this->assertSame('microsoft', OAuthProviderFactory::normalizeProvider('entra'));
        $this->assertSame('facebook', OAuthProviderFactory::normalizeProvider('FB'));
    }

    public function testMicrosoftJwksKeyRotationRefreshAndCooldown(): void
    {
        $generateRsa = function (string $kid): array {
            $rsa = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            $this->assertNotFalse($rsa);
            openssl_pkey_export($rsa, $privatePem);
            $details = openssl_pkey_get_details($rsa);
            $this->assertIsArray($details);

            $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
            $jwk = [
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => $kid,
                'alg' => 'RS256',
                'n'   => $b64url((string) $details['rsa']['n']),
                'e'   => $b64url((string) $details['rsa']['e']),
            ];

            return [$privatePem, $jwk];
        };

        [$oldPem, $oldJwk] = $generateRsa('kid-old');
        [$newPem, $newJwk] = $generateRsa('kid-new');
        [$unknownPem] = $generateRsa('kid-unknown');
        unset($oldPem);

        $tenantUuid = sprintf(
            '%08x-%04x-4%03x-%04x-%012x',
            random_int(0, 0xffffffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff),
            random_int(0x8000, 0xbfff),
            random_int(0, 0xffffffffffff)
        );

        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . '/shared_lib_ms_jwks';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0700, true);
        }
        $cacheFile = $cacheDir . '/jwks_' . $tenantUuid . '.json';
        file_put_contents($cacheFile, (string) json_encode(['keys' => [$oldJwk]]));
        touch($cacheFile, time() - 120);

        $now = time();
        $rotatedToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'                => 'ms_client_rot',
            'tid'                => $tenantUuid,
            'sub'                => 'ms_rot_sub_1',
            'nonce'              => 'nonce_rot_1',
            'name'               => 'Grace Hop',
            'email'              => 'grace@enterprise.co.uk',
            'preferred_username' => 'grace@enterprise.co.uk',
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $newPem, 'RS256', 'kid-new');

        $unknownToken = JWT::encode([
            'iss'                => "https://login.microsoftonline.com/{$tenantUuid}/v2.0",
            'aud'                => 'ms_client_rot',
            'tid'                => $tenantUuid,
            'sub'                => 'ms_rot_sub_2',
            'nonce'              => 'nonce_rot_2',
            'name'               => 'Grace Hop',
            'email'              => 'grace@enterprise.co.uk',
            'preferred_username' => 'grace@enterprise.co.uk',
            'iat'                => $now - 10,
            'nbf'                => $now - 10,
            'exp'                => $now + 3600,
        ], $unknownPem, 'RS256', 'kid-unknown');

        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode(['keys' => [$newJwk]])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $ms = new MicrosoftOAuthProvider(
            clientId: 'ms_client_rot',
            clientSecret: 'ms_secret_rot',
            redirectUri: 'https://app.test/auth/callback/microsoft',
            httpClient: $client,
            tenantId: $tenantUuid
        );

        try {
            $tokenSet = new \Src\Auth\OAuth\OAuthTokenSet(
                accessToken: 'ms_access_rot',
                idToken: $rotatedToken
            );
            $profile = $ms->fetchUserProfile($tokenSet, 'nonce_rot_1');
            $this->assertTrue($profile->emailVerified);
            $this->assertSame('grace@enterprise.co.uk', $profile->email);
            $this->assertCount(1, $history);

            // Second unknown-kid failure within 60s cooldown must NOT trigger another outbound JWKS fetch
            try {
                $ms->fetchUserProfile(new \Src\Auth\OAuth\OAuthTokenSet(accessToken: 'ms_access_rot_2', idToken: $unknownToken), 'nonce_rot_2');
                $this->fail('Expected OAuthException for unknown JWKS kid.');
            } catch (OAuthException $e) {
                $this->assertSame(OAuthException::INVALID_ID_TOKEN, $e->errorCode);
            }
            $this->assertCount(1, $history);
        } finally {
            @unlink($cacheFile);
        }
    }
}
