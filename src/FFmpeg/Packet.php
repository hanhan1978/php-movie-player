<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Exception\FFmpegException;

final class Packet
{
    private ?\FFI\CData $packet;

    public function __construct(
        private FFmpeg $ffmpeg,
        \FFI\CData $packet,
    ) {
        $this->packet = $packet;
    }

    public static function create(FFmpeg $ffmpeg): self
    {
        $packet = $ffmpeg->codec()->av_packet_alloc();
        if (FFI::isNull($packet)) {
            throw new FFmpegException('av_packet_alloc failed');
        }

        return new self($ffmpeg, $packet);
    }

    public function streamIndex(): int
    {
        return (int) $this->packet()->stream_index;
    }

    public function cdata(): \FFI\CData
    {
        return $this->packet();
    }

    public function unref(): void
    {
        $this->ffmpeg->codec()->av_packet_unref($this->packet());
    }

    public function destroy(): void
    {
        if ($this->packet === null) {
            return;
        }

        $packet = $this->packet;
        $this->ffmpeg->codec()->av_packet_free(FFI::addr($packet));
        $this->packet = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    private function packet(): \FFI\CData
    {
        if ($this->packet === null) {
            throw new FFmpegException('Packet has already been destroyed.');
        }

        return $this->packet;
    }
}
