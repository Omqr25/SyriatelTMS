<?php

namespace Tests\Feature;

use App\Models\CertificateTemplateVersion;
use App\Services\Certificate\CertificateBackgrounds;
use App\Services\Certificate\CertificatePdf;
use App\Services\Certificate\CertificatePhpProcess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PdfReader;
use Tests\Support\CertificateFixtures;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\TestCase;

class CertificateTemplatesTest extends TestCase
{
    use CertificateFixtures, UsesIsolatedForwardMigrations;

    private const URI = '/api/v1/certificates/templates';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('T', 32)), 'jwt.secret' => str_repeat('test-secret-', 8)]);
        Storage::fake('private');
    }

    public function test_template_operations_preserve_immutable_versions_and_private_backgrounds(): void
    {
        $actor = $this->member('HR');
        $this->actingAs($actor, 'api');
        $upload = $this->upload($this->pdf())->assertCreated()->json('data');
        $this->assertEqualsWithDelta(210, $upload['page']['width'], .01);
        $this->assertEqualsWithDelta(297, $upload['page']['height'], .01);
        $configuration = $this->configuration();
        $configuration['boxes'][0]['paragraphs'] = [[
            ['text' => 'This is to certify that '], ['token' => 'trainee_name', 'bold' => true],
            ['text' => ' attended '], ['token' => 'program_name', 'italic' => true],
            ['text' => ' in '], ['token' => 'department_name'], ['text' => '.'],
        ]];
        $draftJson = $this->postJson(self::URI.'/draft-background?format=json', ['background_token' => $upload['token']])
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertJsonPath('mime_type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', base64_decode((string) $draftJson->json('content'), true));

        $payload = ['name' => 'Program Excellence', 'background_token' => $upload['token'], 'configuration' => $configuration];
        $saved = $this->postJson(self::URI, $payload)->assertCreated()->assertJsonMissingPath('data.background_path')->json('data');
        $this->getJson(self::URI.'?search=Excellence')->assertOk()->assertJsonPath('per_page', 6)->assertJsonCount(1, 'data');
        $this->getJson(self::URI.'/'.$saved['id'])->assertOk()
            ->assertJsonPath('data.configuration.boxes.0.paragraphs.0.0.text', 'This is to certify that ')
            ->assertJsonPath('data.configuration.boxes.0.paragraphs.0.2.text', ' attended ')
            ->assertJsonPath('data.configuration.boxes.0.paragraphs.0.3.italic', true);
        $proof = $this->postJson(self::URI.'/proof', [
            'version_id' => $saved['version_id'], 'configuration' => $configuration, 'sample' => 'long',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $proof->getContent());
        $proofJson = $this->postJson(self::URI.'/proof?format=json', [
            'version_id' => $saved['version_id'], 'configuration' => $configuration, 'sample' => 'long',
        ])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertJsonPath('mime_type', 'application/pdf')->assertJsonPath('filename', 'certificate-proof.pdf');
        $this->assertStringStartsWith('%PDF-', base64_decode((string) $proofJson->json('content'), true));

        $edit = ['name' => 'Program Excellence Revised', 'version_id' => $saved['version_id'],
            'base_version' => $saved['version_id'], 'configuration' => $configuration];
        $edit['configuration']['boxes'][0]['x'] = 23;
        $second = $this->putJson(self::URI.'/'.$saved['id'], $edit)->assertOk()->assertJsonPath('data.version', 2)->json('data');
        $this->putJson(self::URI.'/'.$saved['id'], $edit)->assertUnprocessable();
        $old = CertificateTemplateVersion::findOrFail($saved['version_id']);
        $this->assertEquals(10, $old->configuration['boxes'][0]['x']);
        $this->assertSame($old->background_path, CertificateTemplateVersion::findOrFail($second['version_id'])->background_path);

        $this->postJson(self::URI.'/'.$saved['id'].'/duplicate', ['name' => 'Copied template'])
            ->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.configuration.boxes.0.x', 23);
        $this->postJson(self::URI.'/'.$saved['id'].'/archive')->assertNoContent();
        $this->getJson(self::URI.'?search=Excellence')->assertJsonCount(0, 'data');
        $this->getJson(self::URI.'?archived=1')->assertJsonCount(1, 'data');
        $this->get(self::URI.'/versions/'.$old->id.'/background')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $storedJson = $this->getJson(self::URI.'/versions/'.$old->id.'/background?format=json')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertJsonPath('mime_type', 'application/pdf');
        $this->assertSame(Storage::disk('private')->get($old->background_path), base64_decode((string) $storedJson->json('content'), true));
        Storage::disk('private')->assertExists($old->background_path);
    }

    public function test_template_access_and_draft_ownership_are_enforced(): void
    {
        $this->getJson(self::URI.'/assets')->assertUnauthorized();
        $this->actingAs($this->member('TRAINEE'), 'api')->getJson(self::URI)->assertForbidden();
        $this->actingAs($this->member('HR'), 'api');
        $token = $this->upload($this->pdf())->assertCreated()->json('data.token');
        $this->actingAs($this->member('HR'), 'api')->postJson(self::URI.'/draft-background', [
            'background_token' => $token,
        ])->assertUnprocessable();
    }

    public function test_unsafe_inputs_and_unsupported_configuration_are_rejected(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $this->upload($this->pdf(true))->assertUnprocessable();
        $this->upload($this->pdf(false, true))->assertUnprocessable();
        $this->upload($this->pdf(false).str_repeat('x', 5 * 1024 * 1024))->assertUnprocessable();
        $this->upload('%PDF-1.4 invalid body')->assertUnprocessable();
        $token = $this->upload($this->pdf())->assertCreated()->json('data.token');
        $request = ['background_token' => $token, 'name' => 'Invalid', 'configuration' => $this->configuration(['salutation'])];
        $this->postJson(self::URI, $request)->assertUnprocessable();
        $request['configuration'] = $this->configuration();
        $request['configuration']['boxes'][0]['paragraphs'][0][0] = ['html' => '<img src="https://example.invalid/x">'];
        $this->postJson(self::URI, $request)->assertUnprocessable();
        $this->assertDatabaseCount('certificate_templates', 0);
    }

    public function test_pdf_backgrounds_with_empty_associated_files_are_accepted(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $this->upload($this->pdf(catalogEntries: '/AF []'))->assertCreated();
    }

    public function test_pdf_background_sanitization_preserves_the_rotated_vector_page_and_removes_attachments(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $xml = '<?xml version="1.0"?><sample>Private source metadata</sample>';
        $pdf = $this->pdf(
            catalogEntries: '/AF [5 0 R] /Names << /EmbeddedFiles << /Names [(note.txt) 5 0 R] >> >> /Metadata 7 0 R',
            pageEntries: '/AF [5 0 R] /CropBox [30 40 560 800] /Rotate 90 /Group << /S /Transparency /CS /DeviceRGB >>',
            extraObjects: [...$this->attachmentObjects(), $this->pdfStream($xml, '/Type /Metadata /Subtype /XML')],
        );

        $upload = $this->upload($pdf)->assertCreated()->json('data');
        $this->assertEqualsWithDelta(268.1111, $upload['page']['width'], .0001);
        $this->assertEqualsWithDelta(186.9722, $upload['page']['height'], .0001);
        $disk = Storage::disk('private');
        $files = $disk->allFiles(CertificateBackgrounds::DRAFTS);
        $this->assertCount(1, $files);
        $draft = $disk->get($files[0]);
        $this->assertStringNotContainsString('note.txt', $draft);
        $this->assertStringNotContainsString('Private source metadata', $draft);

        $verified = new CertificatePdf(['tempDir' => storage_path('framework/testing')]);
        $this->assertSame(1, $verified->passiveSource($disk->path($files[0]), 1));
        $verified->validatePageContents(1);

        $parser = new PdfParser(StreamReader::createByString($draft));
        $page = (new PdfReader($parser))->getPage(1);
        $resources = PdfType::resolve($page->getAttribute('Resources'), $parser);
        $objects = PdfType::resolve(PdfDictionary::get($resources, 'XObject'), $parser);
        $artwork = PdfType::resolve(reset($objects->value), $parser);
        $this->assertSame('Form', PdfDictionary::get($artwork->value, 'Subtype')->value);
        $this->assertSame('0 .5 .5 rg 10 10 50 50 re f', trim($artwork->getUnfilteredStream()));
        $this->assertSame('DeviceRGB', PdfDictionary::get(PdfDictionary::get($artwork->value, 'Group'), 'CS')->value);

        $configuration = $this->configuration();
        $configuration['page'] = $upload['page'];
        $proof = $this->postJson(self::URI.'/proof', [
            'background_token' => $upload['token'], 'configuration' => $configuration, 'sample' => 'short',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $proofParser = new PdfParser(StreamReader::createByString($proof->getContent()));
        [$proofWidth, $proofHeight] = (new PdfReader($proofParser))->getPage(1)->getWidthAndHeight();
        [$width, $height] = $page->getWidthAndHeight();
        $this->assertEqualsWithDelta($width, $proofWidth, .01);
        $this->assertEqualsWithDelta($height, $proofHeight, .01);
    }

    public function test_attachment_sanitization_does_not_allow_unsafe_or_malformed_page_structures(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $fixtures = [
            $this->pdf(active: true, catalogEntries: '/AF []'),
            $this->pdf(catalogEntries: '/Names << /EmbeddedFiles << /Names [] >> /JavaScript << /Names [] >> >>'),
            $this->pdf(catalogEntries: '/AF [4 0 R]'), // A content stream is not an associated file specification.
            $this->pdf(catalogEntries: '/AF []', pageEntries: '/Annots [<< /Subtype /Text >>]'),
            $this->pdf(catalogEntries: '/AF [] /OCProperties << /OCGs [] >>'),
            $this->pdf(catalogEntries: '/AF []', contents: $this->pdfStream('broken compression', '/Filter /FlateDecode')),
            $this->pdf(
                catalogEntries: '/AF []',
                pageEntries: '/Resources << /XObject << /Artwork 5 0 R >> >>',
                extraObjects: [$this->pdfStream('', '/Type /XObject /Subtype /Form /BBox [0 0 10 10] /AF []')],
            ),
            $this->pdf(
                catalogEntries: '/AF []',
                pageEntries: '/Resources << /XObject << /Artwork 5 0 R >> >>',
                extraObjects: [$this->pdfStream('broken compression', '/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Filter /FlateDecode')],
            ),
        ];
        foreach ($fixtures as $fixture) {
            $this->upload($fixture)->assertUnprocessable()
                ->assertJsonPath('errors.background.0', trans('certificates.pdf_background_rejected', [], 'en'));
        }
        $this->assertSame([], Storage::disk('private')->allFiles(CertificateBackgrounds::DRAFTS));
    }

    public function test_pdf_backgrounds_with_cross_reference_streams_are_explicitly_unsupported(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $this->upload($this->pdf(xrefStream: true))->assertUnprocessable()
            ->assertJsonPath('errors.background.0', trans('certificates.pdf_background_unsupported_encoding', [], 'en'));
    }

    public function test_raster_dimensions_and_proof_overflow(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $image = imagecreatetruecolor(880, 440);
        ob_start();
        imagepng($image);
        $imageBytes = ob_get_clean();
        $upload = $this->upload($imageBytes, 'landscape.png')->assertCreated()->json('data');
        $this->assertEqualsWithDelta(2, $upload['page']['width'] / $upload['page']['height'], .00001);
        ob_start();
        imagejpeg($image);
        $jpg = $this->upload(ob_get_clean(), 'landscape.jpg')->assertCreated()->json('data');
        $this->assertSame('image/jpeg', $jpg['mime']);
        $this->assertEqualsWithDelta(2, $jpg['page']['width'] / $jpg['page']['height'], .00001);
        $this->postJson(self::URI.'/draft-background', ['background_token' => $jpg['token']])
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $config = $this->configuration();
        $config['boxes'][0]['h'] = 1;
        $this->postJson(self::URI.'/proof', ['background_token' => $upload['token'], 'configuration' => $config, 'sample' => 'long'])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration');
    }

    public function test_overflow_is_rejected_for_new_versions_and_for_new_issuance_with_legacy_versions(): void
    {
        $actor = $this->member('HR');
        $this->actingAs($actor, 'api');
        $upload = $this->upload($this->pdf())->assertCreated()->json('data');
        $configuration = $this->configuration();
        $configuration['boxes'][0]['h'] = 1;
        $this->postJson(self::URI, ['name' => 'Overflowing sample', 'background_token' => $upload['token'], 'configuration' => $configuration])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->assertDatabaseCount('certificate_templates', 0);

        $version = $this->version($actor);
        $this->putJson(self::URI.'/'.$version->certificate_template_id, [
            'name' => 'Overflowing edit', 'version_id' => $version->id, 'base_version' => $version->id,
            'configuration' => $configuration,
        ])->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->assertDatabaseCount('certificate_template_versions', 1);

        // Existing versions are left intact while issuance filters their eligibility.
        DB::table('certificate_template_versions')->where('id', $version->id)->update(['configuration' => json_encode($configuration, JSON_THROW_ON_ERROR)]);
        $good = $this->version($actor);
        $this->getJson('/api/v1/certificates/issuance/options')->assertOk()->assertJsonCount(1, 'data.versions')
            ->assertJsonPath('data.versions.0.id', $good->id);
        $this->getJson(self::URI.'/'.$version->certificate_template_id)->assertOk();
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $program = $this->program();
        $trainee = $this->trainee($program);
        $issuance = '/api/v1/certificates/issuance/programs/'.$program->id;
        $input = ['template_version_id' => $version->id, 'trainee_ids' => [$trainee->id]];
        $this->postJson($issuance.'/plan', $input + ['mode' => 'explicit'])->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->postJson($issuance.'/confirm', $input + ['request_key' => (string) Str::uuid(), 'confirmed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_document_process_recovers_when_windows_temp_variables_are_stripped(): void
    {
        $this->actingAs($this->member('HR'), 'api');
        $keys = ['TEMP', 'TMP', 'USERPROFILE', 'ComSpec', 'WINDIR'];
        $original = [];
        foreach ($keys as $key) {
            $original[$key] = getenv($key, true);
            putenv($key);
        }

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $directory = Storage::disk('private')->path('certificate-proof-work');
                $process = CertificatePhpProcess::make('certificate-document.php', [$directory, 'normalize'], $directory, 12, 128, false);
                $this->assertNotNull($process);
                $env = array_change_key_case($process->getEnv(), CASE_UPPER);
                $this->assertSame($directory, $env['TEMP'] ?? null);
                $this->assertSame($directory, $env['TMP'] ?? null);
            }

            $this->upload($this->pdf())->assertCreated();
        } finally {
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }
    }

    private function upload(string $bytes, string $name = 'background.pdf')
    {
        return $this->post(self::URI.'/backgrounds', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], [
            'Accept' => 'application/json', 'Accept-Language' => 'en',
        ]);
    }

    private function pdf(
        bool $active = false,
        bool $multiple = false,
        string $catalogEntries = '',
        string $pageEntries = '',
        array $extraObjects = [],
        ?string $contents = null,
        bool $xrefStream = false,
    ): string {
        $action = $active ? '/OpenAction << /S /JavaScript /JS (void 0) >>' : '';
        $count = $multiple ? 2 : 1;
        $pages = $multiple ? '3 0 R 5 0 R' : '3 0 R';
        $leaf = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.276 841.89] /Contents 4 0 R $pageEntries >>";
        $objects = [
            "<< /Type /Catalog /Pages 2 0 R $action $catalogEntries >>",
            "<< /Type /Pages /Count $count /Kids [$pages] >>",
            $leaf,
            $contents ?? $this->pdfStream('0 .5 .5 rg 10 10 50 50 re f'),
        ];
        if ($multiple) {
            $objects[] = $leaf;
        }
        $objects = [...$objects, ...$extraObjects];
        $pdf = "%PDF-2.0\n";
        $offsets = [];
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $offsets[] = strlen($pdf);
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($id + 1)." 0 obj\n$object\nendobj\n";
        }

        if ($xrefStream) {
            $xrefPosition = strlen($pdf);
            $xrefRecords = pack('CNn', 0, 0, 65535);
            foreach ([...$offsets, $xrefPosition] as $offset) {
                $xrefRecords .= pack('CNn', 1, $offset, 0);
            }
            $xrefObject = count($objects) + 1;
            $stream = $this->pdfStream(gzcompress($xrefRecords), '/Type /XRef /Root 1 0 R /W [1 4 2] /Filter /FlateDecode /Size '.($xrefObject + 1));

            return $pdf."$xrefObject 0 obj\n$stream\nendobj\nstartxref\n$xrefPosition\n%%EOF\n";
        }

        return $pdf."xref\n0 ".(count($objects) + 1)."\n$xref"."trailer\n<< /Root 1 0 R /Size ".(count($objects) + 1)." >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    private function attachmentObjects(): array
    {
        return [
            '<< /Type /Filespec /F (note.txt) /AFRelationship /Supplement /EF << /F 6 0 R >> >>',
            $this->pdfStream('Harmless attachment', '/Type /EmbeddedFile /Subtype /text#2Fplain'),
        ];
    }

    private function pdfStream(string $bytes, string $entries = ''): string
    {
        return '<< /Length '.strlen($bytes)." $entries >>\nstream\n$bytes\nendstream";
    }
}
