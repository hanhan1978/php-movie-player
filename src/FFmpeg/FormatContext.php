<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class FormatContext
{
    private ?\FFI\CData $context;

    private function __construct(
        private FFmpeg $ffmpeg,
        \FFI\CData $context,
    ) {
        $this->context = $context;
    }

    public static function open(FFmpeg $ffmpeg, string $path): self
    {
        $context = $ffmpeg->format()->new('AVFormatContext *');
        if ($ffmpeg->format()->avformat_open_input(FFI::addr($context), $path, null, null) < 0) {
            throw new FFmpegException('avformat_open_input failed');
        }

        if ($ffmpeg->format()->avformat_find_stream_info($context, null) < 0) {
            throw new FFmpegException('avformat_find_stream_info failed');
        }

        return new self($ffmpeg, $context);
    }

    public function findBestVideoStream(): int
    {
        return (int) $this->ffmpeg->format()->av_find_best_stream(
            $this->context(),
            FFmpegMediaType::Video,
            -1,
            -1,
            null,
            0,
        );
    }

    public function findBestAudioStream(): int
    {
        return (int) $this->ffmpeg->format()->av_find_best_stream(
            $this->context(),
            FFmpegMediaType::Audio,
            -1,
            -1,
            null,
            0,
        );
    }

    public function readPacket(Packet $packet): int
    {
        $formatPacket = $this->ffmpeg->format()->cast('AVPacket *', $packet->cdata());

        return (int) $this->ffmpeg->format()->av_read_frame($this->context(), $formatPacket);
    }

    public function seekToSeconds(int $streamIndex, float $seconds): void
    {
        $streamTimeBase = $this->streamTimeBase($streamIndex);
        if ($streamTimeBase[1] === 0) {
            return;
        }

        $timestamp = (int) round($seconds * $streamTimeBase[1] / $streamTimeBase[0]);
        if ($this->ffmpeg->format()->av_seek_frame($this->context(), $streamIndex, $timestamp, 0) < 0) {
            throw new FFmpegException('av_seek_frame failed');
        }
    }

    public function streamParameters(int $index): \FFI\CData
    {
        return $this->streamAt($index)->codecpar;
    }

    /**
     * @return array{0:int, 1:int}
     */
    public function streamTimeBase(int $index): array
    {
        $timeBase = $this->streamAt($index)->time_base;

        return [(int) $timeBase->num, (int) $timeBase->den];
    }

    public function streamDurationSeconds(int $index): float
    {
        $stream = $this->streamAt($index);
        if ($stream->duration <= 0) {
            return 0.0;
        }

        return ($stream->duration * $stream->time_base->num) / $stream->time_base->den;
    }

    public function close(): void
    {
        if ($this->context === null) {
            return;
        }

        $context = $this->context;
        $this->ffmpeg->format()->avformat_close_input(FFI::addr($context));
        $this->context = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function context(): \FFI\CData
    {
        if ($this->context === null) {
            throw new FFmpegException('Format context has already been closed.');
        }

        return $this->context;
    }

    private function streamAt(int $index): \FFI\CData
    {
        $context = $this->context();
        if ($index < 0 || $index >= $context->nb_streams) {
            throw new FFmpegException('Invalid stream index.');
        }

        return $context->streams[$index];
    }
}

final class FFmpegMediaType
{
    public const Video = 0;
    public const Audio = 1;
}
