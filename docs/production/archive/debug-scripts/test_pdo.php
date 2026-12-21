<?php
$pdo = new PDO("pgsql:host=127.0.0.1;port=5432;dbname=church_management_test", "church_app", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::PGSQL_ATTR_DISABLE_PREPARES, true);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
$stmt = $pdo->query("SELECT current_user, current_database();");
$result = $stmt->fetch(PDO::FETCH_ASSOC);
echo "User: " . $result['current_user'] . PHP_EOL;
echo "Database: " . $result['current_database'] . PHP_EOL;
echo "Success!" . PHP_EOL;