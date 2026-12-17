<?php

namespace Growthbook;

/**
 * The outcome of `Growthbook::interleave()`.
 */
class InterleaveResult
{
    /** The call disabled interleaving, or the SDK is disabled or in QA mode */
    public const REASON_DISABLED = 'disabled';
    /**
     * The interleaving is not in the payload, or doesn't have two rankers. Check the key, that
     * the features have loaded and that the SDK connection supports interleaving.
     */
    public const REASON_NO_EXPERIMENT = 'noExperiment';
    /** The interleaving's targeting or coverage excludes the user, or its flag names a ranker to serve */
    public const REASON_NOT_TARGETED = 'notTargeted';
    /** There is no value for the interleaving's hash attribute, e.g. no attributes were set */
    public const REASON_NO_HASH_ATTRIBUTE = 'noHashAttribute';
    /** getList threw for the second ranker */
    public const REASON_RANKER_FAILED = 'rankerFailed';
    /** An item has an empty id */
    public const REASON_NO_ITEM_ID = 'noItemId';

    /**
     * The list to show, in order. Don't re-sort or filter it: the analysis only compares items
     * both rankers competed for.
     *
     * @var array<int,mixed>
     */
    public $result;
    /** @var bool True when the list was interleaved from both rankers */
    public $inExperiment;
    /**
     * The key of the ranker whose list was served when it was not interleaved. Null when it was,
     * or when the fallback config was used.
     *
     * @var string|null
     */
    public $variation;
    /**
     * Why the list was not interleaved, one of the REASON_ constants. Null when it was.
     *
     * @var string|null
     */
    public $reason;
    /** @var string */
    public $rankingId;
    /**
     * `experiment_id` and `ranking_id`, to send with engagement events on the list next to the
     * item's id as `item_id`. Empty when the list was not interleaved.
     *
     * @var array{experiment_id?:string,ranking_id?:string}
     */
    public $trackingProps;

    /**
     * @param array<int,mixed>                                 $result
     * @param array{experiment_id?:string,ranking_id?:string} $trackingProps
     */
    public function __construct(array $result, bool $inExperiment, ?string $variation, ?string $reason, string $rankingId, array $trackingProps = [])
    {
        $this->result = $result;
        $this->inExperiment = $inExperiment;
        $this->variation = $variation;
        $this->reason = $reason;
        $this->rankingId = $rankingId;
        $this->trackingProps = $trackingProps;
    }

    /**
     * The properties to log with an engagement event on one item of the list, e.g. a click:
     * the item's id and, when the list was interleaved, the ids the analysis joins on.
     *
     *     $gb->logEvent('Product Clicked', $res->eventProperties($product['id']));
     *
     * @param string $itemId
     * @return array<string,string>
     */
    public function eventProperties(string $itemId): array
    {
        return ['item_id' => $itemId] + $this->trackingProps;
    }
}
