<?php

// Decode in a disposable PHP process. Never rewrite the submitted bytes.
if (PHP_SAPI !== 'cli' || $argc !== 3 || ! function_exists('imagecreatefromstring')) {
    exit(1);
}

function decodeFrame(string $bytes, int $width, int $height): void
{
    if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000 || $width * $height > 20000000) {
        exit(2);
    }
    $image = imagecreatefromstring($bytes);
    if (! $image || imagesx($image) !== $width || imagesy($image) !== $height) {
        exit(2);
    }
}

// GD only reads the first GIF frame. Validate each image block against the same palette.
function validateGif(string $data, int $width, int $height): void
{
    $palette = static fn (int $flags) => ($flags & 128) ? 3 << (1 + ($flags & 7)) : 0;
    $offset = 13 + $palette(ord($data[10]));
    $header = substr($data, 0, $offset);
    $frames = 0;
    while ($offset < strlen($data)) {
        $start = $offset;
        $block = $data[$offset++];
        if ($block === ';' && $frames && $offset === strlen($data)) {
            return;
        }
        if ($block === '!') {
            $offset++;
        } elseif ($block === ',') {
            $frame = unpack('vx/vy/vw/vh/Cflags', $data, $offset);
            if ($frame['x'] + $frame['w'] > $width || $frame['y'] + $frame['h'] > $height) {
                exit(2);
            }
            $offset += 10 + $palette($frame['flags']);
        } else {
            exit(2);
        }
        do {
            $size = ord($data[$offset++]);
            $offset += $size;
        } while ($size);
        if ($block === ',') {
            decodeFrame($header.substr($data, $start, $offset - $start).';', $frame['w'], $frame['h']);
            $frames++;
        }
    }
    exit(2);
}

// Animated WebP is a series of ANMF chunks. GD needs each frame in a static RIFF container.
function validateWebp(string $data, int $width, int $height): void
{
    if (unpack('V', $data, 4)[1] + 8 !== strlen($data)) {
        exit(2);
    }
    if (substr($data, 12, 4) !== 'VP8X' || !(ord($data[20]) & 2)) {
        decodeFrame($data, $width, $height);
        return;
    }
    $number = static fn (string $bytes) => unpack('V', $bytes."\0")[1];
    $frames = 0;
    for ($offset = 12; $offset < strlen($data); $offset += 8 + $length + ($length % 2)) {
        $length = unpack('V', $data, $offset + 4)[1];
        if ($offset + 8 + $length > strlen($data)) {
            exit(2);
        }
        if (substr($data, $offset, 4) !== 'ANMF') {
            continue;
        }
        if ($length < 24) {
            exit(2);
        }
        $header = substr($data, $offset + 8, 16);
        $w = 1 + $number(substr($header, 6, 3));
        $h = 1 + $number(substr($header, 9, 3));
        if (2 * $number(substr($header, 0, 3)) + $w > $width || 2 * $number(substr($header, 3, 3)) + $h > $height) {
            exit(2);
        }
        $frame = substr($data, $offset + 24, $length - 16);
        if (str_starts_with($frame, 'ALPH')) {
            $frame = 'VP8X'.pack('VV', 10, 16).substr($header, 6, 6).$frame;
        }
        decodeFrame('RIFF'.pack('V', 4 + strlen($frame)).'WEBP'.$frame, $w, $h);
        $frames++;
    }
    if (! $frames) {
        exit(2);
    }
}

ini_set('gd.jpeg_ignore_warning', '0');
set_error_handler(static function () { exit(2); });
try {
    $data = file_get_contents($argv[1]);
    $size = getimagesizefromstring($data);
    if (! $size || $size['mime'] !== $argv[2] || $size[0] > 10000 || $size[1] > 10000 || $size[0] * $size[1] > 20000000) {
        exit(2);
    }
    if (($argv[2] === 'image/png' && ! str_ends_with($data, "IEND\xae\x42\x60\x82"))
        || ($argv[2] === 'image/jpeg' && ! str_contains($data, "\xff\xd9"))) {
        exit(2);
    }
    match ($argv[2]) {
        'image/gif' => validateGif($data, $size[0], $size[1]),
        'image/webp' => validateWebp($data, $size[0], $size[1]),
        'image/jpeg', 'image/png' => decodeFrame($data, $size[0], $size[1]),
        default => exit(2),
    };
} catch (Throwable) {
    exit(2);
}
