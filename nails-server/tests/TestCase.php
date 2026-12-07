<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\TestDatabase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        // До створення застосунку: у pest --parallel кожен процес працює з власною nails_test_<N>.
        TestDatabase::prepareProcess();

        return parent::createApplication();
    }
}
