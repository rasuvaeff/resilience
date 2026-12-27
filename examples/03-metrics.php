<?php

declare(strict_types=1);

use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\Bulkhead\SharedBulkhead;
use Rasuvaeff\CircuitBreaker\BreakerConfig;
use Rasuvaeff\CircuitBreaker\CircuitBreaker;
use Rasuvaeff\CircuitBreaker\CircuitObserver;
use Rasuvaeff\CircuitBreaker\CircuitOpenException;
use Rasuvaeff\CircuitBreaker\CircuitTransition;
use Rasuvaeff\CircuitBreaker\InMemoryStorage;
use Rasuvaeff\CircuitBreaker\Ratio;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\Resilience\Pipeline;
use Rasuvaeff\Retry\AttemptRecord;
use Rasuvaeff\Retry\Retry;
use Rasuvaeff\Retry\RetryExhausted;

require dirname(__DIR__) . '/vendor/autoload.php';

// The pipeline has no observer of its own: every layer reports its events
// through its own hooks. This counter stands in for your metrics client.
$metrics = new class implements CircuitObserver {
    /** @var array<string, int> */
    public array $counters = [];

    public function increment(string $name): void
    {
        $this->counters[$name] = ($this->counters[$name] ?? 0) + 1;
    }

    #[\Override]
    public function onTransition(CircuitTransition $transition): void
    {
        $this->increment('circuit.' . $transition->to()->name);
    }
};

$pipeline = Pipeline::for('billing')
    ->bulkhead(new SharedBulkhead(
        name: 'billing',
        maxConcurrent: 1,
        store: new InMemoryBulkheadStore(),
        lease: Duration::seconds(5),
        maxWait: Duration::zero(),
        onAccepted: static fn(string $name, Duration $waited) => $metrics->increment('bulkhead.accepted'),
        onRejected: static fn(string $name, Duration $waited) => $metrics->increment('bulkhead.rejected'),
    ))
    ->retry(
        Retry::new()
            ->maxAttempts(maxAttempts: 2)
            ->withImmediate()
            ->onRetry(static fn(AttemptRecord $attempt) => $metrics->increment('retry.repeated'))
            ->onExhausted(static fn(RetryExhausted $exhausted) => $metrics->increment('retry.exhausted')),
    )
    ->circuitBreaker(new CircuitBreaker(
        config: new BreakerConfig(
            name: 'billing',
            failureThreshold: Ratio::of(failures: 2, window: 10, within: Duration::seconds(60)),
            cooldown: Duration::seconds(30),
            successThreshold: 1,
            isFailure: static fn(\Throwable $e): bool => $e instanceof \DomainException,
        ),
        storage: new InMemoryStorage(),
        observer: $metrics,
    ))
    ->onRejected(static function (\Throwable $rejection) use ($metrics): \Throwable {
        // Once per call, whichever layer rejected it. An open circuit has no
        // hook of its own for a refused call: count it here.
        if ($rejection instanceof CircuitOpenException) {
            $metrics->increment('circuit.rejected');
        }

        return $rejection;
    })
    ->build();

$fallback = static fn(\Throwable $e): string => 'fallback after ' . (new \ReflectionClass($e))->getShortName();

echo $pipeline->call(static fn(): string => 'ok', $fallback), \PHP_EOL;
echo $pipeline->call(static fn(): never => throw new \DomainException('down'), $fallback), \PHP_EOL;
echo $pipeline->call(static fn(): string => 'never runs', $fallback), \PHP_EOL;

ksort($metrics->counters);
foreach ($metrics->counters as $name => $count) {
    printf("%-18s %d\n", $name, $count);
}
