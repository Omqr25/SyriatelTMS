<?php

namespace App\Services\File;

final class EvidenceFilename
{
    public static function forDownload(?string $name, string $mime): string
    {
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'bin',
        };
        $base = pathinfo(str_replace('\\', '/', $name ?? ''), PATHINFO_FILENAME);
        $base = preg_replace('/[^\pL\pN\pM _-]+/u', '_', $base) ?? '';
        $base = trim(mb_strcut($base, 0, 150), ' _-');
        if ($base === '' || preg_match('/^(?:con|prn|aux|nul|com[0-9¹²³]|lpt[0-9¹²³])$/iD', $base)) {
            $base = 'evidence';
        }

        return $base.'.'.$extension;
    }
}
