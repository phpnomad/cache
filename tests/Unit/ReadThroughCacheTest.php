<?php

namespace PHPNomad\Cache\Tests\Unit;

use PHPNomad\Cache\Events\CacheMissed;
use PHPNomad\Cache\Exceptions\CachedItemNotFoundException;
use PHPNomad\Cache\Interfaces\BulkCacheStrategy;
use PHPNomad\Cache\Interfaces\CachePolicy;
use PHPNomad\Cache\Interfaces\CacheStrategy;
use PHPNomad\Cache\Services\CacheableService;
use PHPNomad\Events\Interfaces\EventStrategy;
use PHPUnit\Framework\TestCase;

final class ReadThroughCacheTest extends TestCase
{
    public function testSingleReadAcceptsCachedFalseAndSkipsExistenceCheck(): void
    {
        $backend = $this->createMock(CacheStrategy::class);
        $backend->expects(self::never())->method('exists');
        $backend->expects(self::once())->method('get')->with('post')->willReturn(false);
        $backend->expects(self::never())->method('set');
        $events = $this->createMock(EventStrategy::class);
        $events->expects(self::never())->method('broadcast');
        $cache = new CacheableService($events, $backend, $this->policy());

        self::assertFalse($cache->getWithCache('read', ['key' => 'post'], static function () {
            self::fail('A cached false must be returned without reloading.');
        }));
    }

    public function testSingleMissLoadsOnceBroadcastsAndStoresTheOriginalTtl(): void
    {
        $backend = $this->createMock(CacheStrategy::class);
        $backend->expects(self::once())->method('get')->with('post')
            ->willThrowException(new CachedItemNotFoundException());
        $backend->expects(self::once())->method('set')->with('post', 42, 30);
        $events = $this->createMock(EventStrategy::class);
        $events->expects(self::once())->method('broadcast')->with(self::isInstanceOf(CacheMissed::class));
        $cache = new CacheableService($events, $backend, $this->policy());

        self::assertSame(42, $cache->getWithCache('read', ['key' => 'post', 'ttl' => 30], static fn() => 42));
    }

    public function testExistingScalarStrategyHandlesDuplicatesMissesAndLegitimateNulls(): void
    {
        $backend = $this->createMock(CacheStrategy::class);
        $backend->expects(self::never())->method('exists');
        $backend->expects(self::exactly(3))->method('get')->willReturnCallback(static function (string $key) {
            switch ($key) {
                case 'a': return null;
                case 'b': return false;
                case 'missing': throw new CachedItemNotFoundException();
                default: self::fail("Unexpected cache lookup for $key");
            }
        });
        $cache = new CacheableService($this->createMock(EventStrategy::class), $backend, $this->policy());

        $hits = $cache->getMultiple('read', [
            40 => ['key' => 'a'],
            41 => ['key' => 'private', 'cache' => false],
            42 => ['key' => 'missing'],
            43 => ['key' => 'a'],
            44 => ['key' => 'b'],
        ]);
        self::assertSame([40 => null, 43 => null, 44 => false], $hits);
    }

    public function testExistingScalarStrategyWritesOnlyEligibleValuesWithTheirOwnTtls(): void
    {
        $calls = [];
        $backend = $this->createMock(CacheStrategy::class);
        $backend->expects(self::exactly(2))->method('set')->willReturnCallback(
            static function (string $key, $value, ?int $ttl) use (&$calls): void {
                $calls[] = [$key, $value, $ttl];
            }
        );
        $cache = new CacheableService($this->createMock(EventStrategy::class), $backend, $this->policy());

        $cache->setMultiple('read', [
            5 => ['key' => 'a', 'ttl' => null],
            9 => ['key' => 'private', 'cache' => false],
            12 => ['key' => 'b', 'ttl' => 10],
        ], [12 => false, 9 => 'private', 5 => null]);

        self::assertSame([['b', false, 10], ['a', null, null]], $calls);
    }

    public function testBulkWritesRespectPerKeyPolicyAndGroupOnlyEqualTtls(): void
    {
        $calls = [];
        $backend = $this->createMock(BulkCacheStrategy::class);
        $backend->expects(self::never())->method('set');
        $backend->expects(self::exactly(3))->method('setMultiple')->willReturnCallback(
            static function (array $values, ?int $ttl) use (&$calls): void {
                $calls[$ttl === null ? 'forever' : $ttl] = $values;
            }
        );
        $cache = new CacheableService($this->createMock(EventStrategy::class), $backend, $this->policy());
        $cache->setMultiple('read', [
            ['key' => 'a', 'ttl' => 0],
            ['key' => 'b', 'ttl' => null],
            ['key' => 'c', 'ttl' => 30],
            ['key' => 'd', 'ttl' => 30],
            ['key' => 'private', 'cache' => false],
        ], [null, false, 3, 4, 5]);

        self::assertSame(['a' => null], $calls[0]);
        self::assertSame(['b' => false], $calls['forever']);
        self::assertSame(['c' => 3, 'd' => 4], $calls[30]);
    }

    private function policy(): CachePolicy
    {
        $policy = $this->createMock(CachePolicy::class);
        $policy->method('shouldCache')->willReturnCallback(static fn(string $operation, array $context): bool =>
            $context['cache'] ?? true
        );
        $policy->method('getCacheKey')->willReturnCallback(static fn(array $context): string => $context['key']);
        $policy->method('getTtl')->willReturnCallback(static fn(array $context): ?int => $context['ttl'] ?? null);
        return $policy;
    }
}
