<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

use PDO;
use PDOException;

/**
 * Parameterised PDO repository for `oauth_accounts` account resolution & linking.
 *
 * Architectural guarantees:
 * 1. Legacy Backfill: checks `users.{provider}_id` / `account.{provider}_id` (or composite
 *    `(provider, provider_id)` columns) when `oauth_accounts` has no row yet, and auto-backfills
 *    into `oauth_accounts` on login so users who changed provider emails are never duplicated.
 * 2. Collation & Index Safety: never performs cross-table SQL JOINs between `oauth_accounts.user_id`
 *    and `{userTable}.{idColumn}`. Executes separate indexed point lookups to prevent implicit
 *    collation or type casts from breaking index usage.
 * 3. Account-Takeover Guard: refuses email-based account linking unless `emailVerified === true`.
 */
final class OAuthAccountRepository
{
    private PDO $pdo;
    private string $userTable;
    private string $idColumn;
    private string $emailColumn;
    private ?string $deletedAtColumn;
    private string $oauthTable;

    /** @var array<string, string> */
    private array $legacyProviderColumns;

    /** @var array{provider: string, provider_id: string}|null */
    private ?array $legacyCompositeColumns;

    /**
     * @param array<string, string> $legacyProviderColumns Map of canonical provider name => column name (e.g. ['google' => 'google_id'])
     * @param array{provider: string, provider_id: string}|null $legacyCompositeColumns Optional composite columns (e.g. ['provider' => 'provider', 'provider_id' => 'provider_id'])
     */
    public function __construct(
        PDO $pdo,
        string $userTable = 'users',
        string $idColumn = 'id',
        string $emailColumn = 'email',
        ?string $deletedAtColumn = null,
        array $legacyProviderColumns = [],
        ?array $legacyCompositeColumns = null,
        string $oauthTable = 'oauth_accounts'
    ) {
        $this->pdo = $pdo;
        $this->userTable = self::assertIdentifier($userTable);
        $this->idColumn = self::assertIdentifier($idColumn);
        $this->emailColumn = self::assertIdentifier($emailColumn);
        $this->deletedAtColumn = $deletedAtColumn !== null && $deletedAtColumn !== ''
            ? self::assertIdentifier($deletedAtColumn)
            : null;
        $this->oauthTable = self::assertIdentifier($oauthTable);

        $validatedLegacy = [];
        foreach ($legacyProviderColumns as $provider => $column) {
            $validatedLegacy[strtolower(trim($provider))] = self::assertIdentifier($column);
        }
        $this->legacyProviderColumns = $validatedLegacy;

        if ($legacyCompositeColumns !== null) {
            $this->legacyCompositeColumns = [
                'provider'    => self::assertIdentifier($legacyCompositeColumns['provider']),
                'provider_id' => self::assertIdentifier($legacyCompositeColumns['provider_id']),
            ];
        } else {
            $this->legacyCompositeColumns = null;
        }
    }

    /**
     * Create the `oauth_accounts` table if it does not already exist (MySQL and SQLite safe).
     */
    public function ensureTableExists(): void
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $sql = sprintf(
                'CREATE TABLE IF NOT EXISTS "%s" (
                    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                    "user_id" TEXT NOT NULL,
                    "provider" TEXT NOT NULL,
                    "provider_account_id" TEXT NOT NULL,
                    "email" TEXT DEFAULT NULL,
                    "email_verified" INTEGER NOT NULL DEFAULT 0,
                    "display_name" TEXT DEFAULT NULL,
                    "avatar_url" TEXT DEFAULT NULL,
                    "created_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "updated_at" TEXT DEFAULT NULL,
                    UNIQUE ("provider", "provider_account_id"),
                    UNIQUE ("user_id", "provider")
                )',
                $this->oauthTable
            );
            $this->pdo->exec($sql);
            return;
        }

        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS `%s` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` VARCHAR(255) NOT NULL,
                `provider` VARCHAR(32) NOT NULL,
                `provider_account_id` VARCHAR(255) NOT NULL,
                `email` VARCHAR(255) DEFAULT NULL,
                `email_verified` TINYINT(1) NOT NULL DEFAULT 0,
                `display_name` VARCHAR(255) DEFAULT NULL,
                `avatar_url` TEXT DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_oauth_provider_account` (`provider`, `provider_account_id`),
                UNIQUE KEY `uq_oauth_user_provider` (`user_id`, `provider`),
                KEY `idx_oauth_user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            $this->oauthTable
        );
        $this->pdo->exec($sql);
    }

    /**
     * Resolve an incoming OAuth profile into login, link, create, or reject.
     *
     * Runs separate indexed point lookups (zero cross-table JOINs) and performs
     * automatic legacy column backfill into `oauth_accounts`.
     */
    public function resolveAccount(OAuthUserProfile $profile): OAuthAccountResolution
    {
        // 1. Direct point lookup in `oauth_accounts` by (provider, provider_account_id)
        $binding = $this->findBindingByProviderAccount($profile->provider, $profile->providerAccountId);
        if ($binding !== null) {
            $boundUserId = (string) ($binding['user_id'] ?? '');
            if ($boundUserId !== '') {
                $userRow = $this->findUserById($boundUserId);
                if ($userRow !== null) {
                    $this->refreshBindingMetadata($profile->provider, $profile->providerAccountId, $profile);
                    return new OAuthAccountResolution(
                        action: 'login',
                        user: $userRow,
                        userId: (string) ($userRow[$this->idColumn] ?? $boundUserId),
                    );
                }
            }
            // Orphaned binding (user row was physically deleted/erased): remove stale binding
            if ($this->deletedAtColumn === null || !$this->userExistsIgnoringSoftDelete($boundUserId)) {
                $this->deleteBindingByProviderAccount($profile->provider, $profile->providerAccountId);
            }
        }

        // 2. Legacy Backfill Lookup: check users.{provider}_id or composite (provider, provider_id)
        $legacyUser = $this->findLegacyUser($profile->provider, $profile->providerAccountId);
        if ($legacyUser !== null) {
            $legacyUserId = (string) ($legacyUser[$this->idColumn] ?? '');
            if ($legacyUserId !== '') {
                $this->linkProviderAccount($legacyUserId, $profile);
                return new OAuthAccountResolution(
                    action: 'login',
                    user: $legacyUser,
                    userId: $legacyUserId,
                    backfilledFromLegacy: true,
                );
            }
        }

        // 3. Enforce verified-email requirement before email matching or new user creation
        if (!$profile->emailVerified || $profile->email === null || trim($profile->email) === '') {
            return new OAuthAccountResolution(
                action: 'reject',
                user: null,
                userId: null,
                reason: OAuthException::ACCOUNT_NOT_LINKED,
            );
        }

        $normalizedEmail = strtolower(trim($profile->email));

        // 4. Indexed point lookup in user table by email (no LOWER() wrapper on column)
        $userByEmail = $this->findUserByEmail($normalizedEmail);
        if ($userByEmail !== null) {
            $existingUserId = (string) ($userByEmail[$this->idColumn] ?? '');
            if ($existingUserId === '') {
                return new OAuthAccountResolution(
                    action: 'reject',
                    user: null,
                    userId: null,
                    reason: OAuthException::ACCOUNT_NOT_LINKED,
                );
            }

            // Prevent hijacking if (user_id, provider) is already bound to a different provider_account_id
            $existingProviderBinding = $this->findBindingByUserAndProvider($existingUserId, $profile->provider);
            if ($existingProviderBinding !== null) {
                $boundExtId = (string) ($existingProviderBinding['provider_account_id'] ?? '');
                if ($boundExtId !== '' && !hash_equals($boundExtId, $profile->providerAccountId)) {
                    return new OAuthAccountResolution(
                        action: 'reject',
                        user: null,
                        userId: null,
                        reason: OAuthException::PROVIDER_ALREADY_LINKED,
                    );
                }
            }

            $legacyCol = $this->legacyProviderColumns[$profile->provider] ?? null;
            if ($legacyCol !== null) {
                $legacyExtId = trim((string) ($userByEmail[$legacyCol] ?? ''));
                if ($legacyExtId !== '' && !hash_equals($legacyExtId, $profile->providerAccountId)) {
                    return new OAuthAccountResolution(
                        action: 'reject',
                        user: null,
                        userId: null,
                        reason: OAuthException::PROVIDER_ALREADY_LINKED,
                    );
                }
            }

            if ($this->legacyCompositeColumns !== null) {
                $compProvider = strtolower(trim((string) ($userByEmail[$this->legacyCompositeColumns['provider']] ?? '')));
                $compExtId = trim((string) ($userByEmail[$this->legacyCompositeColumns['provider_id']] ?? ''));
                if ($compProvider === $profile->provider && $compExtId !== '' && !hash_equals($compExtId, $profile->providerAccountId)) {
                    return new OAuthAccountResolution(
                        action: 'reject',
                        user: null,
                        userId: null,
                        reason: OAuthException::PROVIDER_ALREADY_LINKED,
                    );
                }
            }

            $this->linkProviderAccount($existingUserId, $profile);
            return new OAuthAccountResolution(
                action: 'link',
                user: $userByEmail,
                userId: $existingUserId,
            );
        }

        // 5. No existing user — safe to create a new user with verified email
        return new OAuthAccountResolution(
            action: 'create',
            user: null,
            userId: null,
        );
    }

    /**
     * Persist or update an OAuth account binding for `$userId` in `oauth_accounts`.
     */
    public function linkProviderAccount(string $userId, OAuthUserProfile $profile): void
    {
        $existing = $this->findBindingByProviderAccount($profile->provider, $profile->providerAccountId);
        $now = gmdate('Y-m-d H:i:s');

        if ($existing !== null) {
            if ((string) ($existing['user_id'] ?? '') !== $userId) {
                throw new OAuthException(
                    OAuthException::PROVIDER_ALREADY_LINKED,
                    'This external account is already linked to another user.',
                    409
                );
            }
            $this->refreshBindingMetadata($profile->provider, $profile->providerAccountId, $profile);
            return;
        }

        $byUser = $this->findBindingByUserAndProvider($userId, $profile->provider);
        if ($byUser !== null) {
            $boundExt = (string) ($byUser['provider_account_id'] ?? '');
            if ($boundExt !== '' && !hash_equals($boundExt, $profile->providerAccountId)) {
                throw new OAuthException(
                    OAuthException::PROVIDER_ALREADY_LINKED,
                    'This user account is already linked to a different ' . ucfirst($profile->provider) . ' account.',
                    409
                );
            }
            $this->refreshBindingMetadata($profile->provider, $profile->providerAccountId, $profile);
            return;
        }

        $sql = sprintf(
            'INSERT INTO `%s` (`user_id`, `provider`, `provider_account_id`, `email`, `email_verified`, `display_name`, `avatar_url`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            $this->oauthTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $userId,
            $profile->provider,
            $profile->providerAccountId,
            $profile->email,
            $profile->emailVerified ? 1 : 0,
            $profile->displayName,
            $profile->avatarUrl,
            $now,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listLinkedProvidersForUser(string $userId): array
    {
        $sql = sprintf(
            'SELECT `provider`, `provider_account_id`, `email`, `email_verified`, `display_name`, `avatar_url`, `created_at` FROM `%s` WHERE `user_id` = ? ORDER BY `id` ASC',
            $this->oauthTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findBindingByProviderAccount(string $provider, string $providerAccountId): ?array
    {
        $sql = sprintf(
            'SELECT * FROM `%s` WHERE `provider` = ? AND `provider_account_id` = ? LIMIT 1',
            $this->oauthTable
        );
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$provider, $providerAccountId]);
        } catch (PDOException $e) {
            if ($this->isMissingTableError($e) && !$this->pdo->inTransaction()) {
                $this->ensureTableExists();
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$provider, $providerAccountId]);
            } else {
                throw $e;
            }
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function isMissingTableError(PDOException $e): bool
    {
        $sqlState = (string) $e->getCode();
        if ($sqlState === '42S02') {
            return true;
        }
        return str_contains(strtolower($e->getMessage()), 'no such table');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findBindingByUserAndProvider(string $userId, string $provider): ?array
    {
        $sql = sprintf(
            'SELECT * FROM `%s` WHERE `user_id` = ? AND `provider` = ? LIMIT 1',
            $this->oauthTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId, $provider]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function userExistsIgnoringSoftDelete(string $userId): bool
    {
        if ($userId === '') {
            return false;
        }
        $sql = sprintf(
            'SELECT 1 FROM `%s` WHERE `%s` = ? LIMIT 1',
            $this->userTable,
            $this->idColumn
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function deleteBindingByProviderAccount(string $provider, string $providerAccountId): void
    {
        $sql = sprintf(
            'DELETE FROM `%s` WHERE `provider` = ? AND `provider_account_id` = ?',
            $this->oauthTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$provider, $providerAccountId]);
    }

    private function refreshBindingMetadata(string $provider, string $providerAccountId, OAuthUserProfile $profile): void
    {
        $sql = sprintf(
            'UPDATE `%s` SET `email` = ?, `email_verified` = ?, `display_name` = ?, `avatar_url` = ?, `updated_at` = ? WHERE `provider` = ? AND `provider_account_id` = ?',
            $this->oauthTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $profile->email,
            $profile->emailVerified ? 1 : 0,
            $profile->displayName,
            $profile->avatarUrl,
            gmdate('Y-m-d H:i:s'),
            $provider,
            $providerAccountId,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserById(string $userId): ?array
    {
        $deletedClause = $this->deletedAtColumn !== null
            ? sprintf(' AND `%s` IS NULL', $this->deletedAtColumn)
            : '';
        $sql = sprintf(
            'SELECT * FROM `%s` WHERE `%s` = ?%s LIMIT 1',
            $this->userTable,
            $this->idColumn,
            $deletedClause
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserByEmail(string $email): ?array
    {
        $deletedClause = $this->deletedAtColumn !== null
            ? sprintf(' AND `%s` IS NULL', $this->deletedAtColumn)
            : '';
        $sql = sprintf(
            'SELECT * FROM `%s` WHERE `%s` = ?%s LIMIT 1',
            $this->userTable,
            $this->emailColumn,
            $deletedClause
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLegacyUser(string $provider, string $providerAccountId): ?array
    {
        $deletedClause = $this->deletedAtColumn !== null
            ? sprintf(' AND `%s` IS NULL', $this->deletedAtColumn)
            : '';

        $legacyCol = $this->legacyProviderColumns[$provider] ?? null;
        if ($legacyCol !== null) {
            $sql = sprintf(
                'SELECT * FROM `%s` WHERE `%s` = ?%s LIMIT 1',
                $this->userTable,
                $legacyCol,
                $deletedClause
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$providerAccountId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }

        if ($this->legacyCompositeColumns !== null) {
            $sql = sprintf(
                'SELECT * FROM `%s` WHERE `%s` = ? AND `%s` = ?%s LIMIT 1',
                $this->userTable,
                $this->legacyCompositeColumns['provider'],
                $this->legacyCompositeColumns['provider_id'],
                $deletedClause
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$provider, $providerAccountId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    private static function assertIdentifier(string $identifier): string
    {
        $clean = trim($identifier);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $clean) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid SQL identifier: %s', $identifier));
        }

        return $clean;
    }
}
