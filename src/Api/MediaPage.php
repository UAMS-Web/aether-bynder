<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

/**
 * One page of a media search.
 */
final readonly class MediaPage
{
    /**
     * @param  list<Media>  $items  The assets on the page.
     * @param  int  $page  The page number, from 1.
     * @param  int  $limit  The page size asked for.
     * @param  ?int  $total  The number of matching assets, when Bynder reports it.
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $limit,
        public ?int $total,
    ) {}
}
