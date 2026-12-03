<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Laravel takes the application's path from the first Composer
     * autoloader registered. A directory extension's tests load the
     * extension's own autoloader, which registers ahead of KomaEngine's, so
     * name the path.
     */
    public function createApplication()
    {
        $_ENV['APP_BASE_PATH'] ??= dirname(__DIR__);

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }
}
