<?php
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $path = __DIR__ . '/config.php';
    if (!is_file($path)) throw new RuntimeException('Copy config.example.php to config.php and enter your group MySQL settings.');
    $c = require $path;
    if (!empty($c['local_only']) && PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        throw new RuntimeException('This local teaching configuration accepts only requests from this computer.');
    }
    foreach (['host','database','username','password'] as $key) {
        if (!is_array($c) || !isset($c[$key]) || !is_string($c[$key]) || strpos($c[$key], 'YOUR_') === 0) {
            throw new RuntimeException('Complete the private database configuration.');
        }
    }
    if (!preg_match('/^[A-Za-z0-9_.-]+$/D',$c['host']) || !preg_match('/^[A-Za-z0-9_$-]+$/D',$c['database']) || $c['username']==='') {
        throw new RuntimeException('Check host, database, and username in config.php.');
    }
    $port = $c['port'] ?? 3306;
    if (filter_var($port,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]) === false) throw new RuntimeException('Invalid database port.');
    try {
        $pdo=new PDO('mysql:host='.$c['host'].';port='.$port.';dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password'],[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false
        ]);
    } catch (PDOException $e) { throw new RuntimeException('Database connection failed. Check your private configuration and server availability.'); }
    return $pdo;
}
