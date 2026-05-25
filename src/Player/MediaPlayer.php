<?php
declare(strict_types=1);

namespace Player;

use Audio\AudioStream;
use FFmpeg\CodecContext;
use FFmpeg\FFmpeg;
use FFmpeg\FormatContext;
use FFmpeg\Frame;
use FFmpeg\Packet;
use FFmpeg\SwsContext;
use FFmpeg\SwrContext;
use SDL3\BlendMode;
use SDL3\Color;
use SDL3\Event\KeyDownEvent;
use SDL3\Event\MouseButtonDownEvent;
use SDL3\Event\MouseButtonUpEvent;
use SDL3\Event\MouseMotionEvent;
use SDL3\Event\QuitEvent;
use SDL3\Rect;
use SDL3\Renderer;
use SDL3\SDL;
use SDL3\TTF\Font;
use SDL3\TTF\TTF;
use SDL3\Texture;
use SDL3\Window;
use SDL3\WindowFlag;

final class MediaPlayer
{
    private const KEY_ESCAPE = 0x0000001b;
    private const KEY_SPACE = 0x00000020;
    private const KEY_Q = 0x00000071;
    private const KEY_LEFT = 0x40000050;
    private const KEY_RIGHT = 0x4000004f;

    private const AVERROR_EOF = -541478725;
    private const CONTROL_HEIGHT = 128;
    private const MAX_PENDING_VIDEO_FRAMES = 24;
    private const VIDEO_AHEAD_TOLERANCE_SECONDS = 0.01;
    private const MAX_AUDIO_LEAD_SECONDS = 1.25;

    private SDL $sdl;
    private TTF $ttf;
    private ?Font $font = null;
    private Window $window;
    private Renderer $renderer;
    private FFmpeg $ffmpeg;
    private FormatContext $formatContext;
    private ?CodecContext $videoDecoder = null;
    private ?CodecContext $audioDecoder = null;
    private ?SwsContext $videoScaler = null;
    private ?SwrContext $audioResampler = null;
    private ?AudioStream $audioStream = null;
    private ?Texture $videoTexture = null;
    private ?Frame $decodedVideoFrame = null;
    private ?Frame $convertedVideoFrame = null;
    private ?Frame $decodedAudioFrame = null;
    /**
     * @var array<int, array{frame: Frame, pts: float}>
     */
    private array $pendingVideoFrames = [];
    private ?Packet $packet = null;
    private int $videoStreamIndex = -1;
    private int $audioStreamIndex = -1;
    private int $videoWidth = 0;
    private int $videoHeight = 0;
    private float $durationSeconds = 0.0;
    private bool $running = false;
    private bool $paused = false;
    private bool $demuxEof = false;
    private bool $videoDrained = false;
    private bool $audioDrained = false;
    private bool $dragging = false;
    private float $positionSeconds = 0.0;
    private float $clockBaseSeconds = 0.0;
    private int $clockBaseTicks = 0;
    private float $audioClockSeconds = 0.0;
    private ?float $pendingSeekSeconds = null;

    public function run(string $path): void
    {
        $this->sdl = SDL::init(SDL::INIT_VIDEO | SDL::INIT_AUDIO);
        $this->ttf = TTF::init($this->sdl);
        $this->font = $this->openFont($this->ttf);
        $this->ffmpeg = FFmpeg::load();
        $this->formatContext = FormatContext::open($this->ffmpeg, $path);

        $this->videoStreamIndex = $this->formatContext->findBestVideoStream();
        $this->audioStreamIndex = $this->safeBestAudioStream();

        if ($this->videoStreamIndex < 0) {
            throw new \RuntimeException('No video stream found.');
        }

        $videoParameters = $this->formatContext->streamParameters($this->videoStreamIndex);
        $this->videoWidth = (int) $videoParameters->width;
        $this->videoHeight = (int) $videoParameters->height;

        $this->videoDecoder = CodecContext::open($this->ffmpeg, $this->videoStreamIndex, $videoParameters);
        $this->decodedVideoFrame = Frame::create($this->ffmpeg);
        $this->convertedVideoFrame = Frame::create($this->ffmpeg);
        $this->prepareConvertedVideoFrame($this->videoWidth, $this->videoHeight);

        $this->window = new Window($this->sdl, 'PHP Media Player', 1280, 720, []);
        $this->renderer = $this->window->createRenderer();
        $this->renderer->setDrawBlendMode(BlendMode::Blend);

        $this->videoTexture = $this->renderer->createYUVTexture($this->videoWidth, $this->videoHeight);

        if ($this->audioStreamIndex >= 0) {
            $audioParameters = $this->formatContext->streamParameters($this->audioStreamIndex);
            $this->audioDecoder = CodecContext::open($this->ffmpeg, $this->audioStreamIndex, $audioParameters);
            $this->decodedAudioFrame = Frame::create($this->ffmpeg);
            $audioChannels = max(1, (int) $audioParameters->ch_layout->nb_channels);
            $audioSampleRate = max(1, (int) $audioParameters->sample_rate);
            $this->audioStream = AudioStream::openPlayback(
                $this->sdlSampleFormatToSdl($this->ffmpeg->sampleFormat('flt')),
                $audioChannels,
                $audioSampleRate,
            );
            $this->audioResampler = SwrContext::create(
                $this->ffmpeg,
                $this->ffmpeg->sampleFormat('flt'),
                $audioChannels,
                $audioSampleRate,
                (int) $audioParameters->format,
                $audioChannels,
                $audioSampleRate,
            );
        }

        $this->packet = Packet::create($this->ffmpeg);
        $this->durationSeconds = max(
            $this->formatContext->streamDurationSeconds($this->videoStreamIndex),
            $this->audioStreamIndex >= 0 ? $this->formatContext->streamDurationSeconds($this->audioStreamIndex) : 0.0,
        );

        $this->running = true;
        $this->paused = false;
        $this->clockBaseTicks = $this->sdl->ticks();
        $this->clockBaseSeconds = 0.0;
        $this->audioClockSeconds = 0.0;
        $this->positionSeconds = 0.0;

        try {
            while ($this->running) {
                $this->handleEvents();

                if ($this->pendingSeekSeconds !== null) {
                    $this->performSeek($this->pendingSeekSeconds);
                    $this->pendingSeekSeconds = null;
                    $this->drawScene();
                    continue;
                }

                if ($this->paused) {
                    $this->drawScene();
                    $this->sdl->delay(10);
                    continue;
                }

                if ($this->audioStream !== null && $this->queuedAudioSeconds() > self::MAX_AUDIO_LEAD_SECONDS) {
                    $this->flushPendingVideoFrames();
                    $this->drawScene();
                    $this->sdl->delay(5);
                    continue;
                }

                $this->flushPendingVideoFrames();

                $waitMilliseconds = $this->videoFrameWaitMilliseconds();
                if ($waitMilliseconds > 0) {
                    $this->drawScene();
                    $this->sdl->delay($waitMilliseconds);
                    continue;
                }

                if ($this->demuxEof) {
                    $this->drainDecoders();
                    $this->flushPendingVideoFrames();
                    $this->drawScene();
                    if (
                        $this->videoDrained
                        && $this->audioDrained
                        && ($this->audioStream === null || $this->audioStream->queuedBytes() === 0)
                        && $this->pendingVideoFrames === []
                    ) {
                        break;
                    }

                    $this->sdl->delay(5);
                    continue;
                }

                $this->packet->unref();
                $read = $this->formatContext->readPacket($this->packet);
                if ($read < 0) {
                    $this->demuxEof = true;
                    if ($this->videoDecoder !== null) {
                        $this->videoDecoder->drain();
                    }
                    if ($this->audioDecoder !== null) {
                        $this->audioDecoder->drain();
                    }
                    continue;
                }

                if ($this->packet->streamIndex() === $this->videoStreamIndex) {
                    $this->decodeVideoPacket();
                } elseif ($this->packet->streamIndex() === $this->audioStreamIndex) {
                    $this->decodeAudioPacket();
                }

                $this->drawScene();
            }
        } finally {
            $this->closeResources();
        }
    }

    private function safeBestAudioStream(): int
    {
        try {
            return $this->formatContext->findBestAudioStream();
        } catch (\Throwable) {
            return -1;
        }
    }

    private function handleEvents(): void
    {
        foreach ($this->sdl->pollEvents() as $event) {
            if ($event instanceof QuitEvent) {
                $this->running = false;
                return;
            }

            if ($event instanceof KeyDownEvent && !$event->repeat) {
                $this->handleKeyDown($event->keycode);
                continue;
            }

            if ($event instanceof MouseButtonDownEvent && (int) $event->button === 1) {
                $this->dragging = true;
                $this->pendingSeekSeconds = $this->seekFromCoordinates($event->x);
                continue;
            }

            if ($event instanceof MouseButtonUpEvent && (int) $event->button === 1) {
                $this->dragging = false;
                continue;
            }

            if ($event instanceof MouseMotionEvent && $this->dragging) {
                $this->pendingSeekSeconds = $this->seekFromCoordinates($event->x);
            }
        }
    }

    private function handleKeyDown(int $keycode): void
    {
        if ($keycode === self::KEY_ESCAPE || $keycode === self::KEY_Q) {
            $this->running = false;
            return;
        }

        if ($keycode === self::KEY_SPACE) {
            $this->togglePause();
            return;
        }

        if ($keycode === self::KEY_LEFT) {
            $this->pendingSeekSeconds = max(0.0, $this->currentPositionSeconds() - 10.0);
            return;
        }

        if ($keycode === self::KEY_RIGHT) {
            $this->pendingSeekSeconds = min($this->durationSeconds, $this->currentPositionSeconds() + 10.0);
            return;
        }
    }

    private function togglePause(): void
    {
        $current = $this->currentPositionSeconds();
        $this->positionSeconds = $current;

        if ($this->paused) {
            $this->paused = false;
            $this->clockBaseSeconds = $current;
            $this->clockBaseTicks = $this->sdl->ticks();
            return;
        }

        $this->paused = true;
    }

    private function performSeek(float $seconds): void
    {
        $seconds = max(0.0, min($this->durationSeconds, $seconds));

        $targetStream = $this->videoStreamIndex >= 0 ? $this->videoStreamIndex : $this->audioStreamIndex;
        if ($targetStream >= 0) {
            $this->formatContext->seekToSeconds($targetStream, $seconds);
        }

        $this->videoDecoder?->flushBuffers();
        $this->audioDecoder?->flushBuffers();
        $this->audioStream?->clear();
        $this->positionSeconds = $seconds;
        $this->clockBaseSeconds = $seconds;
        $this->clockBaseTicks = $this->sdl->ticks();
        $this->audioClockSeconds = $seconds;
        $this->demuxEof = false;
        $this->videoDrained = false;
        $this->audioDrained = false;
    }

    private function decodeVideoPacket(): void
    {
        if ($this->videoDecoder === null || $this->decodedVideoFrame === null) {
            return;
        }

        $this->videoDecoder->sendPacket($this->packet);

        while (true) {
            $result = $this->videoDecoder->receiveFrame($this->decodedVideoFrame);
            if ($this->isAgain($result) || $result === self::AVERROR_EOF) {
                break;
            }

            if ($result < 0) {
                throw new \RuntimeException('Video decode failed: ' . $this->ffmpeg->error($result));
            }

            $this->queueVideoFrame($this->decodedVideoFrame);
            $this->decodedVideoFrame->unref();
        }
    }

    private function decodeAudioPacket(): void
    {
        if ($this->audioDecoder === null || $this->decodedAudioFrame === null || $this->audioStream === null || $this->audioResampler === null) {
            return;
        }

        $this->audioDecoder->sendPacket($this->packet);

        while (true) {
            $result = $this->audioDecoder->receiveFrame($this->decodedAudioFrame);
            if ($this->isAgain($result) || $result === self::AVERROR_EOF) {
                break;
            }

            if ($result < 0) {
                throw new \RuntimeException('Audio decode failed: ' . $this->ffmpeg->error($result));
            }

            [$buffer, $length] = $this->audioResampler->convert($this->decodedAudioFrame);
            $this->audioStream->putBuffer($buffer, $length);
            $this->audioClockSeconds = max(
                $this->audioClockSeconds,
                $this->framePtsSecondsForStream($this->decodedAudioFrame, $this->audioStreamIndex) + $this->audioBufferSeconds($length),
            );
            $this->decodedAudioFrame->unref();
        }
    }

    private function drainDecoders(): void
    {
        if ($this->videoDecoder !== null && $this->decodedVideoFrame !== null && !$this->videoDrained) {
            while (true) {
                $result = $this->videoDecoder->receiveFrame($this->decodedVideoFrame);
                if ($this->isAgain($result)) {
                    break;
                }
                if ($result === self::AVERROR_EOF) {
                    $this->videoDrained = true;
                    break;
                }
                if ($result < 0) {
                    throw new \RuntimeException('Video drain failed: ' . $this->ffmpeg->error($result));
                }

                $this->queueVideoFrame($this->decodedVideoFrame);
                $this->decodedVideoFrame->unref();
            }
        } else {
            $this->videoDrained = true;
        }

        if ($this->audioDecoder !== null && $this->decodedAudioFrame !== null && !$this->audioDrained) {
            while (true) {
                $result = $this->audioDecoder->receiveFrame($this->decodedAudioFrame);
                if ($this->isAgain($result)) {
                    break;
                }
                if ($result === self::AVERROR_EOF) {
                    $this->audioDrained = true;
                    break;
                }
                if ($result < 0) {
                    throw new \RuntimeException('Audio drain failed: ' . $this->ffmpeg->error($result));
                }

                if ($this->audioResampler !== null && $this->audioStream !== null) {
                    [$buffer, $length] = $this->audioResampler->convert($this->decodedAudioFrame);
                    $this->audioStream->putBuffer($buffer, $length);
                    $this->audioClockSeconds = max(
                        $this->audioClockSeconds,
                        $this->framePtsSecondsForStream($this->decodedAudioFrame, $this->audioStreamIndex) + $this->audioBufferSeconds($length),
                    );
                }
                $this->decodedAudioFrame->unref();
            }
        } else {
            $this->audioDrained = true;
        }
    }

    private function presentVideoFrame(Frame $frame): void
    {
        $ptsSeconds = $this->framePtsSeconds($frame);
        $this->positionSeconds = $ptsSeconds;

        if ($this->videoScaler === null || $frame->width() !== $this->videoWidth || $frame->height() !== $this->videoHeight) {
            $this->recreateVideoPipeline($frame->width(), $frame->height(), $frame->format());
        }

        $this->videoScaler?->scale($frame, $this->convertedVideoFrame);

        [$yPlane, $yPitch] = $this->convertedVideoFrame->plane(0);
        [$uPlane, $uPitch] = $this->convertedVideoFrame->plane(1);
        [$vPlane, $vPitch] = $this->convertedVideoFrame->plane(2);
        $this->videoTexture?->updateYUV($yPlane, $yPitch, $uPlane, $uPitch, $vPlane, $vPitch);
    }

    private function queueVideoFrame(Frame $frame): void
    {
        $queuedFrame = Frame::create($this->ffmpeg);
        $queuedFrame->refFrom($frame);
        $this->pendingVideoFrames[] = [
            'frame' => $queuedFrame,
            'pts' => $this->framePtsSeconds($queuedFrame),
        ];

        if (count($this->pendingVideoFrames) > self::MAX_PENDING_VIDEO_FRAMES) {
            $oldest = array_shift($this->pendingVideoFrames);
            if (is_array($oldest) && isset($oldest['frame']) && $oldest['frame'] instanceof Frame) {
                $oldest['frame']->destroy();
            }
        }
    }

    private function flushPendingVideoFrames(): void
    {
        if ($this->pendingVideoFrames === []) {
            return;
        }

        $current = $this->currentPositionSeconds();

        while ($this->pendingVideoFrames !== []) {
            $next = $this->pendingVideoFrames[0];
            if ($next['pts'] > $current + self::VIDEO_AHEAD_TOLERANCE_SECONDS) {
                break;
            }

            $candidate = array_shift($this->pendingVideoFrames);
            if (is_array($candidate) && isset($candidate['frame']) && $candidate['frame'] instanceof Frame) {
                $this->presentVideoFrame($candidate['frame']);
                $candidate['frame']->destroy();
                return;
            }
        }
    }

    private function videoFrameWaitMilliseconds(): int
    {
        if ($this->pendingVideoFrames === []) {
            return 0;
        }

        $current = $this->currentPositionSeconds();
        $nextPts = $this->pendingVideoFrames[0]['pts'];
        $delta = $nextPts - $current;

        if ($delta <= self::VIDEO_AHEAD_TOLERANCE_SECONDS) {
            return 0;
        }

        return max(1, min(16, (int) floor(($delta * 1000.0) - 1.0)));
    }

    private function recreateVideoPipeline(int $width, int $height, int $sourceFormat): void
    {
        $this->videoWidth = $width;
        $this->videoHeight = $height;

        $this->videoTexture?->destroy();
        $this->videoTexture = $this->renderer->createYUVTexture($width, $height);

        $this->videoScaler?->destroy();
        $this->videoScaler = SwsContext::create(
            $this->ffmpeg,
            $width,
            $height,
            $sourceFormat,
            $width,
            $height,
            $this->ffmpeg->pixelFormat('yuv420p'),
        );

        $this->prepareConvertedVideoFrame($width, $height);
    }

    private function prepareConvertedVideoFrame(int $width, int $height): void
    {
        if ($this->convertedVideoFrame === null) {
            return;
        }

        $this->convertedVideoFrame->unref();
        $frame = $this->convertedVideoFrame->cdata();
        $frame->format = $this->ffmpeg->pixelFormat('yuv420p');
        $frame->width = $width;
        $frame->height = $height;
        if ($this->ffmpeg->util()->av_frame_get_buffer($frame, 32) < 0) {
            throw new \RuntimeException('av_frame_get_buffer failed for video frame');
        }
    }

    private function currentPositionSeconds(): float
    {
        if ($this->paused) {
            return $this->positionSeconds;
        }

        if ($this->audioStream !== null) {
            return max(0.0, $this->audioClockSeconds - $this->queuedAudioSeconds());
        }

        $elapsed = $this->sdl->ticks() - $this->clockBaseTicks;

        return $this->clockBaseSeconds + ($elapsed / 1000.0);
    }

    private function framePtsSeconds(Frame $frame): float
    {
        return $this->framePtsSecondsForStream($frame, $this->videoStreamIndex);
    }

    private function framePtsSecondsForStream(Frame $frame, int $streamIndex): float
    {
        if ($streamIndex < 0) {
            return $this->currentPositionSeconds();
        }

        [$num, $den] = $this->formatContext->streamTimeBase($streamIndex);
        if ($num === 0 || $den === 0) {
            return $this->currentPositionSeconds();
        }

        $pts = $frame->pts();
        if ($pts < 0) {
            return $this->currentPositionSeconds();
        }

        return ($pts * $num) / $den;
    }

    private function queuedAudioSeconds(): float
    {
        if ($this->audioStream === null) {
            return 0.0;
        }

        $sampleFormat = $this->sdlSampleFormatToFfmpeg($this->audioStream->format());
        $bytesPerSample = max(1, $this->ffmpeg->sampleFormatBytes($sampleFormat));
        $bytesPerSecond = max(
            1,
            $bytesPerSample * max(1, $this->audioStream->channels()) * max(1, $this->audioStream->sampleRate()),
        );

        return $this->audioStream->queuedBytes() / $bytesPerSecond;
    }

    private function audioBufferSeconds(int $bytes): float
    {
        if ($this->audioStream === null) {
            return 0.0;
        }

        $sampleFormat = $this->sdlSampleFormatToFfmpeg($this->audioStream->format());
        $bytesPerSample = max(1, $this->ffmpeg->sampleFormatBytes($sampleFormat));
        $bytesPerSecond = max(
            1,
            $bytesPerSample * max(1, $this->audioStream->channels()) * max(1, $this->audioStream->sampleRate()),
        );

        return $bytes / $bytesPerSecond;
    }

    private function seekFromCoordinates(float $x): float
    {
        $bar = $this->progressGeometry();
        $relative = max(0.0, min(1.0, ($x - $bar['x']) / max(1.0, $bar['w'])));

        return $relative * $this->durationSeconds;
    }

    private function drawScene(): void
    {
        [$windowWidth, $windowHeight] = $this->window->getSizeInPixels();
        $controlsTop = max(0, $windowHeight - self::CONTROL_HEIGHT);

        $this->renderer->setDrawColor(6, 7, 10, 255);
        $this->renderer->clear();

        $this->renderer->setDrawColor(0, 0, 0, 255);
        $this->renderer->fillRect(new Rect(0, 0, (float) $windowWidth, (float) $controlsTop));

        if ($this->videoTexture !== null && $this->videoWidth > 0 && $this->videoHeight > 0) {
            $videoRect = $this->fitRect($windowWidth, $controlsTop, $this->videoWidth, $this->videoHeight);
            $this->renderer->renderTexture($this->videoTexture, null, $videoRect);
        }

        $this->renderer->setDrawColor(15, 17, 22, 255);
        $this->renderer->fillRect(new Rect(0, (float) $controlsTop, (float) $windowWidth, (float) self::CONTROL_HEIGHT));
        $this->renderer->setDrawColor(31, 36, 44, 255);
        $this->renderer->fillRect(new Rect(0, (float) $controlsTop, (float) $windowWidth, 1.0));

        $this->drawTexts($windowWidth, $controlsTop);
        $this->drawProgressBar($windowWidth, $windowHeight, $controlsTop);

        $this->renderer->present();
    }

    private function drawTexts(int $windowWidth, int $controlsTop): void
    {
        if ($this->font === null) {
            return;
        }

        $labelColor = new Color(230, 233, 238, 255);
        $mutedColor = new Color(140, 148, 160, 255);

        $playLabel = $this->paused ? 'PAUSE' : 'PLAYING';
        $this->drawText($playLabel, 24, $controlsTop + 18, $labelColor);
        $this->drawText($this->timeLabel(), $windowWidth - 260, $controlsTop + 18, $labelColor);
        $this->drawText('Space pause  Q quit  <-/-> seek', 24, $controlsTop + 64, $mutedColor);
    }

    private function drawProgressBar(int $windowWidth, int $windowHeight, int $controlsTop): void
    {
        $bar = $this->progressGeometry();
        $ratio = $this->durationSeconds > 0.0 ? max(0.0, min(1.0, $this->currentPositionSeconds() / $this->durationSeconds)) : 0.0;

        $this->renderer->setDrawColor(57, 63, 74, 255);
        $this->renderer->fillRect(new Rect($bar['x'], $bar['y'], $bar['w'], $bar['h']));
        $this->renderer->setDrawColor(80, 200, 255, 255);
        $this->renderer->fillRect(new Rect($bar['x'], $bar['y'], $bar['w'] * $ratio, $bar['h']));
        $this->renderer->setDrawColor(130, 220, 255, 255);
        $this->renderer->fillRect(new Rect($bar['x'] + ($bar['w'] * $ratio) - 1.5, $bar['y'] - 4, 3.0, $bar['h'] + 8));
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}
     */
    private function progressGeometry(): array
    {
        [$currentWindowWidth, $windowHeight] = $this->window->getSizeInPixels();

        return [
            'x' => 95.0,
            'y' => (float) (max(0, $windowHeight - self::CONTROL_HEIGHT) + 36),
            'w' => max(0.0, (float) $currentWindowWidth - 190.0),
            'h' => 5.0,
        ];
    }

    private function fitRect(int $windowWidth, int $availableHeight, int $contentWidth, int $contentHeight): Rect
    {
        if ($contentWidth <= 0 || $contentHeight <= 0) {
            return new Rect(0, 0, (float) $windowWidth, (float) $availableHeight);
        }

        $scale = min($windowWidth / $contentWidth, max(1, $availableHeight) / $contentHeight);
        $drawWidth = (float) ($contentWidth * $scale);
        $drawHeight = (float) ($contentHeight * $scale);

        return new Rect(
            (float) (($windowWidth - $drawWidth) / 2),
            (float) ((max(0, $availableHeight) - $drawHeight) / 2),
            $drawWidth,
            $drawHeight,
        );
    }

    private function drawText(string $text, float $x, float $y, Color $color): void
    {
        if ($this->font === null) {
            return;
        }

        $surface = $this->font->renderTextBlended($text, $color);
        $texture = $this->renderer->createTextureFromSurface($surface);
        [$width, $height] = $texture->getSize();
        $this->renderer->renderTexture($texture, null, new Rect($x, $y, (float) $width, (float) $height));
        $texture->destroy();
        $surface->destroy();
    }

    private function timeLabel(): string
    {
        return sprintf('%s / %s', $this->formatSeconds($this->currentPositionSeconds()), $this->formatSeconds($this->durationSeconds));
    }

    private function formatSeconds(float $seconds): string
    {
        $seconds = max(0.0, $seconds);
        $whole = (int) floor($seconds);
        $minutes = intdiv($whole, 60);
        $rest = $whole % 60;

        return sprintf('%02d:%02d', $minutes, $rest);
    }

    private function sdlSampleFormatToFfmpeg(int $sdlFormat): int
    {
        return match ($sdlFormat) {
            0x8010, 0x9010 => $this->ffmpeg->sampleFormat('s16'),
            0x8120, 0x9120 => $this->ffmpeg->sampleFormat('flt'),
            default => $this->ffmpeg->sampleFormat('s16'),
        };
    }

    private function sdlSampleFormatToSdl(int $ffmpegSampleFormat): int
    {
        return match ($ffmpegSampleFormat) {
            $this->ffmpeg->sampleFormat('flt') => 0x8120,
            $this->ffmpeg->sampleFormat('s16') => 0x8010,
            default => 0x8120,
        };
    }

    private function isAgain(int $result): bool
    {
        return in_array($result, [-11, -35], true);
    }

    private function openFont(TTF $ttf): Font
    {
        $paths = [
            '/System/Library/Fonts/Supplemental/Arial Unicode.ttf',
            '/System/Library/Fonts/Helvetica.ttc',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
        ];

        foreach ($paths as $path) {
            if (is_file($path)) {
                return new Font($ttf, $path, 18.0);
            }
        }

        throw new \RuntimeException('No usable system font was found.');
    }

    private function closeResources(): void
    {
        $this->packet?->destroy();
        $this->decodedVideoFrame?->destroy();
        $this->convertedVideoFrame?->destroy();
        $this->decodedAudioFrame?->destroy();
        $this->videoDecoder?->close();
        $this->audioDecoder?->close();
        $this->audioResampler?->destroy();
        $this->audioStream?->destroy();
        $this->videoScaler?->destroy();
        $this->videoTexture?->destroy();
        $this->font?->close();
        $this->ttf->quit();
        $this->window?->destroy();
        $this->sdl->quit();
    }
}
