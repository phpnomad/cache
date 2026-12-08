<?php

namespace PHPNomad\Cache\Services;

use PHPNomad\Cache\Events\CacheMissed;
use PHPNomad\Cache\Exceptions\CachedItemNotFoundException;
use PHPNomad\Cache\Interfaces\BulkCacheStrategy;
use PHPNomad\Cache\Interfaces\DisablesCacheReads;
use PHPNomad\Cache\Interfaces\CachePolicy;
use PHPNomad\Cache\Interfaces\CacheStrategy;
use PHPNomad\Events\Interfaces\EventStrategy;

class CacheableService
{
    protected EventStrategy $eventStrategy;
    protected CacheStrategy $cacheStrategy;
    protected CachePolicy $cachePolicy;

    public function __construct(EventStrategy $eventStrategy, CacheStrategy $cacheStrategy, CachePolicy $cachePolicy)
    {
        $this->eventStrategy = $eventStrategy;
        $this->cacheStrategy = $cacheStrategy;
        $this->cachePolicy = $cachePolicy;
    }

    /**
     * @param array<mixed> $context
     * @param callable(): mixed $callback
     * @return mixed
     */
    public function getWithCache(string $operation, array $context, callable $callback)
    {
        if ($this->readsDisabled() || !$this->cachePolicy->shouldCache($operation, $context)) {
            return $callback();
        }

        try {
            return $this->get($context);
        } catch (CachedItemNotFoundException $e) {
            // Only an absent entry is a miss. Let backend errors keep their own semantics.
        }

        $result = $callback();
        $this->eventStrategy->broadcast(new CacheMissed($operation, $context, $result));
        $this->set($context, $result);

        return $result;
    }

    public function readsDisabled(): bool
    {
        return ($this->cachePolicy instanceof DisablesCacheReads && $this->cachePolicy->readsDisabled())
            || ($this->cacheStrategy instanceof DisablesCacheReads && $this->cacheStrategy->readsDisabled());
    }

    /**
     * Return hits under the same indexes as the supplied contexts.
     *
     * @template TKey of array-key
     * @param array<TKey, array<mixed>> $contexts
     * @return array<TKey, mixed>
     */
    public function getMultiple(string $operation, array $contexts): array
    {
        if ($this->readsDisabled()) {
            return [];
        }

        $keys = [];
        foreach ($contexts as $index => $context) {
            if ($this->cachePolicy->shouldCache($operation, $context)) {
                $keys[$index] = $this->cachePolicy->getCacheKey($context);
            }
        }

        $hits = [];
        if (!$keys) {
            return $hits;
        }

        $uniqueKeys = array_values(array_unique($keys));
        if ($this->cacheStrategy instanceof BulkCacheStrategy) {
            $hits = $this->cacheStrategy->getMultiple($uniqueKeys);
        } else {
            foreach ($uniqueKeys as $key) {
                try {
                    $hits[$key] = $this->cacheStrategy->get($key);
                } catch (CachedItemNotFoundException $e) {
                    continue;
                }
            }
        }

        $results = [];
        foreach ($keys as $index => $key) {
            if (array_key_exists($key, $hits)) {
                $results[$index] = $hits[$key];
            }
        }
        return $results;
    }

    /**
     * Cache freshly loaded values. The values and contexts share their indexes.
     *
     * @template TKey of array-key
     * @param array<TKey, array<mixed>> $contexts
     * @param array<TKey, mixed> $values
     */
    public function setMultiple(string $operation, array $contexts, array $values): void
    {
        if ($this->readsDisabled()) {
            return;
        }

        $values = array_filter(
            $values,
            fn($index) => $this->cachePolicy->shouldCache($operation, $contexts[$index]),
            ARRAY_FILTER_USE_KEY
        );
        $strategy = $this->cacheStrategy;
        if (!$strategy instanceof BulkCacheStrategy) {
            foreach ($values as $index => $value) {
                $this->set($contexts[$index], $value);
            }
            return;
        }

        $groups = [];
        foreach ($values as $index => $value) {
            $context = $contexts[$index];
            $ttl = $this->cachePolicy->getTtl($context);
            $groups[(string) $ttl][$this->cachePolicy->getCacheKey($context)] = $value;
        }

        foreach ($groups as $ttl => $group) {
            $strategy->setMultiple($group, $ttl === '' ? null : (int) $ttl);
        }
    }

    /**
     * Gets the cache key using the provided context.
     *
     * @param array<mixed> $context
     * @return mixed
     * @throws CachedItemNotFoundException
     */
    public function get(array $context)
    {
        return $this->cacheStrategy->get($this->cachePolicy->getCacheKey($context));
    }

    /**
     * Sets the cached object.
     *
     * @param array<mixed> $context
     * @param mixed $value
     * @return void
     */
    public function set(array $context, $value): void
    {
        $this->cacheStrategy->set(
            $this->cachePolicy->getCacheKey($context),
            $value,
            $this->cachePolicy->getTtl($context)
        );
    }

    /**
     * Delete an item from the cache.
     * @param array<mixed> $context
     * @return void
     */
    public function delete(array $context): void
    {
        $this->cacheStrategy->delete($this->cachePolicy->getCacheKey($context));
    }

    /**
     * @param array<mixed> $context
     * @return bool
     */
    public function exists(array $context): bool
    {
        return $this->cacheStrategy->exists($this->cachePolicy->getCacheKey($context));
    }
}