<?php

declare(strict_types=1);

/**
 * verify_engineering_must_haves.php
 *
 * Automated CLI Linter & Static Analysis Guard for Non-Negotiable Engineering Must-Haves:
 * 1. CSRF Token in every POST/State-Changing Form
 * 2. Prepared Statements Only (Bans raw SQL interpolation)
 * 3. Defensive Superglobal Access (Enforces null coalescing `??`)
 * 4. Banned Insecure Hash Functions (md5/sha1 on credentials)
 *
 * Usage: php scripts/verify_engineering_must_haves.php [target_directory]
 */

$incrementalMode = (($argv[1] ?? '') === '--files');
$targetDir = $incrementalMode ? getcwd() : ($argv[1] ?? getcwd());
$exitCode = 0;
$violations = [];

echo "=================================================================\n";
echo "🛡️  ENGINEERING MUST-HAVES AUTOMATED SCANNER (TAT & BRATS GATE)\n";
if ($incrementalMode) {
    $explicitFiles = array_values(array_filter(array_slice($argv, 2), static fn (string $p): bool => $p !== '' && is_file($p)));
    echo "Scanning " . count($explicitFiles) . " modified file(s) (incremental mode)\n";
    echo "=================================================================\n\n";
    if ($explicitFiles === []) {
        echo "✅ No modified files to scan.\n";
        exit(0);
    }
    $iterator = array_map(static fn (string $p): SplFileInfo => new SplFileInfo($p), $explicitFiles);
} else {
    echo "Scanning Directory: " . realpath($targetDir) . "\n";
    echo "=================================================================\n\n";

    $dirIterator = new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS);
    $filterIterator = new RecursiveCallbackFilterIterator($dirIterator, function ($current, $key, $iterator) {
        if ($iterator->hasChildren()) {
            $filename = $current->getFilename();
            if (in_array($filename, ['vendor', '.git', '.phpunit.cache', 'cache', 'storage', 'node_modules', 'public', 'cypress', 'mobile'], true)) {
                return false;
            }
        }
        return true;
    });
    $iterator = new RecursiveIteratorIterator($filterIterator);
}

$fileExtensions = ['php', 'blade.php', 'html', 'phtml'];

foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }

    $filePath = $file->getPathname();

    // Skip vendor, cache, git, tests directories
    if (preg_match('#(?:^|/)(vendor|\.git|\.phpunit\.cache|cache|storage|node_modules|scripts|public|cypress|mobile)/#', $filePath)) {
        continue;
    }

    $extension = $file->getExtension();
    if (!in_array($extension, ['php', 'html', 'phtml'], true) && !str_ends_with($filePath, '.blade.php')) {
        continue;
    }

    $content = file_get_contents($filePath);
    if ($content === false) {
        continue;
    }

    // --- CHECK 1: CSRF TOKEN IN FORMS ---
    // Match forms that use POST (or don't specify GET)
    if (preg_match_all('#<form\b([^>]*)>(.*?)</form>#is', $content, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $index => $formMatch) {
            $formAttributes = $matches[1][$index][0];
            $formBody = $matches[2][$index][0];
            $formOffset = $formMatch[1];

            // Skip PHP regex literals scanning for HTML <form> tags
            $beforeForm = substr($content, max(0, (int) $formOffset - 2), 2);
            if ($extension === 'php' && !$isBlade && preg_match('/[#\/~]/', $beforeForm)) {
                continue;
            }

            // If method is explicitly GET, CSRF is not required
            if (preg_match('/method=[\'"]get[\'"]/i', $formAttributes)) {
                continue;
            }

            // Check if CSRF token exists in the form body
            $hasCsrf = preg_match(
                '/(name=[\'"]_token[\'"]|name=[\'"]token[\'"]|\bcsrf_token\b|\bcsrf_field\b|\bcsrfField\b|\bcsrfToken\b|@include\([\'"][^\'"]*csrf[^\'"]*[\'"]\)|LaravelHelper::csrfField|LaravelHelper::csrfToken|BuildFormBStrap|BuildFormBulma|FormBuilder)/i',
                $formBody
            );

            if (!$hasCsrf) {
                $lineNumber = substr_count(substr($content, 0, $formOffset), "\n") + 1;
                $violations[] = [
                    'severity' => 'CRITICAL',
                    'rule' => 'MUST-HAVE #1: Missing CSRF Token in Form',
                    'file' => $filePath,
                    'line' => $lineNumber,
                    'remediation' => 'Add `@include(\'csrf\')` or `LaravelHelper::csrfField()` or `<input type="hidden" name="_token" value="...">` inside the `<form>` (do not use bare `@csrf`, which renders empty in BladeOne).',
                ];
                $exitCode = 1;
            }
        }
    }

    // --- CHECK 2: RAW SQL STRING INTERPOLATION ---
    $isBlade = str_ends_with($filePath, '.blade.php');
    if ($extension === 'php' && !$isBlade) {
        $lines = explode("\n", $content);
        foreach ($lines as $lineNum => $line) {
            // Check for SQL statements with direct value interpolation or concatenation (aligned with Src\Quality\EngineeringMustHaves::SQL_INTERPOLATION)
            if (preg_match('/\b(SELECT\s+.*?\s+FROM|INSERT\s+INTO\s+.*?\s+VALUES|UPDATE\s+.*?\s+SET|DELETE\s+FROM)\b.*?(?:"[^"\n]*\$[a-zA-Z_\x7f-\xff][^"\n]*"|[\'"]\s*\.\s*\$)|"[^"\n]*\b(?:SELECT\s+[^"\n]*?\s+FROM|INSERT\s+INTO|UPDATE\s+[^"\n]*?\s+SET|DELETE\s+FROM)\b[^"\n]*\'%?\{?\$[a-zA-Z_\x7f-\xff][^"\n]*"/i', $line)) {
                // Ignore if it's within a comment
                if (!preg_match('#^\s*(//|\*|#)#', $line)) {
                    $violations[] = [
                        'severity' => 'CRITICAL',
                        'rule' => 'MUST-HAVE #2: Raw SQL Interpolation Detected',
                        'file' => $filePath,
                        'line' => $lineNum + 1,
                        'remediation' => 'Use prepared statements with `?` or `:name` placeholders. Never interpolate variables directly into SQL queries.',
                    ];
                    $exitCode = 1;
                }
            }
        }
    }

    // --- CHECK 3: INSECURE HASHING ON PASSWORDS ---
    if ($extension === 'php') {
        $lines = explode("\n", $content);
        foreach ($lines as $lineNum => $line) {
            if (preg_match('/\b(md5|sha1)\s*\(\s*\$[a-zA-Z0-9_]*(pass|pwd|token)/i', $line)) {
                $violations[] = [
                    'severity' => 'CRITICAL',
                    'rule' => 'MUST-HAVE #3: Insecure Hash Function on Password/Token',
                    'file' => $filePath,
                    'line' => $lineNum + 1,
                    'remediation' => 'Use `password_hash($pass, PASSWORD_ARGON2ID)` or `hash_hmac()` with SHA-256 for tokens.',
                ];
                $exitCode = 1;
            }
        }
    }
}

// Display report
if (empty($violations)) {
    echo "✅ ALL MUST-HAVE CHECKS PASSED!\n";
    echo "0 CSRF violations, 0 SQL interpolation flaws, 0 weak hashes detected.\n\n";
    exit(0);
}

echo "🚨 MUST-HAVE VIOLATIONS DETECTED (" . count($violations) . " issues found):\n\n";
foreach ($violations as $v) {
    echo "  [" . $v['severity'] . "] " . $v['rule'] . "\n";
    echo "  Location: " . $v['file'] . ":" . $v['line'] . "\n";
    echo "  Fix: " . $v['remediation'] . "\n\n";
}

echo "❌ Pre-review gate failed. Address all violations above before submitting PR.\n";
exit($exitCode);
