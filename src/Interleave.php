<?php

namespace Growthbook;

/**
 * Team-draft interleaving and the helpers `Growthbook::interleave()` builds on. Pure static logic,
 * shared with the other SDKs: the same payload and ranking id must give the same list everywhere.
 */
final class Interleave
{
    /** The event name interleaved impressions are logged under, as in the JS SDK */
    public const EVENT_EXPOSURE = 'Interleave Exposure';

    /** An interleaving's targeting lives in a feature named with this prefix and its key */
    public const FEATURE_PREFIX = '$interleave:';

    /**
     * Merges two rankers' lists. Each round both rankers pick their highest item that isn't
     * placed yet, in the order `$firstPicker` gives for the round: 0 when the first ranker picks
     * first. An item both pick in the same round is placed once and credited to neither.
     *
     * @param array{0:array<int,mixed>,1:array<int,mixed>} $lists
     * @param array{0:string,1:string}                     $variations The rankers' keys, recorded on each item
     * @param callable(mixed):string                       $getItemId
     * @param callable(int):int                            $firstPicker
     * @param int|null                                     $maxItems   Caps the result when positive
     * @return array{items:array<int,mixed>,meta:InterleavedItem[]}
     */
    public static function teamDraft(array $lists, array $variations, callable $getItemId, callable $firstPicker, ?int $maxItems = null): array
    {
        $lists = [array_values($lists[0]), array_values($lists[1])];
        $ids = [array_map($getItemId, $lists[0]), array_map($getItemId, $lists[1])];

        $items = [];
        $meta = [];
        foreach (self::draft($ids, $firstPicker, $maxItems) as $position => [$ranker, $index, $competitive]) {
            $items[] = $lists[$ranker][$index];
            $meta[] = new InterleavedItem($ids[$ranker][$index], $variations[$ranker], $position, $competitive);
        }

        return ['items' => $items, 'meta' => $meta];
    }

    /**
     * The draft over the items' ids: one [ranker, index, competitive] per placed item.
     *
     * @param array{0:array<int,string>,1:array<int,string>} $ids
     * @param callable(int):int                              $firstPicker
     * @param int|null                                       $maxItems
     * @return array<int,array{0:int,1:int,2:bool}>
     */
    public static function draft(array $ids, callable $firstPicker, ?int $maxItems = null): array
    {
        $maxItems = $maxItems !== null && $maxItems > 0 ? $maxItems : null;
        $sizes = [count($ids[0]), count($ids[1])];
        $picks = [];
        /** @var array<string,true> $taken */
        $taken = [];
        $cursors = [0, 0];

        // The index of the ranker's highest item that isn't placed, or -1. A cursor only moves
        // forward, so the draft reads each list once.
        $next = function (int $ranker) use ($ids, $sizes, &$taken, &$cursors): int {
            $c = $cursors[$ranker];
            while ($c < $sizes[$ranker] && isset($taken[$ids[$ranker][$c]])) {
                $c++;
            }
            $cursors[$ranker] = $c;
            return $c < $sizes[$ranker] ? $c : -1;
        };
        // Moves the ranker past the item too, so $next doesn't look it up again
        $place = function (int $ranker, int $index, bool $competitive) use ($ids, &$taken, &$cursors, &$picks): void {
            $taken[$ids[$ranker][$index]] = true;
            $cursors[$ranker] = $index + 1;
            $picks[] = [$ranker, $index, $competitive];
        };
        // A round places two items, so it can't be run with one slot left
        $capped = function (int $n) use ($maxItems, &$picks): bool {
            return $maxItems !== null && count($picks) + $n > $maxItems;
        };

        for ($round = 0;; $round++) {
            $a = $next(0);
            $b = $next(1);
            if ($a < 0 || $b < 0) {
                // One ranker is out of items. The other's remainder isn't competitive.
                $ranker = $a < 0 ? 1 : 0;
                for ($index = $a < 0 ? $b : $a; $index >= 0 && !$capped(1); $index = $next($ranker)) {
                    $place($ranker, $index, false);
                }
                return $picks;
            }

            $first = $firstPicker($round) === 1 ? 1 : 0;
            [$firstIndex, $secondIndex] = $first === 0 ? [$a, $b] : [$b, $a];

            // A shared top is placed once and credited to neither ranker, so the two items
            // placed below are always distinct
            if ($ids[0][$a] === $ids[1][$b]) {
                if ($capped(1)) {
                    return $picks;
                }
                $place($first, $firstIndex, false);
                $cursors[1 - $first] = $secondIndex + 1;
                continue;
            }
            if ($capped(2)) {
                // An earlier tie can leave a single slot. Filling it beats returning a short
                // list, and non-competitive keeps the fill out of the analysis.
                if (!$capped(1)) {
                    $place($first, $firstIndex, false);
                }
                return $picks;
            }
            $place($first, $firstIndex, true);
            $place(1 - $first, $secondIndex, true);
        }
        // Not reached: the loop only ends by returning. PHPStan 1.x can't tell.
        return $picks;
    }

    /**
     * Which ranker picks first in a round: one hash per round, split at the midpoint. hash()
     * buckets into 10000, so this is an even coin flip.
     */
    public static function firstPicker(string $seed, string $rankingId, int $round): int
    {
        return (Growthbook::hash($seed, $rankingId . ':' . $round, 2) ?? 0.0) < 0.5 ? 0 : 1;
    }

    /**
     * An item's id when no getItemId is given, as in the JS SDK: a string or number is its own
     * id, an array or object its `id`. For objects without a public `id` property, such as
     * Doctrine entities, a public `getId()` method is used. "" when there is none.
     *
     * @param mixed $item
     * @return string
     */
    public static function defaultItemId($item): string
    {
        if (is_string($item) || is_int($item) || is_float($item)) {
            return self::jsString($item);
        }
        $id = null;
        if (is_array($item) || $item instanceof \ArrayAccess) {
            $id = $item['id'] ?? null;
        } elseif (is_object($item)) {
            $id = get_object_vars($item)['id'] ?? null;
            if ($id === null && is_callable([$item, 'getId'])) {
                $id = $item->getId();
            }
        }
        return is_scalar($id) ? self::jsString($id) : '';
    }

    /**
     * A hash attribute's value as the exposure records it, or null when the value is missing
     * or falsy as JS tests it: null, false, 0, NaN and "". Unlike bucketing, `true` counts.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function hashValue($value): ?string
    {
        if (!self::isTruthy($value)) {
            return null;
        }
        if (is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1))) {
            // JS String() of an array joins its elements
            return implode(',', array_map(fn($v) => is_scalar($v) ? self::jsString($v) : '', $value));
        }
        if (is_array($value) || is_object($value)) {
            return '[object Object]';
        }
        return is_scalar($value) ? self::jsString($value) : '';
    }

    /**
     * JS truthiness: only null, false, 0, NaN and "" are falsy. Unlike in PHP, "0" and an empty
     * array are truthy.
     *
     * @param mixed $value
     */
    public static function isTruthy($value): bool
    {
        if (is_float($value)) {
            return $value != 0 && !is_nan($value);
        }
        return $value !== null && $value !== false && $value !== 0 && $value !== '';
    }

    /**
     * A version 4 UUID, the default ranking id.
     */
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * A scalar as JS's String() writes it.
     *
     * @internal Shared with Growthbook's hash values
     * @param bool|int|float|string $value
     * @return string
     */
    public static function jsString($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value)) {
            return self::jsNumber($value);
        }
        return (string) $value;
    }

    /**
     * A float as JS's Number.prototype.toString() writes it: the shortest digits that round-trip,
     * in plain notation from 1e-7 up to 1e21 and in exponent notation ("1e-7", "1.5e+21") outside.
     */
    private static function jsNumber(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        if ($value == 0) {
            return '0';
        }
        $sign = $value < 0 ? '-' : '';
        // json_encode writes the shortest digits that round-trip (serialize_precision -1), in
        // its own notation, e.g. "1.0e-5" or "123.45"
        $repr = (string) json_encode(abs($value), JSON_PRESERVE_ZERO_FRACTION);
        $parts = explode('e', strtolower($repr));
        $exponent = isset($parts[1]) ? (int) $parts[1] : 0;
        $mantissa = explode('.', $parts[0]);
        $digits = $mantissa[0] . ($mantissa[1] ?? '');
        // The value is 0.<digits> x 10^$n
        $n = strlen($mantissa[0]) + $exponent;
        $trimmed = ltrim($digits, '0');
        $n -= strlen($digits) - strlen($trimmed);
        $digits = rtrim($trimmed, '0');
        $k = strlen($digits);

        if ($k <= $n && $n <= 21) {
            return $sign . $digits . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return $sign . substr($digits, 0, $n) . '.' . substr($digits, $n);
        }
        if (-6 < $n && $n <= 0) {
            return $sign . '0.' . str_repeat('0', -$n) . $digits;
        }
        $e = $n - 1;
        $mantissa = $k === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);
        return $sign . $mantissa . 'e' . ($e < 0 ? '-' : '+') . abs($e);
    }
}
