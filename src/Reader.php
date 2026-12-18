<?php

declare(strict_types=1);

namespace Palmtree\Csv;

use Palmtree\Csv\Normalizer\NormalizerInterface;
use Palmtree\Csv\Normalizer\NullNormalizer;
use Palmtree\Csv\Row\Row;
use Palmtree\Csv\Util\StringUtil;

/**
 * Reads a CSV file by loading each line into memory one at a time.
 *
 * @implements \Iterator<int, Row>
 */
class Reader extends AbstractCsvDocument implements \Iterator
{
    /** @var class-string<NormalizerInterface> */
    private string $defaultNormalizer = NullNormalizer::class;
    private ?NormalizerInterface $headerNormalizer = null;
    /** @var array<NormalizerInterface> */
    private array $normalizers = [];
    private ?Row $headers = null;
    private ?Row $row = null;
    private ?string $stripBom = StringUtil::BOM_UTF8;
    private int $offset = 0;
    private int $headerOffset = 0;
    private bool $readingHeaders = false;
    /** @var \WeakReference<CsvFileObject>|null */
    private ?\WeakReference $positionedDocument = null;

    public static function read(string $filePath, bool $hasHeaders = true): self
    {
        return new self($filePath, $hasHeaders);
    }

    public function getHeaders(): ?Row
    {
        if ($this->hasHeaders && $this->headers === null) {
            $this->rewind();
        }

        return $this->headers;
    }

    public function getHeader(int|string $key): int|string
    {
        return $this->headers[$key] ?? $key;
    }

    public function setHeaderNormalizer(NormalizerInterface $headerNormalizer): self
    {
        $this->headerNormalizer = $headerNormalizer;

        return $this;
    }

    public function getHeaderNormalizer(): NormalizerInterface
    {
        return $this->headerNormalizer ??= new NullNormalizer();
    }

    public function addNormalizer(int|string $key, NormalizerInterface $normalizer): self
    {
        $this->normalizers[$key] = $normalizer;

        return $this;
    }

    /**
     * @param iterable<NormalizerInterface> $normalizers
     */
    public function addNormalizers(iterable $normalizers): self
    {
        foreach ($normalizers as $key => $normalizer) {
            $this->addNormalizer($key, $normalizer);
        }

        return $this;
    }

    public function getNormalizer(int|string $key): NormalizerInterface
    {
        if ($this->readingHeaders) {
            return $this->getHeaderNormalizer();
        }

        if (!isset($this->normalizers[$key])) {
            $class = $this->getDefaultNormalizer();

            $this->normalizers[$key] = new $class();
        }

        return $this->normalizers[$key];
    }

    /**
     * @param class-string<NormalizerInterface> $defaultNormalizer
     */
    public function setDefaultNormalizer(string $defaultNormalizer): self
    {
        $this->defaultNormalizer = $defaultNormalizer;

        return $this;
    }

    /**
     * @return class-string<NormalizerInterface>
     */
    public function getDefaultNormalizer(): string
    {
        return $this->defaultNormalizer;
    }

    public function setStripBom(?string $stripBom): self
    {
        $this->stripBom = $stripBom;

        return $this;
    }

    public function setOffset(int $offset): self
    {
        $this->offset = $offset;

        return $this;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function setHeaderOffset(int $headerOffset): self
    {
        $this->headerOffset = $headerOffset;

        return $this;
    }

    public function getHeaderOffset(): int
    {
        return $this->headerOffset;
    }

    public function current(): Row
    {
        \assert($this->row instanceof Row);

        return $this->row;
    }

    public function next(): void
    {
        $this->getDocument()->next();
    }

    public function key(): int
    {
        return $this->getDocument()->key();
    }

    public function valid(): bool
    {
        if ($this->positionedDocument?->get() !== $this->getDocument()) {
            $this->rewind();
        }

        $this->row = $this->getCurrentRow();

        return $this->row instanceof Row;
    }

    public function rewind(): void
    {
        $document = $this->getDocument();
        $skippedBom = false;
        if ($this->stripBom) {
            // READ_AHEAD would parse the first record before we can skip the BOM.
            $flags = $document->getFlags();
            $document->setFlags($flags & ~\SplFileObject::READ_AHEAD);
            try {
                $document->rewind();
                $skippedBom = $document->fread(\strlen($this->stripBom)) === $this->stripBom;
            } finally {
                $document->setFlags($flags);
            }
        }

        if (!$skippedBom) {
            $document->rewind();
        } else {
            $document->current();
        }

        $dataOffset = $this->offset + $this->headerOffset;
        if ($this->hasHeaders) {
            if ($this->headerOffset) {
                $this->moveToRow($this->headerOffset, $skippedBom);
            }

            // Set headers to null first so the header row is a zero-based array and can be used
            // to set the array keys of all other rows.
            $this->headers = null;
            $this->readingHeaders = true;

            try {
                $headers = $this->getCurrentRow();
            } finally {
                $this->readingHeaders = false;
            }

            if ($headers !== null) {
                $this->assertUniqueHeaders($headers);
            }

            $this->headers = $headers;

            // After skipping a BOM we advance relative to the header, not from byte zero.
            $dataOffset = $skippedBom ? $this->offset + 1 : $dataOffset + 1;
        }

        if ($dataOffset > 0) {
            $this->moveToRow($dataOffset, $skippedBom);
        }

        $this->positionedDocument = \WeakReference::create($document);
    }

    private function moveToRow(int $offset, bool $skippedBom): void
    {
        $document = $this->getDocument();
        if (!$skippedBom) {
            $document->seek($offset);

            return;
        }

        // seek() rewinds to byte zero, which would include the BOM again.
        // Keys include skipped blank lines. Read each record even without READ_AHEAD.
        for ($i = 0; $i < $offset && $document->valid(); ++$i) {
            $document->current();
            $document->next();
        }
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function toArray(): array
    {
        $result = [];
        foreach ($this as $row) {
            $result[] = $row->toArray();
        }

        return $result;
    }

    protected function getOpenMode(): string
    {
        return 'r';
    }

    /**
     * Header values become the keys of every data row, so a repeated header would make one
     * column overwrite another.
     */
    private function assertUniqueHeaders(Row $headers): void
    {
        $seen = [];
        $duplicates = [];
        foreach ($headers->toArray() as $header) {
            $key = \is_scalar($header) || $header === null ? (string)$header : get_debug_type($header);

            if (isset($seen[$key])) {
                $duplicates[$key] = $key;
            }

            $seen[$key] = true;
        }

        if ($duplicates !== []) {
            throw new \UnexpectedValueException(\sprintf('CSV contains duplicate headers: "%s". Use setHasHeaders(false) to read rows by position.', implode('", "', $duplicates)));
        }
    }

    /**
     * Reads the next line in the CSV file and returns a Row object from it.
     */
    private function getCurrentRow(): ?Row
    {
        $cells = $this->getDocument()->current();

        if (!\is_array($cells) || $cells === [null]) {
            return null;
        }

        return new Row($cells, $this);
    }
}
