<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class SwsContext
{
    private ?\FFI\CData $context;

    private function __construct(
        private FFmpeg $ffmpeg,
        \FFI\CData $context,
    ) {
        $this->context = $context;
    }

    public static function create(
        FFmpeg $ffmpeg,
        int $sourceWidth,
        int $sourceHeight,
        int $sourceFormat,
        int $destinationWidth,
        int $destinationHeight,
        int $destinationFormat,
    ): self {
        $context = $ffmpeg->sws()->sws_getContext(
            $sourceWidth,
            $sourceHeight,
            $sourceFormat,
            $destinationWidth,
            $destinationHeight,
            $destinationFormat,
            2,
            null,
            null,
            null,
        );

        if (FFI::isNull($context)) {
            throw new FFmpegException('sws_getContext failed');
        }

        return new self($ffmpeg, $context);
    }

    public function scale(Frame $source, Frame $destination): void
    {
        $sourceFrame = $this->ffmpeg->sws()->cast('AVFrame *', $source->cdata());
        $destinationFrame = $this->ffmpeg->sws()->cast('AVFrame *', $destination->cdata());

        if ($this->ffmpeg->util()->av_frame_make_writable($destination->cdata()) < 0) {
            throw new FFmpegException('av_frame_make_writable failed');
        }

        $result = $this->ffmpeg->sws()->sws_scale(
            $this->context(),
            $this->ffmpeg->sws()->cast('const uint8_t *const *', $sourceFrame->data),
            $this->ffmpeg->sws()->cast('const int *', $sourceFrame->linesize),
            0,
            $source->height(),
            $this->ffmpeg->sws()->cast('uint8_t *const *', $destinationFrame->data),
            $this->ffmpeg->sws()->cast('int *', $destinationFrame->linesize),
        );

        if ($result < 0) {
            throw new FFmpegException('sws_scale failed');
        }
    }

    public function destroy(): void
    {
        if ($this->context === null) {
            return;
        }

        $this->ffmpeg->sws()->sws_freeContext($this->context);
        $this->context = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    private function context(): \FFI\CData
    {
        if ($this->context === null) {
            throw new FFmpegException('SwsContext has already been destroyed.');
        }

        return $this->context;
    }
}
