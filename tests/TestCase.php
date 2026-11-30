<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function withConfirmedPassword(): static
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);

        return $this;
    }
}
