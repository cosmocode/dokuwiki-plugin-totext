<?php

namespace dokuwiki\plugin\totext\Extractor;

use dokuwiki\plugin\totext\Exception\ExtractionException;
use dokuwiki\Utf8\Clean;

/**
 * Shared base for the Office 97-2003 binary formats, which are stored in a compound file.
 *
 * Opening the compound file is the total-failure gate. Text and metadata are then extracted independently.
 */
abstract class AbstractCompoundFileExtractor implements ExtractorInterface
{
    /** @var int maximum size of the extracted text in bytes */
    protected const MAX_TEXT_SIZE = 10 * 1024 * 1024;

    /** @var array<int, string> summary property identifier => canonical metadata key */
    protected const META_MAP = [
        2 => 'Title',
        3 => 'Subject',
        4 => 'Author',
        5 => 'Keywords',
        6 => 'Description',
        12 => 'Created',
        13 => 'Modified',
        18 => 'Producer',
    ];

    /**
     * Extract the body text of the document.
     *
     * @param CompoundFile $file the opened container
     * @return iterable<string> the text in UTF-8 chunks
     * @throws ExtractionException if the text cannot be read
     */
    abstract protected function extractText(CompoundFile $file): iterable;

    /** @inheritDoc */
    public function extract(string $path): ExtractionResult
    {
        if (!is_file($path)) {
            throw new ExtractionException("File not found: $path");
        }
        $file = new CompoundFile($path);

        $text = '';
        $textError = null;
        try {
            foreach ($this->extractText($file) as $chunk) {
                $text .= $chunk;
                if (strlen($text) > static::MAX_TEXT_SIZE) {
                    $text = substr($text, 0, Clean::correctIdx($text, static::MAX_TEXT_SIZE));
                    break;
                }
            }
            $text = trim($text);
        } catch (\Throwable $e) {
            $text = '';
            $textError = ExtractionException::wrap($e, "Failed to extract text from $path");
        }

        $metadata = [];
        $metadataError = null;
        try {
            $metadata = $this->extractMetadata($file);
        } catch (\Throwable $e) {
            $metadataError = ExtractionException::wrap($e, "Failed to extract metadata from $path");
        }

        return new ExtractionResult($text, $metadata, $textError, $metadataError);
    }

    /**
     * Map the summary properties of the document to the canonical metadata keys.
     *
     * @param CompoundFile $file the opened container
     * @return array<string, string> canonical key => value map
     * @throws ExtractionException if the properties cannot be read
     */
    protected function extractMetadata(CompoundFile $file): array
    {
        $metadata = [];
        foreach ($file->getProperties() as $id => $value) {
            $value = trim($value);
            if (isset(static::META_MAP[$id]) && $value !== '') {
                $metadata[static::META_MAP[$id]] = $value;
            }
        }
        return $metadata;
    }
}
