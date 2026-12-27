<?php

declare(strict_types=1);

namespace Rasuvaeff\Resilience\Tests\Integration;

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\CircuitBreaker\CircuitOpenException;
use Rasuvaeff\Resilience\CompiledPipeline;
use Rasuvaeff\Resilience\Tests\Support\RedisPipeline;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;

/**
 * A process killed inside the callback runs no `finally`: its slot and its
 * half-open probe come back only through their leases in Redis. Runs when
 * `REDIS_HOST` is set.
 */
#[Test]
#[CoversNothing]
final class KilledProcessIntegrationTest
{
    /** The SIG* constants exist only with ext-pcntl. */
    private const int SIGKILL = 9;

    public function theSlotOfAKilledProcessComesBackWithItsLease(): void
    {
        $redis = RedisPipeline::connect();
        if (!$redis instanceof \Redis) {
            Assert::true(actual: true);

            return;
        }

        $name = 'it-slot-' . bin2hex(random_bytes(4));
        $pipeline = RedisPipeline::build($redis, $name);
        $this->killInside($name);

        Assert::same($this->attempt($pipeline), BulkheadFullException::class);
        Assert::same($this->untilAdmitted($pipeline), [BulkheadFullException::class]);
    }

    public function theProbeOfAKilledProcessDoesNotKeepTheCircuitOpen(): void
    {
        $redis = RedisPipeline::connect();
        if (!$redis instanceof \Redis) {
            Assert::true(actual: true);

            return;
        }

        $name = 'it-probe-' . bin2hex(random_bytes(4));
        $pipeline = RedisPipeline::build($redis, $name);

        try {
            $pipeline->call(static fn(): never => throw new \DomainException('downstream is down'));
        } catch (\DomainException) {
            Assert::same($this->attempt($pipeline), CircuitOpenException::class);
        }
        usleep((RedisPipeline::COOLDOWN_MS + 100) * 1_000);
        $this->killInside($name);

        // First the only probe is taken, then its timeout frees it while the
        // slot is still leased, then the lease ends too.
        Assert::same($this->untilAdmitted($pipeline), [CircuitOpenException::class, BulkheadFullException::class]);
    }

    /** Starts a process that enters the callback and kills it there. */
    private function killInside(string $name): void
    {
        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/../Support/hold-slot.php', $name],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start the process');
        }

        $line = fgets($pipes[1]);
        proc_terminate($process, self::SIGKILL);
        $error = stream_get_contents($pipes[2]);
        proc_close($process);

        if ($line !== "inside\n") {
            throw new \RuntimeException('The process did not enter the callback: ' . $error);
        }
    }

    /** @return class-string<\Throwable>|null the rejection, null when admitted */
    private function attempt(CompiledPipeline $pipeline): ?string
    {
        try {
            $pipeline->call(static fn(): string => 'ok');

            return null;
        } catch (CircuitOpenException|BulkheadFullException $rejection) {
            return $rejection::class;
        }
    }

    /** @return list<class-string<\Throwable>> the rejections seen before the first admitted call, without repeats in a row */
    private function untilAdmitted(CompiledPipeline $pipeline): array
    {
        $seen = [];
        $deadline = hrtime(as_number: true) + 10_000_000_000;
        while (hrtime(as_number: true) < $deadline) {
            $rejection = $this->attempt($pipeline);
            if ($rejection === null) {
                return $seen;
            }
            if (($seen === [] ? null : $seen[array_key_last($seen)]) !== $rejection) {
                $seen[] = $rejection;
            }
            usleep(20_000);
        }

        throw new \RuntimeException('The pipeline never recovered');
    }
}
