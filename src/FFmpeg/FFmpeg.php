<?php
declare(strict_types=1);

namespace FFmpeg;

use FFI;
use FFmpeg\Internal\LibraryFinder;

final class FFmpeg
{
    private function __construct(
        private FFI $util,
        private FFI $format,
        private FFI $codec,
        private FFI $sws,
        private FFI $swr,
    ) {
    }

    public static function load(): self
    {
        $util = FFI::cdef(self::utilCdef(), LibraryFinder::ffmpeg('avutil'));
        $format = FFI::cdef(self::formatCdef(), LibraryFinder::ffmpeg('avformat'));
        $codec = FFI::cdef(self::codecCdef(), LibraryFinder::ffmpeg('avcodec'));
        $sws = FFI::cdef(self::swsCdef(), LibraryFinder::ffmpeg('swscale'));
        $swr = FFI::cdef(self::swrCdef(), LibraryFinder::ffmpeg('swresample'));

        return new self($util, $format, $codec, $sws, $swr);
    }

    public function util(): FFI
    {
        return $this->util;
    }

    public function format(): FFI
    {
        return $this->format;
    }

    public function codec(): FFI
    {
        return $this->codec;
    }

    public function sws(): FFI
    {
        return $this->sws;
    }

    public function swr(): FFI
    {
        return $this->swr;
    }

    public function error(int $code): string
    {
        $buffer = $this->util->new('char[256]');
        $this->util->av_strerror($code, $buffer, 256);

        return FFI::string($buffer);
    }

    public function pixelFormat(string $name): int
    {
        return (int) $this->util->av_get_pix_fmt($name);
    }

    public function sampleFormat(string $name): int
    {
        return (int) $this->util->av_get_sample_fmt($name);
    }

    public function sampleFormatBytes(int $sampleFormat): int
    {
        return (int) $this->util->av_get_bytes_per_sample($sampleFormat);
    }

    public function defaultChannelLayout(int $channels): int
    {
        return (int) $this->util->av_get_default_channel_layout($channels);
    }

    private static function utilCdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char      uint8_t;
            typedef unsigned short     uint16_t;
            typedef unsigned int       uint32_t;
            typedef long long          int64_t;
            typedef unsigned long long uint64_t;
            typedef struct AVRational {
                int num;
                int den;
            } AVRational;

            typedef enum AVPixelFormat AVPixelFormat;
            typedef enum AVSampleFormat AVSampleFormat;
            typedef enum AVMediaType AVMediaType;
            typedef int AVChannelOrder;

            typedef struct AVChannelCustom AVChannelCustom;
            typedef struct AVChannelLayout {
                int order;
                int nb_channels;
                union {
                    uint64_t mask;
                    AVChannelCustom *map;
                } u;
                void *opaque;
            } AVChannelLayout;

            typedef struct AVFrame {
                uint8_t *data[8];
                int linesize[8];
                uint8_t **extended_data;
                int width;
                int height;
                int nb_samples;
                int format;
                int pict_type;
                AVRational sample_aspect_ratio;
                int64_t pts;
            } AVFrame;

            typedef struct AVBufferRef AVBufferRef;
            typedef struct AVPacketSideData AVPacketSideData;
            typedef struct AVPacket {
                AVBufferRef *buf;
                int64_t pts;
                int64_t dts;
                uint8_t *data;
                int size;
                int stream_index;
                int flags;
                AVPacketSideData *side_data;
                int side_data_elems;
                int64_t duration;
                int64_t pos;
                void *opaque;
                AVBufferRef *opaque_ref;
                AVRational time_base;
            } AVPacket;

            int av_strerror(int errnum, char *errbuf, size_t errbuf_size);
            enum AVPixelFormat av_get_pix_fmt(const char *name);
            enum AVSampleFormat av_get_sample_fmt(const char *name);
            enum AVSampleFormat av_get_alt_sample_fmt(enum AVSampleFormat sample_fmt, int planar);
            int av_get_bytes_per_sample(enum AVSampleFormat sample_fmt);
            void av_channel_layout_default(AVChannelLayout *ch_layout, int nb_channels);
            void av_channel_layout_uninit(AVChannelLayout *ch_layout);
            int av_samples_get_buffer_size(int *linesize, int nb_channels, int nb_samples, enum AVSampleFormat sample_fmt, int align);
            AVFrame *av_frame_alloc(void);
            int av_frame_get_buffer(AVFrame *frame, int align);
            int av_frame_make_writable(AVFrame *frame);
            int av_frame_ref(AVFrame *dst, const AVFrame *src);
            void av_frame_unref(AVFrame *frame);
            void av_frame_free(AVFrame **frame);
        CDEF;
    }

    private static function formatCdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char      uint8_t;
            typedef unsigned short     uint16_t;
            typedef unsigned int       uint32_t;
            typedef long long          int64_t;
            typedef unsigned long long uint64_t;
            typedef unsigned long      size_t;

            typedef struct AVRational {
                int num;
                int den;
            } AVRational;

            typedef struct AVBufferRef AVBufferRef;
            typedef struct AVPacketSideData AVPacketSideData;
            typedef struct AVPacket {
                AVBufferRef *buf;
                int64_t pts;
                int64_t dts;
                uint8_t *data;
                int size;
                int stream_index;
                int flags;
                AVPacketSideData *side_data;
                int side_data_elems;
                int64_t duration;
                int64_t pos;
                void *opaque;
                AVBufferRef *opaque_ref;
                AVRational time_base;
            } AVPacket;

            typedef struct AVCodecParameters AVCodecParameters;
            typedef struct AVStream {
                void *av_class;
                int index;
                int id;
                AVCodecParameters *codecpar;
                void *priv_data;
                AVRational time_base;
                int64_t start_time;
                int64_t duration;
                int64_t nb_frames;
                int disposition;
                int discard;
                AVRational sample_aspect_ratio;
                void *metadata;
                AVRational avg_frame_rate;
                AVPacket attached_pic;
                int event_flags;
                AVRational r_frame_rate;
                int pts_wrap_bits;
            } AVStream;

            typedef struct AVFormatContext {
                void *av_class;
                void *iformat;
                void *oformat;
                void *priv_data;
                void *pb;
                int ctx_flags;
                unsigned int nb_streams;
                AVStream **streams;
            } AVFormatContext;

            typedef struct AVChannelLayout {
                int order;
                int nb_channels;
                union {
                    uint64_t mask;
                    void *map;
                } u;
                void *opaque;
            } AVChannelLayout;

            typedef struct AVCodecParameters {
                int codec_type;
                int codec_id;
                uint32_t codec_tag;
                uint8_t *extradata;
                int extradata_size;
                void *coded_side_data;
                int nb_coded_side_data;
                int format;
                int64_t bit_rate;
                int bits_per_coded_sample;
                int bits_per_raw_sample;
                int profile;
                int level;
                int width;
                int height;
                AVRational sample_aspect_ratio;
                AVRational framerate;
                int field_order;
                int color_range;
                int color_primaries;
                int color_trc;
                int color_space;
                int chroma_location;
                int video_delay;
                AVChannelLayout ch_layout;
                int sample_rate;
                int block_align;
                int frame_size;
                int initial_padding;
                int trailing_padding;
                int seek_preroll;
                int alpha_mode;
            } AVCodecParameters;

            int avformat_open_input(AVFormatContext **ps, const char *url, void *fmt, void *options);
            int avformat_find_stream_info(AVFormatContext *ic, void *options);
            int av_find_best_stream(AVFormatContext *ic, int type, int wanted_stream_nb, int related_stream, void *decoder_ret, int flags);
            int av_read_frame(AVFormatContext *s, AVPacket *pkt);
            void avformat_close_input(AVFormatContext **s);
            int av_seek_frame(AVFormatContext *s, int stream_index, int64_t timestamp, int flags);
            void avformat_network_init(void);
        CDEF;
    }

    private static function codecCdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char      uint8_t;
            typedef unsigned short     uint16_t;
            typedef unsigned int       uint32_t;
            typedef long long          int64_t;
            typedef unsigned long long uint64_t;
            typedef unsigned long      size_t;

            typedef struct AVRational {
                int num;
                int den;
            } AVRational;

            typedef struct AVChannelLayout {
                int order;
                int nb_channels;
                union {
                    uint64_t mask;
                    void *map;
                } u;
                void *opaque;
            } AVChannelLayout;

            typedef struct AVPacketSideData AVPacketSideData;
            typedef struct AVBufferRef AVBufferRef;
            typedef struct AVPacket {
                AVBufferRef *buf;
                int64_t pts;
                int64_t dts;
                uint8_t *data;
                int size;
                int stream_index;
                int flags;
                AVPacketSideData *side_data;
                int side_data_elems;
                int64_t duration;
                int64_t pos;
                void *opaque;
                AVBufferRef *opaque_ref;
                AVRational time_base;
            } AVPacket;

            typedef struct AVFrame {
                uint8_t *data[8];
                int linesize[8];
                uint8_t **extended_data;
                int width;
                int height;
                int nb_samples;
                int format;
                int pict_type;
                AVRational sample_aspect_ratio;
                int64_t pts;
            } AVFrame;

            typedef struct AVCodecParameters {
                int codec_type;
                int codec_id;
                uint32_t codec_tag;
                uint8_t *extradata;
                int extradata_size;
                void *coded_side_data;
                int nb_coded_side_data;
                int format;
                int64_t bit_rate;
                int bits_per_coded_sample;
                int bits_per_raw_sample;
                int profile;
                int level;
                int width;
                int height;
                AVRational sample_aspect_ratio;
                AVRational framerate;
                int field_order;
                int color_range;
                int color_primaries;
                int color_trc;
                int color_space;
                int chroma_location;
                int video_delay;
                AVChannelLayout ch_layout;
                int sample_rate;
                int block_align;
                int frame_size;
                int initial_padding;
                int trailing_padding;
                int seek_preroll;
                int alpha_mode;
            } AVCodecParameters;

            typedef struct AVCodec AVCodec;
            typedef struct AVCodecContext AVCodecContext;

            AVCodec *avcodec_find_decoder(int id);
            AVCodecContext *avcodec_alloc_context3(const AVCodec *codec);
            int avcodec_parameters_to_context(AVCodecContext *codec, const AVCodecParameters *par);
            int avcodec_open2(AVCodecContext *avctx, const AVCodec *codec, void *options);
            int avcodec_send_packet(AVCodecContext *avctx, const AVPacket *avpkt);
            int avcodec_receive_frame(AVCodecContext *avctx, AVFrame *frame);
            void avcodec_free_context(AVCodecContext **avctx);
            void avcodec_flush_buffers(AVCodecContext *avctx);
            AVPacket *av_packet_alloc(void);
            void av_packet_unref(AVPacket *pkt);
            void av_packet_free(AVPacket **pkt);
        CDEF;
    }

    private static function swsCdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char      uint8_t;
            typedef long long          int64_t;
            typedef struct AVRational {
                int num;
                int den;
            } AVRational;
            typedef struct AVFrame {
                uint8_t *data[8];
                int linesize[8];
                uint8_t **extended_data;
                int width;
                int height;
                int nb_samples;
                int format;
                int pict_type;
                AVRational sample_aspect_ratio;
                int64_t pts;
            } AVFrame;
            typedef struct SwsContext SwsContext;
            SwsContext *sws_getContext(int srcW, int srcH, int srcFormat,
                                       int dstW, int dstH, int dstFormat,
                                       int flags, void *srcFilter, void *dstFilter, const double *param);
            int sws_scale(SwsContext *c, const uint8_t *const srcSlice[], const int srcStride[], int srcSliceY, int srcSliceH,
                          uint8_t *const dst[], const int dstStride[]);
            void sws_freeContext(SwsContext *swsContext);
        CDEF;
    }

    private static function swrCdef(): string
    {
        return <<<'CDEF'
            typedef unsigned char      uint8_t;
            typedef long long          int64_t;
            typedef unsigned long long uint64_t;
            typedef struct SwrContext SwrContext;
            typedef struct AVChannelCustom AVChannelCustom;
            typedef struct AVChannelLayout {
                int order;
                int nb_channels;
                union {
                    uint64_t mask;
                    AVChannelCustom *map;
                } u;
                void *opaque;
            } AVChannelLayout;
            int swr_alloc_set_opts2(SwrContext **ps,
                                    const AVChannelLayout *out_ch_layout,
                                    int out_sample_fmt,
                                    int out_sample_rate,
                                    const AVChannelLayout *in_ch_layout,
                                    int in_sample_fmt,
                                    int in_sample_rate,
                                    int log_offset,
                                    void *log_ctx);
            int swr_init(SwrContext *s);
            int swr_convert(SwrContext *s, uint8_t *const *out, int out_count,
                            const uint8_t *const *in, int in_count);
            int64_t swr_get_delay(SwrContext *s, int64_t base);
            void swr_free(SwrContext **s);
        CDEF;
    }
}
