<?php

namespace PHPNomad\Cache\Interfaces;

interface BulkCacheStrategy extends CacheStrategy
{
    /**
     * @param list<string> $keys
     * @return array<string, mixed> Hits keyed by cache key, including cached false and null.
     */
    public function getMultiple(array $keys): array;

    /** @param array<string, mixed> $values Cache values keyed by cache key, all with the same TTL. */
    public function setMultiple(array $values, ?int $ttl): void;
}
