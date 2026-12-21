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
        // At the edges, surrounding whitespace may be absent. Match whole tokens, not a byte mask.
        $value = trim($value);
        $token = trim($this->delimiter);

        if ($token !== '') {
            while (str_starts_with($value, $token)) {
                $value = ltrim(substr($value, \strlen($token)));
            }
            while (str_ends_with($value, $token)) {
                $value = rtrim(substr($value, 0, -\strlen($token)));
            }
        }

        $normalizedValue = explode($this->delimiter, $value);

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
