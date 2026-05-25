# php-media-player

PHP + FFI + SDL3 のメディアプレイヤープロトタイプです。

## 開発用の依存切り替え

ローカルで `ffi-sdl3` を触りながら開発するときは、path 依存を使います。

```bash
composer local:install
```

公開済みの `hanhan1978/ffi-sdl3:^0.1.3` で確認したいときは、通常の依存解決を使います。

```bash
composer release:install
```

## 環境変数

ローカルの SDL3 / FFmpeg ライブラリの実パスは [.env.example](.env.example) を参考にして `.env` に置きます。

## 起動

```bash
php bin/play.php /path/to/video.mp4
```
