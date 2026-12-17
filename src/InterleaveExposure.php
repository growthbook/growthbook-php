<?php

namespace Growthbook;

/**
 * One interleaved impression, handed to the `interleaveExposureCallback` and sent to the
 * event-logging plugins as an "Interleave Exposure" event.
 */
class InterleaveExposure
{
    /** @var int Milliseconds since the Unix epoch */
    public $timestamp;
    /** @var string The interleaving's tracking key */
    public $experimentId;
    /** @var string */
    public $rankingId;
    /** @var string */
    public $hashAttribute;
    /** @var string */
    public $hashValue;
    /** @var InterleavedItem[] */
    public $items;

    /**
     * @param InterleavedItem[] $items
     */
    public function __construct(int $timestamp, string $experimentId, string $rankingId, string $hashAttribute, string $hashValue, array $items)
    {
        $this->timestamp = $timestamp;
        $this->experimentId = $experimentId;
        $this->rankingId = $rankingId;
        $this->hashAttribute = $hashAttribute;
        $this->hashValue = $hashValue;
        $this->items = $items;
    }

    /**
     * The exposure as the event properties the JS SDK logs.
     *
     * @return array{timestamp:int,experimentId:string,rankingId:string,hashAttribute:string,hashValue:string,items:array<int,array{itemId:string,variation:string,position:int,competitive:bool}>}
     */
    public function toArray(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'experimentId' => $this->experimentId,
            'rankingId' => $this->rankingId,
            'hashAttribute' => $this->hashAttribute,
            'hashValue' => $this->hashValue,
            'items' => array_map(fn(InterleavedItem $item) => $item->toArray(), $this->items),
        ];
    }
}
