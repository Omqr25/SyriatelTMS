<?php

namespace Tests\Feature;

use App\Services\File\EvidenceFilename;
use App\Services\File\UploadValidator;
use App\Services\Training\EnglishScoreWorkbook;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\PdfUpload;
use Tests\TestCase;
use ZipArchive;

final class UploadValidationTest extends TestCase
{
    private function reject(string $field, UploadedFile $file, string $reason): void
    {
        try {
            app(UploadValidator::class)->validate([$field => $file]);
            $this->fail('Invalid upload accepted');
        } catch (ValidationException $error) {
            $this->assertSame([$reason], $error->errors()[$field]);
        }
    }

    public function test_pdf_boundaries_and_original_bytes(): void
    {
        foreach (['cv' => 10, 'national_id' => 2, 'academic_qualification' => 5, 'personal_photo' => 1, 'evidences.0' => 30] as $field => $limit) {
            $file = PdfUpload::make(pages: $limit);
            $original = $file->get();
            app(UploadValidator::class)->validate([$field => $file]);
            $this->assertSame($original, $file->get());
            $this->reject($field, PdfUpload::make(pages: $limit + 1), __('uploads.pages', ['limit' => $limit]));
        }
        config(['upload_validation.pages.personal_photo' => 2]);
        app(UploadValidator::class)->validate(['personal_photo' => PdfUpload::make(pages: 2)]);
    }

    public function test_real_qpdf_object_streams_password_handling_and_malformed_input(): void
    {
        $source = PdfUpload::make();
        foreach ([null, '', 'secret'] as $password) {
            $command = [config('upload_validation.qpdf'), '--object-streams=generate'];
            if ($password !== null) {
                array_push($command, '--encrypt', $password, 'owner', '256', '--');
            }
            $bytes = (new Process([...$command, $source->getRealPath(), '-']))->mustRun()->getOutput();
            $this->assertStringContainsString('/ObjStm', $bytes);
            $upload = UploadedFile::fake()->createWithContent('modern.pdf', $bytes);
            if ($password === 'secret') {
                $this->reject('cv', $upload, __('uploads.password'));
            } else {
                app(UploadValidator::class)->validate(['cv' => $upload]);
                $this->assertSame($bytes, $upload->get());
            }
        }
        $warningObjects = [
            '<< /Type /Catalog /Pages 2 0 R /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>',
        ];
        $warningPdf = "%PDF-1.4\n";
        $warningXref = "xref\n0 4\n0000000000 65535 f \n";
        foreach ($warningObjects as $index => $object) {
            $warningXref .= sprintf("%010d 00000 n \n", strlen($warningPdf));
            $warningPdf .= ($index + 1)." 0 obj\n$object\nendobj\n";
        }
        $warningPdf .= $warningXref."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n".strlen($warningPdf)."\n%%EOF\n";
        $warningUpload = UploadedFile::fake()->createWithContent('warning.pdf', $warningPdf);
        app(UploadValidator::class)->validate(['cv' => $warningUpload]);
        $this->assertSame($warningPdf, $warningUpload->get());

        $this->reject('cv', UploadedFile::fake()->createWithContent('bad.pdf', '%PDF-1.7 broken'), __('uploads.invalid'));
    }

    public function test_missing_binary_does_not_block_images_and_invalid_images_fail(): void
    {
        config(['upload_validation.qpdf' => base_path('missing-qpdf')]);
        $this->reject('cv', PdfUpload::make(), __('uploads.unavailable'));
        foreach (['png', 'jpg', 'webp'] as $extension) {
            $image = imagecreatetruecolor(5, 5);
            ob_start();
            match ($extension) {
                'jpg' => imagejpeg($image),
                'png' => imagepng($image),
                'webp' => imagewebp($image),
            };
            $bytes = ob_get_clean();
            $file = UploadedFile::fake()->createWithContent("photo.$extension", $bytes);
            app(UploadValidator::class)->validate(['evidence' => $file]);
            $this->assertSame($bytes, $file->get());
            $this->reject('evidence', UploadedFile::fake()->createWithContent("bad.$extension", substr($bytes, 0, 20)), __('uploads.image'));
        }
        $this->reject('personal_photo', UploadedFile::fake()->image('wide.png', 10001, 1), __('uploads.image'));
        $png = UploadedFile::fake()->image('large.png', 1, 1)->get();
        $png = substr_replace($png, pack('NN', 5000, 4001), 16, 8);
        $png = substr_replace($png, pack('N', crc32(substr($png, 12, 17))), 29, 4);
        $this->reject('personal_photo', UploadedFile::fake()->createWithContent('large.png', $png), __('uploads.image'));
    }

    public function test_download_name_uses_detected_type(): void
    {
        $this->assertSame('résumé_pdf.jpg', EvidenceFilename::forDownload('../résumé.pdf.exe', 'image/jpeg'));
        $this->assertSame('ملف.pdf', EvidenceFilename::forDownload("C:\\folder\\ملف\u{202e}.cmd", 'application/pdf'));
        $this->assertSame('evidence.png', EvidenceFilename::forDownload('CON.txt', 'image/png'));
        $this->assertSame('evidence.bin', EvidenceFilename::forDownload(null, 'application/octet-stream'));
    }

    public function test_scratch_cleanup_is_limited_to_expired_import_directories(): void
    {
        $base = sys_get_temp_dir().'/score-test-'.Str::uuid();
        $original = storage_path();
        $this->app->useStoragePath($base);
        try {
            $root = storage_path('app/private/score-validation');
            $old = $root.'/'.Str::uuid();
            $recent = $root.'/'.Str::uuid();
            foreach ([$old, $recent, $root.'/other'] as $directory) {
                File::makeDirectory($directory, 0700, true);
            }
            touch($old, time() - 7300);
            touch($root.'/other', time() - 7300);
            EnglishScoreWorkbook::cleanScratch();
            $this->assertDirectoryDoesNotExist($old);
            $this->assertDirectoryExists($recent);
            $this->assertDirectoryExists($root.'/other');
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($base);
        }
    }

    public function test_unsafe_workbook_entries_are_rejected_and_scratch_is_cleaned(): void
    {
        $pattern = storage_path('app/private/score-validation/*');
        $before = glob($pattern);
        foreach (['../bad.xml', 'XL/Workbook.xml', 'xl\\bad.xml', 'encrypted.xml'] as $entry) {
            $file = UploadedFile::fake()->create('scores.xlsx');
            $workbook = new EnglishScoreWorkbook;
            $workbook->writeTemplate($file->getRealPath());
            $zip = new ZipArchive;
            $zip->open($file->getRealPath(), ZipArchive::CREATE);
            $zip->addFromString($entry, 'test');
            if ($entry === 'encrypted.xml') {
                $this->assertTrue($zip->setEncryptionName($entry, ZipArchive::EM_AES_256, 'test'));
            }
            $zip->close();
            try {
                $workbook->read($file->getRealPath());
                $this->fail('Unsafe archive accepted');
            } catch (ValidationException $error) {
                $this->assertSame([__('english_scores.invalid_workbook')], $error->errors()['file']);
            }
            $this->assertSame($before, glob($pattern));
        }
    }
}
