<?php

namespace Bherila\GenAiLaravel\Tests\Unit;

use Bherila\GenAiLaravel\Clients\GeminiClient;
use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\FileConversion\WordArchiveSanitizer;
use Bherila\GenAiLaravel\FileConversion\WordDocumentToPdf;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

/**
 * PhpWord reads a .docx with image loading on, and for an image whose
 * relationship is `TargetMode="External"` it loads the target itself: a URL is
 * fetched by the server and a local file ends up in the PDF. The documents are
 * built here; `http` and `https` are served by a recording stream wrapper, so a
 * fetch is seen and nothing leaves the process.
 */
class WordArchiveSanitizerTest extends TestCase
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const REMOTE_IMAGE = 'https://ssrf-probe.invalid/pixel.gif';

    protected function setUp(): void
    {
        parent::setUp();

        RecordingRemoteHost::$opened = [];
    }

    /**
     * Where a document can keep its external relationship, and the target.
     *
     * PhpWord reads every non-directory entry under `word/_rels/` as a
     * relationships part, whatever its suffix, keyed by the name without
     * `.xml.rels`, and a later entry replaces an earlier one with that key.
     *
     * @return array<string, array{string, string}>
     */
    public static function placements(): array
    {
        return [
            'the document part, over https' => ['document.xml.rels', self::REMOTE_IMAGE],
            'the document part, over http' => ['document.xml.rels', 'http://ssrf-probe.invalid/pixel.gif'],
            'a suffix-less word/_rels/document' => ['suffix-less document', self::REMOTE_IMAGE],
            'a later entry with the document key' => ['duplicate document key', self::REMOTE_IMAGE],
            'a suffix-less header part' => ['suffix-less header', self::REMOTE_IMAGE],
        ];
    }

    #[DataProvider('placements')]
    public function test_an_external_image_is_never_fetched_and_the_embedded_image_still_renders(string $placement, string $target): void
    {
        $docx = $this->docxWithExternalImage($placement, $target);

        $pdf = $this->withRecordingRemoteHost(
            fn (): string => (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true),
        );

        $this->assertSame([], RecordingRemoteHost::$opened);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, $this->imageCount($pdf), 'The image inside the archive is drawn, and only that one.');
    }

    public function test_a_local_file_named_as_an_external_image_never_reaches_the_pdf(): void
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'genai-local-secret-');
        $image = imagecreatetruecolor(7, 3);
        $this->assertNotFalse($image);
        imagegif($image, $local);

        try {
            $docx = $this->docxWithExternalImage('document.xml.rels', 'file://'.$local);
            $pdf = (string) base64_decode(WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME), true);
        } finally {
            @unlink($local);
        }

        $this->assertSame(1, $this->imageCount($pdf), 'Only the image inside the archive is drawn, not the local file.');
    }

    public function test_gemini_inline_files_are_cleaned_by_the_converter_itself(): void
    {
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        ])]);
        $docx = $this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE);

        $this->withRecordingRemoteHost(function () use ($docx): void {
            (new GeminiClient(apiKey: 'test'))->converseWithInlineFile(base64_encode($docx), self::DOCX_MIME, 'Summarize.');
        });

        $this->assertSame([], RecordingRemoteHost::$opened);
        $sent = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage'));
        $this->assertCount(1, $sent);
        $parts = $sent->first()[0]->data()['contents'][0]['parts'] ?? [];
        $pdfs = array_values(array_filter($parts, fn (array $part): bool => ($part['inline_data']['mime_type'] ?? '') === 'application/pdf'));
        $this->assertCount(1, $pdfs);
        $this->assertSame(1, $this->imageCount((string) base64_decode($pdfs[0]['inline_data']['data'], true)));
    }

    public function test_external_relationships_are_removed_from_every_part_and_internal_ones_kept(): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip): void {
            $zip->addFromString(
                'word/_rels/header1.xml.rels',
                '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rIdHeaderRemote" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="file:///etc/passwd" TargetMode=" external "/>'
                .'<Other Id="rIdOddlyNamed" Target="http://ssrf-probe.invalid/odd" TargetMode="External"/>'
                .'</Relationships>',
            );
        });

        $parts = $this->relationshipsParts(WordArchiveSanitizer::withoutExternalRelationships($docx));

        $this->assertArrayHasKey('word/_rels/document.xml.rels', $parts);
        $this->assertStringNotContainsString('TargetMode', $parts['word/_rels/document.xml.rels']);
        $this->assertStringNotContainsString('ssrf-probe', $parts['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('media/', $parts['word/_rels/document.xml.rels'], 'The embedded image relationship stays.');
        $this->assertArrayHasKey('word/_rels/header1.xml.rels', $parts);
        $this->assertStringNotContainsString('rIdHeaderRemote', $parts['word/_rels/header1.xml.rels']);
        $this->assertStringNotContainsString('rIdOddlyNamed', $parts['word/_rels/header1.xml.rels']);
    }

    public function test_a_document_with_no_external_relationship_is_passed_through_unchanged(): void
    {
        $word = new PhpWord;
        $word->addSection()->addText('Nothing external here.');
        $docx = $this->save($word);

        $this->assertSame($docx, WordArchiveSanitizer::withoutExternalRelationships($docx));
    }

    public function test_a_corrupt_archive_is_refused_rather_than_converted(): void
    {
        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('not a readable Word archive');

        WordDocumentToPdf::convert(base64_encode('PK not really a zip archive'), self::DOCX_MIME);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableRelationships(): array
    {
        return [
            'not well-formed' => ['<Relationships><Relationship Id="rId1"', 'not well-formed XML'],
            'a document type declaration' => [
                '<?xml version="1.0"?><!DOCTYPE Relationships [<!ENTITY m "External">]>'
                .'<Relationships><Relationship Id="rIdRemote" Target="'.self::REMOTE_IMAGE.'" TargetMode="&m;"/></Relationships>',
                'declares a document type',
            ],
            'larger than any real one' => [
                // Distinct numbers, so the archive's compression ratio stays
                // ordinary and the part, not the archive, is what is refused.
                '<Relationships>'.implode(' ', range(1, 200_000)).'</Relationships>',
                'too large to check',
            ],
        ];
    }

    #[DataProvider('unreadableRelationships')]
    public function test_a_relationships_part_that_cannot_be_checked_is_refused(string $xml, string $reason): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip) use ($xml): void {
            $zip->addFromString('word/_rels/document.xml.rels', $xml);
        });

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage($reason);

        $this->withRecordingRemoteHost(fn (): string => WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME));
    }

    public function test_two_entries_with_one_name_are_refused(): void
    {
        $docx = $this->withArchive($this->docxWithExternalImage('document.xml.rels', self::REMOTE_IMAGE), function (ZipArchive $zip): void {
            // Same length as the real name, renamed below in the raw bytes,
            // which no ZIP library will write on purpose.
            $zip->addFromString('word/_rels/documenX.xml.rels', '<Relationships/>');
        });
        $docx = str_replace('word/_rels/documenX.xml.rels', 'word/_rels/document.xml.rels', $docx);

        $path = $this->tempFile($docx);
        try {
            WordArchiveSanitizer::sanitizeFile($path);
            $this->fail('An archive naming one relationships part twice was not refused.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('more than once', $e->getMessage());
        } finally {
            @unlink($path);
        }

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('more than once');
        WordDocumentToPdf::convert(base64_encode($docx), self::DOCX_MIME);
    }

    /**
     * A one-page letter with a header, a hyperlink, and one image stored
     * inside the archive, plus a VML image whose relationship, marked external,
     * names $target. The relationship is kept where $placement says.
     */
    private function docxWithExternalImage(string $placement, string $target): string
    {
        $png = (string) tempnam(sys_get_temp_dir(), 'genai-docx-image-');
        $image = imagecreatetruecolor(4, 4);
        $this->assertNotFalse($image);
        imagepng($image, $png);

        try {
            $word = new PhpWord;
            $section = $word->addSection();
            $section->addHeader()->addText('Example letterhead');
            $section->addText('A letter with a picture.');
            $section->addLink('https://example.invalid/terms', 'Terms');
            $section->addImage($png, ['width' => 20, 'height' => 20]);
            $docx = $this->save($word);
        } finally {
            @unlink($png);
        }

        $external = '<Relationship Id="rIdRemote" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="'.$target.'" TargetMode="External"/>';
        $pict = '<w:p><w:r><w:pict><v:shape><v:imagedata r:id="rIdRemote"/></v:shape></w:pict></w:r></w:p>';

        return $this->withArchive($docx, function (ZipArchive $zip) use ($placement, $external, $pict): void {
            $documentRels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $this->assertStringContainsString('</Relationships>', $documentRels);
            $withExternal = str_replace('</Relationships>', $external.'</Relationships>', $documentRels);

            if ($placement === 'suffix-less header') {
                $header = (string) $zip->getFromName('word/header1.xml');
                $this->assertNotSame('', $header);
                $zip->addFromString('word/header1.xml', (string) preg_replace('#(<w:hdr\b[^>]*>)#', '$1'.$pict, $header, 1));
                $zip->deleteName('word/_rels/header1.xml.rels');
                $zip->addFromString('word/_rels/header1', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$external.'</Relationships>');

                return;
            }

            $document = (string) $zip->getFromName('word/document.xml');
            $this->assertStringContainsString('<w:body>', $document);
            $zip->addFromString('word/document.xml', str_replace('<w:body>', '<w:body>'.$pict, $document));

            if ($placement === 'suffix-less document') {
                $this->assertTrue($zip->deleteName('word/_rels/document.xml.rels'));
            }

            $this->assertTrue($zip->addFromString(match ($placement) {
                'document.xml.rels' => 'word/_rels/document.xml.rels',
                'suffix-less document', 'duplicate document key' => 'word/_rels/document',
                default => throw new \LogicException("Unknown placement {$placement}."),
            }, $withExternal));
        });
    }

    private function imageCount(string $pdf): int
    {
        return (int) preg_match_all('#/Subtype\s*/Image#', $pdf);
    }

    private function save(PhpWord $word): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'genai-docx-');
        IOFactory::createWriter($word, 'Word2007')->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function tempFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'genai-docx-');
        file_put_contents($path, $bytes);

        return $path;
    }

    private function withArchive(string $bytes, callable $edit): string
    {
        $path = $this->tempFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $edit($zip);
        $zip->close();
        $edited = (string) file_get_contents($path);
        @unlink($path);

        return $edited;
    }

    /**
     * @return array<string, string>
     */
    private function relationshipsParts(string $bytes): array
    {
        $path = $this->tempFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if (str_ends_with($name, '.rels')) {
                $parts[$name] = (string) $zip->getFromIndex($index);
            }
        }
        $zip->close();
        @unlink($path);

        return $parts;
    }

    /**
     * Runs $convert with `http` and `https` served by the recording host.
     *
     * @template T
     *
     * @param  callable(): T  $convert
     * @return T
     */
    private function withRecordingRemoteHost(callable $convert): mixed
    {
        foreach (['http', 'https'] as $scheme) {
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, RecordingRemoteHost::class);
        }

        try {
            return $convert();
        } finally {
            stream_wrapper_restore('http');
            stream_wrapper_restore('https');
        }
    }
}

/**
 * Stands in for every `http` host: records each open and serves a valid 1x1
 * GIF, so a fetch that happens is seen rather than failing the conversion.
 */
final class RecordingRemoteHost
{
    /** @var list<string> */
    public static array $opened = [];

    /** @var resource|null */
    public $context;

    private string $body = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$opened[] = $path;
        $this->body = (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->body);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->body)];
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        self::$opened[] = $path;

        return ['size' => strlen($this->body)];
    }
}
