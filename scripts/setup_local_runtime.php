<?php

// Explicit disposable localhost instance only. Never uses an existing application's credentials.
if (file_exists(__DIR__.'/../.env')) {
    fwrite(STDERR, "Refusing to replace an existing .env.\n");
    exit(1);
}
$db = new PDO('mysql:host=127.0.0.1;port=33316', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$secret = bin2hex(random_bytes(32));
$db->exec('CREATE DATABASE tsl_business_candidate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec('CREATE DATABASE tsl_business_tests CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec("CREATE USER 'tsl_candidate'@'127.0.0.1' IDENTIFIED BY ".$db->quote($secret));
$db->exec("GRANT ALL ON tsl_business_candidate.* TO 'tsl_candidate'@'127.0.0.1'");
$db->exec("GRANT ALL ON tsl_business_tests.* TO 'tsl_candidate'@'127.0.0.1'");
$rootSecret = bin2hex(random_bytes(32));
$db->exec("ALTER USER 'root'@'localhost' IDENTIFIED BY ".$db->quote($rootSecret));
$env = file_get_contents(__DIR__.'/../.env.example');
$env = str_replace(['DB_PORT=3306', 'DB_DATABASE=tsl_business', 'DB_USERNAME=root', 'DB_PASSWORD=', 'MAIL_MAILER=smtp', 'APP_URL=http://localhost:8000'], ['DB_PORT=33316', 'DB_DATABASE=tsl_business_candidate', 'DB_USERNAME=tsl_candidate', 'DB_PASSWORD='.$secret, 'MAIL_MAILER=log', 'APP_URL=http://127.0.0.1:8017'], $env);
$env .= "\nAI_MODE=off\n";
file_put_contents(__DIR__.'/../.env', $env);
file_put_contents(__DIR__.'/../storage/framework/testing/mysql-admin.json', json_encode(['host' => '127.0.0.1', 'port' => 33316, 'username' => 'root', 'password' => $rootSecret]));
echo "Created isolated candidate and test schemas; secrets stored only in ignored local runtime files.\n";
