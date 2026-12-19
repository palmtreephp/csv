<?php

declare(strict_types=1);

namespace Palmtree\Csv\Normalizer;

class ArrayNormalizer extends AbstractNormalizer
{
    /** @var non-empty-string */
    private string $delimiter = ',';

    /**
     * @return array<int, mixed>
     */
    #[\Override]
    public function normalize(string $value): array
    {
        return $this->getNormalizedValue($value);
    }

    /**
     * @return array<int, mixed>
     */
    protected function getNormalizedValue(string $value): array
    {
        // A trim() mask would strip individual bytes of the delimiter from valid values.
        $parts = explode($this->delimiter, $value);
        $first = 0;
        $last = \count($parts) - 1;

        while ($first < $last && trim($parts[$first]) === '') {
            ++$first;
        }
        while ($last > $first && trim($parts[$last]) === '') {
            --$last;
        }

        $parts[$first] = ltrim($parts[$first]);
        $parts[$last] = rtrim($parts[$last]);
        $normalizedValue = \array_slice($parts, $first, $last - $first + 1);

        foreach ($normalizedValue as &$part) {
            $part = $this->normalizer->normalize($part);
        }

        return $normalizedValue;
    }

    /**
     * Sets the delimiter to pass to explode(). Defaults to , (comma).
     *
     * @param non-empty-string $delimiter
     */
    public function delimiter(string $delimiter): self
    {
        $this->delimiter = $delimiter;

        return $this;
    }
}
