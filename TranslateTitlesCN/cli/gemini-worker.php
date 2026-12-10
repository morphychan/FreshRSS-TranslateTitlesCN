<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require_once dirname(__DIR__) . '/lib/GeminiQueue.php';
require_once dirname(__DIR__) . '/lib/TranslationService.php';
require (getenv('FRESHRSS_ROOT') ?: '/app/www') . '/cli/_cli.php';

final class GeminiTitleWriter extends Minz_ModelPdo {
    public function replace(FreshRSS_Entry $entry, string $original, string $hash, string $translation, string $entryDaoClass): int|false {
        $dbType = $this->pdo->dbType();
        // SQLite stores the raw 16-byte digest, while the job stores lowercase hex.
        $hashPredicate = $dbType === 'sqlite'
            ? 'lower(hex(hash))=:hash'
            : 'hash=' . $entryDaoClass::sqlHexDecode(':hash');
        $titleColumn = $dbType === 'mysql' ? 'BINARY title' : 'title';
        $sql = "UPDATE `_entry` SET title=:title WHERE id=:id AND {$titleColumn}=:original AND {$hashPredicate}";
        $newTitle = safe_utf8(mb_strcut($translation . ' - ' . $original, 0, 8192, 'UTF-8'));
        $query = $this->pdo->prepare($sql);
        if ($query === false || !$query->execute([
            ':title' => $newTitle, ':id' => $entry->id(), ':original' => $original, ':hash' => $hash,
        ])) {
            return false;
        }
        return $query->rowCount();
    }
}

const GEMINI_CONCURRENCY = 4;
const GEMINI_MAX_REQUESTS = 12;
const GEMINI_MAX_LOOKUPS = 96;
const GEMINI_RUN_SECONDS = 40;
const GEMINI_RECHECK_SECONDS = 180;

/** Reuse the same multi handle across waves. Persist each completion as it arrives. */
function geminiWave(CurlMultiHandle $multi, string $key, array $jobs, callable $onResult): void {
    $active = new SplObjectStorage();
    try {
        foreach ($jobs as $file => [$entry, $job]) {
            $h = TranslationService::newGeminiRequest();
            if ($h === false) {
                throw new RuntimeException('Cannot initialize Gemini request');
            }
            $original = TranslationService::prepareGeminiRequest($h, $key, $job['title'], GeminiQueue::summary($entry));
            $retryAfter = (object) ['seconds' => 0];
            curl_setopt($h, CURLOPT_HEADERFUNCTION, static function (CurlHandle $_, string $line) use ($retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, 12));
                    $seconds = ctype_digit($value) ? (int) $value : max(0, (strtotime($value) ?: 0) - time());
                    $retryAfter->seconds = min(PHP_INT_MAX - time(), $seconds);
                }
                return strlen($line);
            });
            if (curl_multi_add_handle($multi, $h) !== CURLM_OK) {
                throw new RuntimeException('Cannot schedule Gemini request');
            }
            $active[$h] = [$file, $original, $retryAfter];
        }
        while (count($active) > 0) {
            if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                throw new RuntimeException('Concurrent Gemini request loop failed');
            }
            while (($message = curl_multi_info_read($multi)) !== false) {
                $h = $message['handle'];
                [$file, $original, $retryAfter] = $active[$h];
                $response = curl_multi_getcontent($h);
                $result = TranslationService::geminiResult($h, $response ?? false, $original, $message['result']);
                $result['retryAfter'] = $retryAfter->seconds;
                curl_multi_remove_handle($multi, $h);
                $active->detach($h);
                $onResult($file, $result);
            }
            if ($running > 0 && curl_multi_select($multi, 0.25) === -1) {
                usleep(10000);
            }
        }
    } finally {
        foreach ($active as $h) {
            curl_multi_remove_handle($multi, $h);
        }
    }
}

function geminiCooldown(GeminiQueue $queue): int {
    return (int) @file_get_contents($queue->dir . '/.cooldown');
}

function commitGeminiTitle(GeminiQueue $queue, GeminiTitleWriter $writer, string $daoClass, string $file, FreshRSS_Entry $entry, array $job): int {
    try {
        $updated = $writer->replace($entry, $job['title'], $job['hash'], $job['translation'], $daoClass);
    } catch (PDOException) {
        $updated = false;
    }
    if ($updated === false) {
        // This is a local retry, never another paid API call.
        $queue->transition($file, $job, 'ready', time() + 60);
        error_log('TranslateTitlesCN: Gemini title write deferred; translation kept');
        return 0;
    }
    // If removal fails, the ready state still cannot send another request.
    @unlink($file);
    return $updated;
}

function saveGeminiResult(GeminiQueue $queue, string $file, array $job, array $result): ?array {
    if ($result['status'] === 429) {
        $until = max(geminiCooldown($queue), time() + max(60, $result['retryAfter']));
        if ($queue->write('.cooldown', (string) $until)) {
            $queue->transition($file, $job, 'queued', $until);
        } else {
            // Leave the unclear claim on disk rather than immediately sending it again.
            error_log('TranslateTitlesCN: could not persist Gemini cooldown');
        }
        return null;
    }
    if ($result['translation'] === '') {
        // Terminal state also protects against an unlink failure.
        if ($queue->transition($file, $job, 'done')) {
            @unlink($file);
        }
        return null;
    }
    $job['translation'] = $result['translation'];
    return $queue->transition($file, $job, 'ready') ? $job : null;
}

function finishGeminiWave(CurlMultiHandle $multi, string $key, GeminiQueue $queue, GeminiTitleWriter $writer, string $daoClass, array $wave): array {
    $claimed = [];
    foreach ($wave as $file => [$entry, $job]) {
        if ($queue->transition($file, $job, 'inflight')) {
            $claimed[$file] = [$entry, $job];
        }
    }
    $ready = [];
    $rateLimited = 0;
    geminiWave($multi, $key, $claimed, static function (string $file, array $result) use ($queue, $claimed, &$ready, &$rateLimited): void {
        [$entry, $job] = $claimed[$file];
        if ($result['status'] === 429) {
            $rateLimited++;
        }
        $saved = saveGeminiResult($queue, $file, $job, $result);
        if ($saved !== null) {
            $ready[$file] = [$entry, $saved];
        }
    });
    $written = 0;
    foreach ($ready as $file => [$entry, $job]) {
        $written += commitGeminiTitle($queue, $writer, $daoClass, $file, $entry, $job);
    }
    return [count($claimed), $written, $rateLimited];
}

function runGeminiWorker(string $user): void {
    $queue = GeminiQueue::forUser($user);
    if ($queue === null) {
        return;
    }
    $lock = fopen($queue->dir . '/.worker.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open queue lock');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }
    try {
        $deadline = microtime(true) + GEMINI_RUN_SECONDS;
        clearstatcache();
        $pending = $queue->pending(deadline: $deadline);
        if (!$pending->valid()) {
            return;
        }
        cliInitUser($user);
        $conf = FreshRSS_Context::userConf();
        if ($conf->TranslateService !== 'gemini' || !Minz_ExtensionManager::isExtensionEnabled('TranslateTitlesCN')) {
            return;
        }
        $cooldown = geminiCooldown($queue) > time();
        $key = $cooldown ? null : TranslationService::geminiKey();
        $dao = FreshRSS_Factory::createEntryDao($user);
        $writer = new GeminiTitleWriter($user);
        $multi = $key !== null ? curl_multi_init() : null;
        $sent = $written = $rateLimited = $lookups = 0;
        $wave = [];
        foreach ($pending as $file => $job) {
            if ($lookups >= GEMINI_MAX_LOOKUPS || microtime(true) >= $deadline) {
                break;
            }
            $feed = $job['feed'];
            if (($conf->TranslateTitles[$feed] ?? 'auto') === 'never') {
                @unlink($file);
                continue;
            }
            $ready = ($job['state'] ?? 'queued') === 'ready';
            if (!$ready && ($multi === null || $rateLimited > 0 || $sent >= GEMINI_MAX_REQUESTS || count($wave) >= GEMINI_CONCURRENCY || microtime(true) >= $deadline - 8)) {
                continue;
            }
            // Look at the committed table, not the temporary ingestion table.
            $lookups++;
            $entry = $dao->searchByGuid($feed, $job['guid']);
            if ($entry === null || strtolower($entry->hash()) !== $job['hash']) {
                $queue->transition($file, $job, $ready ? 'ready' : 'queued', time() + GEMINI_RECHECK_SECONDS);
                continue;
            }
            if ($entry->title() !== $job['title']) {
                @unlink($file);
                continue;
            }
            if ($ready) {
                $written += commitGeminiTitle($queue, $writer, $dao::class, $file, $entry, $job);
                continue;
            }
            $wave[$file] = [$entry, $job];
            if (count($wave) === GEMINI_CONCURRENCY && microtime(true) < $deadline - 8) {
                [$attempted, $n, $limited] = finishGeminiWave($multi, $key, $queue, $writer, $dao::class, $wave);
                $sent += $attempted;
                $written += $n;
                $rateLimited += $limited;
                $wave = [];
            }
        }
        if ($wave !== [] && $multi !== null && microtime(true) < $deadline - 8) {
            [$attempted, $n, $limited] = finishGeminiWave($multi, $key, $queue, $writer, $dao::class, $wave);
            $sent += $attempted;
            $written += $n;
            $rateLimited += $limited;
        }
        if ($sent > 0 || $written > 0) {
            printf("TranslateTitlesCN: queue sent=%d translated=%d rate_limited=%d\n", $sent, $written, $rateLimited);
        }
    } finally {
        $queue->saveCursor();
        fclose($lock);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argc !== 2) {
            throw new InvalidArgumentException('Usage: php gemini-worker.php USER');
        }
        runGeminiWorker($argv[1]);
    } catch (Throwable $e) {
        error_log('TranslateTitlesCN: Gemini worker failed (' . get_class($e) . ')');
        exit(1);
    }
}
