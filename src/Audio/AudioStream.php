<?php
declare(strict_types=1);

namespace Audio;

use FFI;
use Audio\Internal\LibraryFinder;
use RuntimeException;

final class AudioStream
{
    private const SDL_AUDIO_DEVICE_DEFAULT_PLAYBACK = 0xFFFFFFFF;

    private function __construct(
        private FFI $ffi,
        private ?\FFI\CData $stream,
        private int $format,
        private int $channels,
        private int $sampleRate,
    ) {
    }

    public static function openPlayback(int $inputFormat, int $inputChannels, int $inputSampleRate): self
    {
        $ffi = FFI::cdef(self::cdef(), LibraryFinder::sdl3Path());
        $stream = $ffi->SDL_OpenAudioDeviceStream(self::SDL_AUDIO_DEVICE_DEFAULT_PLAYBACK, null, null, null);
        if ($stream === null || FFI::isNull($stream)) {
            throw new RuntimeException('SDL_OpenAudioDeviceStream failed: ' . FFI::string($ffi->SDL_GetError()));
        }

        $spec = $ffi->new('SDL_AudioSpec');
        $spec->format = $inputFormat;
        $spec->channels = $inputChannels;
        $spec->freq = $inputSampleRate;
        if (!$ffi->SDL_SetAudioStreamFormat($stream, FFI::addr($spec), null)) {
            throw new RuntimeException('SDL_SetAudioStreamFormat failed: ' . FFI::string($ffi->SDL_GetError()));
        }

        $self = new self($ffi, $stream, 0, 0, 0);
        $self->refreshFormat();

        if (!$ffi->SDL_ResumeAudioStreamDevice($stream)) {
            throw new RuntimeException('SDL_ResumeAudioStreamDevice failed: ' . FFI::string($ffi->SDL_GetError()));
        }

        return $self;
    }

    public function refreshFormat(): void
    {
        $spec = $this->ffi->new('SDL_AudioSpec');
        if (!$this->ffi->SDL_GetAudioStreamFormat($this->stream(), FFI::addr($spec), null)) {
            throw new RuntimeException('SDL_GetAudioStreamFormat failed: ' . FFI::string($this->ffi->SDL_GetError()));
        }

        $this->format = (int) $spec->format;
        $this->channels = (int) $spec->channels;
        $this->sampleRate = (int) $spec->freq;
    }

    public function clear(): void
    {
        if (!$this->ffi->SDL_ClearAudioStream($this->stream())) {
            throw new RuntimeException('SDL_ClearAudioStream failed: ' . FFI::string($this->ffi->SDL_GetError()));
        }
    }

    public function queuedBytes(): int
    {
        return (int) $this->ffi->SDL_GetAudioStreamQueued($this->stream());
    }

    public function putBuffer(\FFI\CData $buffer, int $length): void
    {
        if ($length <= 0) {
            return;
        }

        $data = FFI::cast('const void *', FFI::addr($buffer[0]));
        if (!$this->ffi->SDL_PutAudioStreamData($this->stream(), $data, $length)) {
            throw new RuntimeException('SDL_PutAudioStreamData failed: ' . FFI::string($this->ffi->SDL_GetError()));
        }
    }

    public function format(): int
    {
        return $this->format;
    }

    public function channels(): int
    {
        return $this->channels;
    }

    public function sampleRate(): int
    {
        return $this->sampleRate;
    }

    public function destroy(): void
    {
        if ($this->stream === null) {
            return;
        }

        $this->ffi->SDL_DestroyAudioStream($this->stream);
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    private function stream(): \FFI\CData
    {
        if ($this->stream === null) {
            throw new RuntimeException('Audio stream has already been destroyed.');
        }

        return $this->stream;
    }

    private static function cdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char  Uint8;
            typedef unsigned short Uint16;
            typedef unsigned int   Uint32;
            typedef struct SDL_AudioStream SDL_AudioStream;
            typedef Uint32 SDL_AudioDeviceID;

            typedef struct SDL_AudioSpec {
                int format;
                int channels;
                int freq;
            } SDL_AudioSpec;

            SDL_AudioStream *SDL_OpenAudioDeviceStream(SDL_AudioDeviceID devid, const SDL_AudioSpec *spec, void *callback, void *userdata);
            bool SDL_ResumeAudioStreamDevice(SDL_AudioStream *stream);
            bool SDL_SetAudioStreamFormat(SDL_AudioStream *stream, const SDL_AudioSpec *src_spec, const SDL_AudioSpec *dst_spec);
            bool SDL_ClearAudioStream(SDL_AudioStream *stream);
            int SDL_GetAudioStreamQueued(SDL_AudioStream *stream);
            bool SDL_PutAudioStreamData(SDL_AudioStream *stream, const void *buf, int len);
            bool SDL_GetAudioStreamFormat(SDL_AudioStream *stream, SDL_AudioSpec *src_spec, SDL_AudioSpec *dst_spec);
            void SDL_DestroyAudioStream(SDL_AudioStream *stream);
            const char *SDL_GetError(void);
        CDEF;
    }
}
