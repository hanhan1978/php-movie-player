<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class SwrContext
{
    private ?\FFI\CData $context;

    private function __construct(
        private FFmpeg $ffmpeg,
        \FFI\CData $context,
        private int $inputChannels,
        private int $outputChannels,
        private int $outputSampleFormat,
        private int $outputSampleRate,
        private int $inputSampleRate,
    ) {
        $this->context = $context;
    }

    public static function create(
        FFmpeg $ffmpeg,
        int $outputSampleFormat,
        int $outputChannels,
        int $outputSampleRate,
        int $inputSampleFormat,
        int $inputChannels,
        int $inputSampleRate,
    ): self {
        $outputLayoutSource = $ffmpeg->util()->new('AVChannelLayout');
        $inputLayoutSource = $ffmpeg->util()->new('AVChannelLayout');
        $ffmpeg->util()->av_channel_layout_default(FFI::addr($outputLayoutSource), $outputChannels);
        $ffmpeg->util()->av_channel_layout_default(FFI::addr($inputLayoutSource), $inputChannels);

        $outputLayout = $ffmpeg->swr()->new('AVChannelLayout');
        $inputLayout = $ffmpeg->swr()->new('AVChannelLayout');
        FFI::memcpy(FFI::addr($outputLayout), FFI::addr($outputLayoutSource), FFI::sizeof($outputLayout));
        FFI::memcpy(FFI::addr($inputLayout), FFI::addr($inputLayoutSource), FFI::sizeof($inputLayout));

        $context = $ffmpeg->swr()->new('SwrContext *');
        $result = $ffmpeg->swr()->swr_alloc_set_opts2(
            FFI::addr($context),
            FFI::addr($outputLayout),
            $outputSampleFormat,
            $outputSampleRate,
            FFI::addr($inputLayout),
            $inputSampleFormat,
            $inputSampleRate,
            0,
            null,
        );

        $ffmpeg->util()->av_channel_layout_uninit(FFI::addr($outputLayoutSource));
        $ffmpeg->util()->av_channel_layout_uninit(FFI::addr($inputLayoutSource));

        if ($result < 0 || FFI::isNull($context)) {
            throw new FFmpegException('swr_alloc_set_opts failed');
        }

        if ($ffmpeg->swr()->swr_init($context) < 0) {
            throw new FFmpegException('swr_init failed');
        }

        return new self($ffmpeg, $context, $inputChannels, $outputChannels, $outputSampleFormat, $outputSampleRate, $inputSampleRate);
    }

    /**
     * @return array{0: \FFI\CData, 1: int}
     */
    public function convert(Frame $frame): array
    {
        $inSamples = $frame->nbSamples();
        $delay = (int) $this->ffmpeg->swr()->swr_get_delay($this->context(), $this->inputSampleRate);
        $outSamples = (int) ceil((($delay + $inSamples) * $this->outputSampleRate) / max(1, $this->inputSampleRate));

        $bufferSize = $this->bufferSize($outSamples);
        $buffer = $this->ffmpeg->util()->new("uint8_t[$bufferSize]");
        $inputPlanes = $this->ffmpeg->swr()->cast('const uint8_t *const *', $frame->dataPointer());
        $outputBuffer = $this->ffmpeg->swr()->cast('uint8_t *', FFI::addr($buffer[0]));
        $outputPlanes = $this->ffmpeg->swr()->new('uint8_t *[1]');
        $outputPlanes[0] = $outputBuffer;
        $converted = $this->ffmpeg->swr()->swr_convert(
            $this->context(),
            $outputPlanes,
            $outSamples,
            $inputPlanes,
            $inSamples,
        );

        if ($converted < 0) {
            throw new FFmpegException('swr_convert failed');
        }

        return [$buffer, $converted * $this->outputChannels * $this->ffmpeg->util()->av_get_bytes_per_sample($this->outputSampleFormat)];
    }

    public function destroy(): void
    {
        if ($this->context === null) {
            return;
        }

        $context = $this->context;
        $this->ffmpeg->swr()->swr_free(FFI::addr($context));
        $this->context = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    private function bufferSize(int $samples): int
    {
        $size = $this->ffmpeg->util()->av_samples_get_buffer_size(null, $this->outputChannels, $samples, $this->outputSampleFormat, 1);
        if ($size < 0) {
            throw new FFmpegException('av_samples_get_buffer_size failed');
        }

        return (int) $size;
    }

    private function context(): \FFI\CData
    {
        if ($this->context === null) {
            throw new FFmpegException('SwrContext has already been destroyed.');
        }

        return $this->context;
    }
}
