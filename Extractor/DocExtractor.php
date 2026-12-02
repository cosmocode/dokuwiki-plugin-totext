<?php

namespace dokuwiki\plugin\totext\Extractor;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use Generator;

/**
 * Extracts text and metadata from Word 97-2003 (.doc) documents.
 *
 * The text is read from the file in chunks. The memory use does not depend on the amount of text.
 */
class DocExtractor extends AbstractCompoundFileExtractor
{
    /** @var int the main document body */
    protected const MAIN = 0x4C;
    /** @var int the footnotes */
    protected const FOOTNOTES = 0x50;
    /** @var int the page headers and footers */
    protected const HEADERS = 0x54;
    /** @var int the endnotes */
    protected const ENDNOTES = 0x60;
    /** @var int the text boxes of the main document */
    protected const TEXTBOXES = 0x64;
    /** @var int the text boxes of the page headers and footers */
    protected const HEADER_TEXTBOXES = 0x68;

    /** @var int[] the parts of the document that are extracted, in output order */
    protected const STORIES = [
        self::MAIN,
        self::FOOTNOTES,
        self::ENDNOTES,
        self::HEADERS,
        self::TEXTBOXES,
        self::HEADER_TEXTBOXES,
    ];

    /** @var int number of characters to read from the file in one step */
    protected const CHUNK = 32768;

    /** @var CompoundFile the container of the document */
    protected CompoundFile $file;
    /** @var array{sectors: int[], size: int, mini: bool} the stream that contains the text */
    protected array $wordDocument;
    /** @var string the start of the WordDocument stream, contains the character count of each story */
    protected string $fib;
    /** @var array<int, array{start: int, end: int, offset: int, compressed: bool}> where the text is stored */
    protected array $pieces;

    /** @inheritDoc */
    protected function extractText(CompoundFile $file): iterable
    {
        $this->file = $file;
        $this->loadPieces();
        foreach (static::STORIES as $story) {
            yield from $this->readStory($story);
        }
    }

    /**
     * Read the list of text pieces from the document streams
     *
     * @throws ExtractionException if the file is not a readable Word 97-2003 document
     */
    protected function loadPieces(): void
    {
        $this->wordDocument = $this->file->openStream('WordDocument');
        $this->fib = $this->file->readStream($this->wordDocument, 0, 0x1AA);
        if (CompoundFile::uint16($this->fib, 0) !== 0xA5EC || CompoundFile::uint16($this->fib, 2) < 0xC1) {
            throw new ExtractionException('Not a Word 97-2003 document');
        }
        $flags = CompoundFile::uint16($this->fib, 0x0A);
        if ($flags & 0x0100) {
            throw new ExtractionException('The document is encrypted');
        }

        $table = $this->file->openStream(($flags & 0x0200) ? '1Table' : '0Table');
        $clx = $this->file->readStream(
            $table,
            CompoundFile::uint32($this->fib, 0x1A2),
            CompoundFile::uint32($this->fib, 0x1A6)
        );

        // blocks of formatting data come before the piece table
        $pos = 0;
        while (($clx[$pos] ?? '') === "\x01") {
            $pos += 3 + CompoundFile::uint16($clx, $pos + 1);
        }
        if (($clx[$pos] ?? '') !== "\x02") {
            throw new ExtractionException('No piece table found');
        }
        $plc = substr($clx, $pos + 5, CompoundFile::uint32($clx, $pos + 1));

        // the piece table has n+1 character positions, then n descriptors of 8 bytes
        $pieces = [];
        $count = intdiv(strlen($plc) - 4, 12);
        for ($i = 0; $i < $count; $i++) {
            $fc = CompoundFile::uint32($plc, ($count + 1) * 4 + $i * 8 + 2);
            $compressed = (bool)($fc & 0x40000000);
            $fc &= 0x3FFFFFFF;
            $pieces[] = [
                'start' => CompoundFile::uint32($plc, $i * 4),
                'end' => CompoundFile::uint32($plc, $i * 4 + 4),
                'offset' => $compressed ? intdiv($fc, 2) : $fc,
                'compressed' => $compressed,
            ];
        }
        $this->pieces = $pieces;
    }

    /**
     * Read the text of one part of the document
     *
     * Paragraphs, table cells and page breaks end with a line feed. Field instructions, for example the target of
     * a hyperlink, are not part of the text.
     *
     * @param int $story one of the story constants of this class
     * @return Generator<string> the text in UTF-8 chunks
     * @throws ExtractionException if the document is damaged
     */
    protected function readStory(int $story): Generator
    {
        $from = 0;
        for ($pos = self::MAIN; $pos < $story; $pos += 4) {
            $from += CompoundFile::uint32($this->fib, $pos);
        }
        $to = $from + CompoundFile::uint32($this->fib, $story);

        $fields = [];
        foreach ($this->pieces as $piece) {
            $cp = max($from, $piece['start']);
            $end = min($to, $piece['end']);

            while ($cp < $end) {
                $count = min(self::CHUNK, $end - $cp);
                $skip = $cp - $piece['start'];

                if ($piece['compressed']) {
                    $raw = $this->file->readStream($this->wordDocument, $piece['offset'] + $skip, $count);
                    $text = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
                } else {
                    $raw = $this->file->readStream($this->wordDocument, $piece['offset'] + 2 * $skip, 2 * $count);
                    // keep the two halves of a surrogate pair in the same chunk
                    if ($count > 1 && (ord($raw[-1]) & 0xFC) === 0xD8) {
                        $raw = substr($raw, 0, -2);
                        $count--;
                    }
                    $text = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
                }

                $text = $this->clean($text, $fields);
                if ($text !== '') {
                    yield $text;
                }
                $cp += $count;
            }
        }
    }

    /**
     * Convert the control characters of Word and remove the field instructions
     *
     * @param string $text UTF-8 text as stored in the document
     * @param bool[] $fields the open fields, true while the text is part of the field instruction
     * @return string
     */
    protected function clean(string $text, array &$fields): string
    {
        $text = strtr($text, "\r\x07\x0B\x0C\x0E\x1E", "\n\n\n\n\n-");

        $out = '';
        foreach (preg_split('/([\x13-\x15])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            if ($part === "\x13") {
                $fields[] = true;
            } elseif ($part === "\x14") {
                if ($fields) {
                    $fields[count($fields) - 1] = false;
                }
            } elseif ($part === "\x15") {
                array_pop($fields);
            } elseif (!in_array(true, $fields, true)) {
                $out .= $part;
            }
        }

        return preg_replace('/[\x00-\x08\x0F-\x1F]/', '', $out);
    }
}
