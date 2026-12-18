<?php

namespace Tests\Unit;

use App\Services\CallTranscription\GroqAudioPreparer;
use App\Services\CallTranscription\GroqAudioTooLargeException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Throwable;

class GroqAudioPreparerTest extends TestCase
{
    private GroqAudioPreparer $preparer;
    private ?string $workDir = null;
    private Container $previousContainer;
    private $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireFfmpeg();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstance(HttpFactory::class);
        $app->instance(HttpFactory::class, new HttpFactory());
        $app->instance('config', new Repository([
            'services' => [
                'groq' => [
                    'download_verify_ssl' => true,
                ],
            ],
        ]));

        $this->preparer = new GroqAudioPreparer();
        $this->workDir = $this->preparer->makeWorkDir();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->workDir !== null) {
                $this->preparer->removeDir($this->workDir);
            }
        } finally {
            Facade::clearResolvedInstance(HttpFactory::class);
            Facade::setFacadeApplication($this->previousFacadeApplication);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    public function test_probe_and_extract_channels_from_stereo_audio(): void
    {
        $stereo = $this->workDir . '/stereo.wav';
        $this->generateStereo($stereo);

        $metadata = $this->preparer->probe($stereo, 5);
        $this->assertSame(2, $metadata['channels']);
        $this->assertEqualsWithDelta(3.0, $metadata['duration'], 0.15);

        $left = $this->preparer->extractChannel($stereo, 0, 2, $this->workDir, 8000, 5);
        $right = $this->preparer->extractChannel($stereo, 1, 2, $this->workDir, 8000, 5);

        foreach ([$left, $right] as $channelFile) {
            $this->assertFileExists($channelFile);
            $json = $this->ffprobeJson($channelFile);
            $stream = $json['streams'][0] ?? [];

            $this->assertSame('flac', $stream['codec_name'] ?? null);
            $this->assertSame(1, (int) ($stream['channels'] ?? 0));
            $this->assertSame('8000', (string) ($stream['sample_rate'] ?? ''));
            $this->assertEqualsWithDelta(3.0, (float) ($json['format']['duration'] ?? 0), 0.15);
        }
    }

    public function test_extracted_channel_contains_only_its_own_side(): void
    {
        $leftOnly = $this->workDir . '/left-only.wav';

        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3:sample_rate=48000',
            '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono',
            '-filter_complex', '[0:a][1:a]amerge=inputs=2[out]',
            '-map', '[out]', '-t', '3', '-ac', '2', '-c:a', 'pcm_s16le',
            $leftOnly,
        ]);
        $process->setTimeout(20);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Could not generate the left-only fixture.');

        $left = $this->preparer->extractChannel($leftOnly, 0, 2, $this->workDir, 8000, 5);
        $right = $this->preparer->extractChannel($leftOnly, 1, 2, $this->workDir, 8000, 5);

        $leftVolume = $this->meanVolumeDb($left);
        $rightVolume = $this->meanVolumeDb($right);

        $this->assertGreaterThan(-30.0, $leftVolume);
        $this->assertLessThan(-80.0, $rightVolume);
    }

    public function test_mono_extraction_skips_pan_filter(): void
    {
        $mono = $this->workDir . '/mono.wav';

        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3:sample_rate=16000',
            '-ac', '1', '-c:a', 'pcm_s16le', $mono,
        ]);
        $process->setTimeout(20);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Could not generate the mono fixture.');

        $metadata = $this->preparer->probe($mono, 5);
        $this->assertSame(1, $metadata['channels']);

        $output = $this->preparer->extractChannel($mono, 0, 1, $this->workDir, 8000, 5);
        $json = $this->ffprobeJson($output);
        $stream = $json['streams'][0] ?? [];

        $this->assertSame('flac', $stream['codec_name'] ?? null);
        $this->assertSame(1, (int) ($stream['channels'] ?? 0));
        $this->assertSame('8000', (string) ($stream['sample_rate'] ?? ''));
    }

    public function test_download_with_http_fake_writes_file(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://audio.example/stream' => Http::response('fake-audio-bytes', 200, [
                'Content-Length' => '16',
            ]),
        ]);

        $path = $this->preparer->download('https://audio.example/stream', $this->workDir, 1000, 5);

        $this->assertFileExists($path);
        $this->assertSame('fake-audio-bytes', file_get_contents($path));
    }

    public function test_download_rejects_declared_content_length_above_limit(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://audio.example/stream' => Http::response('short', 200, [
                'Content-Length' => '500',
            ]),
        ]);

        $caught = null;

        try {
            $this->preparer->download('https://audio.example/stream', $this->workDir, 100, 5);
        } catch (GroqAudioTooLargeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(GroqAudioTooLargeException::class, $caught);
        $this->assertStringNotContainsString('https://', $caught->getMessage());
        $this->assertStringNotContainsString($this->workDir, $caught->getMessage());
    }

    public function test_download_rejects_actual_bytes_above_limit(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://audio.example/stream' => Http::response(str_repeat('a', 500)),
        ]);

        $caught = null;

        try {
            $this->preparer->download('https://audio.example/stream', $this->workDir, 100, 5);
        } catch (GroqAudioTooLargeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(GroqAudioTooLargeException::class, $caught);
        $this->assertStringNotContainsString('https://', $caught->getMessage());
        $this->assertStringNotContainsString($this->workDir, $caught->getMessage());
    }

    public function test_download_http_error_hides_body_and_url(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://audio.example/stream' => Http::response('secret-body', 500),
        ]);

        $caught = null;

        try {
            $this->preparer->download('https://audio.example/stream', $this->workDir, 1000, 5);
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertStringContainsString('500', $caught->getMessage());
        $this->assertStringNotContainsString('secret-body', $caught->getMessage());
        $this->assertStringNotContainsString('https://', $caught->getMessage());
    }

    public function test_download_connection_failure_logs_only_exception_class_and_hides_url(): void
    {
        $url = 'https://audio.example/private-download-token';
        $logger = new class {
            public array $warnings = [];

            public function warning($message, array $context = []): void
            {
                $this->warnings[] = ['message' => $message, 'context' => $context];
            }
        };
        Log::swap($logger);

        try {
            Http::preventStrayRequests();
            Http::fake([
                $url => function () use ($url) {
                    throw new ConnectionException('Could not connect to ' . $url);
                },
            ]);

            $caught = null;

            try {
                $this->preparer->download($url, $this->workDir, 1000, 5);
            } catch (\RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertSame('Audio download failed.', $caught->getMessage());
            $this->assertStringNotContainsString($url, $caught->getMessage());
            $this->assertCount(1, $logger->warnings);
            $this->assertSame('Groq audio download failed', $logger->warnings[0]['message']);
            $this->assertSame(['error' => 'ConnectionException'], $logger->warnings[0]['context']);

            $logged = json_encode($logger->warnings[0]);
            $this->assertStringNotContainsString($url, $logged);
            $this->assertStringNotContainsString('audio.example', $logged);
            $this->assertStringNotContainsString('Could not connect', $logged);
        } finally {
            Log::clearResolvedInstance('log');
        }
    }

    public function test_remove_dir_deletes_work_directory(): void
    {
        $dir = $this->preparer->makeWorkDir();
        $nested = $dir . '/nested';
        mkdir($nested, 0700, true);
        file_put_contents($dir . '/a.txt', 'a');
        file_put_contents($nested . '/b.txt', 'b');

        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));

        $this->preparer->removeDir($dir);

        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_remove_dir_is_silent_for_missing_directory(): void
    {
        $missing = sys_get_temp_dir() . '/fspbx-groq-missing-' . bin2hex(random_bytes(4));

        $this->preparer->removeDir($missing);

        $this->assertDirectoryDoesNotExist($missing);
    }

    public function test_remove_dir_refuses_directory_outside_make_work_dir_prefix(): void
    {
        $foreign = sys_get_temp_dir() . '/not-a-groq-work-dir-' . bin2hex(random_bytes(4));
        mkdir($foreign, 0700, true);
        file_put_contents($foreign . '/keep.txt', 'keep');

        try {
            $this->preparer->removeDir($foreign);
            $this->assertDirectoryExists($foreign);
            $this->assertFileExists($foreign . '/keep.txt');
        } finally {
            @unlink($foreign . '/keep.txt');
            @rmdir($foreign);
        }
    }

    private function requireFfmpeg(): void
    {
        foreach ([['ffmpeg', '-version'], ['ffprobe', '-version']] as $command) {
            try {
                $process = new Process($command);
                $process->setTimeout(5);
                $process->run();

                if (!$process->isSuccessful()) {
                    $this->markTestSkipped('ffmpeg/ffprobe is not available.');
                }
            } catch (Throwable) {
                $this->markTestSkipped('ffmpeg/ffprobe is not available.');
            }
        }
    }

    private function generateStereo(string $output): void
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3:sample_rate=48000',
            '-f', 'lavfi', '-i', 'sine=frequency=880:duration=3:sample_rate=48000',
            '-filter_complex', '[0:a][1:a]amerge=inputs=2[out]',
            '-map', '[out]', '-ac', '2', '-c:a', 'pcm_s16le',
            $output,
        ]);
        $process->setTimeout(20);
        $process->run();

        $this->assertTrue($process->isSuccessful(), 'Could not generate the stereo fixture.');
    }

    private function ffprobeJson(string $file): array
    {
        $process = new Process([
            'ffprobe', '-v', 'error',
            '-show_entries', 'stream=codec_name,channels,sample_rate:format=duration',
            '-of', 'json',
            $file,
        ]);
        $process->setTimeout(5);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'ffprobe failed for extracted audio.');

        return json_decode($process->getOutput(), true) ?: [];
    }

    private function meanVolumeDb(string $file): float
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-hide_banner', '-i', $file,
            '-af', 'volumedetect', '-f', 'null', '-',
        ]);
        $process->setTimeout(10);
        $process->run();

        if (preg_match('/mean_volume:\s*(-?[0-9.]+)\s*dB/', $process->getErrorOutput(), $matches) !== 1) {
            $this->fail('Could not parse volumedetect output.');
        }

        return (float) $matches[1];
    }
}
