<?php

namespace DantePiazza\Apify\Contracts;

interface NormalizerInterface
{
    /**
     * Normalize (or transform) a single raw Apify item.
     *
     * Return null to discard the item from the final results.
     */
    public function normalize(array $item): ?array;
}
