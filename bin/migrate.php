<?php
declare(strict_types=1);

// Creates the database if needed and applies sql/*.sql once. Usage: php bin/migrate.php
require __DIR__ . '/../vendor/autoload.php';

use App\Config;
use App\Db;

$name = Config::env('DB_NAME', 'service_desk');
if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
    fwrite(STDERR, "Invalid DB_NAME\n");
    exit(1);
}

// SQL Server may still be starting: retry for up to ~60 s.
$master = null;
for ($i = 0; $i < 30 && $master === null; $i++) {
    try {
        $master = Db::connect('master');
    } catch (PDOException $e) {
        sleep(2);
    }
}
if ($master === null) {
    fwrite(STDERR, "Cannot connect to SQL Server\n");
    exit(1);
}
$master->exec("IF DB_ID(N'$name') IS NULL CREATE DATABASE [$name]");

$db = Db::connect($name);
$db->exec("IF OBJECT_ID('schema_migrations') IS NULL CREATE TABLE schema_migrations (script VARCHAR(100) PRIMARY KEY)");
$applied = $db->query('SELECT script FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);

foreach (glob(__DIR__ . '/../sql/[0-9]*.sql') as $path) {
    $file = basename($path);
    if (in_array($file, $applied, true)) {
        continue;
    }
    foreach (preg_split('/^\s*GO\s*$/mi', file_get_contents($path)) as $batch) {
        if (trim($batch) !== '') {
            $db->exec($batch);
        }
    }
    $db->prepare('INSERT INTO schema_migrations (script) VALUES (?)')->execute([$file]);
    echo "applied $file\n";
}
echo "database $name is up to date\n";
