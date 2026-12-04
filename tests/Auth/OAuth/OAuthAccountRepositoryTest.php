<?php

declare(strict_types=1);

namespace Tests\Auth\OAuth;

use PDO;
use PHPUnit\Framework\TestCase;
use Src\Auth\OAuth\OAuthAccountRepository;
use Src\Auth\OAuth\OAuthException;
use Src\Auth\OAuth\OAuthUserProfile;

final class OAuthAccountRepositoryTest extends TestCase
{
    private function createUsersDb(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            email TEXT UNIQUE NOT NULL,
            google_id TEXT DEFAULT NULL,
            password TEXT NOT NULL,
            deleted_at TEXT DEFAULT NULL
        )');

        return $pdo;
    }

    public function testCreatesNewUserAndLinksMultipleVerifiedProvidersWithoutDuplication(): void
    {
        $pdo = $this->createUsersDb();
        $repo = new OAuthAccountRepository(
            pdo: $pdo,
            userTable: 'users',
            idColumn: 'id',
            emailColumn: 'email',
            deletedAtColumn: 'deleted_at',
            legacyProviderColumns: ['google' => 'google_id']
        );
        $repo->ensureTableExists();

        // 1. Existing Google user in DB (no oauth_accounts row yet — tests legacy backfill too)
        $pdo->prepare('INSERT INTO users (id, name, email, google_id, password) VALUES (?, ?, ?, ?, ?)')
            ->execute(['user_100', 'Alice Smith', 'alice@example.co.uk', 'gg_sub_1', 'GOOGLE_AUTH']);

        // 2. User signs in with Discord using the same verified email -> must link to user_100
        $discordProfile = new OAuthUserProfile(
            provider: 'discord',
            providerAccountId: 'disc_555',
            email: 'alice@example.co.uk',
            emailVerified: true,
            displayName: 'Alice Discord',
            firstName: 'Alice',
            lastName: 'Discord',
            avatarUrl: 'https://cdn.discordapp.com/avatars/disc_555/abc.png'
        );

        $resDiscord = $repo->resolveAccount($discordProfile);
        $this->assertSame('link', $resDiscord->action);
        $this->assertSame('user_100', $resDiscord->userId);

        // 3. Same user signs in with Microsoft & LinkedIn -> all safely link to user_100
        $msProfile = new OAuthUserProfile('microsoft', 'ms_777', 'alice@example.co.uk', true, 'Alice MS', 'Alice', 'MS', null);
        $liProfile = new OAuthUserProfile('linkedin', 'li_888', 'alice@example.co.uk', true, 'Alice LI', 'Alice', 'LI', null);

        $this->assertSame('link', $repo->resolveAccount($msProfile)->action);
        $this->assertSame('link', $repo->resolveAccount($liProfile)->action);

        $linked = $repo->listLinkedProvidersForUser('user_100');
        $this->assertCount(3, $linked);
        $this->assertSame(['discord', 'microsoft', 'linkedin'], array_column($linked, 'provider'));

        // 4. Subsequent Discord login resolves directly to 'login'
        $repeatDiscord = $repo->resolveAccount($discordProfile);
        $this->assertSame('login', $repeatDiscord->action);
        $this->assertSame('user_100', $repeatDiscord->userId);

        // 5. Brand-new LinkedIn user with unused email resolves to 'create'
        $newLi = new OAuthUserProfile('linkedin', 'li_999', 'newperson@example.co.uk', true, 'New Person', 'New', 'Person', null);
        $resCreate = $repo->resolveAccount($newLi);
        $this->assertSame('create', $resCreate->action);
    }

    public function testRejectsUnverifiedDiscordEmailMatchingExistingGoogleUser(): void
    {
        $pdo = $this->createUsersDb();
        $repo = new OAuthAccountRepository(
            pdo: $pdo,
            userTable: 'users',
            legacyProviderColumns: ['google' => 'google_id']
        );
        $repo->ensureTableExists();

        $pdo->prepare('INSERT INTO users (id, name, email, google_id, password) VALUES (?, ?, ?, ?, ?)')
            ->execute(['user_200', 'Bob Jones', 'bob@example.co.uk', 'gg_bob', 'GOOGLE_AUTH']);

        $unverifiedDiscord = new OAuthUserProfile(
            provider: 'discord',
            providerAccountId: 'disc_attacker',
            email: 'bob@example.co.uk',
            emailVerified: false,
            displayName: 'Attacker',
            firstName: 'Attacker',
            lastName: '',
            avatarUrl: null
        );

        $res = $repo->resolveAccount($unverifiedDiscord);
        $this->assertSame('reject', $res->action);
        $this->assertSame(OAuthException::ACCOUNT_NOT_LINKED, $res->reason);
        $this->assertCount(0, $repo->listLinkedProvidersForUser('user_200'));
    }

    public function testLegacyBackfillPreventsDuplicatesEvenWhenProviderEmailChanged(): void
    {
        $pdo = $this->createUsersDb();
        $repo = new OAuthAccountRepository(
            pdo: $pdo,
            userTable: 'users',
            legacyProviderColumns: ['google' => 'google_id']
        );
        $repo->ensureTableExists();

        $pdo->prepare('INSERT INTO users (id, name, email, google_id, password) VALUES (?, ?, ?, ?, ?)')
            ->execute(['user_300', 'Legacy User', 'old.email@example.co.uk', 'gg_legacy_300', 'GOOGLE_AUTH']);

        // User changed their email at Google to new.email@example.co.uk, but google_id matches
        $googleProfile = new OAuthUserProfile(
            provider: 'google',
            providerAccountId: 'gg_legacy_300',
            email: 'new.email@example.co.uk',
            emailVerified: true,
            displayName: 'Legacy User',
            firstName: 'Legacy',
            lastName: 'User',
            avatarUrl: null
        );

        $res = $repo->resolveAccount($googleProfile);
        $this->assertSame('login', $res->action);
        $this->assertSame('user_300', $res->userId);
        $this->assertTrue($res->backfilledFromLegacy);

        $linked = $repo->listLinkedProvidersForUser('user_300');
        $this->assertCount(1, $linked);
        $this->assertSame('google', $linked[0]['provider']);
        $this->assertSame('gg_legacy_300', $linked[0]['provider_account_id']);
    }

    public function testLegacyCompositeColumnsAndProviderHijackRejection(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE account (
            id TEXT PRIMARY KEY,
            email TEXT UNIQUE NOT NULL,
            provider TEXT DEFAULT NULL,
            provider_id TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL
        )');

        $repo = new OAuthAccountRepository(
            pdo: $pdo,
            userTable: 'account',
            deletedAtColumn: 'deleted_at',
            legacyCompositeColumns: ['provider' => 'provider', 'provider_id' => 'provider_id']
        );
        $repo->ensureTableExists();

        $pdo->prepare('INSERT INTO account (id, email, provider, provider_id) VALUES (?, ?, ?, ?)')
            ->execute(['acct_1', 'party@example.co.uk', 'facebook', 'fb_orig_1']);

        // Backfills composite legacy Facebook row
        $fbRes = $repo->resolveAccount(new OAuthUserProfile('facebook', 'fb_orig_1', 'renamed@example.co.uk', true, 'Party', 'Party', '', null));
        $this->assertSame('login', $fbRes->action);
        $this->assertTrue($fbRes->backfilledFromLegacy);

        // Attempting to hijack acct_1 with a DIFFERENT facebook provider_account_id matching its email must be rejected
        $hijackRes = $repo->resolveAccount(new OAuthUserProfile('facebook', 'fb_attacker_999', 'party@example.co.uk', true, 'Hijack', 'Hijack', '', null));
        $this->assertSame('reject', $hijackRes->action);
        $this->assertSame(OAuthException::PROVIDER_ALREADY_LINKED, $hijackRes->reason);
    }

    public function testScopedProviderIsolatesOverlappingNumericIdsAcrossSeparateTables(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE staff (no INTEGER PRIMARY KEY, staffEmail TEXT UNIQUE NOT NULL, deleted_at TEXT DEFAULT NULL)');
        $pdo->exec('CREATE TABLE client_portal_accounts (id INTEGER PRIMARY KEY, client_email TEXT UNIQUE NOT NULL)');

        $pdo->prepare('INSERT INTO staff (no, staffEmail) VALUES (?, ?)')->execute([1, 'carer@bcp.co.uk']);
        $pdo->prepare('INSERT INTO client_portal_accounts (id, client_email) VALUES (?, ?)')->execute([1, 'facility@bcp.co.uk']);

        $carerRepo = new OAuthAccountRepository($pdo, userTable: 'staff', idColumn: 'no', emailColumn: 'staffEmail', deletedAtColumn: 'deleted_at');
        $clientRepo = new OAuthAccountRepository($pdo, userTable: 'client_portal_accounts', idColumn: 'id', emailColumn: 'client_email');
        $carerRepo->ensureTableExists();

        $carerProfile = new OAuthUserProfile('google:carer', 'gg_carer_1', 'carer@bcp.co.uk', true, 'Carer One', 'Carer', 'One', null);
        $clientProfile = new OAuthUserProfile('google:client', 'gg_client_1', 'facility@bcp.co.uk', true, 'Facility One', 'Facility', 'One', null);

        $r1 = $carerRepo->resolveAccount($carerProfile);
        $r2 = $clientRepo->resolveAccount($clientProfile);

        $this->assertSame('link', $r1->action);
        $this->assertSame('1', $r1->userId);
        $this->assertSame('link', $r2->action);
        $this->assertSame('1', $r2->userId);

        // Cross-portal login attempt using carer's Google subject must NOT resolve a client account
        $crossAttempt = $clientRepo->resolveAccount(new OAuthUserProfile('google:client', 'gg_carer_1', 'unregistered@bcp.co.uk', true, 'Carer One', 'Carer', 'One', null));
        $this->assertSame('create', $crossAttempt->action);
    }

    public function testResolveAccountSelfHealsMissingOAuthTableWithoutHotPathEnsureCall(): void
    {
        $pdo = $this->createUsersDb();
        $pdo->prepare('INSERT INTO users (id, name, email, google_id, password) VALUES (?, ?, ?, ?, ?)')
            ->execute(['user_400', 'Lazy Heal', 'heal@example.co.uk', 'gg_heal_400', 'GOOGLE_AUTH']);

        // Intentionally do NOT call ensureTableExists() beforehand
        $repo = new OAuthAccountRepository(
            pdo: $pdo,
            userTable: 'users',
            idColumn: 'id',
            emailColumn: 'email',
            deletedAtColumn: 'deleted_at',
            legacyProviderColumns: ['google' => 'google_id']
        );

        $res = $repo->resolveAccount(new OAuthUserProfile(
            provider: 'discord',
            providerAccountId: 'disc_heal_400',
            email: 'heal@example.co.uk',
            emailVerified: true,
            displayName: 'Lazy Heal',
            firstName: 'Lazy',
            lastName: 'Heal',
            avatarUrl: null
        ));

        $this->assertSame('link', $res->action);
        $this->assertSame('user_400', $res->userId);
    }
}
