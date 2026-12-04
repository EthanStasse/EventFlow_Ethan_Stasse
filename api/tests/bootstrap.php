<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ('test' === ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null)) {
    $projectDir = str_replace('\\', '/', dirname(__DIR__));
    $databaseUrl = 'sqlite:///'.$projectDir.'/var/test.db';
    $_SERVER['DATABASE_URL'] = $databaseUrl;
    $_ENV['DATABASE_URL'] = $databaseUrl;
    putenv('DATABASE_URL='.$databaseUrl);
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
