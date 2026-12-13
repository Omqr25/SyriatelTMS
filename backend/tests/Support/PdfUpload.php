<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

final class PdfUpload
{
    public static function make(string $name = 'document.pdf', int $pages = 1): UploadedFile
    {
        $kids = implode(' ', array_map(fn ($id) => "$id 0 R", range(3, $pages + 2)));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            "<< /Type /Pages /Count $pages /Kids [$kids] >>",
            ...array_fill(0, $pages, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>'),
        ];
        $size = count($objects) + 1;
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 $size\n0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n$object\nendobj\n";
        }
        $pdf .= $xref."trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";

        return UploadedFile::fake()->createWithContent($name, $pdf);
    }
}
