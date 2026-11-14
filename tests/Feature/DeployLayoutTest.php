<?php

namespace Tests\Feature;

use Tests\TestCase;

class DeployLayoutTest extends TestCase
{
    /** The deploy branch has no composer.json; nothing may need it at runtime. */
    public function test_the_application_namespace_does_not_come_from_composer_json(): void
    {
        $this->assertSame('App\\', app()->getNamespace());
    }
}
