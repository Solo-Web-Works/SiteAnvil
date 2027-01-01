<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

/** Bulk theme action for one site: install, activate or remove. */
final class ManageTheme extends ItemManage
{
    protected function kind(): string
    {
        return 'theme';
    }
}
