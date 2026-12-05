<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
require_once __DIR__ . '/../src/core.php';
if (PHP_SAPI !== 'cli') { exit(1); }
$passwd=rtrim((string) fgets(STDIN), "\r\n");
$token=rtrim((string) fgets(STDIN), "\r\n");
if (strlen($passwd)<10) { fwrite(STDERR,"Adminjelszó legalább 10 karakter legyen.\n");exit(1); }
if (!preg_match('/^[0-9a-f]{64}$/D', $token)) { fwrite(STDERR,"Hibás induló API-token.\n");exit(1); }
try {
    $db=kp_db();
    $db->exec(file_get_contents(__DIR__ . '/../db/schema.sql'));
    $existing=(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if($existing>0) { fwrite(STDERR,"Már léteznek felhasználók; admin nem írható felül.\n");exit(2); }
    kp_query('INSERT INTO users(username,display_name,password_hash,role,active,created_at,must_change_password) VALUES (?,?,?,?,1,?,0)',
        ['admin','Rendszergazda',password_hash($passwd,PASSWORD_DEFAULT),'admin',kp_now()]);
    kp_query('INSERT INTO api_credentials(id,token_hash,created_at) VALUES (1,?,?)', [hash('sha256', $token),kp_now()]);
    echo "Adatbázis inicializálva, admin és API-kulcs létrehozva.\n";
} catch(Throwable $e) {
    fwrite(STDERR, 'Hiba: '.$e->getMessage()."\n");exit(1);
}
