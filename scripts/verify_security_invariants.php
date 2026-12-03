<?php

declare(strict_types=1);

/**
 * Portfolio Security & Deployment Invariants Scanner (SEC-01 .. SEC-08)
 *
 * Complements verify_engineering_must_haves.php by catching semantic, templating,
 * auth state-machine, and PWA deployment bugs that regex form/SQL checks miss:
 *   SEC-01  Empty BladeOne @csrf directive (must use @include('csrf') or $_SESSION['token'])
 *   SEC-02  Same-origin mutating fetch() in Blade templates without CSRF header/token
 *   SEC-03  Fail-open APP_ENV defaults & unguarded /api/test/ routes
 *   SEC-04  Unsafe image/* MIME wildcards (SVG XSS) & missing trailing separator in realpath() check
 *   SEC-05  Partial-2FA super_admin auth bypasses & unguarded RouteDispatch 2FA hydration
 *   SEC-06  Raw exception message leakage in Cron controllers & unbounded php://input in Telemetry
 *   SEC-07  Zero-symlink invariant (repo-wide in full mode; critical paths in incremental mode)
 *   SEC-08  Root vs. public/ PWA parity (sw.js, manifest.json, and manifest local icon files)
 *
 * Usage:
 *   php scripts/verify_security_invariants.php [--root=/path/to/app]
 *   php scripts/verify_security_invariants.php [--root=/path/to/app] --files <file1> <file2> ...
 */

final class SecurityInvariantScanner
{
    private string $rootDir;
    private bool $incrementalMode = false;
    private bool $skipFsChecks = false;

    /** @var list<string> */
    private array $explicitFiles = [];

    /** @var list<array{severity: string, rule: string, file: string, line: int, message: string, remediation: string}> */
    private array $violations = [];

    /**
     * @param list<string> $argv
     */
    public static function fromArgv(array $argv): self
    {
        $scanner = new self(dirname(__DIR__));
        $collectingFiles = false;

        foreach (array_slice($argv, 1) as $arg) {
            if ($arg === '--files') {
                $scanner->incrementalMode = true;
                $collectingFiles = true;
                continue;
            }
            if ($arg === '--skip-fs') {
                $scanner->skipFsChecks = true;
                continue;
            }
            if (str_starts_with($arg, '--root=')) {
                $candidate = substr($arg, 7);
                $resolved = realpath($candidate);
                $scanner->rootDir = $resolved !== false ? $resolved : rtrim($candidate, '/\\');
                continue;
            }
            if ($collectingFiles && $arg !== '') {
                $scanner->explicitFiles[] = $arg;
            }
        }

        $scanner->rootDir = rtrim($scanner->rootDir, '/\\');
        return $scanner;
    }

    public function __construct(string $rootDir)
    {
        $resolved = realpath($rootDir);
        $this->rootDir = rtrim($resolved !== false ? $resolved : $rootDir, '/\\');
    }

    public function run(): int
    {
        echo "=================================================================\n";
        echo "🔐 SOVEREIGN SECURITY & DEPLOYMENT INVARIANTS SCANNER (SEC-01..08)\n";

        if ($this->incrementalMode) {
            $files = $this->resolveExplicitFiles();
            echo "Scanning " . count($files) . " modified file(s) (incremental mode)\n";
            echo "=================================================================\n\n";
            foreach ($files as $filePath) {
                $this->scanFile($filePath);
            }
            $this->scanSymlinksIncremental($files);
            if ($this->touchesPwaFiles($files)) {
                $this->scanPwaParity();
            }
        } else {
            echo "Scanning Directory: {$this->rootDir}\n";
            echo "=================================================================\n\n";
            foreach ($this->collectRepoFiles() as $filePath) {
                $this->scanFile($filePath);
            }
            $this->scanSymlinksFull();
            $this->scanPwaParity();
        }

        return $this->reportAndExitCode();
    }

    /**
     * @return list<string>
     */
    private function resolveExplicitFiles(): array
    {
        $resolved = [];
        foreach ($this->explicitFiles as $file) {
            $candidate = str_starts_with($file, '/')
                ? $file
                : $this->rootDir . DIRECTORY_SEPARATOR . $file;
            if (is_file($candidate)) {
                $real = realpath($candidate);
                $resolved[] = $real !== false ? $real : $candidate;
            }
        }
        return array_values(array_unique($resolved));
    }

    /**
     * @return list<string>
     */
    private function collectRepoFiles(): array
    {
        $files = [];
        if (!is_dir($this->rootDir)) {
            return [];
        }

        $skipDirs = ['vendor', '.git', '.phpunit.cache', '.php_tmp', 'cache', 'storage', 'node_modules', 'scripts', 'bootstrap'];
        $dirIterator = new RecursiveDirectoryIterator($this->rootDir, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS);
        $filterIterator = new RecursiveCallbackFilterIterator(
            $dirIterator,
            static function (SplFileInfo $current) use ($skipDirs): bool {
                if ($current->isLink()) {
                    return false;
                }
                if ($current->isDir()) {
                    return !in_array($current->getFilename(), $skipDirs, true);
                }
                return true;
            }
        );

        foreach (new RecursiveIteratorIterator($filterIterator) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function scanFile(string $filePath): void
    {
        $relPath = $this->relativePath($filePath);
        if (preg_match('#^(vendor|\.git|node_modules|storage|cache|bootstrap|\.phpunit\.cache|\.php_tmp|scripts)/#', $relPath)) {
            return;
        }
        if (str_starts_with($relPath, 'tests/')) {
            return;
        }

        $content = @file_get_contents($filePath);
        if ($content === false) {
            return;
        }

        if (str_ends_with($relPath, '.blade.php')) {
            $this->checkBladeEmptyCsrf($relPath, $content);
            $this->checkBladeFetchCsrf($relPath, $content);
            return;
        }

        if (str_ends_with($relPath, '.php') && preg_match('#^(app|src|controllers|models|services|middleware|routes)/#', $relPath)) {
            $this->checkEnvironmentGating($relPath, $content);
            $this->checkMediaAndPathTraversal($relPath, $content);
            $this->checkSuperAdmin2fa($relPath, $content);
            $this->checkCronAndTelemetryBoundaries($relPath, $content);
        }
    }

    private function checkBladeEmptyCsrf(string $relPath, string $content): void
    {
        $scrubbed = $this->scrubBladeComments($content);
        if (preg_match_all('/@csrf(?![A-Za-z0-9_])/', $scrubbed, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $line = $this->lineNumberAt($scrubbed, (int) $match[1]);
                if ($this->isLineIgnored($content, $line, 'SEC-01')) {
                    continue;
                }
                $this->addViolation(
                    'CRITICAL',
                    'SEC-01: Empty BladeOne @csrf Directive',
                    $relPath,
                    $line,
                    'BladeOne compiles @csrf to $this->csrf_token which Utility::view() leaves empty ("").',
                    'Replace @csrf with @include(\'csrf\') or <input type="hidden" name="_token" value="{{ htmlspecialchars($_SESSION[\'token\'] ?? \'\', ENT_QUOTES, \'UTF-8\') }}">.'
                );
            }
        }
    }

    private function checkBladeFetchCsrf(string $relPath, string $content): void
    {
        if (!preg_match_all('/\bfetch\s*\(/', $content, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $csrfMarkers = '/(X-CSRF-TOKEN|X-XSRF-TOKEN|csrf-token|csrfToken|csrf_token|_token|getCsrfToken|csrf-exempt)/i';
        $exemptEndpoints = '/(\/api\/telemetry\/event|\/api\/csp-report|https?:\/\/)/i';

        foreach ($matches[0] as $match) {
            $offset = (int) $match[1];
            $urlSlice = substr($content, $offset, 180);
            $window = substr($content, $offset, 700);
            if (!preg_match('/\bmethod\s*:\s*[\'"`](POST|PUT|PATCH|DELETE)[\'"`]/i', $window)) {
                continue;
            }
            if (!preg_match('/(\/admin\/|\/api\/|prefix\s*\+\s*[\'"]\/api\/|adminPrefix\s*\+\s*[\'"]\/api\/)/i', $urlSlice)) {
                continue;
            }
            if (preg_match($exemptEndpoints, $urlSlice)) {
                continue;
            }
            $contextStart = max(0, $offset - 260);
            $csrfWindow = substr($content, $contextStart, ($offset - $contextStart) + 700);
            if (preg_match($csrfMarkers, $csrfWindow)) {
                continue;
            }
            if (preg_match('/\bheaders\s*:\s*(?:this\.)?([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $window, $hdrFn)) {
                $fnName = preg_quote($hdrFn[1], '/');
                if (preg_match('/(?:function\s+' . $fnName . '|' . $fnName . '\s*\([^)]*\)\s*\{|' . $fnName . '\s*=\s*(?:\([^)]*\)|[A-Za-z_][A-Za-z0-9_]*)\s*=>)[\s\S]{0,600}?(X-CSRF-TOKEN|X-XSRF-TOKEN|csrf-token|getCsrfToken)/i', $content)) {
                    continue;
                }
            }

            $line = $this->lineNumberAt($content, $offset);
            if ($this->isLineIgnored($content, $line, 'SEC-02')) {
                continue;
            }
            $this->addViolation(
                'HIGH',
                'SEC-02: Mutating Same-Origin fetch() Missing CSRF Token',
                $relPath,
                $line,
                'POST/PUT/PATCH/DELETE fetch() call to an admin or API endpoint omits X-CSRF-TOKEN or _token.',
                'Include X-CSRF-TOKEN from <meta name="csrf-token"> or pass _token in the request body.'
            );
        }
    }

    private function checkEnvironmentGating(string $relPath, string $content): void
    {
        $patterns = [
            '/\$_ENV\[[\'"]APP_ENV[\'"]\]\s*\?\?\s*[\'"](local|dev|development|testing|test)[\'"]/i'
                => 'Fail-open APP_ENV default (if APP_ENV is unset in production, test/debug guards stay enabled).',
            '/getenv\(\s*[\'"]APP_ENV[\'"]\s*\)\s*\?:\s*[\'"](local|dev|development|testing|test)[\'"]/i'
                => 'Fail-open getenv("APP_ENV") default (defaults to non-production when unset).',
        ];

        foreach ($patterns as $regex => $msg) {
            if (preg_match_all($regex, $content, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $line = $this->lineNumberAt($content, (int) $match[1]);
                    if ($this->isLineIgnored($content, $line, 'SEC-03')) {
                        continue;
                    }
                    $this->addViolation(
                        'CRITICAL',
                        'SEC-03: Fail-Open APP_ENV Default',
                        $relPath,
                        $line,
                        $msg,
                        'Default APP_ENV to \'production\' and require an explicit allowlist: in_array($env, [\'local\', \'testing\', \'test\', \'development\'], true).'
                    );
                }
            }
        }

        if (preg_match('/(Test|Debug).*Controller\.php$/i', $relPath)) {
            if (preg_match_all('/\$env\s*===?\s*[\'"]production[\'"]/', $content, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $line = $this->lineNumberAt($content, (int) $match[1]);
                    if ($this->isLineIgnored($content, $line, 'SEC-03')) {
                        continue;
                    }
                    $this->addViolation(
                        'CRITICAL',
                        'SEC-03: Blocklist APP_ENV Check in Test/Debug Controller',
                        $relPath,
                        $line,
                        'Comparing $env === \'production\' fails open on staging, preprod, or misspelled environments.',
                        'Gate with an explicit non-production allowlist (local, testing, test, development).'
                    );
                }
            }
        }

        if (preg_match('#^(app/router|routes)/.*\.php$#', $relPath) && str_contains($content, '/api/test/')) {
            $hasAllowlist = (bool) preg_match('/in_array\s*\([^;]*\[[^\]]*[\'"]local[\'"][^\]]*\]/', $content)
                || (bool) preg_match('/[\'"]production[\'"]/', $content);
            if (!$hasAllowlist) {
                $offset = (int) strpos($content, '/api/test/');
                $line = $this->lineNumberAt($content, $offset);
                if (!$this->isLineIgnored($content, $line, 'SEC-03')) {
                    $this->addViolation(
                        'CRITICAL',
                        'SEC-03: Unconditional /api/test/ Route Registration',
                        $relPath,
                        $line,
                        '/api/test/* DAST routes are registered without an explicit non-production APP_ENV gate in the router.',
                        'Wrap /api/test/* route registrations inside an explicit non-production APP_ENV allowlist check.'
                    );
                }
            }
        }
    }

    private function checkMediaAndPathTraversal(string $relPath, string $content): void
    {
        if (preg_match('/(Media|Upload|Asset|File).*Controller\.php$/i', $relPath)) {
            if (preg_match_all('/(str_starts_with|strpos)\s*\([^;\n]*[\'"]image\/[\'"]/', $content, $matches, PREG_OFFSET_CAPTURE)) {
                $hasSvgRejectionOrAllowlist = (bool) preg_match('/(isAllowedMediaMime|svg|ALLOWED_MEDIA_MIMES|image\/png)/i', $content);
                if (!$hasSvgRejectionOrAllowlist) {
                    foreach ($matches[0] as $match) {
                        $line = $this->lineNumberAt($content, (int) $match[1]);
                        if ($this->isLineIgnored($content, $line, 'SEC-04')) {
                            continue;
                        }
                        $this->addViolation(
                            'HIGH',
                            'SEC-04: Wildcard image/* MIME Allows image/svg+xml XSS',
                            $relPath,
                            $line,
                            'Allowing all image/* MIME types permits inline SVG script execution.',
                            'Use an explicit safe MIME allowlist (jpeg, png, gif, webp, avif) and emit X-Content-Type-Options: nosniff.'
                        );
                    }
                }
            }
        }

        if (preg_match_all('/strpos\s*\(\s*realpath\([^)]+\)\s*,\s*\$[A-Za-z_][A-Za-z0-9_]*\s*\)\s*!==\s*0/', $content, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $line = $this->lineNumberAt($content, (int) $match[1]);
                if ($this->isLineIgnored($content, $line, 'SEC-04')) {
                    continue;
                }
                $this->addViolation(
                    'HIGH',
                    'SEC-04: Missing Directory Separator in realpath() Prefix Check',
                    $relPath,
                    $line,
                    'strpos(realpath($file), $base) !== 0 allows sibling prefix escape (e.g. /images vs /images_private).',
                    'Compare against rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR with str_starts_with().'
                );
            }
        }
    }

    private function checkSuperAdmin2fa(string $relPath, string $content): void
    {
        if (preg_match('/Admin.*Controller\.php$/i', $relPath)) {
            if (preg_match('/function\s+requireSuperAdmin\s*\([^)]*\)[^{]*\{([\s\S]{0,600}?)\n\s*\}/', $content, $methodMatch, PREG_OFFSET_CAPTURE)) {
                $body = $methodMatch[1][0];
                $offset = (int) $methodMatch[0][1];
                if (str_contains($body, 'super_admin')
                    && !str_contains($body, '2fa_passed')
                    && !str_contains($body, 'SuperAdminGuard')
                ) {
                    $line = $this->lineNumberAt($content, $offset);
                    if (!$this->isLineIgnored($content, $line, 'SEC-05')) {
                        $this->addViolation(
                            'CRITICAL',
                            'SEC-05: requireSuperAdmin() Omits 2FA Verification Check',
                            $relPath,
                            $line,
                            'BaseAdminAuthController sets type=super_admin before 2FA; checking type alone allows 2FA bypass.',
                            'Delegate to SuperAdminGuard::assertSuperAdmin() or verify ($_SESSION[\'auth\'][\'2fa_passed\'] ?? false) === true.'
                        );
                    }
                }
            }
        }

        if (basename($relPath) === 'RouteDispatch.php') {
            $pos = strpos($content, 'checkTrustedDevice(');
            if ($pos !== false) {
                $window = substr($content, $pos, 600);
                if (!preg_match('/2fa_passed[\'"\]]*\s*\?\?\s*false\)\s*!==\s*true/', $window)
                    && !preg_match('/empty\s*\(\s*\$_SESSION\[[\'"]auth[\'"]\]\[[\'"]2fa_passed[\'"]\]\s*\)/', substr($window, (int) strpos($window, '}') + 1))
                ) {
                    $line = $this->lineNumberAt($content, $pos);
                    if (!$this->isLineIgnored($content, $line, 'SEC-05')) {
                        $this->addViolation(
                            'CRITICAL',
                            'SEC-05: RouteDispatch 2FA Hydration Missing Fail-Closed Gate',
                            $relPath,
                            $line,
                            'Trusted-device 2FA auto-hydration is not followed by a fail-closed check rejecting 2fa_passed !== true.',
                            'After trusted-device hydration, reject any session where ($_SESSION[\'auth\'][\'2fa_passed\'] ?? false) !== true.'
                        );
                    }
                }
            }
        }
    }

    private function checkCronAndTelemetryBoundaries(string $relPath, string $content): void
    {
        if (preg_match('/Cron.*Controller\.php$/i', $relPath)) {
            if (preg_match_all('/[\'"]message[\'"]\s*=>\s*[^\n;]*\.\s*\$(e|th|err|exception)->getMessage\(\)/i', $content, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $line = $this->lineNumberAt($content, (int) $match[1]);
                    if ($this->isLineIgnored($content, $line, 'SEC-06')) {
                        continue;
                    }
                    $this->addViolation(
                        'MEDIUM',
                        'SEC-06: Raw Exception Leakage in Cron API Response',
                        $relPath,
                        $line,
                        'Concatenating $e->getMessage() into Cron JSON responses exposes internal SQL/infrastructure details.',
                        'Log $e->getMessage() with error_log() and return a generic error string.'
                    );
                }
            }
        }

        if (preg_match('/Telemetry.*Controller\.php$/i', $relPath)) {
            if (preg_match_all('/file_get_contents\s*\(\s*[\'"]php:\/\/input[\'"]\s*\)/', $content, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $line = $this->lineNumberAt($content, (int) $match[1]);
                    if ($this->isLineIgnored($content, $line, 'SEC-06')) {
                        continue;
                    }
                    $this->addViolation(
                        'HIGH',
                        'SEC-06: Unbounded php://input Read in TelemetryController',
                        $relPath,
                        $line,
                        'Unbounded file_get_contents(\'php://input\') on an unauthenticated endpoint enables memory DoS.',
                        'Pass a length limit (e.g. file_get_contents(\'php://input\', false, null, 0, 65537)) and return HTTP 413 if exceeded.'
                    );
                }
            }
        }
    }

    private function scanSymlinksFull(): void
    {
        if ($this->skipFsChecks || !is_dir($this->rootDir)) {
            return;
        }

        $symlinks = $this->findSymlinksRecursive($this->rootDir);
        $this->checkSharedLibSymlink();

        foreach ($symlinks as $linkPath) {
            $rel = $this->relativePath($linkPath);
            $this->addViolation(
                'HIGH',
                'SEC-07: Production Symlink Detected',
                $rel,
                1,
                "Symbolic link detected ({$rel}). Symlinks cause deployment drift or Open_basedir/rsync failures in production.",
                'Replace the symlink with a physical file copy or composer/build artifact.'
            );
        }
    }

    /**
     * @param list<string> $modifiedFiles
     */
    private function scanSymlinksIncremental(array $modifiedFiles): void
    {
        if ($this->skipFsChecks || !is_dir($this->rootDir)) {
            return;
        }

        $this->checkSharedLibSymlink();
        $criticalRelPaths = ['sw.js', 'public/sw.js', 'manifest.json', 'public/manifest.json', 'offline.html'];
        $checked = [];

        foreach ($criticalRelPaths as $rel) {
            $candidate = $this->rootDir . DIRECTORY_SEPARATOR . $rel;
            if (is_link($candidate)) {
                $checked[$rel] = true;
                $this->addViolation(
                    'HIGH',
                    'SEC-07: Critical PWA Symlink Detected',
                    $rel,
                    1,
                    "Symbolic link detected at {$rel}. Root/public PWA files must be physical files.",
                    'Replace the symlink with a physical copy matching public/.'
                );
            }
        }

        foreach ($modifiedFiles as $path) {
            $rel = $this->relativePath($path);
            if (!isset($checked[$rel]) && is_link($path)) {
                $this->addViolation(
                    'HIGH',
                    'SEC-07: Modified File Is a Symlink',
                    $rel,
                    1,
                    "Modified path {$rel} is a symlink.",
                    'Replace the symlink with a physical file.'
                );
            }
        }
    }

    private function checkSharedLibSymlink(): void
    {
        $sharedLib = $this->rootDir . '/vendor/modernman00/shared-lib';
        if (is_link($sharedLib)) {
            $this->addViolation(
                'CRITICAL',
                'SEC-07: vendor/modernman00/shared-lib Is a Symlink',
                'vendor/modernman00/shared-lib',
                1,
                'shared-lib must be a physically installed Composer package in production.',
                'Run composer update modernman00/shared-lib with path symlink disabled.'
            );
        }
    }

    /**
     * @return list<string>
     */
    private function findSymlinksRecursive(string $dir): array
    {
        $found = [];
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return [];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
            $rel = $this->relativePath($fullPath);

            if ($entry === '.git' || $entry === 'node_modules' || $entry === '.phpunit.cache' || $entry === '.php_tmp' || $rel === 'vendor/bin') {
                continue;
            }

            if (is_link($fullPath)) {
                $found[] = $fullPath;
                continue;
            }

            if (is_dir($fullPath)) {
                $found = array_merge($found, $this->findSymlinksRecursive($fullPath));
            }
        }

        return $found;
    }

    private function scanPwaParity(): void
    {
        if ($this->skipFsChecks) {
            return;
        }

        $rootSw = $this->rootDir . '/sw.js';
        $pubSw = $this->rootDir . '/public/sw.js';
        if (is_file($rootSw) && is_file($pubSw) && !is_link($rootSw) && !is_link($pubSw)) {
            if (hash_file('sha256', $rootSw) !== hash_file('sha256', $pubSw)) {
                $this->addViolation(
                    'MEDIUM',
                    'SEC-08: Service Worker Root/Public Drift',
                    'sw.js',
                    1,
                    'Root sw.js differs from public/sw.js.',
                    'Copy public/sw.js to root sw.js so both document roots serve identical workers.'
                );
            }
        }

        $rootManifest = $this->rootDir . '/manifest.json';
        $pubManifest = $this->rootDir . '/public/manifest.json';
        if (is_file($rootManifest) && is_file($pubManifest) && !is_link($rootManifest) && !is_link($pubManifest)) {
            if (hash_file('sha256', $rootManifest) !== hash_file('sha256', $pubManifest)) {
                $this->addViolation(
                    'MEDIUM',
                    'SEC-08: PWA Manifest Root/Public Drift',
                    'manifest.json',
                    1,
                    'Root manifest.json differs from public/manifest.json.',
                    'Sync public/manifest.json to root manifest.json.'
                );
            }
        }

        $manifestToInspect = is_file($pubManifest) ? $pubManifest : (is_file($rootManifest) ? $rootManifest : null);
        if ($manifestToInspect !== null && is_dir($this->rootDir . '/public')) {
            $decoded = json_decode((string) file_get_contents($manifestToInspect), true);
            if (is_array($decoded)) {
                $iconPaths = [];
                foreach ((array) ($decoded['icons'] ?? []) as $icon) {
                    if (is_array($icon) && is_string($icon['src'] ?? null)) {
                        $iconPaths[] = $icon['src'];
                    }
                }
                foreach ((array) ($decoded['shortcuts'] ?? []) as $shortcut) {
                    if (!is_array($shortcut)) {
                        continue;
                    }
                    foreach ((array) ($shortcut['icons'] ?? []) as $icon) {
                        if (is_array($icon) && is_string($icon['src'] ?? null)) {
                            $iconPaths[] = $icon['src'];
                        }
                    }
                }

                $checkedPaths = [];
                foreach ($iconPaths as $src) {
                    if (!str_starts_with($src, '/')) {
                        continue;
                    }
                    $cleanRel = ltrim((string) strtok($src, '?#'), '/');
                    if ($cleanRel === '' || isset($checkedPaths[$cleanRel])) {
                        continue;
                    }
                    $checkedPaths[$cleanRel] = true;

                    $inPublic = is_file($this->rootDir . '/public/' . $cleanRel);
                    $inRoot = is_file($this->rootDir . '/' . $cleanRel);
                    if ($inPublic && !$inRoot && is_file($rootManifest)) {
                        $this->addViolation(
                            'MEDIUM',
                            'SEC-08: Manifest Icon Missing at App Root',
                            'manifest.json',
                            1,
                            "Manifest icon '/{$cleanRel}' exists in public/ but is missing at app root.",
                            "Copy public/{$cleanRel} to {$cleanRel} so both root and public document roots serve it."
                        );
                    } elseif (!$inPublic && !$inRoot) {
                        $this->addViolation(
                            'MEDIUM',
                            'SEC-08: Broken Manifest Icon Reference',
                            $this->relativePath($manifestToInspect),
                            1,
                            "Manifest references missing icon '/{$cleanRel}'.",
                            "Add the asset at public/{$cleanRel} (and root if applicable) or remove the broken entry."
                        );
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $files
     */
    private function touchesPwaFiles(array $files): bool
    {
        foreach ($files as $file) {
            $base = basename($file);
            if (in_array($base, ['sw.js', 'manifest.json', 'mobile-shortcut-192x192.png'], true)) {
                return true;
            }
        }
        return false;
    }

    private function scrubBladeComments(string $content): string
    {
        $withoutBlade = preg_replace_callback(
            '/\{\{--.*?--\}\}/s',
            static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
            $content
        ) ?? $content;

        return preg_replace_callback(
            '/<!--.*?-->/s',
            static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
            $withoutBlade
        ) ?? $withoutBlade;
    }

    private function lineNumberAt(string $content, int $offset): int
    {
        return substr_count(substr($content, 0, max(0, $offset)), "\n") + 1;
    }

    private function isLineIgnored(string $content, int $line, string $ruleCode): bool
    {
        $lines = explode("\n", $content);
        $indices = [max(0, $line - 2), max(0, $line - 1)];
        foreach ($indices as $idx) {
            if (!isset($lines[$idx])) {
                continue;
            }
            if (str_contains($lines[$idx], 'security-invariant-ignore: ' . $ruleCode)
                || str_contains($lines[$idx], 'security-invariant-ignore:' . $ruleCode)
            ) {
                return true;
            }
        }
        return false;
    }

    private function relativePath(string $path): string
    {
        $prefix = $this->rootDir . DIRECTORY_SEPARATOR;
        $clean = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
        return str_replace('\\', '/', $clean);
    }

    private function addViolation(
        string $severity,
        string $rule,
        string $file,
        int $line,
        string $message,
        string $remediation
    ): void {
        $this->violations[] = [
            'severity' => $severity,
            'rule' => $rule,
            'file' => $file,
            'line' => $line,
            'message' => $message,
            'remediation' => $remediation,
        ];
    }

    private function reportAndExitCode(): int
    {
        if ($this->violations === []) {
            echo "✅ ALL SECURITY INVARIANTS PASSED (0 violations).\n\n";
            return 0;
        }

        echo "❌ SECURITY INVARIANT VIOLATIONS FOUND: " . count($this->violations) . "\n\n";
        foreach ($this->violations as $v) {
            echo "─────────────────────────────────────────────────────────────────\n";
            echo "  Severity    : {$v['severity']}\n";
            echo "  Rule        : {$v['rule']}\n";
            echo "  Location    : {$v['file']}:{$v['line']}\n";
            echo "  Issue       : {$v['message']}\n";
            echo "  Remediation : {$v['remediation']}\n";
        }
        echo "─────────────────────────────────────────────────────────────────\n";
        echo "\n🚫 Blocked by Security Invariants Scanner.\n";
        return 1;
    }
}

exit(SecurityInvariantScanner::fromArgv($argv)->run());
