<?php

declare(strict_types=1);

namespace Src\functionality;

use Src\Exceptions\NotFoundException;
use Src\functionality\middleware\GetRequestData;
use Src\functionality\middleware\AuthGateMiddleware;
use Src\{Limiter, LoginUtility as CheckSanitise, Token, CorsHandler, JwtHandler, Recaptcha};


/**
 * PasswordRecoveryService.
 *
 * Handles secure forgot-password flow with sanitisation,
 * CAPTCHA verification, rate limiting, and token issuance.
 *
 * Usage:
 * show function is used to display the forgot-password page
 * the forgot link must have an $_get['verify'] parameter like this  <a href="/appTestForgot?verify=1"> Forgot password? Please click this link</a>
 *  $verify = $_GET['verify'] ?? null;
 * PasswordRecoveryService::show(['verify' => 1]);

 * $service->processRecovery();
 */
class PasswordRecoveryService
{
    public static function show(string $viewPath): void
    {
        if (isset($_SESSION['auth']) && is_array($_SESSION['auth'])) {
            unset(
                $_SESSION['auth']['2FA_token_ts'],
                $_SESSION['auth']['identifyCust'],
                $_SESSION['auth']['pendingUser'],
                $_SESSION['auth']['codeVerified'],
                $_SESSION['auth']['codeVerified_ts'],
                $_SESSION['auth']['codeVerified_email'],
                $_SESSION['auth']['codeVerified_purpose']
            );
        }
        $_SESSION['auth']['purpose'] = 'password_reset';
        $value = AuthGateMiddleware::getSessionValue('auth.showLogin');
        if ($value !== null) {

            AuthGateMiddleware::enforce('auth.showLogin', $value);
        } else {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
        }


        view2($viewPath);
    }


    /**
     * Handles a forgot-password recovery request and initiates token-based authentication.
     *
     * This function is triggered via JavaScript when the recovery form is submitted.
     * It applies security controls, validates input, locates the user, and issues a recovery token.
     *
     * 🔄 Recovery Flow:
     * 1. Apply CORS headers for cross-origin access.
     * 2. Verify CAPTCHA to prevent automated abuse.
     * 3. Enforce rate limiting based on the user's email.
     * 4. Validate and sanitize input fields.
     * 5. Locate the user record in the database.
     * 6. Generate a JWT token and optionally send a recovery email.
     * 7. Finalize recovery by setting session variables and issuing token.
     *
     * ⚙️ Required Environment Variables (set in `.env`):
     * - `DB_TABLE_CODE_MGT` — Name of the database table used for managing recovery codes.
     *
     * 📁 Required View Configuration:
     * - `$pathToSentCodeNotification` — Path to the view file used for rendering the recovery token message.
     *
     * 🧠 Developer Notes:
     * - JavaScript must be used to handle the form submission and trigger this function.
     * - Recovery email sets `$_SESSION['auth']['2FA_token_ts']` and `$_SESSION['auth']['identifyCust']`.
     *
     * @param string $pathToSentCodeNotification path to the view file for token notification
     * @param bool $issueJwt whether to issue a JWT token during recovery
     * @param bool $isCaptcha whether to enforce CAPTCHA verification
     * @param bool $isCaptchaV3 whether to use reCAPTCHA v3 verification
     * @param string $captchaAction action label used for CAPTCHA verification
     *
     * @throws NotFoundException if input is missing or user cannot be found
     */
    public static function process(bool $issueJwt = true, bool $isCaptcha = false, bool $isCaptchaV3 = false, string $captchaAction = 'FORGOT')
    {
        try {
            CorsHandler::setHeaders();               // Apply CORS headers for API access
            $input = GetRequestData::getRequestData(); // Get POST data from the request
            if (!$input) {
                throw new NotFoundException('There was no post data');
            }

            // this is reCAPTCHA v3
            if ($isCaptchaV3) {
                Recaptcha::verifyCaptchaEnterprise($input, $captchaAction);
                unset($input['action'], $input['token']);
            } elseif ($isCaptcha) {
                // this is reCAPTCHA v2
                Recaptcha::verifyCaptcha($input);
            }
            // A missing/non-string email used to reach Limiter::limit(null) and surface as a
            // TypeError (HTTP 500). Reject it as a normal 400 instead.
            if (!isset($input['email']) || !is_string($input['email']) || trim($input['email']) === '') {
                throw new \Src\Exceptions\BadRequestException('Please enter your email address');
            }
            Limiter::limit($input['email']);         // Rate limit by email address

            if (empty($input)) {
                throw new NotFoundException('Missing recovery input');
            }
            $token = $input['token'] ?? '';

            // Apply field-level sanitisation constraints
            $sanitised = CheckSanitise::getSanitisedInputData($input, [
                'data' => ['email'],
                'min'  => [5],
                'max'  => [50],
            ]);


            // Attempt to locate user record
            $user = CheckSanitise::useEmailToFindData($sanitised);

            if (empty($user)) {
                throw new NotFoundException('User not found');
            }

            // Clear any prior 2FA / pending login / reset verification flags so another user's codeVerified or pendingUser cannot carry over
            if (isset($_SESSION['auth']) && is_array($_SESSION['auth'])) {
                unset(
                    $_SESSION['auth']['pendingUser'],
                    $_SESSION['auth']['codeVerified'],
                    $_SESSION['auth']['codeVerified_ts'],
                    $_SESSION['auth']['codeVerified_email'],
                    $_SESSION['auth']['codeVerified_purpose']
                );
            }

            // create a JWT token (short-lived 15-minute TTL for password recovery)
            $token = JwtHandler::jwtEncodeDataAndSetCookies($user, 'auth_forgot', 900);

            // Issue and optionally send recovery token via email and sets sessions $_SESSION['auth']['2FA_token_ts'] and $_SESSION['auth']['identifyCust']
            $pathToSentCodeNotification = $_ENV['PATH_TO_SENT_CODE_NOTIFICATION'];
            Token::generateSendTokenEmail($user, $pathToSentCodeNotification);
            $_SESSION['auth']['purpose'] = 'password_reset';

            self::finaliseRecovery($token, $issueJwt);
            return true;
        } catch (\Throwable $error) {
            \Src\Utility::showError($error);
        }
    }

    /**
     * Finalise recovery flow after token delivery.
     * Handles session security and user messaging.
     */
    private static function finaliseRecovery(string $token, bool $issueJwt = true): void
    {
        Limiter::$argLimiter?->reset();              // Reset argument-based rate limiter
        Limiter::$ipLimiter?->reset();               // Reset IP-level rate limiter

        // After successful login unset the CSRF token to prevent reuse
        unset($_SESSION['token']);
        session_regenerate_id(true);                // Prevent session fixation attack

        // Never expose the auth_forgot JWT in the response body; it is managed strictly via HttpOnly cookie.
        \Src\Utility::msgSuccess(200, 'Recovery token sent to your email successfully');
    }
}
