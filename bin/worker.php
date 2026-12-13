<?php
declare(strict_types=1);

// Process one queued video. After it completes, start a new worker for the next
// item. That process exits if the lock is held or the queue is empty, and it
// opens that job's own log. A failed job does not start another worker.
// Cron runs this every minute. A job left in processing while this process holds
// the lock has no live worker, so it is queued again and run.

require dirname(__DIR__) . '/src/bootstrap.php';

set_time_limit(0);

function logmsg(string $message): void
{
    global $log, $id;
    if ($log !== '') {
        file_put_contents($log, gmdate('c') . ' ' . $message . "\n", FILE_APPEND);
    }
    echo "$id: $message\n";
}

// Run a command without a shell. Stdout can feed a progress callback; stderr is appended to the job log.
// Encoding, audio extraction, and transcription go through here, so they run at low priority.
function command_run(array $args, ?callable $progress = null): void
{
    global $log;
    $spec = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', $log, 'a'],
    ];
    $command = polite_argv($args);
    logmsg('Running: ' . implode(' ', array_map(
        static fn (string $arg): string => preg_match('/\s/', $arg) ? escapeshellarg($arg) : $arg,
        $command
    )));
    $process = proc_open($command, $spec, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch ' . ($args[0] ?? 'command'));
    }

    stream_set_blocking($pipes[1], true);
    try {
        while (($line = fgets($pipes[1])) !== false) {
            if ($progress) {
                $progress(trim($line));
            }
        }
    } finally {
        fclose($pipes[1]);
    }

    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException(($args[0] ?? 'Command') . ' failed with exit ' . $exit . '; see worker log');
    }
}

function probe(string $source): array
{
    $command = [
        pathof('ffprobe'),
        '-v', 'error',
        '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height',
        '-of', 'json',
        $source,
    ];
    $spec = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $spec, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('ffprobe could not start');
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Invalid media file: ' . substr($error, 0, 400));
    }

    $data = json_decode($output, true);
    if (!is_array($data)) {
        throw new RuntimeException('Invalid ffprobe JSON');
    }
    return $data;
}

function whisper_supports_prompt(): bool
{
    static $supports = null;
    if ($supports !== null) {
        return $supports;
    }
    $spec = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([pathof('whisper'), '--help'], $spec, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        $supports = false;
        return false;
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $supports = str_contains((string) $output . (string) $error, '--prompt');
    return $supports;
}

// Map FFmpeg's out_time_us onto this rung's share of the 5%–75% progress slice.
function progress_ffmpeg(string $line): void
{
    global $id, $duration, $rungIndex, $rungCount;
    if (preg_match('/^out_time_us=(\d+)$/', $line, $matches) && $duration > 0) {
        $fraction = min(1, ((float) $matches[1] / 1e6) / $duration);
        $count = max(1, (int) $rungCount);
        $span = 70 / $count;
        update_job($id, 'processing', 'hls', 5 + $span * (int) $rungIndex + $span * $fraction);
    }
}

// flock works on Ubuntu and macOS. The Linux flock(1) utility does not.
$lock = fopen(pathof('lock_file'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

init_db();
require_media_mount();

// Claim one queued job. The named lock is the same one a delete or enqueue holds,
// so the file cannot disappear between the busy check and this claim. The row
// lock still keeps two workers from taking the same row.
if (!job_write_lock(10)) {
    exit(0);
}
$db = db();
$restarted = [];
try {
    $db->beginTransaction();
    try {
        // This process holds the worker lock, so a processing row has no live worker.
        $stale = $db->query("SELECT id FROM jobs WHERE status='processing' ORDER BY created_at, id FOR UPDATE")->fetchAll();
        if ($stale) {
            $reset = $db->prepare("UPDATE jobs SET status='queued', stage='queued', progress=0, error=NULL, started_at=NULL, finished_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=?");
            foreach ($stale as $row) {
                $reset->execute([$row['id']]);
                $restarted[] = (string) $row['id'];
            }
        }
        $job = $db->query("SELECT * FROM jobs WHERE status='queued' ORDER BY created_at, id LIMIT 1 FOR UPDATE")->fetch();
        if (!$job) {
            $db->commit();
            exit(0);
        }
        $statement = $db->prepare("UPDATE jobs SET status='processing', stage='probe', progress=1, started_at=CURRENT_TIMESTAMP, finished_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $statement->execute([$job['id']]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
} finally {
    job_write_unlock();
}

$id = $job['id'];
$log = '';
$runStarted = time();

try {
    $work = content_dir('work', $id);
    $final = content_dir('media', $id);
    // A leftover staging directory is from a crashed run. The published tree stays until publish_staged().
    if (is_dir($work)) {
        remove_tree(realpath($work));
    }
    if (!is_dir($work) && !mkdir($work, 0770, true)) {
        throw new RuntimeException('Could not create staging directory');
    }
    // This run's log. The next process sets its own path after it claims a job.
    $log = job_log_path($id);
    logmsg('--- run started: ' . $job['original_name'] . ' ---');
    if (in_array($id, $restarted, true)) {
        logmsg('Previous worker died. Starting this job again.');
    }
    if (!is_file($job['source_path'])) {
        throw new RuntimeException('Source file is missing. Published files were left in place');
    }
    $actual = hash_file('sha256', $job['source_path']);
    if ($actual !== $id) {
        throw new RuntimeException('Source file no longer matches this job. Published files were left in place');
    }
    $probe = probe($job['source_path']);
    $duration = (float) ($probe['format']['duration'] ?? 0);
    if ($duration <= 0) {
        throw new RuntimeException('Source has no readable duration');
    }

    $videoStream = null;
    $audioStream = null;
    foreach (($probe['streams'] ?? []) as $stream) {
        if (($stream['codec_type'] ?? '') === 'video' && !$videoStream) {
            $videoStream = $stream;
        }
        if (($stream['codec_type'] ?? '') === 'audio' && !$audioStream) {
            $audioStream = $stream;
        }
    }
    if (!$videoStream) {
        throw new RuntimeException('Video stream required');
    }

    $statement = db()->prepare('UPDATE jobs SET duration=? WHERE id=?');
    $statement->execute([$duration, $id]);

    $video = cfg()['video'];
    $sourceHeight = (int) ($videoStream['height'] ?? 0);
    $sourceWidth = (int) ($videoStream['width'] ?? 0);
    $heights = video_ladder_heights($video, $sourceHeight);
    // Copy only a single rung that is already H.264/AAC at that height.
    // A ladder is transcoded at every rung so the keyframes line up.
    $copyAll = count($heights) === 1
        && ($video['copy_compatible'] ?? false)
        && ($videoStream['codec_name'] ?? '') === 'h264'
        && ($audioStream['codec_name'] ?? '') === 'aac'
        && $sourceHeight <= $heights[0];

    $rungCount = count($heights);
    $rungIndex = 0;
    $variants = [];
    update_job($id, 'processing', 'hls', 5);
    foreach ($heights as $height) {
        $dir = $work . '/' . $height;
        if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
            throw new RuntimeException('Could not create rendition directory');
        }
        $copy = $copyAll;
        $args = [
            pathof('ffmpeg'),
            '-hide_banner', '-loglevel', 'warning', '-nostdin', '-y',
            '-progress', 'pipe:1', '-stats_period', '2',
            '-i', $job['source_path'],
            '-map', '0:v:0', '-map', '0:a:0?',
        ];
        if ($copy) {
            $args = array_merge($args, ['-c', 'copy']);
            logmsg('HLS ' . $height . ' stream copy');
        } else {
            $args = array_merge($args, [
                '-vf', 'scale=-2:' . $height,
                '-c:v', 'libx264',
                '-preset', (string) $video['preset'],
                '-crf', (string) $video['crf'],
                '-threads', (string) $video['threads'],
                '-pix_fmt', 'yuv420p',
                '-force_key_frames', 'expr:gte(t,n_forced*' . (int) $video['segment_seconds'] . ')',
                '-c:a', 'aac',
                '-b:a', '128k',
            ]);
            logmsg('HLS ' . $height . ' transcode');
        }
        $args = array_merge($args, [
            '-f', 'hls',
            '-hls_time', (string) $video['segment_seconds'],
            '-hls_playlist_type', 'vod',
        ]);
        if (!$copy) {
            $args[] = '-hls_flags';
            $args[] = 'independent_segments';
        }
        $args = array_merge($args, [
            '-hls_segment_filename', $dir . '/segment%05d.ts',
            $dir . '/index.m3u8',
        ]);
        command_run($args, 'progress_ffmpeg');
        if (!is_file($dir . '/index.m3u8')) {
            throw new RuntimeException('No HLS playlist generated for ' . $height);
        }
        $width = $sourceWidth;
        $renderedHeight = $height;
        $sample = glob($dir . '/segment*.ts') ?: [];
        if ($sample !== []) {
            $probed = probe($sample[0]);
            foreach (($probed['streams'] ?? []) as $stream) {
                if (($stream['codec_type'] ?? '') === 'video') {
                    $width = (int) ($stream['width'] ?? $width);
                    $renderedHeight = (int) ($stream['height'] ?? $renderedHeight);
                    break;
                }
            }
        }
        $bytes = 0;
        foreach (glob($dir . '/segment*.ts') ?: [] as $segment) {
            $bytes += (int) (filesize($segment) ?: 0);
        }
        $bandwidth = $duration > 0 ? (int) ceil(($bytes * 8) / $duration) : 1000000;
        $variants[] = [
            'bandwidth' => max(1, $bandwidth),
            'width' => max(2, $width),
            'height' => max(2, $renderedHeight),
            'uri' => $height . '/index.m3u8',
        ];
        $rungIndex++;
    }
    usort($variants, static fn (array $a, array $b): int => $b['bandwidth'] <=> $a['bandwidth']);
    $master = ["#EXTM3U", "#EXT-X-VERSION:3"];
    foreach ($variants as $variant) {
        $master[] = '#EXT-X-STREAM-INF:BANDWIDTH=' . $variant['bandwidth']
            . ',RESOLUTION=' . $variant['width'] . 'x' . $variant['height'];
        $master[] = $variant['uri'];
    }
    if (file_put_contents($work . '/index.m3u8', implode("\n", $master) . "\n") === false) {
        throw new RuntimeException('Could not write master playlist');
    }

    $preparedHash = null;
    if ((int) $job['captions'] === 1 && (bool) cfg()['captions']['enabled']) {
        $prepared = null;
        $slug = collection_slug_of_path($job['source_path']);
        if ($slug !== null) {
            $collectionRoot = realpath(collections_root() . '/' . $slug);
            if ($collectionRoot !== false) {
                $prepared = find_prepared_caption($job['source_path'], $collectionRoot);
            }
        }
        if ($prepared !== null) {
            update_job($id, 'processing', 'whisper', 83);
            $shown = $prepared;
            $collectionRoot = realpath(collections_root() . '/' . $slug);
            if ($collectionRoot !== false && str_starts_with($prepared, $collectionRoot . '/')) {
                $shown = substr($prepared, strlen($collectionRoot) + 1);
            }
            logmsg('Using prepared captions ' . $shown);
            $preparedHash = caption_file_sha256($prepared);
            if ($preparedHash === null) {
                throw new RuntimeException('Could not hash prepared captions');
            }
            logmsg('Caption SHA-256 ' . $preparedHash);
            $raw = file_get_contents($prepared);
            if (!is_string($raw)) {
                throw new RuntimeException('Could not read prepared captions');
            }
            try {
                $text = caption_vtt_text($raw);
            } catch (InvalidArgumentException $error) {
                throw new RuntimeException('Prepared captions: ' . $error->getMessage());
            }
            if (file_put_contents($work . '/captions.vtt', $text) === false) {
                throw new RuntimeException('Could not write captions.vtt');
            }
        } else {
            update_job($id, 'processing', 'audio', 77);
            logmsg('Extracting Whisper input');
            $wav = $work . '/audio.wav';
            command_run([
                pathof('ffmpeg'),
                '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
                '-i', $job['source_path'],
                '-vn', '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le',
                $wav,
            ]);

            update_job($id, 'processing', 'whisper', 83);
            logmsg('Generating captions');
            $captions = cfg()['captions'];
            $args = [
                pathof('whisper'),
                '-m', pathof('whisper_model'),
                '-f', $wav,
                '-l', (string) $captions['language'],
                '-t', (string) $captions['threads'],
                '-ovtt',
                '-of', $work . '/captions',
            ];
            // -p is processors in whisper-cli. The vocabulary flag is the long form --prompt.
            $prompt = trim((string) ($job['caption_prompt'] ?? ''));
            if ($prompt !== '') {
                if (whisper_supports_prompt()) {
                    $args[] = '--prompt';
                    $args[] = $prompt;
                    logmsg('Whisper vocabulary prompt (' . strlen($prompt) . ' bytes)');
                } else {
                    logmsg('NOTE: whisper-cli has no --prompt; vocabulary will not be used');
                }
            }
            command_run($args);
            @unlink($wav);
            if (!is_file($work . '/captions.vtt')) {
                throw new RuntimeException('Whisper did not produce captions.vtt');
            }
            $rules = (string) ($job['caption_replacements'] ?? '');
            if (trim($rules) !== '') {
                $applied = apply_caption_replacements($work . '/captions.vtt', $rules);
                logmsg('Caption replacements applied: ' . $applied);
            }
        }
    }

    // Check the mount again so a drive unplugged mid-job is not published.
    require_media_mount();
    update_job($id, 'processing', 'publish', 98);

    // Apache only exposes /media. The finished staging tree is renamed into place on this volume.
    publish_staged($work, $final);

    $wroteCaptions = is_file($work . '/captions.vtt') ? 1 : 0;
    $statement = db()->prepare("UPDATE jobs SET status='completed', stage='completed', progress=100, caption_sha256=?, captions_update_at=CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE NULL END, finished_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=?");
    $statement->execute([$preparedHash, $wroteCaptions, $id]);
    logmsg('Completed in ' . format_elapsed(time() - $runStarted));
    echo "Completed $id\n";
} catch (Throwable $error) {
    logmsg('ERROR: ' . $error->getMessage() . ' after ' . format_elapsed(time() - $runStarted));
    update_job($id, 'failed', 'failed', (float) (job_by_id($id)['progress'] ?? 0), $error->getMessage());
    db()->prepare('UPDATE jobs SET finished_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
    exit(1);
}

// Drop the lock before the next process starts. If this process still held it,
// the new worker would see the lock and exit without taking the next job.
flock($lock, LOCK_UN);
fclose($lock);
start_worker();
exit(0);
