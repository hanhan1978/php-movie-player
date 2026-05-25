<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class Frame
{
    private ?\FFI\CData $frame;

    public function __construct(
        private FFmpeg $ffmpeg,
        \FFI\CData $frame,
    ) {
        $this->frame = $frame;
    }

    public static function create(FFmpeg $ffmpeg): self
    {
        $frame = $ffmpeg->util()->av_frame_alloc();
        if (FFI::isNull($frame)) {
            throw new FFmpegException('av_frame_alloc failed');
        }

        return new self($ffmpeg, $frame);
    }

    public function width(): int
    {
        return (int) $this->frame()->width;
    }

    public function height(): int
    {
        return (int) $this->frame()->height;
    }

    public function format(): int
    {
        return (int) $this->frame()->format;
    }

    public function nbSamples(): int
    {
        return (int) $this->frame()->nb_samples;
    }

    public function pts(): int
    {
        return (int) $this->frame()->pts;
    }

    /**
     * @return array{0: \FFI\CData, 1: int}
     */
    public function plane(int $index): array
    {
        return [$this->frame()->data[$index], (int) $this->frame()->linesize[$index]];
    }

    public function dataPointer(): \FFI\CData
    {
        return $this->frame()->extended_data;
    }

    public function cdata(): \FFI\CData
    {
        return $this->frame();
    }

    public function refFrom(Frame $source): void
    {
        $this->unref();
        if ($this->ffmpeg->util()->av_frame_ref($this->frame(), $source->cdata()) < 0) {
            throw new FFmpegException('av_frame_ref failed');
        }
    }

    public function unref(): void
    {
        $this->ffmpeg->util()->av_frame_unref($this->frame());
    }

    public function destroy(): void
    {
        if ($this->frame === null) {
            return;
        }

        $frame = $this->frame;
        $this->ffmpeg->util()->av_frame_free(FFI::addr($frame));
        $this->frame = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    private function frame(): \FFI\CData
    {
        if ($this->frame === null) {
            throw new FFmpegException('Frame has already been destroyed.');
        }

        return $this->frame;
    }
}
