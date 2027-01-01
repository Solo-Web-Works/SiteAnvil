<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Support\Logger;

interface Operation
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function run(array $payload, Logger $log): array;
}
