<?php

namespace dokuwiki\plugin\totext\test;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use dokuwiki\plugin\totext\Extractor\PptExtractor;
use dokuwiki\plugin\totext\Extractor\PptxExtractor;
use DokuWikiTest;

/**
 * Tests for the PPT extractor, run against real Apache Tika sample presentations.
 *
 * @group plugin_totext
 */
class PptExtractorTest extends DokuWikiTest
{
    /** @var string[] */
    protected $pluginsEnabled = ['totext'];

    public function testExtractsSlideText()
    {
        $text = (new PptExtractor())->extract(Samples::path('tika-sample.ppt'))->text;
        $this->assertStringStartsWith("=== Slide 1 ===\nSample Powerpoint Slide\n", $text);
        $this->assertStringContainsString('Powerpoint X for Mac', $text);
        $this->assertStringNotContainsString('=== Slide 2 ===', $text);
    }

    public function testExtractsTablesTextBoxesAndNotes()
    {
        $text = (new PptExtractor())->extract(Samples::path('tika-various.ppt'))->text;
        $this->assertStringContainsString('Row 1 Col 1', $text);
        $this->assertStringContainsString('Here is a text box', $text);
        $this->assertStringContainsString('--- Notes ---', $text);
        $this->assertLessThan(
            strpos($text, 'This is the footer text.'),
            strpos($text, '--- Notes ---'),
            'notes text must follow the notes header'
        );
    }

    public function testPreservesMultibyteUtf8()
    {
        $text = (new PptExtractor())->extract(Samples::path('tika-various.ppt'))->text;
        $this->assertStringContainsString('ゾルゲと尾崎', $text, 'Japanese text lost');
        $this->assertStringContainsString('𐌲𐌿𐍄𐌹𐍃𐌺', $text, 'four-byte Gothic text lost');
    }

    public function testSlideTextMatchesPptxVersion()
    {
        // both samples are the same presentation, the order of the lines must agree
        $lines = fn(string $text) => array_values(array_filter(array_map('trim', explode("\n", $text))));
        $ppt = $lines((new PptExtractor())->extract(Samples::path('tika-various.ppt'))->text);
        $pptx = $lines((new PptxExtractor())->extract(Samples::path('tika-various.pptx'))->text);

        $notes = array_search('--- Notes ---', $pptx);
        $this->assertSame(array_slice($pptx, 0, $notes + 1), array_slice($ppt, 0, $notes + 1));
    }

    public function testExtractsSummaryMetadata()
    {
        $meta = (new PptExtractor())->extract(Samples::path('tika-sample.ppt'))->metadata;
        $this->assertSame('Sample Powerpoint Slide', $meta['Title']);
        $this->assertSame('Keith Bennett', $meta['Author']);
        $this->assertSame('2007-09-14T17:33:12Z', $meta['Created']);
        $this->assertSame('Microsoft PowerPoint', $meta['Producer']);
    }

    public function testEncryptedPresentationRecordsTextError()
    {
        $result = (new PptExtractor())->extract(Samples::path('tika-protected.ppt'));
        $this->assertInstanceOf(ExtractionException::class, $result->textError);
        $this->assertStringContainsString('encrypted', $result->textError->getMessage());
        $this->assertSame('', $result->text);
    }

    public function testCorruptFileThrows()
    {
        $this->expectException(ExtractionException::class);
        (new PptExtractor())->extract(Samples::corrupt('ppt'));
    }
}
