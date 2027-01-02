<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

/**
 * Lines and columns of one source as `Carve::positionOf()` gives them, without reading the source again per offset.
 *
 * @internal
 */
final class SourcePositions
{
    /**
     * @var list<int>
     */
    private array $starts = [0];

    /**
     * The last offset and its column, so that findings on one long line continue from each other.
     *
     * @var array{int, int}
     */
    private array $last = [0, 1];

    public function __construct(private readonly string $source)
    {
        $at = 0;
        while (($break = strpos($source, "\n", $at)) !== false) {
            $at = $break + 1;
            $this->starts[] = $at;
        }
    }

    /**
     * @return array{line: int, column: int} Both from 1, the column in code points.
     */
    public function at(int $offset): array
    {
        $offset = max(0, min($offset, strlen($this->source)));
        $low = 0;
        $high = count($this->starts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->starts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        [$start, $column] = $this->last;
        if ($start < $this->starts[$low] || $start > $offset) {
            $start = $this->starts[$low];
            $column = 1;
        }
        if ($start === 0 && $offset >= 3 && str_starts_with($this->source, "\xEF\xBB\xBF")) {
            $start = 3;
        }

        $column += mb_strlen(substr($this->source, $start, $offset - $start), 'UTF-8');
        $this->last = [$offset, $column];

        return ['line' => $low + 1, 'column' => $column];
    }
}
