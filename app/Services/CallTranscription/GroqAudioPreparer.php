<?php

namespace App\Services\CallTranscription;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class GroqAudioPreparer
{
    private const WORK_DIR_PREFIX = 'fspbx-groq-';

    public function makeWorkDir(): string
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $dir = $base . DIRECTORY_SEPARATOR . self::WORK_DIR_PREFIX . bin2hex(random_bytes(8));

        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the temporary audio directory.');
        }

        @chmod($dir, 0700);

        return $dir;
    }

    public function download(string $url, string $dir, int $maxBytes, int $timeoutSeconds): string
    {
        $path = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'audio-' . bin2hex(random_bytes(8));

        $verifySsl = app()->bound('config')
            ? (bool) config('services.groq.download_verify_ssl', true)
            : true;

        try {
            $response = Http::timeout($timeoutSeconds)
                ->sink($path)
                ->withOptions(['verify' => $verifySsl])
                ->get($url);
        } catch (Throwable $e) {
            Log::warning('Groq audio download failed', ['error' => class_basename($e)]);

            $this->deleteFile($path);

            throw new RuntimeException('Audio download failed.');
        }

        if ($response->failed()) {
            $this->deleteFile($path);

            throw new RuntimeException('Audio download failed with HTTP ' . $response->status() . '.');
        }

        $declared = $response->header('Content-Length');

        if ($declared !== '' && is_numeric($declared) && (int) $declared > $maxBytes) {
            $this->deleteFile($path);

            throw new GroqAudioTooLargeException();
        }

        if (!is_file($path)) {
            $this->deleteFile($path);

            throw new RuntimeException('Audio download failed.');
        }

        if (filesize($path) > $maxBytes) {
            $this->deleteFile($path);

            throw new GroqAudioTooLargeException();
        }

        return $path;
    }

    public function probe(string $file, int $timeout = 5): array
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-show_entries', 'stream=channels:format=duration',
            '-of', 'json',
            $file,
        ]);

        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (Throwable) {
            throw new RuntimeException('Audio probe failed.');
        }

        if (!$process->isSuccessful()) {
            throw new RuntimeException('Audio probe failed.');
        }

        $decoded = json_decode($process->getOutput(), true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Audio probe returned invalid output.');
        }

        $channels = 0;

        foreach (($decoded['streams'] ?? []) as $stream) {
            if (isset($stream['channels']) && (int) $stream['channels'] > 0) {
                $channels = (int) $stream['channels'];
                break;
            }
        }

        $duration = (float) ($decoded['format']['duration'] ?? 0);

        if ($channels <= 0 || $duration <= 0) {
            throw new RuntimeException('Audio probe returned invalid metadata.');
        }

        return [
            'duration' => $duration,
            'channels' => $channels,
        ];
    }

    public function extractChannel(
        string $file,
        int $channelIndex,
        int $channels,
        string $dir,
        int $sampleRate,
        int $timeout
    ): string {
        $output = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'channel-' . $channelIndex . '.flac';

        $arguments = ['ffmpeg', '-nostdin', '-v', 'error', '-y', '-i', $file];

        if ($channels > 1) {
            $arguments[] = '-af';
            $arguments[] = 'pan=mono|c0=c' . $channelIndex;
        }

        $arguments[] = '-ar';
        $arguments[] = (string) $sampleRate;
        $arguments[] = '-ac';
        $arguments[] = '1';
        $arguments[] = '-c:a';
        $arguments[] = 'flac';
        $arguments[] = $output;

        $process = new Process($arguments);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (Throwable) {
            $this->deleteFile($output);

            throw new RuntimeException('Audio channel extraction failed.');
        }

        if (!$process->isSuccessful() || !is_file($output)) {
            $this->deleteFile($output);

            throw new RuntimeException('Audio channel extraction failed.');
        }

        return $output;
    }

    public function removeDir(string $dir): void
    {
        try {
            $dir = rtrim($dir, DIRECTORY_SEPARATOR);

            if ($dir === '' || !is_dir($dir) || is_link($dir)) {
                return;
            }

            $base = basename($dir);

            if (!str_starts_with($base, self::WORK_DIR_PREFIX) || strlen($base) <= strlen(self::WORK_DIR_PREFIX)) {
                return;
            }

            $realDir = realpath($dir);
            $realParent = realpath(dirname($dir));
            $realBase = realpath(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR));

            if ($realDir === false || $realParent === false || $realBase === false || $realParent !== $realBase) {
                return;
            }

            foreach (scandir($realDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $realDir . DIRECTORY_SEPARATOR . $entry;

                if (is_link($path) || is_file($path)) {
                    @unlink($path);
                } elseif (is_dir($path)) {
                    foreach (scandir($path) ?: [] as $child) {
                        if ($child === '.' || $child === '..') {
                            continue;
                        }

                        $childPath = $path . DIRECTORY_SEPARATOR . $child;

                        if (is_link($childPath) || is_file($childPath)) {
                            @unlink($childPath);
                        }
                    }

                    @rmdir($path);
                }
            }

            @rmdir($realDir);
        } catch (Throwable) {
            // Cleanup must never throw.
        }
    }

    private function deleteFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
