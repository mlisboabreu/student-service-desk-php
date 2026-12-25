<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Db
{
    public static function connect(?string $database = null): PDO
    {
        $host = Config::env('DB_HOST', 'localhost');
        $port = Config::env('DB_PORT', '1433');
        $name = $database ?? Config::env('DB_NAME', 'service_desk');
        // TrustServerCertificate: the local Docker SQL Server uses a self-signed certificate.
        $dsn = "sqlsrv:Server=$host,$port;Database=$name;TrustServerCertificate=1;LoginTimeout=10";
        return new PDO($dsn, Config::env('DB_USER', 'sa'), Config::env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
