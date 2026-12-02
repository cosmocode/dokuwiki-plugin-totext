<?php

namespace dokuwiki\plugin\totext\Extractor;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use Generator;

/**
 * Extracts text and metadata from Excel 97-2003 (.xls) workbooks.
 *
 * Each sheet is rendered under a "=== Sheet: <name> ===" header with
 * tab-separated cells and newline-separated rows. Numbers and dates are
 * emitted as the stored numeric values.
 */
class XlsExtractor extends AbstractCompoundFileExtractor
{
    /** @var int record type of a formula cell with its last result */
    protected const FORMULA = 0x0006;
    /** @var int record type of the end of the workbook globals, of a sheet or of an embedded chart */
    protected const EOF = 0x000A;
    /** @var int record type of the encryption data */
    protected const FILEPASS = 0x002F;
    /** @var int record type of the continuation of a record that is larger than the record size limit */
    protected const CONTINUE = 0x003C;
    /** @var int record type of the name and position of a sheet */
    protected const BOUNDSHEET = 0x0085;
    /** @var int record type of a row of number cells */
    protected const MULRK = 0x00BD;
    /** @var int record type of the shared string table */
    protected const SST = 0x00FC;
    /** @var int record type of a cell that refers to the shared string table */
    protected const LABELSST = 0x00FD;
    /** @var int record type of a floating point number cell */
    protected const NUMBER = 0x0203;
    /** @var int record type of a cell with its own string */
    protected const LABEL = 0x0204;
    /** @var int record type of a boolean or error cell */
    protected const BOOLERR = 0x0205;
    /** @var int record type of the string result of the formula cell before it */
    protected const STRING = 0x0207;
    /** @var int record type of a number cell in a compact encoding */
    protected const RK = 0x027E;
    /** @var int record type of the start of the workbook globals, of a sheet or of an embedded chart */
    protected const BOF = 0x0809;

    /** @var int number of bytes to read from the file in one step */
    protected const BLOCK = 65536;
    /** @var int maximum size of the cache for shared strings in bytes */
    protected const CACHE_SIZE = 1048576;

    /** @var CompoundFile the container of the workbook */
    protected CompoundFile $file;
    /** @var array{sectors: int[], size: int, mini: bool} the stream that contains the records */
    protected array $stream;
    /** @var string the part of the stream that was read last */
    protected string $buffer;
    /** @var int position of the buffer in the stream */
    protected int $bufferStart;
    /** @var string a second buffer, it keeps the reads in the shared string table apart from the reads in a sheet */
    protected string $otherBuffer;
    /** @var int position of the second buffer in the stream */
    protected int $otherBufferStart;
    /** @var array<int, array{name: string, offset: int}> the worksheets in tab order */
    protected array $sheets;
    /** @var string for each shared string its position and the bytes left in its record, 6 packed bytes each */
    protected string $strings;
    /** @var array<int, string> shared strings that were read before, by their position in the table */
    protected array $cache;
    /** @var int number of bytes that the cache can still take */
    protected int $cacheLeft;

    /** @inheritDoc */
    protected function extractText(CompoundFile $file): iterable
    {
        $this->file = $file;
        $this->loadWorkbook();

        foreach ($this->sheets as $sheet) {
            yield "=== Sheet: {$sheet['name']} ===\n";
            yield from $this->readSheet($sheet['offset']);
            yield "\n";
        }
    }

    /**
     * Read the list of sheets and the positions of the shared strings
     *
     * @throws ExtractionException if the file is not a readable Excel 97-2003 workbook
     */
    protected function loadWorkbook(): void
    {
        $this->stream = $this->file->openStream('Workbook');
        $this->buffer = '';
        $this->bufferStart = 0;
        $this->otherBuffer = '';
        $this->otherBufferStart = 0;
        $this->sheets = [];
        $this->strings = '';
        $this->cache = [];
        $this->cacheLeft = self::CACHE_SIZE;

        [$type, $data] = $this->readRecord(0);
        if ($type !== self::BOF || CompoundFile::uint16($data, 0) !== 0x0600) {
            throw new ExtractionException('Not an Excel 97-2003 workbook');
        }

        $pos = 4 + strlen($data);
        while ($type !== self::EOF) {
            [$type, $data] = $this->readRecord($pos);
            if ($type === self::FILEPASS) {
                throw new ExtractionException('The workbook is encrypted');
            } elseif ($type === self::BOUNDSHEET && CompoundFile::uint16($data, 4) >> 8 === 0) {
                $namePos = $pos + 10;
                $nameLeft = strlen($data) - 6;
                $this->sheets[] = [
                    'name' => $this->readString($namePos, $nameLeft, 1),
                    'offset' => CompoundFile::uint32($data, 0),
                ];
            } elseif ($type === self::SST) {
                $this->loadStrings($pos + 12, strlen($data) - 8, CompoundFile::uint32($data, 4));
            }
            $pos += 4 + strlen($data);
        }
    }

    /**
     * Remember the position of each string in the shared string table
     *
     * @param int $pos position of the first string in the stream
     * @param int $left number of bytes from that position to the end of the record
     * @param int $count number of strings in the table
     * @throws ExtractionException if the table is damaged
     */
    protected function loadStrings(int $pos, int $left, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            if ($left === 0 && $this->readRecord($pos, true)[0] !== self::CONTINUE) {
                break;
            }
            if ($left === 0) {
                $left = $this->continueRecord($pos);
            }
            $this->strings .= pack('Vv', $pos, $left);
            $this->readString($pos, $left, 2, true);
        }
    }

    /**
     * Read the cells of one worksheet
     *
     * @param int $pos position of the sheet in the stream
     * @return Generator<string> the cells as tab separated rows in UTF-8 chunks
     * @throws ExtractionException if the records are damaged
     */
    protected function readSheet(int $pos): Generator
    {
        $out = '';
        $lastRow = null;
        $formula = '';
        // charts in a sheet are nested blocks with their own start and end records
        $depth = 0;

        do {
            [$type, $data] = $this->readRecord($pos);
            $recordPos = $pos;
            $pos += 4 + strlen($data);

            if ($type === self::BOF) {
                $depth++;
            } elseif ($type === self::EOF) {
                $depth--;
            }
            if ($depth !== 1) {
                continue;
            }

            // each entry is a column and a value
            $cells = [];
            if ($type === self::LABELSST) {
                $cells[] = [CompoundFile::uint16($data, 2), $this->getString(CompoundFile::uint32($data, 6))];
            } elseif ($type === self::LABEL) {
                $textPos = $recordPos + 10;
                $textLeft = strlen($data) - 6;
                $cells[] = [CompoundFile::uint16($data, 2), $this->readString($textPos, $textLeft)];
            } elseif ($type === self::NUMBER && strlen($data) >= 14) {
                $cells[] = [CompoundFile::uint16($data, 2), $this->formatNumber(unpack('e', $data, 6)[1])];
            } elseif ($type === self::RK) {
                $cells[] = [CompoundFile::uint16($data, 2), $this->decodeRk(CompoundFile::uint32($data, 6))];
            } elseif ($type === self::MULRK) {
                $column = CompoundFile::uint16($data, 2);
                for ($i = 4; $i + 6 <= strlen($data) - 2; $i += 6) {
                    $cells[] = [$column++, $this->decodeRk(CompoundFile::uint32($data, $i + 2))];
                }
            } elseif ($type === self::BOOLERR && strlen($data) >= 8 && $data[7] === "\0") {
                $cells[] = [CompoundFile::uint16($data, 2), (string)ord($data[6])];
            } elseif ($type === self::FORMULA && strlen($data) >= 14) {
                // the last two result bytes are 0xFFFF if the result is not a number
                if (substr($data, 12, 2) !== "\xFF\xFF") {
                    $cells[] = [CompoundFile::uint16($data, 2), $this->formatNumber(unpack('e', $data, 6)[1])];
                } elseif ($data[6] === "\x01") {
                    $cells[] = [CompoundFile::uint16($data, 2), (string)ord($data[8])];
                } elseif ($data[6] === "\x00") {
                    // a string result follows in its own record
                    $formula = $data;
                    continue;
                }
            } elseif ($type === self::STRING && $formula !== '') {
                $textPos = $recordPos + 4;
                $textLeft = strlen($data);
                $cells[] = [CompoundFile::uint16($formula, 2), $this->readString($textPos, $textLeft)];
                $data = $formula;
                $formula = '';
            }

            if ($cells) {
                $row = CompoundFile::uint16($data, 0);
                if ($lastRow !== null) {
                    $out .= $row === $lastRow ? "\t" : "\n";
                }
                $lastRow = $row;
                $out .= implode("\t", array_column($cells, 1));
            }
            if (strlen($out) >= self::BLOCK) {
                yield $out;
                $out = '';
            }
        } while ($depth > 0);

        yield $out;
    }

    /**
     * Get a string of the shared string table
     *
     * @param int $index position of the string in the table
     * @return string the UTF-8 text, empty if the table has no such string
     * @throws ExtractionException if the string is damaged
     */
    protected function getString(int $index): string
    {
        if (isset($this->cache[$index])) {
            return $this->cache[$index];
        }
        if (($index + 1) * 6 > strlen($this->strings)) {
            return '';
        }
        ['pos' => $pos, 'left' => $left] = unpack('Vpos/vleft', $this->strings, $index * 6);

        $this->swapBuffers();
        try {
            $text = $this->readString($pos, $left);
        } finally {
            $this->swapBuffers();
        }

        if (strlen($text) <= $this->cacheLeft) {
            $this->cache[$index] = $text;
            $this->cacheLeft -= strlen($text);
        }
        return $text;
    }

    /**
     * Read a string and move the position behind it
     *
     * A string can continue in the next record. The characters then start with a new flag byte, which gives their
     * size for that record.
     *
     * @param int $pos position of the string in the stream
     * @param int $left number of bytes from that position to the end of the record
     * @param int $lengthSize size of the character count in bytes, 1 or 2
     * @param bool $skip true to only move the position
     * @return string the UTF-8 text, empty if skipped
     * @throws ExtractionException if the string is damaged
     */
    protected function readString(int &$pos, int &$left, int $lengthSize = 2, bool $skip = false): string
    {
        $head = $this->readData($pos, $left, $lengthSize + 1);
        $count = $lengthSize === 1 ? ord($head[0]) : CompoundFile::uint16($head, 0);
        $flags = ord($head[$lengthSize]);
        // formatting runs and phonetic data follow the characters
        $extra = 0;
        if ($flags & 0x08) {
            $extra += 4 * CompoundFile::uint16($this->readData($pos, $left, 2), 0);
        }
        if ($flags & 0x04) {
            $extra += CompoundFile::uint32($this->readData($pos, $left, 4), 0);
        }

        $text = '';
        $wide = $flags & 0x01;
        while ($count > 0) {
            if ($left === 0) {
                $left = $this->continueRecord($pos);
                $wide = ord($this->readData($pos, $left, 1)) & 0x01;
            }
            $size = $wide ? 2 : 1;
            $chars = min($count, intdiv($left, $size));
            if ($chars === 0) {
                throw new ExtractionException('Damaged string');
            }
            $raw = $this->readData($pos, $left, $chars * $size, $skip);
            if (!$skip) {
                $text .= mb_convert_encoding($raw, 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
            }
            $count -= $chars;
        }

        $this->readData($pos, $left, $extra, true);
        return $text;
    }

    /**
     * Read record data that can continue in the next records, and move the position behind it
     *
     * @param int $pos position of the data in the stream
     * @param int $left number of bytes from that position to the end of the record
     * @param int $length number of bytes to read
     * @param bool $skip true to only move the position
     * @return string the data, empty if skipped
     * @throws ExtractionException if the data ends before the length is reached
     */
    protected function readData(int &$pos, int &$left, int $length, bool $skip = false): string
    {
        $data = '';
        while ($length > 0) {
            if ($left === 0) {
                $left = $this->continueRecord($pos);
            }
            $count = min($length, $left);
            if (!$skip) {
                $data .= $this->read($pos, $count);
            }
            $pos += $count;
            $left -= $count;
            $length -= $count;
        }
        return $data;
    }

    /**
     * Move the position from the end of a record into the continuation record that follows
     *
     * @param int $pos position of the continuation record in the stream, changed to the position of its data
     * @return int size of the data of the continuation record
     * @throws ExtractionException if no continuation record follows
     */
    protected function continueRecord(int &$pos): int
    {
        $header = unpack('vtype/vlength', $this->read($pos, 4));
        if ($header['type'] !== self::CONTINUE || $header['length'] === 0) {
            throw new ExtractionException('Damaged workbook');
        }
        $pos += 4;
        return $header['length'];
    }

    /**
     * Read one record
     *
     * @param int $pos position of the record in the stream
     * @param bool $headerOnly true to not read the data
     * @return array{int, string} the record type and the data
     * @throws ExtractionException if the record is not inside the stream
     */
    protected function readRecord(int $pos, bool $headerOnly = false): array
    {
        $header = unpack('vtype/vlength', $this->read($pos, 4));
        return [$header['type'], $headerOnly ? '' : $this->read($pos + 4, $header['length'])];
    }

    /**
     * Read bytes from the stream through the buffer
     *
     * @param int $pos position in the stream
     * @param int $length number of bytes
     * @return string
     * @throws ExtractionException if the bytes are not inside the stream
     */
    protected function read(int $pos, int $length): string
    {
        if ($pos < $this->bufferStart || $pos + $length > $this->bufferStart + strlen($this->buffer)) {
            $block = max($length, min(self::BLOCK, $this->stream['size'] - $pos));
            $this->buffer = $this->file->readStream($this->stream, $pos, $block);
            $this->bufferStart = $pos;
        }
        return substr($this->buffer, $pos - $this->bufferStart, $length);
    }

    /**
     * Exchange the two read buffers
     */
    protected function swapBuffers(): void
    {
        [$this->buffer, $this->otherBuffer] = [$this->otherBuffer, $this->buffer];
        [$this->bufferStart, $this->otherBufferStart] = [$this->otherBufferStart, $this->bufferStart];
    }

    /**
     * Decode a number in the compact encoding
     *
     * @param int $rk the encoded value: bit 0 divides by 100, bit 1 marks an integer, the other 30 bits are the
     *                integer or the upper bits of a floating point number
     * @return string
     */
    protected function decodeRk(int $rk): string
    {
        if ($rk & 0x02) {
            $value = $rk >> 2;
            if ($value & 0x20000000) {
                $value -= 0x40000000;
            }
        } else {
            $value = unpack('e', pack('VV', 0, $rk & 0xFFFFFFFC))[1];
        }
        return $this->formatNumber(($rk & 0x01) ? $value / 100 : $value);
    }

    /**
     * Convert a number to text with the 15 significant digits that Excel uses
     *
     * @param float|int $value
     * @return string
     */
    protected function formatNumber(float|int $value): string
    {
        return (string)(float)sprintf('%.15E', $value);
    }
}
