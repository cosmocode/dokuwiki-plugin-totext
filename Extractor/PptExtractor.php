<?php

namespace dokuwiki\plugin\totext\Extractor;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use Generator;

/**
 * Extracts text and metadata from PowerPoint 97-2003 (.ppt) presentations.
 *
 * Slides are emitted in presentation order under "=== Slide N ===" headers,
 * each optionally followed by a "--- Notes ---" section. Only the current
 * version of each slide is read. Text of the slide masters is not part of the
 * output.
 */
class PptExtractor extends AbstractCompoundFileExtractor
{
    /** @var int record type of the container with the presentation wide data */
    protected const DOCUMENT = 0x03E8;
    /** @var int record type of the container of one slide */
    protected const SLIDE = 0x03EE;
    /** @var int record type of the container of one notes page */
    protected const NOTES = 0x03F0;
    /** @var int record type of the reference from a slide list to a slide or notes page */
    protected const SLIDE_PERSIST = 0x03F3;
    /** @var int record type of the reference from a text box to a text in the slide list */
    protected const OUTLINE_REF = 0x0F9E;
    /** @var int record type of the start of a text in the slide list */
    protected const TEXT_HEADER = 0x0F9F;
    /** @var int record type of a text with two bytes per character */
    protected const TEXT_CHARS = 0x0FA0;
    /** @var int record type of a text with one byte per character */
    protected const TEXT_BYTES = 0x0FA8;
    /** @var int record type of the list of slides, of masters or of notes pages */
    protected const SLIDE_LIST = 0x0FF0;
    /** @var int record type of the description of one save operation */
    protected const USER_EDIT = 0x0FF5;
    /** @var int record type of the pointer to the newest save operation */
    protected const CURRENT_USER = 0x0FF6;
    /** @var int record type of the list with the positions of the records that a save operation wrote */
    protected const PERSIST_DIRECTORY = 0x1772;
    /** @var int record type of the text of a shape, its content is a list of records */
    protected const CLIENT_TEXTBOX = 0xF00D;

    /** @var int number of bytes to read from the file in one step */
    protected const CHUNK = 65536;

    /** @var CompoundFile the container of the presentation */
    protected CompoundFile $file;
    /** @var array{sectors: int[], size: int, mini: bool} the stream that contains the records */
    protected array $stream;
    /** @var array<int, int> position of the current version of each persist object by identifier */
    protected array $persist;
    /** @var array<int, array{persist: int, texts: array<int, array{int, int, int}|null>}> the slides in order */
    protected array $slides;
    /** @var array<int, int> persist identifier of each notes page by notes identifier */
    protected array $notes;

    /** @inheritDoc */
    protected function extractText(CompoundFile $file): iterable
    {
        $this->file = $file;
        $this->loadSlides();

        foreach ($this->slides as $number => $slide) {
            yield '=== Slide ' . ($number + 1) . " ===\n";
            yield from $this->readTexts($slide['persist'], self::SLIDE, $slide['texts']);

            $notes = '';
            foreach ($this->readNotes($slide['persist']) as $chunk) {
                $notes .= $chunk;
                if (strlen($notes) > static::MAX_TEXT_SIZE) {
                    break;
                }
            }
            if (trim($notes) !== '') {
                yield "--- Notes ---\n" . $notes;
            }
        }
    }

    /**
     * Read the positions of the current records and the list of slides
     *
     * @throws ExtractionException if the file is not a readable PowerPoint 97-2003 presentation
     */
    protected function loadSlides(): void
    {
        $this->persist = [];
        $this->notes = [];

        $user = $this->file->openStream('Current User');
        $head = $user['size'] < 20 ? '' : $this->file->readStream($user, 0, 20);
        if ($head === '' || CompoundFile::uint16($head, 2) !== self::CURRENT_USER) {
            throw new ExtractionException('Not a PowerPoint 97-2003 presentation');
        }
        if (CompoundFile::uint32($head, 12) === 0xF3D1C4DF) {
            throw new ExtractionException('The presentation is encrypted');
        }
        $this->stream = $this->file->openStream('PowerPoint Document');

        // each save operation points to the one before it, the newest position of a record is the valid one
        $documentRef = null;
        $seen = [];
        $offset = CompoundFile::uint32($head, 16);
        while ($offset !== 0) {
            $edit = $this->readHeader($offset);
            if ($edit['type'] !== self::USER_EDIT || isset($seen[$offset])) {
                throw new ExtractionException('Damaged presentation');
            }
            if ($edit['length'] > 28) {
                throw new ExtractionException('The presentation is encrypted');
            }
            $seen[$offset] = true;
            $body = $this->file->readStream($this->stream, $offset + 8, 20);
            $documentRef ??= CompoundFile::uint32($body, 16);
            $this->loadPersistDirectory(CompoundFile::uint32($body, 12));
            $offset = CompoundFile::uint32($body, 8);
        }

        if (!isset($this->persist[$documentRef])) {
            throw new ExtractionException('Damaged presentation');
        }
        $pos = $this->persist[$documentRef];
        $document = $this->readHeader($pos);
        if ($document['type'] !== self::DOCUMENT) {
            throw new ExtractionException('Damaged presentation');
        }

        // only the slide lists in the document container are read, all records inside of them are handled as a
        // flat sequence
        $slides = [];
        $end = $pos + 8 + $document['length'];
        $list = null;
        $listEnd = 0;
        $pos += 8;
        while ($pos + 8 <= $end) {
            $record = $this->readHeader($pos);
            if ($pos >= $listEnd) {
                $list = null;
            }

            if ($record['type'] === self::SLIDE_LIST) {
                $list = $record['instance'];
                $listEnd = $pos + 8 + $record['length'];
                $pos += 8;
                continue;
            }
            if ($list !== null && $record['container']) {
                $pos += 8;
                continue;
            }

            if ($record['type'] === self::SLIDE_PERSIST && $list !== null) {
                $body = $this->file->readStream($this->stream, $pos + 8, 16);
                if ($list === 0) {
                    $slides[] = ['persist' => CompoundFile::uint32($body, 0), 'texts' => []];
                } elseif ($list === 2) {
                    $this->notes[CompoundFile::uint32($body, 12)] = CompoundFile::uint32($body, 0);
                }
            } elseif ($list === 0 && $slides) {
                $texts = &$slides[count($slides) - 1]['texts'];
                if ($record['type'] === self::TEXT_HEADER) {
                    $texts[] = null;
                } elseif ($texts && in_array($record['type'], [self::TEXT_CHARS, self::TEXT_BYTES])) {
                    $texts[count($texts) - 1] = [$pos + 8, $record['length'], $record['type']];
                }
                unset($texts);
            }
            $pos += 8 + $record['length'];
        }
        $this->slides = $slides;
    }

    /**
     * Add the record positions of one save operation to the list of current positions
     *
     * @param int $offset position of the persist directory in the stream
     * @throws ExtractionException if the directory is damaged
     */
    protected function loadPersistDirectory(int $offset): void
    {
        $record = $this->readHeader($offset);
        if ($record['type'] !== self::PERSIST_DIRECTORY) {
            throw new ExtractionException('Damaged presentation');
        }
        $body = $this->file->readStream($this->stream, $offset + 8, $record['length']);

        // each entry has the first identifier in 20 bits and a count in 12 bits, then one position per identifier
        $pos = 0;
        while ($pos + 4 <= strlen($body)) {
            $entry = CompoundFile::uint32($body, $pos);
            $pos += 4;
            for ($id = $entry & 0xFFFFF, $count = $entry >> 20; $count > 0; $count--, $id++, $pos += 4) {
                $this->persist[$id] ??= CompoundFile::uint32($body, $pos);
            }
        }
    }

    /**
     * Read the text of the notes page of a slide
     *
     * @param int $persistId persist identifier of the slide container
     * @return Generator<string> the text in UTF-8 chunks
     * @throws ExtractionException if the records are damaged
     */
    protected function readNotes(int $persistId): Generator
    {
        if (!isset($this->persist[$persistId])) {
            return;
        }

        // the first record in the slide container has the identifier of the notes page at byte 24
        $offset = $this->persist[$persistId];
        $notesId = CompoundFile::uint32($this->file->readStream($this->stream, $offset + 32, 4), 0);
        if (isset($this->notes[$notesId])) {
            yield from $this->readTexts($this->notes[$notesId], self::NOTES);
        }
    }

    /**
     * Read all texts of a slide or of a notes page
     *
     * @param int $persistId persist identifier of the slide or notes container
     * @param int $type expected record type of the container
     * @param array<int, array{int, int, int}|null> $outline position, length and record type of the texts that
     *                                                         the slide list has for this slide
     * @return Generator<string> the text in UTF-8 chunks
     * @throws ExtractionException if the records are damaged
     */
    protected function readTexts(int $persistId, int $type, array $outline = []): Generator
    {
        if (!isset($this->persist[$persistId])) {
            return;
        }
        $pos = $this->persist[$persistId];
        $container = $this->readHeader($pos);
        if ($container['type'] !== $type) {
            return;
        }

        // all records in the container are handled as a flat sequence
        $end = $pos + 8 + $container['length'];
        $pos += 8;
        while ($pos + 8 <= $end) {
            $record = $this->readHeader($pos);
            $pos += 8;
            if ($record['container'] || $record['type'] === self::CLIENT_TEXTBOX) {
                continue;
            }

            if ($record['type'] === self::TEXT_CHARS || $record['type'] === self::TEXT_BYTES) {
                yield from $this->readText($pos, min($record['length'], $end - $pos), $record['type']);
            } elseif ($record['type'] === self::OUTLINE_REF) {
                $index = CompoundFile::uint32($this->file->readStream($this->stream, $pos, 4), 0);
                if (isset($outline[$index])) {
                    yield from $this->readText(...$outline[$index]);
                }
            }
            $pos += $record['length'];
        }
    }

    /**
     * Read the content of one text record
     *
     * @param int $pos position of the text in the stream
     * @param int $length length of the text in bytes
     * @param int $type record type of the text
     * @return Generator<string> the text in UTF-8 chunks, with a line feed at the end
     * @throws ExtractionException if the text is not inside the stream
     */
    protected function readText(int $pos, int $length, int $type): Generator
    {
        $encoding = 'ISO-8859-1';
        if ($type === self::TEXT_CHARS) {
            $encoding = 'UTF-16LE';
            $length -= $length % 2;
        }

        while ($length > 0) {
            $raw = $this->file->readStream($this->stream, $pos, min(self::CHUNK, $length));
            // keep the two halves of a surrogate pair in the same chunk
            if ($type === self::TEXT_CHARS && strlen($raw) > 2 && (ord($raw[-1]) & 0xFC) === 0xD8) {
                $raw = substr($raw, 0, -2);
            }
            $pos += strlen($raw);
            $length -= strlen($raw);

            $text = strtr(mb_convert_encoding($raw, 'UTF-8', $encoding), "\r\x0B", "\n\n");
            yield preg_replace('/[\x00-\x08\x0C-\x1F]/', '', $text);
        }
        yield "\n";
    }

    /**
     * Read the header of a record
     *
     * @param int $pos position of the record in the stream
     * @return array{type: int, instance: int, container: bool, length: int} length is the size of the content
     * @throws ExtractionException if the header is not inside the stream
     */
    protected function readHeader(int $pos): array
    {
        $header = unpack('vversion/vtype/Vlength', $this->file->readStream($this->stream, $pos, 8));
        return [
            'type' => $header['type'],
            'instance' => $header['version'] >> 4,
            'container' => ($header['version'] & 0xF) === 0xF,
            'length' => $header['length'],
        ];
    }
}
