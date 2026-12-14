<?php

declare(strict_types=1);

namespace Wpdev\Ops;

use Wpdev\Support\Logger;

interface Operation
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function run(array $payload, Logger $log): array;
}
