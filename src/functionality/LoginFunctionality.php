<?php

declare(strict_types=1);

namespace Src\functionality;


use InvalidArgumentException;
use Src\Exceptions\NotFoundException;
use Src\functionality\middleware\GetRequestData;
use Src\{CorsHandler, JwtHandler, Limiter, Recaptcha, Utility};
use Src\functionality\middleware\Validator;

/**
 * Handles user login functionality within the application.
 *
 * Notes:
 * - Supports both session-based and JWT-based authentication flows.
 * - Applies rate limiting and CAPTCHA validation.
 * - Designed for integration into a reusable authentication library.
 */
class LoginFunctionality
{
    public static function show(string $viewPath): void
    {
        // Optional: trigger view layer response (depends on app structure)
        $_SESSION['auth']['showLogin'] = true; // Example session flag for view logic meant for forgot password flow
        view2($viewPath);
    }

    /**
     * Authenticates a login request and returns either a JWT or session-based response.
     *
     * This function is triggered via JavaScript when the login form is submitted.
     * It performs input sanitization, CAPTCHA verification, rate limiting, and credential authentication.
     *
     * 🔐 Authentication Flow:
     * 1. Sanitize input and extract user identifier (e.g., email or username).
     * 2. Apply CORS headers and verify CAPTCHA using the provided action label.
     * 3. Enforce rate limiting based on the identifier to prevent brute-force attempts.
     * 4. Authenticate credentials using JwtHandler.
     * 5. Respond with a JWT (if $issueJwt is true) or session-based login.
     *
     * ⚙️ Required Environment Variables (set in `.env`):
     * - `COOKIE_TOKEN_LOGIN` — Name of the cookie used to store the token.
     * - `JWT_KEY_PUBLIC` — Public key for validating JWTs.
     * - `JWT_KEY_PRIVATE` — Private key for signing JWTs.
     * - `CAPTCHA_KEY` — Secret key for reCAPTCHA verification.
     * - `DB_TABLE_LOGIN` — Name of the login table in your database.
     * - `COOKIE_TOKEN_LOGIN` — Name of the cookie to store the JWT (e.g. `auth_token`, `login_token`)
     * - `COOKIE_EXPIRE` — Expiry time for the cookie in seconds
     * - `APP_ENV` — Used to determine cookie strictness (`local`, `development`, `production`)
     * - `APP_URL` — Used to extract domain for cookie scope
     * - `PATH_TO_SENT_CODE_NOTIFICATION` — Path to the email view template for sending 2FA code
     * - `SUSPICIOUS_ALERT` — Optional flag for triggering alerts on suspicious login attempts
     *
     * 🍪 Cookie Behavior:
     * - Cookie is only set if `rememberMe` is present in the POST payload.
     * - Cookie is `secure` and `httponly` in production environments with HTTPS.
     *
     *
     * 🗂️ Required Database Setup:
     * - Create an `audit_logs` table to track login attempts and authentication events.
     *
     * 🧠 Developer Notes:
     * - Password is removed from the returned user payload for safety.
     * Ensure to set role in your DB table for role-based access control (e.g. `users` table).
     * - Audit logs include IP and user agent for traceability.
     * - Session variables `auth.2FA_token_ts` and `auth.identifyCust` are set for downstream verification.
     *
     * @param bool $isCaptcha whether to enforce CAPTCHA verification
     * @param bool $issueJwt whether to issue a JWT token upon successful login
     * @param string $returnType response type ('json' or array)
     * @param bool $isCaptchaV3 whether to use reCAPTCHA v3 verification
     * @param string $captchaAction action label used for CAPTCHA verification
     * @param string $role default role to verify/assign
     *
     * @throws NotFoundException if the login payload is missing or malformed.
     */
    public static function login(bool $isCaptcha = false, bool $issueJwt = true, string $returnType = 'json', bool $isCaptchaV3 = false, string $captchaAction = 'LOGIN', string $role = 'users')
    {
        try {
            \Src\LoginUtility::checkIpBan(\Src\Utility::getUserIpAddr());
            $input = GetRequestData::getRequestData();
            if (!$input) {
                throw new NotFoundException('There was no post data');
            }


            if (empty($input['email']) && empty($input['username'])) {
                throw new InvalidArgumentException('Email or username is required');
            }

            // Allow flexibility between 'email' and 'username' login styles
            $email = Utility::cleanSession($input['email']) ?? Utility::cleanSession($input['username']) ?? '';



            CorsHandler::setHeaders();
            // this is reCAPTCHA v3
            if ($isCaptchaV3) {
                Recaptcha::verifyCaptchaEnterprise($input, $captchaAction);
                unset($input['action'], $input['token']);
            } elseif ($isCaptcha) {
                // this is reCAPTCHA v2
                Recaptcha::verifyCaptcha($input);
            }
            Limiter::limit($email);

            // Authenticate user, send code and generate JWT tokens if requested

            Validator::requireKeys($input, ['email', 'password']);
            // add role to the authentication process
            $input['role'] = $role;
            if (isset($_SESSION['auth']) && is_array($_SESSION['auth'])) {
                unset(
                    $_SESSION['auth']['codeVerified'],
                    $_SESSION['auth']['codeVerified_ts'],
                    $_SESSION['auth']['codeVerified_email'],
                    $_SESSION['auth']['codeVerified_purpose']
                );
            }
            $userD = JwtHandler::authenticate($input, $role);
            $_SESSION['auth']['purpose'] = 'login_2fa';
            

            if (!is_array($userD) || (!isset($userD['token']) && !isset($userD['status'])) || !isset($userD['userId'])) {
                throw new \UnexpectedValueException('Malformed authentication result');
            }

            // The token is not returned if pending 2FA.
            $token = $userD['token'] ?? null;
            $userId = $userD['userId'];

            // Prevent brute-force abuse by clearing rate limits
            Limiter::$argLimiter?->reset();
            Limiter::$ipLimiter?->reset();

            // Clear CSRF token and regenerate session ID
            unset($_SESSION['token']);
            session_regenerate_id(true);

            $msg = 'Verification code sent to your email successfully';

            // Handle response format
            if ($returnType === 'json') {
                Utility::msgSuccess(200, $msg, "xxxx");
            } else {
                return ['message' => $msg, 'code' => "xxxx", 'id' => $userId];
            }
        } catch (\Throwable $th) {
            // Allow calling code to handle specific failure scenarios
            if ($returnType === 'json') {
                Utility::showError($th); // only output here
            } else {
                throw $th; // let the caller handle it
            }
        }
    }
}
