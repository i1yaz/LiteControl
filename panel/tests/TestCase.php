<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\AssertsTenantIsolation;

abstract class TestCase extends BaseTestCase
{
    use AssertsTenantIsolation;
}
