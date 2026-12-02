<?php

namespace dokuwiki\plugin\totext\test;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use dokuwiki\plugin\totext\Extractor\DocExtractor;
use DokuWikiTest;

/**
 * Tests for the DOC extractor, run against real Apache Tika sample documents.
 *
 * @group plugin_totext
 */
class DocExtractorTest extends DokuWikiTest
{
    /** @var string[] */
    protected $pluginsEnabled = ['totext'];

    /** text limit in bytes used by the limited extractor */
    public const LIMIT = 50;

    public function testExtractsHeadingsBodyAndTables()
    {
        $text = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->text;
        $this->assertStringContainsString('Sample Word Document Title', $text);
        $this->assertStringContainsString('Heading Level 1', $text);
        $this->assertStringContainsString('This is a sample Microsoft Word Document.', $text);
        $this->assertStringContainsString('This is a table', $text);
        $this->assertStringContainsString('Nested table', $text);
    }

    public function testExtractsHeaderAndFooterText()
    {
        $text = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->text;
        $this->assertStringContainsString('This is the header for our document', $text);
        $this->assertStringContainsString('This is the footer for our document', $text);
    }

    public function testExtractsFootnotesAndTextBoxes()
    {
        $text = (new DocExtractor())->extract(Samples::path('tika-various.doc'))->text;
        $this->assertStringContainsString('This is a footnote.', $text);
        $this->assertStringContainsString('Here is a text box', $text);
    }

    public function testKeepsFieldResultWithoutInstruction()
    {
        // the sample stores the link as: HYPERLINK "http://tika.apache.org/" + separator + Tika
        $text = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->text;
        $this->assertStringContainsString('Apache Tika: http://tika.apache.org/ Tika', $text);
        $this->assertStringNotContainsString('HYPERLINK', $text);
    }

    public function testPreservesMultibyteUtf8()
    {
        $text = (new DocExtractor())->extract(Samples::path('tika-various.doc'))->text;
        $this->assertStringContainsString('ゾルゲと尾崎', $text, 'Japanese text lost');
        $this->assertStringContainsString('𐌲𐌿𐍄𐌹𐍃𐌺', $text, 'four-byte Gothic text lost');
    }

    public function testConvertsEightBitText()
    {
        // the sample stores its text with one byte per character, the apostrophe is byte 0x92
        $text = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->text;
        $this->assertStringContainsString('That’s it!', $text);
    }

    public function testTruncatesTextAtLimit()
    {
        $full = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->text;
        $limited = new class extends DocExtractor {
            protected const MAX_TEXT_SIZE = DocExtractorTest::LIMIT;
        };
        $text = $limited->extract(Samples::path('tika-sample.doc'))->text;
        $this->assertLessThanOrEqual(self::LIMIT, strlen($text));
        $this->assertNotSame('', $text);
        $this->assertStringStartsWith($text, $full);
    }

    public function testExtractsSummaryMetadata()
    {
        $meta = (new DocExtractor())->extract(Samples::path('tika-sample.doc'))->metadata;
        $this->assertSame('Sample Word Document', $meta['Title']);
        $this->assertSame('Keith Bennett', $meta['Author']);
        $this->assertSame('2010-11-12T16:22:00Z', $meta['Created']);
        $this->assertSame('2010-11-12T16:22:00Z', $meta['Modified']);
        $this->assertSame('Microsoft Office Word', $meta['Producer']);
    }

    public function testDropsEmptyAndUnmappedMetadataValues()
    {
        $meta = (new DocExtractor())->extract(Samples::path('tika-various.doc'))->metadata;
        $this->assertSame(['Created', 'Modified', 'Subject', 'Author', 'Keywords'], array_keys($meta));
        $this->assertSame('Subject is here', $meta['Subject']);
        $this->assertSame('Keyword1 Keyword2', $meta['Keywords']);
    }

    public function testEncryptedDocumentRecordsTextErrorButKeepsMetadata()
    {
        $result = (new DocExtractor())->extract(Samples::path('tika-protected.doc'));
        $this->assertInstanceOf(ExtractionException::class, $result->textError);
        $this->assertSame('', $result->text);
        $this->assertNull($result->metadataError);
        $this->assertSame('Antoni', $result->metadata['Author']);
    }

    public function testCorruptFileThrows()
    {
        $this->expectException(ExtractionException::class);
        (new DocExtractor())->extract(Samples::corrupt('doc'));
    }
}
