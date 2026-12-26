<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\MariaDbTestSafetyGuard;

abstract class TestCase extends BaseTestCase
{
    /**
     * Enforce fail-closed database isolation BEFORE RefreshDatabase or any
     * other test trait touches database connections or migrations.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        MariaDbTestSafetyGuard::assertSafe($this->app);

        return parent::setUpTraits();
    }
}
