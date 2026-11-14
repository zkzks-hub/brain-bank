<?php

namespace App\Foundation;

use Illuminate\Foundation\Application as BaseApplication;

/**
 * The deploy branch ships without composer.json (so the hosting never runs
 * Composer). Laravel reads the application namespace from composer.json
 * unless it is set, so it is set here.
 */
class Application extends BaseApplication
{
    protected $namespace = 'App\\';
}
