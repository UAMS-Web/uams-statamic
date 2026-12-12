<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Boots the application with `BUSINESS_PROFILE_SYNC_ENABLED=false` (#2004).
 */
class ListingSyncSwitchedOffTestCase extends ListingSyncSwitchTestCase
{
    protected const ?string SWITCH_VALUE = 'false';
}
