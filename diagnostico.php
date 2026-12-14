<?php
header('Content-Type: text/plain; charset=utf-8');

echo 'PHP: ' . PHP_VERSION . "\n";
echo 'php.ini: ' . (php_ini_loaded_file() ?: 'no encontrado') . "\n";
echo 'sqlsrv_connect disponible: ' . (function_exists('sqlsrv_connect') ? 'SI' : 'NO') . "\n";

foreach (array('DB_SERVER', 'DB_NAME', 'DB_USER', 'DB_PASSWORD') as $nombre) {
    $valor = getenv($nombre);
    echo $nombre . ' detectada: ' . ($valor !== false && $valor !== '' ? 'SI' : 'NO') . "\n";
}
?>