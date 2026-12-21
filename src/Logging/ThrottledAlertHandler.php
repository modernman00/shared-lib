<?php

declare(strict_types=1);

namespace Src\Logging;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\HandlerWrapper;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Wraps an alert (email) handler so an identical error cannot flood an inbox.
 *
 * Records are grouped by a signature (level + exception class + message with
 * numbers/ids normalised + file:line). The first record of a signature is
 * delivered immediately. Repeats inside the throttle window are counted, not
 * delivered. The first record after the window expires is delivered with a
 * "N similar alerts suppressed" note, so the count is never lost.
 *
 * Only wrap the ALERT handler with this class. File logging must stay
 * un-throttled so every occurrence remains in the log.
 *
 * Fails open: if the throttle store cannot be read or written the alert is
 * delivered. A noisy inbox is safer than a silent outage.
 *
 * Env:
 *   LOGGER_ALERT_THROTTLE_SECONDS  window in seconds, default 1800, 0 disables
 *   LOGGER_ALERT_MIN_LEVEL         monolog level name for alert emails, default "error"
 *   LOGGER_ALERT_STORE_DIR         writable directory for throttle state
 */
final class ThrottledAlertHandler extends HandlerWrapper
{
    public const DEFAULT_WINDOW_SECONDS = 1800;

    private readonly int $windowSeconds;
    private readonly string $storeDir;

    public function __construct(
        HandlerInterface $handler,
        ?int $windowSeconds = null,
        ?string $storeDir = null,
        private readonly ?\Closure $clock = null
    ) {
        parent::__construct($handler);
        $this->windowSeconds = max(0, $windowSeconds ?? self::envWindowSeconds());
        $this->storeDir = $storeDir
            ?? (string) (($_ENV['LOGGER_ALERT_STORE_DIR'] ?? '') !== ''
                ? $_ENV['LOGGER_ALERT_STORE_DIR']
                : sys_get_temp_dir() . '/shared-lib-alert-throttle');
    }

    public static function envWindowSeconds(): int
    {
        $raw = $_ENV['LOGGER_ALERT_THROTTLE_SECONDS'] ?? null;
        return is_numeric($raw) ? max(0, (int) $raw) : self::DEFAULT_WINDOW_SECONDS;
    }

    /**
     * Minimum level that is emailed. An explicit LOGGER_ALERT_MIN_LEVEL wins.
     * Otherwise the requested level is used, except that the old "Debug" default
     * (which emailed every log line) is raised to Error, as documented.
     */
    public static function resolveMinLevel(Level $requested): Level
    {
        $configured = trim((string) ($_ENV['LOGGER_ALERT_MIN_LEVEL'] ?? ''));
        if ($configured !== '') {
            try {
                return Level::fromName(ucfirst(strtolower($configured)));
            } catch (\Throwable) {
                // Monolog throws UnhandledMatchError for unknown names. A typo in .env
                // must never take the logger down, so fall through to the default.
            }
        }
        return $requested === Level::Debug ? Level::Error : $requested;
    }

    public static function signature(LogRecord $record): string
    {
        $context = $record->context;
        $class = is_string($context['class'] ?? null) ? $context['class'] : '';
        $file = is_string($context['file'] ?? null) ? $context['file'] : '';
        $line = is_scalar($context['line'] ?? null) ? (string) $context['line'] : '';
        // Ids, counts and hashes differ per request but describe the same fault.
        $message = (string) preg_replace('/\b[0-9a-f]{8,}\b|\d+/i', '#', $record->message . ' ' . (string) ($context['message'] ?? ''));

        return hash('sha256', implode('|', [$record->level->getName(), $class, $message, $file, $line]));
    }

    public function handle(LogRecord $record): bool
    {
        if ($this->windowSeconds === 0 || !$this->handler->isHandling($record)) {
            return $this->handler->handle($record);
        }

        try {
            $suppressed = $this->claim(self::signature($record));
        } catch (\Throwable) {
            return $this->handler->handle($record); // fail open
        }

        if ($suppressed === null) {
            return false; // duplicate inside the window: counted, not delivered
        }

        if ($suppressed > 0) {
            $record = $record->with(
                message: sprintf('%s [%d similar alert(s) suppressed in the last %d min]', $record->message, $suppressed, (int) ceil($this->windowSeconds / 60)),
                extra: $record->extra + ['suppressed_count' => $suppressed]
            );
        }

        return $this->handler->handle($record);
    }

    /**
     * @return int|null null = suppress this record; int = deliver it, with that
     *                  many earlier duplicates having been suppressed.
     */
    private function claim(string $signature): ?int
    {
        if (!is_dir($this->storeDir) && !@mkdir($this->storeDir, 0770, true) && !is_dir($this->storeDir)) {
            throw new \RuntimeException('Throttle store not writable.');
        }

        $fh = @fopen($this->storeDir . '/' . $signature . '.json', 'c+');
        if ($fh === false) {
            throw new \RuntimeException('Throttle state not openable.');
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                throw new \RuntimeException('Throttle state not lockable.');
            }
            $state = json_decode((string) stream_get_contents($fh), true);
            $now = $this->now();
            $start = is_array($state) ? (int) ($state['start'] ?? 0) : 0;
            $count = is_array($state) ? (int) ($state['suppressed'] ?? 0) : 0;

            if ($start > 0 && ($now - $start) < $this->windowSeconds) {
                $result = null;
                $next = ['start' => $start, 'suppressed' => $count + 1];
            } else {
                $result = $count;
                $next = ['start' => $now, 'suppressed' => 0];
            }

            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($next));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        $this->maybePrune();

        return $result;
    }

    /** Roughly 1 in 50 deliveries removes state files nobody has touched for a long time. */
    private function maybePrune(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }
        $cutoff = time() - max($this->windowSeconds * 4, 86400);
        foreach (glob($this->storeDir . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
