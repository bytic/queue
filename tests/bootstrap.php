<?php

use Nip\Cache\Stores\Repository;
use Nip\Container\Container;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

define('PROJECT_BASE_PATH', __DIR__ . '/..');
define('TEST_BASE_PATH', __DIR__);
define('TEST_FIXTURE_PATH', __DIR__ . DIRECTORY_SEPARATOR . 'fixtures');

require dirname(__DIR__) . '/vendor/autoload.php';

// The records of bytic/orm keep the structure of their table in the cache
$container = new Container();
$container->set('cache.store', new Repository(new ArrayAdapter()));
Container::setInstance($container);
