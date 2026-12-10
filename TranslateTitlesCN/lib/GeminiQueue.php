<?php

final class GeminiQueue {
    private const MAX_AGE = 86400;
    public const SCAN_LIMIT = 256;
    private ?string $cursor = null;

    private function __construct(public readonly string $dir) {}

    // An operator enables queuing for a user only after installing the worker.
    public static function forUser(string $user): ?self {
        if (!preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $user)) {
            return null;
        }
        $dir = DATA_PATH . '/users/' . $user . '/translate-titles-gemini';
        return is_dir($dir) ? new self($dir) : null;
    }

    public static function summary(FreshRSS_Entry $entry): string {
        $html = mb_strcut($entry->content(false), 0, 4096, 'UTF-8');
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, 260, 'UTF-8');
    }

    public function enqueue(FreshRSS_Entry $entry): void {
        $job = [
            'feed' => $entry->feed()->id(),
            'guid' => safe_ascii(substr($entry->guid(), 0, 767)),
            'hash' => strtolower($entry->hash()),
            'title' => safe_utf8(mb_strcut($entry->title(), 0, 8192, 'UTF-8')),
        ];
        $json = json_encode($job, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || !$this->write(
            hash('sha256', $json) . '.json',
            (string) json_encode($job + ['created' => time()], JSON_INVALID_UTF8_SUBSTITUTE),
            false,
        )) {
            error_log('TranslateTitlesCN: could not queue Gemini translation; keeping original title');
        }
    }

    public function write(string $name, string $contents, bool $replace = true): bool {
        $tmp = @tempnam($this->dir, '.pending-');
        if ($tmp === false) {
            return false;
        }
        try {
            // Publish complete files. Enqueue may not overwrite an existing claim or saved result.
            if (realpath(dirname($tmp)) !== realpath($this->dir)
                || @file_put_contents($tmp, $contents) !== strlen($contents)) {
                return false;
            }
            $dest = $this->dir . '/' . $name;
            return $replace ? @rename($tmp, $dest) : (@link($tmp, $dest) || is_file($dest));
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    public function save(string $file, array $job): bool {
        $json = json_encode($job, JSON_INVALID_UTF8_SUBSTITUTE);
        return $json !== false && $this->write(basename($file), $json);
    }

    public function transition(string $file, array $job, string $state, int $nextCheck = 0): bool {
        $job['state'] = $state;
        $job['not_before'] = $nextCheck;
        if ($this->save($file, $job)) {
            return true;
        }
        error_log('TranslateTitlesCN: could not persist Gemini job state ' . $state);
        return false;
    }

    public function saveCursor(): void {
        if ($this->cursor !== null) {
            $this->write('.cursor', $this->cursor);
        }
    }

    /** Enumerate eligible jobs with a rotating cursor so a long backlog can be scanned in slices. */
    public function pending(?int $now = null, float $deadline = INF, int $limit = self::SCAN_LIMIT): Generator {
        $now ??= time();
        $files = glob($this->dir . '/*.json') ?: [];
        $previous = trim((string) @file_get_contents($this->dir . '/.cursor'));
        $pivot = 0;
        foreach ($files as $index => $file) {
            if (strcmp(basename($file), $previous) > 0) {
                $pivot = $index;
                break;
            }
        }
        $count = count($files);
        for ($i = 0; $i < min($count, $limit) && microtime(true) < $deadline; $i++) {
            $file = $files[($i + $pivot) % $count];
            $name = basename($file);
            if (!preg_match('/\A[a-f0-9]{64}\.json\z/', $name)) {
                continue;
            }
            $this->cursor = $name;
            $job = json_decode((string) @file_get_contents($file), true);
            if (!is_array($job) || !is_int($job['feed'] ?? null) || !is_string($job['guid'] ?? null)
                || !is_string($job['title'] ?? null) || !is_string($job['hash'] ?? null)) {
                @unlink($file);
                continue;
            }
            $job['created'] ??= @filemtime($file) ?: $now; // Existing queue files have no timestamp.
            if ($job['created'] < $now - self::MAX_AGE) {
                @unlink($file);
                continue;
            }
            $state = $job['state'] ?? 'queued';
            if (!in_array($state, ['queued', 'ready'], true) || ($job['not_before'] ?? 0) > $now) {
                continue;
            }
            if ($state === 'ready' && !is_string($job['translation'] ?? null)) {
                continue;
            }
            yield $file => $job;
        }
    }
}
