<?php
declare(strict_types=1);

// Creates (or updates the password of) a staff user. Usage: php bin/create-staff.php "Name" email password
require __DIR__ . '/../vendor/autoload.php';

use App\Db;

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php bin/create-staff.php \"Name\" email password\n");
    exit(1);
}
[, $name, $email, $password] = $argv;
$db = Db::connect();
$hash = password_hash($password, PASSWORD_DEFAULT);
$email = strtolower(trim($email));
$st = $db->prepare('UPDATE staff_users SET name = ?, password_hash = ? WHERE email = ?');
$st->execute([$name, $hash, $email]);
if ($st->rowCount() === 0) {
    $db->prepare('INSERT INTO staff_users (name, email, password_hash) VALUES (?, ?, ?)')->execute([$name, $email, $hash]);
}
echo "staff user $email ready\n";
