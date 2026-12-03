<?php

declare(strict_types=1);

namespace Src\functionality;
// src directory  
use Src\{
    CheckToken,
    Exceptions\NotFoundException,
    Exceptions\UnauthorisedException,
    JwtHandler,
    Limiter,
    LoginUtility as CheckSanitise,
    ToSendEmail,
    Update,
    Utility
};
use Src\functionality\middleware\AuthGateMiddleware;
use Src\functionality\middleware\GetRequestData;

/**
 * Handles secure password change flow via token-based recovery.
 *
 * Usage:
 * PasswordResetFunctionality::processRequest($viewPath);
 */
class PasswordResetFunctionality
{
    /**
     * Validate reset eligibility (e.g. session token present).
     *
     * @param string $viewPath
     * @param string $identifySession
     *
     * @throws UnauthorisedException
     */
    public static function show(string $viewPath, string $identifySession = 'token'): void
    {
        if (
            !isset($_SESSION['auth']['identifyCust'])
            || ($_SESSION['auth']['codeVerified'] ?? false) !== true
            || ($_SESSION['auth']['codeVerified_purpose'] ?? '') !== 'password_reset'
            || !isset($_SESSION['auth']['codeVerified_ts'])
            || !is_numeric($_SESSION['auth']['codeVerified_ts'])
        ) {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
            return;
        }

        if ((time() - (int) $_SESSION['auth']['codeVerified_ts']) > 900) {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
            return;
        }

        $value = $_SESSION['auth']['identifyCust'];
        if ($value !== null) {
            AuthGateMiddleware::enforce('auth.identifyCust', $value);
        } else {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
            return;
        }
        view2($viewPath);
    }

    /**
     * Handles a password change request using session-based email and token authentication.
     *
     * This function is triggered via JavaScript when the user submits the password change form.
     * It validates the input, verifies the token, updates the password, and sends a confirmation email.
     *
     * 🔐 Password Change Flow:
     * 1. Decode and sanitize incoming POST data (`password`, `confirm_password`).
     * 2. Verify token integrity using `CheckToken`.
     * 3. Decode user identity from JWT (`auth_forgot`).
     * 4. Enforce rate limiting based on the user's email.
     * 5. Hash the new password securely using bcrypt.
     * 6. Update the password in the login table.
     * 7. Send a confirmation email using the provided view template.
     * 8. Clear rate limits, destroy session and cookies, and respond with success.
     *
     * ⚙️ Required Environment Variables (set in `.env`):
     * - `DB_TABLE_LOGIN` — Name of the database table used for storing login credentials.
     * - `PATH_TO_PASSWORD_CHANGE_NOTIFICATION` — Path to the view file used for rendering the password change confirmation message.
     *
     * 🧠 Developer Notes:
     * - JavaScript must be used to handle the form submission and trigger this function.
     * - JWT must be issued and stored in session under `auth_forgot` before this function is called.
     * - This function clears `$_SESSION['token']` and destroys the session and cookies after execution.
     *
     * @throws NotFoundException if user data is missing or invalid
     * @return bool
     */
    public static function process(): bool
    {

        try {
            $input = GetRequestData::getRequestData();
        if (!$input) {
            throw new NotFoundException('There was no post data');
        }

        // Enforce completed & fresh password_reset 2FA verification before allowing password reset
        if (
            ($_SESSION['auth']['codeVerified'] ?? false) !== true
            || ($_SESSION['auth']['codeVerified_purpose'] ?? '') !== 'password_reset'
            || !isset($_SESSION['auth']['codeVerified_ts'])
            || !is_numeric($_SESSION['auth']['codeVerified_ts'])
            || (time() - (int) $_SESSION['auth']['codeVerified_ts']) > 900
        ) {
            throw new UnauthorisedException('Verification code required or expired. Please restart password recovery.');
        }

        // Extract and sanitise incoming password field
        $cleanData = CheckSanitise::getSanitisedInputData($input, [
            'data' => ['password', 'confirm_password'],
            'min'  => [8, 8],
            'max'  => [30, 30],
        ]);


        // get the users information using jwt decode
        $user = JwtHandler::jwtDecodeData('auth_forgot');

        /** @var object{data?: object{email?: string, id?: int}, email?: string, id?: int} $user */

        $userEmail = $user->data->email ?? $user->email ?? null;
        
        if (!$userEmail) {
            throw new NotFoundException('We cannot locate the information');
        }

        // Enforce email binding between verified OTP challenge and auth_forgot JWT
        $verifiedEmail = strtolower(trim((string) ($_SESSION['auth']['codeVerified_email'] ?? '')));
        $tokenEmail = strtolower(trim((string) $userEmail));
        if ($verifiedEmail === '' || !hash_equals($verifiedEmail, $tokenEmail)) {
            throw new UnauthorisedException('Verification challenge does not match this account. Please restart password recovery.');
        }
        
        Limiter::limit((string)$userEmail);

        // Step 6: Hash new password
        $hashedPassword = \hashPassword($cleanData['password']);

        // Update password
        $update = new Update($_ENV['DB_TABLE_LOGIN']);
        $update->updateTable('password', $hashedPassword, 'email', $userEmail);

        // Revoke all existing sessions by incrementing token_version
        $userId = $user->data->id ?? $user->id ?? null;
        if ($userId) {
            try {
                $db = \Src\Db::connect2();
                if ($db) {
                    $loginTable = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($_ENV['DB_TABLE_LOGIN'] ?? 'users')) ?: 'users';
                    $sql = sprintf('UPDATE `%s` SET token_version = token_version + 1 WHERE id = ?', $loginTable);
                    $stmt = $db->prepare($sql);
                    $stmt->execute([$userId]);
                }
            } catch (\PDOException $e) {
                // Silently fail if token_version column hasn't been migrated yet
            }
        }

        $pathToPwdChangeNotification = $_ENV['PATH_TO_PASSWORD_CHANGE_NOTIFICATION'] ?? '';

        // Attempt confirmation email — fail gracefully if SMTP is misconfigured
        if ($pathToPwdChangeNotification) {
            try {
                $emailData = ToSendEmail::genEmailArray(
                    viewPath: $pathToPwdChangeNotification,
                    data: ['email' => $userEmail],
                    subject: 'PASSWORD CHANGE'
                );
                ToSendEmail::sendEmailGeneral($emailData, 'member');
            } catch (\Throwable $mailErr) {
                // Log the SMTP failure but do NOT block the password change from succeeding
                error_log('[PasswordReset] Confirmation email failed: ' . $mailErr->getMessage());
            }
        }

        // Prevent brute-force abuse by clearing rate limits
        Limiter::$argLimiter?->reset();
        Limiter::$ipLimiter?->reset();

        unset($_SESSION['token']);

        // DESTROY SESSION
        session_destroy();
        // DESTROY COOKIES
        \destroyCookie();

        Utility::msgSuccess(200, 'Password was successfully changed');
        return true;
        } catch (\Throwable $th) {
            Utility::showError($th);
            return false;
        }
        
    }
}
