<?php
declare(strict_types=1);

// Front controller. php -S is only for the demo; use php-fpm or Apache for real deployments.
require __DIR__ . '/../vendor/autoload.php';

use App\App;
use App\Request;

(new App())->handle(Request::fromGlobals())->send();
