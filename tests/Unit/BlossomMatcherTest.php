<?php

use App\Services\BlossomMatcher;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * An undirected graph on $vertexCount vertices, as the neighbour lists the
 * matcher takes.
 *
 * @param  list<array{int, int}>  $edges
 * @return array<int, list<int>>
 */
function graphOf(int $vertexCount, array $edges): array
{
    $neighbours = array_fill(0, $vertexCount, []);

    foreach ($edges as [$from, $to]) {
        $neighbours[$from][] = $to;
        $neighbours[$to][] = $from;
    }

    return $neighbours;
}

/**
 * The matched pairs, each smaller vertex first, after checking that every
 * pair is an edge of the graph and each vertex is matched at most once.
 *
 * @param  array<int, list<int>>  $neighbours
 * @param  array<int, int|null>  $mates
 * @return list<array{int, int}>
 */
function matchedPairs(array $neighbours, array $mates): array
{
    $pairs = [];

    foreach ($mates as $vertex => $mate) {
        if ($mate === null) {
            continue;
        }

        expect($mates[$mate])->toBe($vertex)
            ->and($neighbours[$vertex])->toContain($mate);

        if ($vertex < $mate) {
            $pairs[] = [$vertex, $mate];
        }
    }

    return $pairs;
}

test('a graph with no vertices has no matching', function () {
    expect((new BlossomMatcher())->maximumMatching([]))->toBe([]);
});

test('it matches every vertex where an odd cycle has to be looked through to do so', function () {
    // A five-cycle 0–4 with a tail 4–5–6 and a spur 2–7. Matching 0–1 and
    // 2–3 first leaves 4 to be reached only by going round the cycle the
    // other way, which only blossom contraction finds.
    $neighbours = graphOf(8, [[0, 1], [1, 2], [2, 3], [3, 4], [4, 0], [4, 5], [5, 6], [2, 7]]);

    $mates = (new BlossomMatcher())->maximumMatching($neighbours);

    expect(matchedPairs($neighbours, $mates))->toBe([[0, 1], [2, 7], [3, 4], [5, 6]]);
});

test('it finds the only perfect matching when there is just one', function () {
    // Two triangles joined by one edge: the joining edge must be used, and
    // each triangle then has one edge left for its other two vertices.
    $neighbours = graphOf(6, [[0, 1], [1, 2], [2, 0], [3, 4], [4, 5], [5, 3], [2, 3]]);

    $mates = (new BlossomMatcher())->maximumMatching($neighbours);

    expect(matchedPairs($neighbours, $mates))->toBe([[0, 1], [2, 3], [4, 5]]);
});

test('where no perfect matching exists it matches as many as it can, leaving the rest unmatched', function () {
    // A star: the centre can take only one of its three leaves.
    $neighbours = graphOf(4, [[0, 1], [0, 2], [0, 3]]);

    $mates = (new BlossomMatcher())->maximumMatching($neighbours);

    expect(matchedPairs($neighbours, $mates))->toHaveCount(1)
        ->and(array_filter($mates, fn (?int $mate): bool => $mate === null))->toHaveCount(2);
});

/**
 * The size of a maximum matching, found by trying every way of matching or
 * skipping the lowest vertex left.
 *
 * @param  array<int, list<int>>  $neighbours
 * @param  array<int, true>  $used
 */
function largestMatchingByBruteForce(array $neighbours, array $used = []): int
{
    $free = array_values(array_filter(array_keys($neighbours), fn (int $vertex): bool => ! isset($used[$vertex])));

    if (count($free) < 2) {
        return 0;
    }

    $first = $free[0];
    $best = largestMatchingByBruteForce($neighbours, $used + [$first => true]);

    foreach ($neighbours[$first] as $mate) {
        if (! isset($used[$mate])) {
            $best = max($best, 1 + largestMatchingByBruteForce($neighbours, $used + [$first => true, $mate => true]));
        }
    }

    return $best;
}

test('it matches as many vertices as any matching could, on graphs drawn at random', function () {
    $randomizer = new Randomizer(new Mt19937(285));

    for ($graph = 0; $graph < 300; $graph++) {
        $vertexCount = $randomizer->getInt(2, 10);
        $edges = [];

        for ($from = 0; $from < $vertexCount; $from++) {
            for ($to = $from + 1; $to < $vertexCount; $to++) {
                if ($randomizer->getInt(1, 100) <= 35) {
                    $edges[] = [$from, $to];
                }
            }
        }

        $neighbours = graphOf($vertexCount, $edges);

        expect(matchedPairs($neighbours, (new BlossomMatcher())->maximumMatching($neighbours)))
            ->toHaveCount(largestMatchingByBruteForce($neighbours));
    }
});
