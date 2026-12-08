<?php

namespace App\Services;

/**
 * Maximum-cardinality matching in a general graph — Edmonds' blossom
 * algorithm in its O(V^3) form.
 *
 * `HungarianMatcher` needs the field split into two sides first, and any
 * split forbids every pairing within a side. Where who may meet whom is not
 * bipartite (anyone may meet anyone they have not already played), this
 * searches every pairing instead: augmenting paths are grown from each
 * unmatched vertex, and an odd cycle met on the way (a blossom) is contracted
 * to its base so the search can pass through it.
 *
 * Deterministic: the same neighbour lists always yield the same matching, so
 * a caller wanting chance shuffles the vertices before building them.
 */
class BlossomMatcher
{
    /** @var array<int, list<int>> */
    private array $neighbours = [];

    /** @var array<int, int|null> */
    private array $mates = [];

    /** @var array<int, int|null> the vertex each was reached from in the current search */
    private array $parents = [];

    /** @var array<int, int> the base of the blossom each belongs to */
    private array $bases = [];

    /** @var array<int, bool> */
    private array $reached = [];

    /** @var list<int> */
    private array $queue = [];

    /**
     * @param  array<int, list<int>>  $neighbours  each vertex's neighbours, vertices numbered from zero
     * @return array<int, int|null> each vertex's mate, or null where it is left unmatched
     */
    public function maximumMatching(array $neighbours): array
    {
        $this->neighbours = $neighbours;
        $this->mates = array_fill(0, count($neighbours), null);

        foreach (array_keys($neighbours) as $root) {
            if ($this->mates[$root] !== null) {
                continue;
            }

            $end = $this->augmentingPathFrom($root);

            // Flip the path: each vertex along it takes the one it was
            // reached from, freeing that one's old mate to take the next.
            while ($end !== null) {
                $previous = $this->parents[$end];
                $next = $this->mates[$previous];

                $this->mates[$end] = $previous;
                $this->mates[$previous] = $end;

                $end = $next;
            }
        }

        return $this->mates;
    }

    /**
     * Breadth-first search from an unmatched root for an unmatched vertex at
     * the end of a path alternating unmatched and matched edges.
     *
     * @return int|null the far end of the path, its route back held in `parents`
     */
    private function augmentingPathFrom(int $root): ?int
    {
        $vertexCount = count($this->neighbours);

        $this->parents = array_fill(0, $vertexCount, null);
        $this->bases = range(0, $vertexCount - 1);
        $this->reached = array_fill(0, $vertexCount, false);
        $this->reached[$root] = true;
        $this->queue = [$root];

        while ($this->queue !== []) {
            $vertex = array_shift($this->queue);

            foreach ($this->neighbours[$vertex] as $neighbour) {
                if ($this->bases[$vertex] === $this->bases[$neighbour] || $this->mates[$vertex] === $neighbour) {
                    continue;
                }

                $closesOddCycle = $neighbour === $root
                    || ($this->mates[$neighbour] !== null && $this->parents[$this->mates[$neighbour]] !== null);

                if ($closesOddCycle) {
                    $this->contractBlossom($vertex, $neighbour);

                    continue;
                }

                if ($this->parents[$neighbour] !== null) {
                    continue;
                }

                $this->parents[$neighbour] = $vertex;

                if ($this->mates[$neighbour] === null) {
                    return $neighbour;
                }

                $this->reached[$this->mates[$neighbour]] = true;
                $this->queue[] = $this->mates[$neighbour];
            }
        }

        return null;
    }

    /**
     * Fold the odd cycle the edge $vertex–$neighbour closes into its base,
     * queueing every vertex of it not yet searched from.
     */
    private function contractBlossom(int $vertex, int $neighbour): void
    {
        $base = $this->commonBase($vertex, $neighbour);
        $inBlossom = array_fill(0, count($this->neighbours), false);

        $this->markPath($vertex, $base, $neighbour, $inBlossom);
        $this->markPath($neighbour, $base, $vertex, $inBlossom);

        foreach (array_keys($this->neighbours) as $member) {
            if (! $inBlossom[$this->bases[$member]]) {
                continue;
            }

            $this->bases[$member] = $base;

            if (! $this->reached[$member]) {
                $this->reached[$member] = true;
                $this->queue[] = $member;
            }
        }
    }

    /**
     * The nearest base the two vertices' routes back to the root share.
     */
    private function commonBase(int $first, int $second): int
    {
        $onFirstRoute = [];

        while (true) {
            $first = $this->bases[$first];
            $onFirstRoute[$first] = true;

            if ($this->mates[$first] === null) {
                break;
            }

            $first = $this->parents[$this->mates[$first]];
        }

        while (true) {
            $second = $this->bases[$second];

            if (isset($onFirstRoute[$second])) {
                return $second;
            }

            $second = $this->parents[$this->mates[$second]];
        }
    }

    /**
     * Walk from $vertex back to the blossom's base, marking each base passed
     * and pointing the path's parents round the cycle so an augmenting path
     * can later be traced back through it.
     *
     * @param  array<int, bool>  $inBlossom
     */
    private function markPath(int $vertex, int $base, int $child, array &$inBlossom): void
    {
        while ($this->bases[$vertex] !== $base) {
            $mate = $this->mates[$vertex];

            $inBlossom[$this->bases[$vertex]] = true;
            $inBlossom[$this->bases[$mate]] = true;
            $this->parents[$vertex] = $child;

            $child = $mate;
            $vertex = $this->parents[$mate];
        }
    }
}
