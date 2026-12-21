<?php

declare(strict_types=1);


use helpers\classes\Blade;
use helpers\Middleware\CSPMiddleware;
use Monolog\Level;
use Monolog\Logger;
use Src\Data\EmailData;
use Src\Exceptions\ForbiddenException;
use Src\LoggerFactory;
use Src\Select;
use Src\SendEmail;

// use RuntimeException;

if (!function_exists('env')) {
    /**
     * Gets the value of an environment variable with optional fallback.
     */
    function env(string $key, mixed $default = null): mixed
    {
        $val = $_ENV[$key] ?? getenv($key);
        if ($val === false || $val === null || $val === '') {
            return $default;
        }

        return match (strtolower((string)$val)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'empty', '(empty)' => '',
            'null', '(null)'   => null,
            default            => $val,
        };
    }
}

if (!function_exists('isTestEnv')) {
    /**
     * True when the consuming application is exercising controller methods
     * directly under PHPUnit (its test bootstrap does define('TESTING_ENV', true)).
     *
     * When true, the response/redirect/view/error helpers capture their payload
     * into the $__testResponse / $__testRedirect / $__testView / $__testError
     * globals and return, instead of writing to the wire and calling exit() —
     * which would otherwise kill the test process mid-assertion.
     *
     * This library's OWN test suite does not define TESTING_ENV (it mocks
     * collaborators with Mockery instead), so this is a no-op there.
     */
    function isTestEnv(): bool
    {
        return defined('TESTING_ENV') && constant('TESTING_ENV') === true;
    }
}

if (!function_exists('normalizeViewData')) {
    /**
     * Recursively normalises view data so that apostrophes and quotation entities
     * (e.g. &#039;, &apos;, &rsquo;, and double-encoded &amp;#039;) are decoded back
     * to authentic UTF-8 characters prior to Blade template rendering.
     *
     * This ensures names like "Jummy's Birthday" render cleanly in HTML, attributes,
     * JavaScript/JSON payloads, Canvas flyers, and OpenGraph meta tags, while
     * preserving full XSS protection via Blade's automatic escaping.
     */
    function normalizeViewData(mixed $data): mixed
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = normalizeViewData($value);
            }
            return $data;
        }

        if (!is_string($data) || $data === '' || !str_contains($data, '&')) {
            return $data;
        }

        // Decode recursively up to 3 times for multi-encoded entities (&amp;amp;#039; -> &amp;#039; -> &#039; -> ')
        $current = $data;
        for ($i = 0; $i < 3; $i++) {
            if (!str_contains($current, '&')) {
                break;
            }
            $replaced = str_replace(
                ['&amp;#039;', '&amp;#39;', '&amp;apos;', '&amp;#x27;', '&amp;#x0027;', '&amp;quot;', '&amp;#034;', '&amp;#34;', '&amp;#x22;'],
                ['&#039;', '&#39;', '&apos;', '&#x27;', '&#x0027;', '&quot;', '&#034;', '&#34;', '&#x22;'],
                $current
            );
            $replaced = str_replace(
                ['&#039;', '&#39;', '&apos;', '&#x27;', '&#x0027;', '&rsquo;', '&#8217;', '&#x2019;', '&lsquo;', '&#8216;', '&#x2018;', '&quot;', '&#034;', '&#34;', '&#x22;'],
                ["'", "'", "'", "'", "'", '’', '’', '’', '‘', '‘', '‘', '"', '"', '"', '"'],
                $replaced
            );
            if ($replaced === $current) {
                break;
            }
            $current = $replaced;
        }

        return $current;
    }
}

if (!function_exists('view2')) {
    /**
     * Renders a view with CSP middleware enabled.
     */
    function view2(string $viewFile, array $data = [])
    {
        viewBuilderWithCSP($viewFile, $data, ['enable' => true]);
    }
}

if (!function_exists('viewBuilderWithCSP')) {
    /**
     * Internal helper for rendering views with CSP options.
     */
    function viewBuilderWithCSP(string $viewFile, array $data = [], array $cspOptions = [])
    {
        try {
            $data = normalizeViewData($data);
            CSPMiddleware::handle($data);
            if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['token'])) {
                $domain = parse_url($_ENV['APP_URL'] ?? '', PHP_URL_HOST) ?: '';
                setcookie('XSRF-TOKEN', $_SESSION['token'], [
                    'expires' => 0,
                    'path' => '/',
                    'domain' => $domain,
                    'secure' => ($_ENV['APP_ENV'] ?? 'local') !== 'local',
                    'httponly' => false,
                    'samesite' => 'Lax'
                ]);
            }
            view($viewFile, $data);
        } catch (\Throwable $e) {
            showError($e);
        }
    }
}

if (!function_exists('view')) {
    /**
     * Renders a BladeOne template.
     * Supports both dot notation (msg.user) and path notation (msg/user).
     */
    function view(string $path, array $data = [])
    {
        $normalizedPath = str_replace(['/', '\\'], '.', $path);
        $data = normalizeViewData($data);
        if (isTestEnv() && in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            $GLOBALS['__testView'] = ['path' => $normalizedPath, 'data' => $data];
            return;
        }
        try {
            $blade = Blade::get();
            echo $blade->run($normalizedPath, $data);
        } catch (\Throwable $e) {
            showError($e);
        }
    }
}

function p($data): void
{
    if ($data === []) {
        echo '<pre>';
        var_export($data);
        echo '</pre>';
    } else {
        echo '<pre>';
        print_r($data);
        echo '</pre>';
    }
}

if (!function_exists('loggedDetection')) {
    function loggedDetection(string $filename, string $receivingEmail): bool
    {
        //TODO send text to the user with the code
        EmailData::defineConstants('admin');
        $getIp = getUserIpAddr();
        $msg = "Hello, <br><br> This is a notification that a <strong>logged -in</strong> has been detected from this file : $filename at this time: " . date('h:i:sa') . "  and with this IP address: $getIp  <br><br>  IT Security Team";

        SendEmail::sendEmail($receivingEmail, 'logged-in', 'LOGGED-IN DETECTION', $msg);

        return true;
    }
}

/**
 * compare two variable or use to verify.
 */
if (!function_exists('compare')) {
    function compare($var1, $var2): bool
    {
        if ($var1 != $var2) {
            return false;
        }

        return true;
    }
}

// GET IP ADDRESS

function getUserIpAddr(): string
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        //ip from share internet
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        //ip pass from proxy
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        $ip = $_SERVER['REMOTE_ADDR'];
    }

    return $ip;
}

/**
 * $month is the terms
 * while the date is the month.
 *
 * @return string[]
 *
 * @psalm-return array{fullDate: string, dateFormat: string}
 */
function addMonthsToDate($months, $date): array
{
    $dt = new \DateTime($date, new \DateTimeZone('Europe/London'));
    $oldDay = $dt->format('d');
    $dt->add(new \DateInterval("P{$months}M"));
    $newDay = $dt->format('d');
    if ($oldDay != $newDay) {
        // Check if the day is changed, if so we skipped to the next month.
        // Substract days to go back to the last day of previous month.
        $dt->sub(new \DateInterval('P' . $newDay . 'D'));
    }
    $newDay3 = $dt->format('Y-m-d');
    $newDay2 = $dt->format(" jS \of F Y"); // 2016-02-29

    //  return $newDay2;
    return ['fullDate' => $newDay2, 'dateFormat' => $newDay3];
}

function cleanSession($x): string|null|int
{
    if ($x) {
        $z = preg_replace(
            pattern: '/[^0-9A-Za-z@.]/',
            replacement: '',
            subject: $x
        );

        return htmlspecialchars(trim($x), ENT_QUOTES, 'UTF-8');
    } else {
        return null;
    }
}

/**
 * Display or log an error, using Monolog for logging.
 *
 * @param \Throwable $th The exception to handle
 * @param Logger $logger Monolog logger instance
 * @param bool $returnResponse If true, return the response instead of echoing it
 *                             ENSURE YOU HAVE THESE ENVIRONMENT VARIABLES SET:
 *                             - LOGGER_NAME: The name of the logger channel (e.g., 'app', 'errors')
 *                             - USER_EMAIL: The email address to send error alerts from
 *                             - MAILER_DSN: The SMTP DSN for sending emails
 *
 * @return string|null JSON response if $returnResponse is true
 *
 * @example - Utility::showError2($e, LoggerFactory::getLogger());
 */
function showError2(\Throwable $th, Logger $logger): ?string
{
    $isLocal = isLocalEnv();

    // Determine HTTP status code
    $statusCode = ($th instanceof \Src\Exceptions\HttpException)
        ? $th->getStatusCode()
        : ((int) $th->getCode() >= 100 && (int) $th->getCode() <= 599 ? (int) $th->getCode() : 500);

    // Set HTTP response code
    if (!headers_sent()) {
        http_response_code($statusCode);
    } else {
        $logger->warning('⚠️ Headers already sent, cannot set HTTP response code: ' . $statusCode);
    }

    // Map status codes or exception types to Monolog log levels
    $logLevel = match (true) {
        $statusCode >= 500 => Level::Critical, // Server errors (500-599)
        $th instanceof \Src\Exceptions\ForbiddenException => Level::Alert, // Security-related
        $th instanceof \Src\Exceptions\InvalidArgumentException => Level::Error, // Input errors
        $th instanceof \Src\Exceptions\NotFoundException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\UnauthorisedException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\HttpException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\TooManyLoginAttemptsException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\TooManyRequestsException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\ValidationException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\CaptchaVerificationException => Level::Warning, // Input errors
        $th instanceof \Src\Exceptions\RecaptchaFailedException => Level::Warning, // Client CAPTCHA challenge failures
        $th instanceof \Src\Exceptions\RecaptchaCheatingException => Level::Alert,
        $th instanceof \Src\Exceptions\RecaptchaBrokenException => Level::Critical,
        default => Level::Error // Default for other exceptions
    };

    // Log the error with context. This must never throw: one of the configured
    // handlers emails Critical-level errors, and if that mail send fails (e.g. bad
    // SMTP creds), an unguarded failure here would replace the real error response
    // with an opaque, uncaught 500.
    try {
        $logger->log($logLevel, '🚨 Application Error', [
            'message' => $th->getMessage(),
            'code' => $statusCode,
            'file' => $th->getFile(),
            'line' => $th->getLine(),
            'trace' => $th->getTraceAsString(),
        ]);
    } catch (\Throwable $loggingError) {
        error_log('Failed to log application error: ' . $loggingError->getMessage());
    }

    // 5. Prepare a nice message for the user or developer
    $errorMessage = match (true) {
        $th instanceof \Src\Exceptions\HttpException => $th->getMessage(),
        $th instanceof \Src\Exceptions\RecaptchaFailedException,
        $th instanceof \Src\Exceptions\CaptchaVerificationException => 'Security verification failed. Please refresh the page and try again.',
        $th instanceof \Src\Exceptions\RecaptchaCheatingException => 'We could not verify this request. Please refresh the page and try again.',
        $th instanceof \Src\Exceptions\RecaptchaBrokenException => 'Security check is temporarily unavailable. Please try again shortly.',
        $isLocal => "Error on line {$th->getLine()} in {$th->getFile()}: {$th->getMessage()}",
        default => 'An unexpected error occurred.',
    };

    // 6. Return or display the JSON/HTML error message
    $isApi = false;
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        $isApi = true;
    } elseif (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        $isApi = true;
    } elseif (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/api/') !== false) {
        $isApi = true;
    } elseif (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        $isApi = true;
    }

    if ($isApi) {
        header('Content-Type: application/json');
        $response = json_encode(['message' => $errorMessage, 'code' => $statusCode, 'status' => 'error'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $response ?: '{"status":"error"}';
    } else {
        // Render the 500 view if it exists, otherwise fallback to plain text
        try {
            $blade = \helpers\classes\Blade::get();
             // Check if a specific error view exists (e.g., errors.401, errors.404)
                $viewName = 'errors.' . $statusCode;
                
                // BladeOne's viewExists() checks if the template file is present
                 try {
                    // Attempt to render the specific status code view (e.g. errors.401)
                    $html = $blade->run($viewName, ['message' => $errorMessage]);
                } catch (\Throwable $e) {
                    // If the specific view doesn't exist, BladeOne throws an exception. Fallback to 500.
                    $html = $blade->run('errors.500', ['message' => $errorMessage]);
                }
                return $html;
        } catch (\Throwable $e) {
            // Fallback if view engine or template fails
             return "<h1>{$statusCode} Server Error</h1><p>" . htmlspecialchars($errorMessage) . "</p>";
        }
    }
}

function showError($th): void
{
    if (isTestEnv() && in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        $GLOBALS['__testError'] = $th;
        return;
    }
    try {
        $logger = LoggerFactory::getLogger();
        $error = showError2($th, $logger);
        if ($error) {
            echo $error;
        }
    } catch (\Throwable $e) {
        error_log("Error in showError: " . $e->getMessage() . " | Original error: " . ($th instanceof \Throwable ? $th->getMessage() : var_export($th, true)));
        if (($_ENV['APP_ENV'] ?? '') === 'local') {
            echo "<pre style='color:red;padding:20px;background:#18181b;'><strong>Application Error:</strong> " . htmlspecialchars($th instanceof \Throwable ? $th->getMessage() : (string)$th) . "\n" . htmlspecialchars($th instanceof \Throwable ? $th->getTraceAsString() : '') . "</pre>";
        }
    }
}
// FUNCTION TO SEND TEXT TO PHONE

function sendText($message, $numbers, $sender): void
{
    $apiKey = urlencode('y9X1o/Ko6M4-MCz6zJfBeGMv9TMOLG54k0c53EfCfo');
    $numbers = [$numbers];
    $sender = urlencode($sender);
    $message = rawurlencode($message);
    $numbers = implode(',', $numbers);
    // Prepare data for POST request
    $data = ['apikey' => $apiKey, 'numbers' => $numbers, 'sender' => $sender, 'message' => $message];
    $ch = curl_init('http://api.txtlocal.com/send/');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $result = curl_exec($ch); // This is the result from the API
    if (PHP_VERSION_ID < 80500) {
        @curl_close($ch);
    }
    echo $result;
}

// ADD COUNTRY CODE

function addCountryCode($mobile, $code): string
{
    $telephone = $mobile;
    $telephone = substr($telephone, 1);
    $telephone = $code . $telephone;

    return $telephone;
}

/**
 * return a bulma panel row.
 */
function changeToJs($variableName, $variable): void
{
    echo "<script> const $variableName = $variable </script>";
}

/**
 * @param mixed $time that is the full date and time e.g 2010-04-28 17:25:43
 *
 * @return string | bool
 */
function humanTiming($time)
{
    try {
        $time = strtotime($time);
        $time = time() - $time; // to get the time since that moment
        $time = ($time < 1) ? 1 : $time;
        $tokens = [
            31536000 => 'year',
            2592000 => 'month',
            604800 => 'week',
            86400 => 'day',
            3600 => 'hour',
            60 => 'minute',
            1 => 'second',
        ];

        foreach ($tokens as $unit => $text) {
            if ($time < $unit) {
                continue;
            }
            $numberOfUnits = floor($time / $unit);

            return $numberOfUnits . ' ' . $text . (($numberOfUnits > 1) ? 's' : '');
        }

        return 'just now'; // Default fallback if time is not within any unit
    } catch (\Throwable $th) {
        return false;
    }
}

function milliSeconds(): string
{
    $microtime = microtime();
    $comps = explode(' ', $microtime);

    // Note: Using a string here to prevent loss of precision
    // in case of "overflow" (PHP converts it to a double)
    return sprintf('%d%03d', $comps[1], $comps[0] * 1000);
}

function msgSuccess(int $code, mixed $msg, mixed $token = null): void
{
    if (isTestEnv() && in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        $GLOBALS['__testResponse'] = [
            'code' => $code,
            'message' => $msg,
            'token' => $token,
            'status' => 'success',
        ];
        return;
    }
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode([
        'message' => $msg,
        'token' => $token,
        'status' => 'success',
    ]);
}
/**
 * only use in the catch block.
 *
 * @param int $code
 * @param mixed $msg
 */
function msgException(int $code, mixed $msg): void
{
    throw new \Src\Exceptions\HttpException((string) $msg, $code);
}

function throwError(int $code, mixed $msg): void
{
    throw new \Exception($msg, $code);
}

/**
 * Summary of checkInput.
 *
 * @param mixed $data
 *
 * @return array|string|null
 */
function checkInput($data)
{
    if ($data !== null) {
        $data = (string)$data;
        $data = trim($data);
        $data = strip_tags($data);
        // Emoji support: also keep Fitzpatrick skin-tone modifiers (U+1F3FB-1F3FF, category Sk),
        // the zero-width joiner (U+200D), variation selector-16 (U+FE0F) and keycap (U+20E3).
        // Without these, tones/ZWJ sequences are stripped and revert to the default emoji.
        $data = preg_replace('/[^\p{L}\p{N}\p{P}\p{Z}\p{So}\p{Sc}+\x{1F3FB}-\x{1F3FF}\x{200D}\x{FE0F}\x{20E3}]/u', '', $data);

        return $data;
    } else {
        msgException(406, 'problem with your entry');
    }
}

function checkInputImage($data)
{
    if ($data !== null) {
        $data = trim($data);
        $data = stripslashes($data);
        $data = strip_tags($data);
        $data = preg_replace('/[^a-zA-Z0-9\-\_\.\s]/', '', $data);

        return $data;
    } else {
        msgException(406, 'image name not well formed');

        return null;
    }
}

function checkInputEmail(string $data): string
{
    if ($data) {
        $data = trim($data);
        $data = stripslashes($data);
        $data = strip_tags($data);
        $data = filter_var($data, FILTER_SANITIZE_EMAIL);
    }

    return $data;
}

// check if it is local env and return true or false
function isLocalEnv(): bool
{
    $env = $_ENV['APP_ENV'] ?? '';

    return in_array($env, ['local', 'development'], true);
}

/**
 * Get the base URL of the application.
 */
function baseUrl(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

    return $scheme . '://' . $_SERVER['HTTP_HOST'];
}

/**
 * Generate a full URL from a relative path.
 */
function url(string $path = ''): string
{
    return rtrim(baseUrl(), '/') . '/' . ltrim($path, '/');
}

/**
 * Generate the full URL to an asset in the /public directory.
 */
function asset(string $path = ''): string
{
    return url('public/' . ltrim($path, '/'));
}

/**
 * Generate a URL from a named route with optional parameters.
 */
function route(string $name, array $params = []): string
{
    $uri = $name;
    foreach ($params as $key => $val) {
        $uri = str_replace("{{$key}}", urlencode($val), $uri);
    }

    return url($uri);
}

if (!function_exists('admin_url')) {
    /**
     * Generate dynamic admin URL using ADMIN_SECRET_PATH environment setting.
     */
    function admin_url(string $path = ''): string
    {
        return \Src\Utility::adminUrl($path);
    }
}

/**
 * Retrieve a value from the old POST data or return default.
 */
function old(string $key, $default = ''): mixed
{
    return $_POST[$key] ?? $default;
}



/**


 * Redirect the user to a given path and stop execution.
 */
function redirect(string $path): void
{
    if (isTestEnv() && in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        $GLOBALS['__testRedirect'] = $path;
        return;
    }
    header('Location: ' . url($path));
    exit;
}

/**
 * destroy all cookies.
 */
function destroyCookie(): void
{
    $env = $_ENV['APP_ENV'] ?? 'production';
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
               (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $secure = !in_array($env, ['local', 'development'], true) && $isHttps;

    foreach ($_COOKIE as $key => $value) {
        $cookieOptions = [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        if (!empty($_ENV['COOKIE_DOMAIN'])) {
            $cookieOptions['domain'] = $_ENV['COOKIE_DOMAIN'];
        }
        setcookie((string) $key, '', $cookieOptions);
        unset($_COOKIE[$key]);
    }
}

/**
 * Return the full URL to an asset in the /public/build directory.
 * If in development, points to the Vite dev server.
 * If not in development, uses the Vite manifest to determine the correct URL.
 * @param string $path The relative path to the asset.
 * @return string The full URL to the asset.
 * @throws RuntimeException If the Vite manifest is not found, or if the given path is not found in the manifest.
 */
if (!function_exists('viteAsset')) {
    /**
     * Resolves Vite assets using the project root.
     */
    function viteAsset(string $path): string
    {
        $isDev = ($_ENV['APP_ENV'] ?? 'local') === 'local';

        if ($isDev) {
            return "http://localhost:5173/$path";
        }

        static $manifest = null;

        if ($manifest === null) {
            $root = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 4);
            $manifestPath = "$root/public/build/manifest.json";
            
            if (!file_exists($manifestPath)) {
                throw new RuntimeException('Vite manifest not found at: ' . $manifestPath);
            }

            $manifestContent = file_get_contents($manifestPath);
            $manifest = json_decode($manifestContent, true);
        }

        if (!isset($manifest[$path])) {
            throw new RuntimeException("Path {$path} not found in Vite manifest.");
        }

        return '/public/build/' . $manifest[$path]['file'];
    }
}

function logger(): Logger
{
    return LoggerFactory::getLogger();
}

/**
 * Send a POST request with Guzzle.
 *
 * @param string $url
 * @param array $formData
 * @param array $options
 *
 * @return array|null
 */
function sendPostRequest(string $url, array $formData, array $options = []): ?array
{
    try {
        static $client = null;

        if ($client === null) {
            $client = new \GuzzleHttp\Client();
        }

        // Merge default options
        $requestOptions = array_merge([
            'form_params' => $formData,
            'timeout' => 5,
        ], $options);

        $response = $client->post($url, $requestOptions);

        $body = $response->getBody()->getContents();
        $data = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Src\Exceptions\RecaptchaException('Invalid JSON: ' . json_last_error_msg());
        }

        return $data;
    } catch (\Exception $e) {
        throw $e;
    }
}

function checkEmailExist($email): array|int|string
{
    $query = Select::formAndMatchQuery(
        selection: 'SELECT_COUNT_ONE',
        table: $_ENV['DB_TABLE_LOGIN'],
        identifier1: 'email'
    );
    $result = Select::selectFn2(query: $query, bind: [$email]);

    return $result ? $result[0] : 0;
}

/**
/**
 * Hashes a given password using modern standards (Argon2id with defensive fallback).
 * 
 * @param string $password The password to hash
 * @param array|int $options The hashing options or legacy cost
 * 
 * @return string The hashed password
 */
function hashPassword($password, $options = 12)
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;

    if (is_int($options)) {
        $hashOptions = ($algo === PASSWORD_DEFAULT) ? ['cost' => $options] : [];
    } else {
        $hashOptions = is_array($options) ? $options : [];
    }

    return password_hash($password, $algo, $hashOptions);
}

// unset post data 
function unsetPostData($data, $keysToRemove)
{

    if ($keysToRemove) {
        foreach ($data as $key => $value) {
            // Remove key if it matches
            if (in_array($key, $keysToRemove, true)) {
                unset($data[$key]);
                continue;
            }

            // If value is an array, recurse
            if (is_array($value)) {
                $data[$key] = unsetPostData($value, $keysToRemove);
            }
        }
        return $data;
    } else {
        return $data;
    }
}

/**
 * Recursively hashes all passwords in an array using the given hash function.
 * 
 * This function will hash any string value that has a key of 'password'.
 * It will also recurse into any sub-arrays that may contain passwords.
 * 
 * @param array $data The array to hash passwords in
 * @return array The array with hashed passwords
 */
function hashPasswordsInArray(array $data): array
{
    foreach ($data as $key => $value) {
        // If the key matches and the value is a string, hash it
        if (in_array($key, ['password'], true) && is_string($value)) {
            $data[$key] = \hashPassword($value); // Replace with your actual hash function
            continue;
        }

        // If value is an array, recurse
        if (is_array($value)) {
            $data[$key] = hashPasswordsInArray($value);
        }
    }

    return $data;
}

/**
 * Prevents abuse by limiting the rate at which a user can react to
 * certain stimuli. If the user reacts too quickly, an exception is thrown.
 *
 * This function should be used in conjunction with a try-catch block to
 * handle the exception that is thrown when abuse is detected.
 *
 * @throws ForbiddenException If the user is reacting too quickly.
 */
function preventAbuseTogglin()
{
    $lastReactionTime = $_SESSION['last_reaction_time'] ?? 0;
    if (time() - $lastReactionTime < 2) {
        throw new ForbiddenException('You are reacting too quickly. Please slow down.');
    }
    $_SESSION['last_reaction_time'] = time();
}

/**
 * Standardized JSON API success response.
 *
 * @param mixed $data
 * @param string|null $message
 * @param int $statusCode
 * @param array<string, string> $headers
 */
function apiSuccess(mixed $data = null, ?string $message = null, int $statusCode = 200, array $headers = []): void
{
    \Src\ApiResponse::success($data, $message, $statusCode, $headers);
}

/**
 * Standardized JSON API error response.
 *
 * @param string|array<string, mixed> $error
 * @param int $statusCode
 * @param string|null $code
 * @param mixed $data
 * @param array<string, string> $headers
 */
function apiError(string|array $error, int $statusCode = 400, ?string $code = null, mixed $data = null, array $headers = []): void
{
    \Src\ApiResponse::error($error, $statusCode, $code, $data, $headers);
}

// set id for any application
/**
 * Summary of setId
 * @param array $postData that is the $_POST or $_GET data
 * @param string $name  the name of the field to get the name from
 * @param string $table  the table to check for the id
 * @throws Exception
 * @return array{0: mixed}
 */
function setId(array $postData, string $name, string $table): array
    {

        $sanitiseName = ($postData["$name"]) ? checkInput($postData["$name"]) : throw new Exception("Provide Info");

        $idName = preg_replace('/[^A-Za-z ]/', '', $sanitiseName);
        $id = random_int(1000, 900000);
        $id .= strtoupper($idName);

        //check if the reference number exist
        $query = Select::formAndMatchQuery(selection: 'SELECT_COUNT_ONE', table: $table, identifier1: 'id');
        $idCheck = Select::selectFn2($query, [$id]);
        if ($idCheck >= 1) {
            $id = (random_int(100, 999999));
            $id .= strtoupper($idName);
        }
        $postData['id'] = $id;
        return $postData;
    }

    /**
 * Set a unique ID for any application.
 *
 * @param array  $postData The $_POST or $_GET data.
 * @param string $name     The name of the field to get the name from.
 * @param string $table    The table to check for the id.
 * @param int    $digits   Number of random digits to prepend (default 6).
 * @throws Exception
 * @return array{0: mixed}
 */
function setId2(array $postData, string $name, string $table, int $digits = 6): array
{
    // Validate and sanitise the incoming name
    if (empty($postData[$name])) {
        throw new Exception("Provide Info");
    }

    $sanitisedName = strtoupper(checkInput($postData[$name]));

    // Guard against invalid digit counts
    if ($digits < 1) {
        throw new Exception("Number of digits must be at least 1");
    }

    // Dynamically determine the random range from the digit count
    $min = (int) pow(10, $digits - 1);   // e.g. 6 digits → 100000
    $max = (int) pow(10, $digits) - 1;   // e.g. 6 digits → 999999

    // Keep generating until we find one that doesn't already exist
    do {
        $id = random_int($min, $max) . $sanitisedName;

        // Check if the reference number already exists
        // Adjust this query to match your Select class API
        $query = Select::formAndMatchQuery(selection: 'SELECT_COUNT_ONE', table: $table, identifier1: 'id');
        $idCheck = Select::selectFn2($query, [$id]);

        $exists = !empty($idCheck);
    } while ($exists);

    return [$id];
}

if (!function_exists('response_json')) {
    /**
     * Return a JSON response with status code and headers.
     *
     * @param mixed $data
     * @param int $statusCode
     * @param array<string, string> $headers
     * @return string
     */
    function response_json(mixed $data, int $statusCode = 200, array $headers = []): string
    {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            foreach ($headers as $key => $val) {
                header($key . ': ' . $val);
            }
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        echo $json ?: '{}';
        return $json ?: '{}';
    }
}

if (!function_exists('__')) {
    /**
     * Global I18n translation helper.
     *
     * @param string $key Dotted translation key (e.g. 'nav.home', 'auth.submit')
     * @param string|null $fallback Fallback string if key not found
     * @param array<string, string|int|float> $replace Replacement pairs
     * @return string
     */
    function __(string $key, ?string $fallback = null, array $replace = []): string
    {
        return \Src\I18n::trans($key, $replace, $fallback);
    }
}

if (!function_exists('trans')) {
    /**
     * Global I18n translation alias.
     *
     * @param string $key Dotted translation key
     * @param array<string, string|int|float> $replace Replacement pairs
     * @param string|null $fallback Fallback string
     * @return string
     */
    function trans(string $key, array $replace = [], ?string $fallback = null): string
    {
        return \Src\I18n::trans($key, $replace, $fallback);
    }
}

if (!function_exists('renderBiometricPasskeyPrompt')) {
    /**
     * Renders the Universal Biometric Passkey Activation Prompt for authenticated users
     * who have not yet activated a biometric passkey on their account/device.
     */
    function renderBiometricPasskeyPrompt(?string $nonce = null): string
    {
        try {
            return \Src\functionality\WebAuthnFunctionality::renderActivationPrompt($nonce);
        } catch (\Throwable) {
            return '';
        }
    }
}




