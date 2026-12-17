<?php

namespace Growthbook;

/**
 * One item of an interleaved list, as the exposure records it.
 */
class InterleavedItem
{
    /** @var string */
    public $itemId;
    /**
     * The key of the ranker that drafted the item. Arbitrary for a tie, since both rankers
     * picked it; the supplying ranker for a leftover or a maxItems fill.
     *
     * @var string
     */
    public $variation;
    /** @var int The item's 0-based index in the list */
    public $position;
    /**
     * False for ties, for items left after one ranker ran out and for maxItems fills.
     * The analysis only counts competitive items.
     *
     * @var bool
     */
    public $competitive;

    public function __construct(string $itemId, string $variation, int $position, bool $competitive)
    {
        $this->itemId = $itemId;
        $this->variation = $variation;
        $this->position = $position;
        $this->competitive = $competitive;
    }

    /**
     * @return array{itemId:string,variation:string,position:int,competitive:bool}
     */
    public function toArray(): array
    {
        return [
            'itemId' => $this->itemId,
            'variation' => $this->variation,
            'position' => $this->position,
            'competitive' => $this->competitive,
        ];
    }
}
