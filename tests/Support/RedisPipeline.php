<?php

declare(strict_types=1);

namespace Rasuvaeff\Resilience\Tests\Support;

use Rasuvaeff\Bulkhead\Redis\PhpRedisScriptRunner as BulkheadRunner;
use Rasuvaeff\Bulkhead\RedisBulkheadStore;
use Rasuvaeff\Bulkhead\SharedBulkhead;
use Rasuvaeff\CircuitBreaker\BreakerConfig;
use Rasuvaeff\CircuitBreaker\CircuitBreaker;
use Rasuvaeff\CircuitBreaker\Ratio;
use Rasuvaeff\CircuitBreaker\Redis\PhpRedisScriptRunner as BreakerRunner;
use Rasuvaeff\CircuitBreaker\RedisStorage;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\Resilience\CompiledPipeline;
use Rasuvaeff\Resilience\Pipeline;

/** The same pipeline in the test and in the process it kills. */
final class RedisPipeline
{
    public const int LEASE_MS = 1_500;

    public const int PROBE_TIMEOUT_MS = 700;

    public const int COOLDOWN_MS = 200;

    /** @param non-empty-string $name */
    public static function build(\Redis $redis, string $name): CompiledPipeline
    {
        return Pipeline::for($name)
            ->bulkhead(new SharedBulkhead(
                name: $name,
                maxConcurrent: 1,
                store: new RedisBulkheadStore(new BulkheadRunner($redis)),
                lease: Duration::millis(self::LEASE_MS),
                maxWait: Duration::zero(),
            ))
            ->circuitBreaker(new CircuitBreaker(
                config: new BreakerConfig(
                    name: $name,
                    failureThreshold: Ratio::of(failures: 1, window: 1, within: Duration::seconds(30)),
                    cooldown: Duration::millis(self::COOLDOWN_MS),
                    successThreshold: 1,
                    isFailure: static fn(\Throwable $e): bool => $e instanceof \DomainException,
                    probeTimeout: Duration::millis(self::PROBE_TIMEOUT_MS),
                ),
                storage: new RedisStorage(new BreakerRunner($redis)),
            ))
            ->build();
    }

    public static function connect(): ?\Redis
    {
        $host = getenv('REDIS_HOST');
        if ($host === false || $host === '') {
            return null;
        }

        $redis = new \Redis();
        $redis->connect($host, (int) (getenv('REDIS_PORT') ?: 6379));

        return $redis;
    }
}
