<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The current store is static; never let one test leak it into the next.
        \App\Support\CurrentStore::forget();

        // Feature tests check responses, not compiled assets; CI builds assets separately.
        $this->withoutVite();
    }
}
