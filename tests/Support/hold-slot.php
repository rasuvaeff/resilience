<?php

declare(strict_types=1);

/** Enters the callback of the pipeline named in argv and stays there: KilledProcessIntegrationTest kills it. */

use Rasuvaeff\Resilience\Tests\Support\RedisPipeline;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$redis = RedisPipeline::connect() ?? throw new RuntimeException('REDIS_HOST is not set');

RedisPipeline::build($redis, $argv[1])->call(static function (): void {
    echo "inside\n";
    sleep(30);
});
