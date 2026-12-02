<?php

namespace dokuwiki\plugin\totext\test;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use dokuwiki\plugin\totext\Extractor\XlsExtractor;
use dokuwiki\plugin\totext\Extractor\XlsxExtractor;
use DokuWikiTest;

/**
 * Tests for the XLS extractor, run against real Apache Tika sample workbooks.
 *
 * @group plugin_totext
 */
class XlsExtractorTest extends DokuWikiTest
{
    /** @var string[] */
    protected $pluginsEnabled = ['totext'];

    public function testIncludesSheetHeaderAndTabSeparatedCells()
    {
        $text = (new XlsExtractor())->extract(Samples::path('tika-sample.xls'))->text;
        $this->assertStringStartsWith("=== Sheet: Feuil1 ===\nSample Excel Worksheet", $text);
        $this->assertStringContainsString("Number\tSquare", $text);
    }

    public function testExtractsNumbersAndFormulaResults()
    {
        // the first column has number cells, the second column has formulas
        $text = (new XlsExtractor())->extract(Samples::path('tika-sample.xls'))->text;
        $this->assertStringContainsString("\n1\t1\n2\t4\n3\t9\n", $text);
        $this->assertStringContainsString("\n15\t225\n", $text);
    }

    public function testTextMatchesXlsxVersion()
    {
        // both samples are the same workbook, only the tabs of blank cells differ
        $rows = fn(string $text) => array_map('rtrim', explode("\n", $text));
        $xls = (new XlsExtractor())->extract(Samples::path('tika-sample.xls'))->text;
        $xlsx = (new XlsxExtractor())->extract(Samples::path('tika-sample.xlsx'))->text;
        $this->assertSame($rows($xlsx), $rows($xls));
    }

    public function testExtractsSummaryMetadata()
    {
        $meta = (new XlsExtractor())->extract(Samples::path('tika-sample.xls'))->metadata;
        $this->assertSame('Simple Excel document', $meta['Title']);
        $this->assertSame('Keith Bennett', $meta['Author']);
        $this->assertSame('Microsoft Excel', $meta['Producer']);
    }

    public function testEncryptedWorkbookRecordsTextErrorButKeepsMetadata()
    {
        $result = (new XlsExtractor())->extract(Samples::path('tika-protected.xls'));
        $this->assertInstanceOf(ExtractionException::class, $result->textError);
        $this->assertSame('', $result->text);
        $this->assertNull($result->metadataError);
        $this->assertSame('Antoni', $result->metadata['Author']);
    }

    public function testCorruptFileThrows()
    {
        $this->expectException(ExtractionException::class);
        (new XlsExtractor())->extract(Samples::corrupt('xls'));
    }
}
