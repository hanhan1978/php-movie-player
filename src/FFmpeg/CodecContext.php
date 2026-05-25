<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class CodecContext
{
    private ?\FFI\CData $context;

    private function __construct(
        private FFmpeg $ffmpeg,
        private int $streamIndex,
        private int $codecType,
        \FFI\CData $context,
    ) {
        $this->context = $context;
    }

    public static function open(FFmpeg $ffmpeg, int $streamIndex, \FFI\CData $parameters): self
    {
        $codecParameters = $ffmpeg->codec()->new('AVCodecParameters');
        FFI::memcpy(FFI::addr($codecParameters), $parameters, FFI::sizeof($codecParameters));

        $codec = $ffmpeg->codec()->avcodec_find_decoder((int) $codecParameters->codec_id);
        if (FFI::isNull($codec)) {
            throw new FFmpegException('avcodec_find_decoder failed');
        }

        $context = $ffmpeg->codec()->avcodec_alloc_context3($codec);
        if (FFI::isNull($context)) {
            throw new FFmpegException('avcodec_alloc_context3 failed');
        }

        if ($ffmpeg->codec()->avcodec_parameters_to_context($context, FFI::addr($codecParameters)) < 0) {
            throw new FFmpegException('avcodec_parameters_to_context failed');
        }

        if ($ffmpeg->codec()->avcodec_open2($context, $codec, null) < 0) {
            throw new FFmpegException('avcodec_open2 failed');
        }

        return new self($ffmpeg, $streamIndex, (int) $codecParameters->codec_type, $context);
    }

    public function streamIndex(): int
    {
        return $this->streamIndex;
    }

    public function codecType(): int
    {
        return $this->codecType;
    }

    public function sendPacket(?Packet $packet): void
    {
        $result = $this->ffmpeg->codec()->avcodec_send_packet($this->context(), $packet?->cdata());
        if ($result < 0) {
            throw new FFmpegException('avcodec_send_packet failed: ' . $this->ffmpeg->error($result));
        }
    }

    public function receiveFrame(Frame $frame): int
    {
        $codecFrame = $this->ffmpeg->codec()->cast('AVFrame *', $frame->cdata());

        return (int) $this->ffmpeg->codec()->avcodec_receive_frame($this->context(), $codecFrame);
    }

    public function flushBuffers(): void
    {
        $this->ffmpeg->codec()->avcodec_flush_buffers($this->context());
    }

    public function drain(): void
    {
        $result = $this->ffmpeg->codec()->avcodec_send_packet($this->context(), null);
        if ($result < 0 && !in_array($result, [-11, -35, -541478725], true)) {
            throw new FFmpegException('avcodec_send_packet(NULL) failed: ' . $this->ffmpeg->error($result));
        }
    }

    public function close(): void
    {
        if ($this->context === null) {
            return;
        }

        $context = $this->context;
        $this->ffmpeg->codec()->avcodec_free_context(FFI::addr($context));
        $this->context = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function context(): \FFI\CData
    {
        if ($this->context === null) {
            throw new FFmpegException('Codec context has already been closed.');
        }

        return $this->context;
    }
}
