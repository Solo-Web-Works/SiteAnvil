<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

/** Bulk plugin action for one site: install, activate, deactivate, update or remove. */
final class ManagePlugin extends ItemManage
{
    protected function kind(): string
    {
        return 'plugin';
    }
}
