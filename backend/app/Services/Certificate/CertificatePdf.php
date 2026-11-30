<?php

namespace App\Services\Certificate;

use DomainException;
use Mpdf\Mpdf;
use OverflowException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PageBoundaries;

final class CertificatePdf extends Mpdf
{
    private const BLOCKED_KEYS = [
        'OpenAction', 'AA', 'A', 'AcroForm', 'XFA', 'Names', 'Annots', 'AF', 'EF', 'EmbeddedFiles',
        'RichMedia', 'JS', 'URI', 'Collection', 'UserUnit', 'FFilter', 'FDecodeParms',
    ];

    public function passivePage(string $source): string
    {
        $this->passiveSource($source, 1);

        return $this->importArchivePage(1);
    }

    public function passiveSource(string $source, int $pageLimit): int
    {
        return $this->verifySource($source, $pageLimit, false);
    }

    public function importBackgroundPage(string $source): string
    {
        $this->verifySource($source, 1, true);
        $this->validatePageContents(1);

        return $this->importArchivePage(1);
    }

    private function verifySource(string $source, int $pageLimit, bool $discardBackgroundAttachments): int
    {
        $pages = $this->setSourceFile($source);
        if ($pages > $pageLimit) {
            throw new OverflowException('PDF page count exceeds the supported range.');
        }
        if ($pages < 1) {
            throw new DomainException('PDF has no pages.');
        }
        $reader = $this->getPdfReader($this->currentReaderId);
        $parser = $reader->getParser();
        $backgroundPage = $discardBackgroundAttachments ? $reader->getPage(1)->getPageObject()->objectNumber : null;
        $seen = [];
        $budget = 25000;
        $this->verifyGraph($parser->getCatalog(), $parser, $seen, $budget, 0, $backgroundPage);

        return $pages;
    }

    public function validatePageContents(int $page): void
    {
        // FPDI's convenience method ignores decoding failures. Reject those before importing or storing originals.
        $reader = $this->getPdfReader($this->currentReaderId);
        $parser = $reader->getParser();
        $contents = PdfType::resolve(PdfDictionary::get($reader->getPage($page)->getPageDictionary(), 'Contents'), $parser);
        if ($contents instanceof PdfNull) {
            return;
        }
        foreach ($contents instanceof PdfArray ? $contents->value : [$contents] as $reference) {
            $stream = PdfType::resolve($reference, $parser);
            if (! $stream instanceof PdfStream) {
                throw new DomainException('Invalid PDF page content stream.');
            }
            $stream->getUnfilteredStream();
        }
    }

    public function importArchivePage(int $page): string
    {
        $dictionary = $this->getPdfReader($this->currentReaderId)->getPage($page)->getPageDictionary();
        $group = PdfDictionary::get($dictionary, 'Group');
        $template = $this->importPage($page, PageBoundaries::CROP_BOX, false);
        if (! $group instanceof PdfNull) {
            // Retain the source's transparency and color space without adding an extra group to plain pages.
            $this->importedPages[$template]['stream']->value->value['Group'] = $group;
        }

        return $template;
    }

    private function verifyGraph(PdfType $node, PdfParser $parser, array &$seen, int &$budget, int $depth, ?int $backgroundPage): void
    {
        if (--$budget < 0 || $depth > 64) {
            throw new DomainException('PDF structure exceeds the supported limit.');
        }
        $catalog = $backgroundPage !== null && $depth === 0;
        $page = false;
        if ($node instanceof PdfIndirectObjectReference) {
            if (isset($seen[$node->value])) {
                return;
            }
            $seen[$node->value] = true;
            $page = $node->value === $backgroundPage;
            $node = $parser->getIndirectObject($node->value)->value;
            if ($backgroundPage !== null && $node instanceof PdfIndirectObjectReference) {
                throw new DomainException('Unsupported PDF object reference.');
            }
        }
        $form = null;
        if ($node instanceof PdfStream) {
            $stream = $node;
            $node = $node->value;
            if (isset($node->value['F']) && ! ($node->value['F'] instanceof PdfNull)) {
                throw new DomainException('External PDF streams are unsupported.');
            }
            $subtype = $node->value['Subtype'] ?? null;
            if ($backgroundPage !== null && $subtype instanceof PdfName && self::decodeName($subtype->value) === 'Form') {
                $form = $stream;
            }
            if ($subtype instanceof PdfName && self::decodeName($subtype->value) === 'Image') {
                $width = $node->value['Width'] ?? null;
                $height = $node->value['Height'] ?? null;
                if (! ($width instanceof PdfNumeric) || ! ($height instanceof PdfNumeric) ||
                    min($width->value, $height->value) < 1 || max($width->value, $height->value) > 4000 ||
                    $width->value * $height->value > 8000000) {
                    throw new DomainException('The embedded PDF image exceeds the supported dimensions.');
                }
            }
        }
        if ($node instanceof PdfDictionary || $node instanceof PdfArray) {
            foreach ($node->value as $key => $value) {
                // PDF names may express ASCII characters using hexadecimal escapes.
                $key = is_string($key) ? self::decodeName($key) : $key;
                if (($catalog || $page) && $this->isDiscardedAttachment($key, $value, $catalog, $parser, $budget)) {
                    continue;
                }
                if ($backgroundPage !== null && ! ($value instanceof PdfNull)
                    && (in_array($key, ['OCProperties', 'OC'], true) || ($catalog && $key === 'OutputIntents'))) {
                    throw new DomainException('The PDF requires unsupported layers or document color settings.');
                }
                if (! ($value instanceof PdfNull) && in_array($key, self::BLOCKED_KEYS, true)) {
                    throw new DomainException('Active PDF content or unsupported PDF structure.');
                }
                $this->verifyGraph($value, $parser, $seen, $budget, $depth + 1, $backgroundPage);
            }
        } elseif ($node instanceof PdfName && in_array(self::decodeName($node->value), [
            'JavaScript', 'Launch', 'GoToR', 'GoToE', 'SubmitForm', 'ImportData', 'EmbeddedFile', 'RichMedia', 'PS', 'XFA', 'JPXDecode', 'JBIG2Decode',
        ], true)) {
            throw new DomainException('Active PDF content is unsupported.');
        }
        $form?->getUnfilteredStream();
    }

    private function isDiscardedAttachment(int|string $key, PdfType $value, bool $catalog, PdfParser $parser, int &$budget): bool
    {
        // The fresh output imports artwork, so catalog/page attachment declarations are unreachable from it.
        // Inspect only the declaration, never the embedded file stream. All artwork uses the strict graph checks.
        if ($key === 'AF') {
            $files = $this->resolveAttachmentDeclaration($value, $parser);
            if (! $files instanceof PdfArray || ($budget -= count($files->value)) < 0) {
                return false;
            }
            foreach ($files->value as $file) {
                if (! $file instanceof PdfIndirectObjectReference) {
                    return false;
                }
                $spec = $this->resolveAttachmentDeclaration($file, $parser);
                if (! $spec instanceof PdfDictionary) {
                    return false;
                }
                $type = PdfDictionary::get($spec, 'Type');
                $filename = PdfDictionary::get($spec, 'UF', PdfDictionary::get($spec, 'F'));
                if ((! $filename instanceof PdfString && ! $filename instanceof PdfHexString)
                    || (! $type instanceof PdfNull && (! $type instanceof PdfName || self::decodeName($type->value) !== 'Filespec'))) {
                    return false;
                }
            }

            return true;
        }
        if ($catalog && $key === 'Names') {
            $names = $this->resolveAttachmentDeclaration($value, $parser);
            if ($names instanceof PdfDictionary && count($names->value) === 1) {
                $name = array_key_first($names->value);

                return self::decodeName((string) $name) === 'EmbeddedFiles'
                    && $this->resolveAttachmentDeclaration($names->value[$name], $parser) instanceof PdfDictionary;
            }
        }

        return false;
    }

    private function resolveAttachmentDeclaration(PdfType $node, PdfParser $parser): PdfType
    {
        return $node instanceof PdfIndirectObjectReference ? $parser->getIndirectObject($node->value)->value : $node;
    }

    private static function decodeName(string $name): string
    {
        return preg_replace_callback('/#([a-fA-F0-9]{2})/', fn ($match) => chr(hexdec($match[1])), $name);
    }
}
