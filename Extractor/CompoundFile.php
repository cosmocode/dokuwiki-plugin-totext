<?php

namespace dokuwiki\plugin\totext\Extractor;

use dokuwiki\plugin\totext\Exception\ExtractionException;

/**
 * Read the streams of a compound file, the container of the Office 97-2003 binary formats
 *
 * Streams are read from the file in parts on request.
 */
class CompoundFile
{
    /** @var int sector numbers from this value up are markers, for example for the end of a chain */
    protected const MAX_SECTOR = 0xFFFFFFFA;
    /** @var int size of a sector in the mini stream */
    protected const MINI_SECTOR_SIZE = 64;
    /** @var int size of a directory entry */
    protected const DIR_ENTRY_SIZE = 128;
    /** @var int maximum size of a property value and of the property index in bytes */
    protected const MAX_PROPERTY_SIZE = 65536;

    /** @var resource handle of the file */
    protected $fh;
    /** @var int size of a sector in bytes */
    protected int $sectorSize;
    /** @var string the sector allocation table as packed 32 bit integers */
    protected string $fat;
    /** @var string the allocation table of the mini stream as packed 32 bit integers */
    protected string $miniFat;
    /** @var int streams smaller than this are stored in the mini stream */
    protected int $miniCutoff;
    /** @var array{sectors: int[], size: int, mini: bool} the stream that contains all small streams */
    protected array $miniStream;
    /** @var array<string, array{start: int, size: int}> the streams in the root storage by name */
    protected array $entries = [];

    /**
     * Open a file and read the structure of the container
     *
     * @param string $file path to the file
     * @throws ExtractionException if the file is not a readable compound file
     */
    public function __construct(string $file)
    {
        $this->fh = @fopen($file, 'rb');
        if (!$this->fh) {
            throw new ExtractionException("Cannot open $file");
        }

        $this->loadContainer();
    }

    /**
     * Close the file
     */
    public function __destruct()
    {
        if ($this->fh) {
            fclose($this->fh);
        }
    }

    /**
     * Open a stream of the root storage
     *
     * @param string $name name of the stream
     * @return array{sectors: int[], size: int, mini: bool}
     * @throws ExtractionException if the stream does not exist
     */
    public function openStream(string $name): array
    {
        if (!isset($this->entries[$name])) {
            throw new ExtractionException("No $name stream found");
        }
        $entry = $this->entries[$name];
        return $this->openChain($entry['start'], $entry['size'], $entry['size'] < $this->miniCutoff);
    }

    /**
     * Read a part of a stream
     *
     * @param array{sectors: int[], size: int, mini: bool} $stream
     * @param int $offset position in the stream
     * @param int $length number of bytes
     * @return string
     * @throws ExtractionException if the part is not inside the stream
     */
    public function readStream(array $stream, int $offset, int $length): string
    {
        if ($offset + $length > $stream['size']) {
            throw new ExtractionException('Read outside of the stream');
        }
        $sectorSize = $stream['mini'] ? self::MINI_SECTOR_SIZE : $this->sectorSize;

        $data = '';
        while ($length > 0) {
            $index = intdiv($offset, $sectorSize);
            $sector = $stream['sectors'][$index];
            $inSector = $offset % $sectorSize;
            $count = $sectorSize - $inSector;
            // sectors that follow each other in the file are read in one step
            while (
                $count < $length &&
                ($stream['sectors'][++$index] ?? -1) === $sector + intdiv($inSector + $count, $sectorSize)
            ) {
                $count += $sectorSize;
            }
            $count = min($length, $count);

            if ($stream['mini']) {
                $data .= $this->readStream($this->miniStream, $sector * $sectorSize + $inSector, $count);
            } else {
                $data .= $this->readFile(($sector + 1) * $sectorSize + $inSector, $count);
            }
            $offset += $count;
            $length -= $count;
        }
        return $data;
    }

    /**
     * Get the summary properties of the document, for example the title and the author
     *
     * The keys are the property identifiers of the summary information property set. Only text and date
     * properties are returned. Dates have the format 2010-11-12T16:21:00Z.
     *
     * @return array<int, string> the UTF-8 values by property identifier
     * @throws ExtractionException if the property set is damaged
     */
    public function getProperties(): array
    {
        if (($this->entries["\x05SummaryInformation"]['size'] ?? 0) === 0) {
            return [];
        }
        $stream = $this->openStream("\x05SummaryInformation");

        $set = self::uint32($this->readStream($stream, 44, 4), 0);
        $count = self::uint32($this->readStream($stream, $set + 4, 4), 0);
        if ($count * 8 > self::MAX_PROPERTY_SIZE) {
            throw new ExtractionException('Damaged property set');
        }
        $index = $this->readStream($stream, $set + 8, $count * 8);

        $codepage = 1252;
        $encoded = [];
        $properties = [];
        for ($i = 0; $i < $count; $i++) {
            $id = self::uint32($index, $i * 8);
            $pos = $set + self::uint32($index, $i * 8 + 4);
            $head = $this->readStream($stream, $pos, 8);
            $type = self::uint32($head, 0);
            $size = self::uint32($head, 4);

            if ($type === 2 && $id === 1) {
                $codepage = $size & 0xFFFF;
            } elseif ($type === 30 && $size <= self::MAX_PROPERTY_SIZE) {
                $encoded[$id] = $this->readStream($stream, $pos + 8, $size);
            } elseif ($type === 31 && $size * 2 <= self::MAX_PROPERTY_SIZE) {
                $raw = $this->readStream($stream, $pos + 8, $size * 2);
                $properties[$id] = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
            } elseif ($type === 64) {
                // 100 nanosecond steps since 1601-01-01
                $time = unpack('P', $this->readStream($stream, $pos + 4, 8))[1];
                if ($time > 0) {
                    $properties[$id] = gmdate('Y-m-d\TH:i:s\Z', intdiv($time, 10000000) - 11644473600);
                }
            }
        }

        $charset = match ($codepage) {
            65001 => 'UTF-8',
            1200 => 'UTF-16LE',
            10000 => 'MACINTOSH',
            default => "CP$codepage",
        };
        foreach ($encoded as $id => $raw) {
            $text = @iconv($charset, 'UTF-8', $raw);
            $properties[$id] = $text === false ? mb_convert_encoding($raw, 'UTF-8', 'Windows-1252') : $text;
        }

        return array_map(static fn($value) => rtrim($value, "\0"), $properties);
    }

    /**
     * Read an unsigned 16 bit little endian integer from binary data
     *
     * @param string $data
     * @param int $offset position of the integer in the data
     * @return int
     * @throws ExtractionException if the position is outside of the data
     */
    public static function uint16(string $data, int $offset): int
    {
        if ($offset < 0 || $offset + 2 > strlen($data)) {
            throw new ExtractionException('Damaged document');
        }
        return unpack('v', $data, $offset)[1];
    }

    /**
     * Read an unsigned 32 bit little endian integer from binary data
     *
     * @param string $data
     * @param int $offset position of the integer in the data
     * @return int
     * @throws ExtractionException if the position is outside of the data
     */
    public static function uint32(string $data, int $offset): int
    {
        if ($offset < 0 || $offset + 4 > strlen($data)) {
            throw new ExtractionException('Damaged document');
        }
        return unpack('V', $data, $offset)[1];
    }

    /**
     * Read the structure of the compound file
     *
     * @throws ExtractionException if the file is not a compound file or is damaged
     */
    protected function loadContainer(): void
    {
        $header = $this->readFile(0, 512);
        if (!str_starts_with($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new ExtractionException('Not a compound file');
        }

        $shift = self::uint16($header, 0x1E);
        if ($shift !== 9 && $shift !== 12) {
            throw new ExtractionException('Unsupported sector size');
        }
        $this->sectorSize = 1 << $shift;
        $this->miniCutoff = self::uint32($header, 0x38);

        // the header lists the first 109 sectors of the allocation table, a chain of sectors lists the others
        $fatSectors = array_values(unpack('V109', $header, 0x4C));
        $maxSectors = intdiv(fstat($this->fh)['size'], $this->sectorSize);
        $next = self::uint32($header, 0x44);
        while ($next < self::MAX_SECTOR) {
            if (count($fatSectors) > $maxSectors) {
                throw new ExtractionException('Damaged allocation table');
            }
            $list = array_values(unpack('V*', $this->readSector($next)));
            $next = array_pop($list);
            array_push($fatSectors, ...$list);
        }

        $this->fat = '';
        foreach ($fatSectors as $sector) {
            if ($sector < self::MAX_SECTOR) {
                $this->fat .= $this->readSector($sector);
            }
        }

        // the streams in the root storage are a binary tree below the first directory entry
        $dir = $this->openChain(self::uint32($header, 0x30));
        $root = $this->readStream($dir, 0, self::DIR_ENTRY_SIZE);
        $todo = [self::uint32($root, 0x4C)];
        $seen = [];
        while ($todo) {
            $id = array_pop($todo);
            if ($id >= intdiv($dir['size'], self::DIR_ENTRY_SIZE) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $entry = $this->readStream($dir, $id * self::DIR_ENTRY_SIZE, self::DIR_ENTRY_SIZE);
            $nameLength = min(64, max(2, self::uint16($entry, 0x40)));
            $name = mb_convert_encoding(substr($entry, 0, $nameLength - 2), 'UTF-8', 'UTF-16LE');
            $this->entries[$name] = [
                'start' => self::uint32($entry, 0x74),
                'size' => self::uint32($entry, 0x78),
            ];
            $todo[] = self::uint32($entry, 0x44);
            $todo[] = self::uint32($entry, 0x48);
        }

        $this->miniStream = $this->openChain(self::uint32($root, 0x74), self::uint32($root, 0x78));
        $miniFat = $this->openChain(self::uint32($header, 0x3C));
        $this->miniFat = $this->readStream($miniFat, 0, $miniFat['size']);
    }

    /**
     * Collect the sectors of a stream
     *
     * @param int $start number of the first sector
     * @param int|null $size size of the stream in bytes, null to use the full size of all sectors
     * @param bool $mini true if the stream is stored in the mini stream
     * @return array{sectors: int[], size: int, mini: bool}
     * @throws ExtractionException if the sector chain is damaged
     */
    protected function openChain(int $start, ?int $size = null, bool $mini = false): array
    {
        $fat = $mini ? $this->miniFat : $this->fat;
        $max = intdiv(strlen($fat), 4);

        $sectors = [];
        for ($sector = $start; $sector < self::MAX_SECTOR; $sector = self::uint32($fat, $sector * 4)) {
            if (count($sectors) >= $max) {
                throw new ExtractionException('Damaged sector chain');
            }
            $sectors[] = $sector;
        }

        $full = count($sectors) * ($mini ? self::MINI_SECTOR_SIZE : $this->sectorSize);
        return ['sectors' => $sectors, 'size' => min($size ?? $full, $full), 'mini' => $mini];
    }

    /**
     * Read one sector of the file
     *
     * @param int $sector number of the sector
     * @return string
     * @throws ExtractionException if the sector is not inside the file
     */
    protected function readSector(int $sector): string
    {
        return $this->readFile(($sector + 1) * $this->sectorSize, $this->sectorSize);
    }

    /**
     * Read bytes from the file
     *
     * @param int $offset position in the file
     * @param int $length number of bytes
     * @return string
     * @throws ExtractionException if the file is too short
     */
    protected function readFile(int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        fseek($this->fh, $offset);
        $data = fread($this->fh, $length);
        if ($data === false || strlen($data) !== $length) {
            throw new ExtractionException('Unexpected end of file');
        }
        return $data;
    }
}
