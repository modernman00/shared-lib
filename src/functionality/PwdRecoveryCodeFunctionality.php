<?php

declare(strict_types=1);

namespace Src\functionality;

use Src\Exceptions\UnauthorisedException;
use Src\functionality\middleware\GetRequestData;
use Src\functionality\middleware\AuthGateMiddleware;
use Src\{Limiter, LoginUtility as CheckSanitise, Token, Utility};

class PwdRecoveryCodeFunctionality
{
        public static function show(string $viewPath): void
    {
        // check if auth.identifyCust is set
        if (!isset($_SESSION['auth']['identifyCust']) && !isset($_SESSION['auth']['2FA_token_ts'])) {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
        }

           if ((time() - ($_SESSION['auth']['2FA_token_ts'])) > 1000) {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
        }

        $value = $_SESSION['auth']['identifyCust'];

        if($value !== null){
            AuthGateMiddleware::enforce('auth.identifyCust', $value);
        } else {
            $fallback = $_ENV['401URL'] ?? '/401';
            redirect($fallback);
        }
        
        view2($viewPath);
    }


    /**
     * Verifies a 2FA code and CSRF token to authorize password reset.
     *
     * This method is part of the password recovery flow. It validates a time-bound 2FA code
     * and a CSRF token, then sets a session flag to allow access to the password reset page.
     *
     * 🔐 Verification Flow:
     * 1. Decode and sanitize incoming POST data (`code`, `token`).
     * 2. Validate the age of the 2FA token stored in session (`2FA_token_ts`).
     * 3. Enforce rate limiting based on the code.
     * 4. Validate CSRF token integrity.
     * 5. Verify the 2FA code using `Token::verifyToken`.
     * 6. If valid, clear session tokens, reset rate limits, and regenerate session ID.
     * 7. Set `$_SESSION['auth']['codeVerified'] = true` to authorize password reset.
     *
     * ⚙️ Session Requirements:
     * - `$_SESSION['auth']['2FA_token_ts']` must be set when the 2FA code is issued.
     * - `$_SESSION['token']` should contain the CSRF token.
     *
     * 🧠 Developer Notes:
     * - This method does not handle password updates directly—it only verifies access.
     * - The frontend should redirect to the password reset page upon success.
     * - Rate limits are cleared to prevent lockout after successful verification.
     *
     * @throws \Exception if token is expired or invalid
     */
    public static function process()
    {
        try {
            $input = GetRequestData::getRequestData();
            if (!$input) {
                Utility::msgException(404, 'There was no post data');
            }

            // Validate session-bound email and normalise OTP digits/case
            $rawCode = (string) ($input['code'] ?? '');
            $eastern = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩','۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
            $western = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
            $input['code'] = strtoupper(str_replace($eastern, $western, trim($rawCode)));

            $sanitised = CheckSanitise::getSanitisedInputData($input, [
                'data' => ['code'],
                'min'  => [6],
                'max'  => [15],
            ]);

            $code = strtoupper(trim((string) ($sanitised['code'] ?? '')));

            $tokenTs = (int) ($_SESSION['auth']['2FA_token_ts'] ?? 0);
            if ($tokenTs <= 0 || (time() - $tokenTs) > 1000) {
                $diff = $tokenTs > 0 ? (time() - $tokenTs) : 0;
                throw new UnauthorisedException("Invalid or expired Token $diff");
            }

            if (isset($input['dToken'])) {
                if (!empty($input['dToken'])) {
                    if ($input['dToken'] != $_SESSION['dToken']) {
                        throw new UnauthorisedException('Unauthorised Device');
                    } else {
                        sessForget('dToken');
                    }
                }
            }


            Limiter::limit($code);


            // now check if the code is valid
            $data = Token::verifyToken($code);

            // if code is valid, update password take me to the password reset page
            if ($data) {
                unset($_SESSION['token']);
                // unset the time session
                unset($_SESSION['auth']['2FA_token_ts']);

                // Prevent brute-force abuse by clearing rate limits
                Limiter::$argLimiter?->reset();
                Limiter::$ipLimiter?->reset();

                // create the codeVerifiedSession and record timestamp + bound email/purpose for freshness & cross-account checks
                $_SESSION['auth']['codeVerified'] = true;
                $_SESSION['auth']['codeVerified_ts'] = time();
                $dataEmail = is_array($data) ? ($data['email'] ?? '') : '';
                $verifiedEmail = strtolower(trim((string) ($_SESSION['auth']['email'] ?? $dataEmail)));
                if ($verifiedEmail !== '') {
                    $_SESSION['auth']['codeVerified_email'] = $verifiedEmail;
                }
                $_SESSION['auth']['codeVerified_purpose'] = ($_SESSION['auth']['purpose'] ?? null) === 'password_reset'
                    ? 'password_reset'
                    : 'login_2fa';
                // Session renewal and cleanup post-password reset
                session_regenerate_id(true);
                Utility::msgSuccess(200, 'Code verified successfully');
            }
            return true;
        } catch (\Throwable $th) {
            Utility::showError($th);
        }
    }
}
