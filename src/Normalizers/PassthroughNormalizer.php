<?php

namespace DantePiazza\Apify\Normalizers;

use DantePiazza\Apify\Contracts\NormalizerInterface;

/**
 * Default normalizer: returns every item exactly as Apify delivered it.
 *
 * Extend or replace this class to apply your own field mapping,
 * type casting, or filtering logic.
 *
 * Example (in your project):
 *
 *   class InstagramNormalizer extends PassthroughNormalizer
 *   {
 *       public function normalize(array $item): ?array
 *       {
 *           // discard items without a timestamp
 *           if (empty($item['timestamp'])) {
 *               return null;
 *           }
 *
 *           return [
 *               'id'           => $item['id'] ?? null,
 *               'account'      => $item['ownerUsername'] ?? '',
 *               'caption'      => $item['caption'] ?? '',
 *               'published_at' => $item['timestamp'],
 *           ];
 *       }
 *   }
 */
class PassthroughNormalizer implements NormalizerInterface
{
    public function normalize(array $item): ?array
    {
        return $item;
    }
}
