<?php
/* Respaldo completo de SQL Server. Compatible con PHP 5.6. */
session_start();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

function escaparRespaldo($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function registrarErrorSql($contexto)
{
    error_log($contexto . ': ' . print_r(sqlsrv_errors(), true));
}

if (!isset($_SESSION['respaldo_csrf'])) {
    $fuerte = false;
    $bytes = function_exists('openssl_random_pseudo_bytes')
        ? openssl_random_pseudo_bytes(32, $fuerte)
        : false;

    if ($bytes === false || !$fuerte) {
        error_log('No se pudo generar un token CSRF seguro para respaldo_sql.php.');
        die('No se pudo iniciar el formulario de respaldo. Revise el log del servidor.');
    }

    $_SESSION['respaldo_csrf'] = bin2hex($bytes);
}

$servidor = getenv('DB_SERVER');
$baseDatos = getenv('DB_NAME');
$tokenConfigurado = getenv('BACKUP_TOKEN');
$directorio = getenv('SQL_BACKUP_DIR');

if ($directorio === false || $directorio === '') {
    $directorio = 'C:\\Respaldo_SQL';
}

$mensajes = array();
$archivoRespaldo = '';
$esPost = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';

if ($esPost) {
    $csrfRecibido = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
    $tokenRecibido = isset($_POST['backup_token']) ? (string)$_POST['backup_token'] : '';

    if (!hash_equals($_SESSION['respaldo_csrf'], $csrfRecibido)) {
        $mensajes[] = 'La solicitud expiró o no es válida. Recargue la página e inténtelo de nuevo.';
    } elseif ($tokenConfigurado === false || $tokenConfigurado === '') {
        error_log('Falta configurar la variable de entorno BACKUP_TOKEN.');
        $mensajes[] = 'El respaldo no está habilitado: falta configurar BACKUP_TOKEN en el servidor web.';
    } elseif (!hash_equals($tokenConfigurado, $tokenRecibido)) {
        $mensajes[] = 'Token de autorización incorrecto.';
    } elseif (!is_string($servidor) ||
        !preg_match('/^(?:tcp:)?192\.168\.1\.50(?:$|[\\\\,])/i', trim($servidor))) {
        $mensajes[] = 'DB_SERVER debe apuntar al servidor SQL 192.168.1.50.';
    } elseif (!is_string($baseDatos) || trim($baseDatos) === '') {
        $mensajes[] = 'Falta configurar DB_NAME en el servidor web.';
    } elseif (strpos($directorio, "\0") !== false) {
        $mensajes[] = 'El directorio de respaldo configurado no es válido.';
    } elseif (!function_exists('sqlsrv_query') || !function_exists('sqlsrv_configure')) {
        error_log('La extensión SQLSRV no está disponible o está incompleta.');
        $mensajes[] = 'La extensión SQLSRV no está disponible correctamente en el servidor.';
    } elseif (!sqlsrv_configure('WarningsReturnAsErrors', 0)) {
        registrarErrorSql('No se pudo configurar SQLSRV para ignorar mensajes informativos');
        $mensajes[] = 'No se pudo preparar SQLSRV para ejecutar el respaldo. Revise el log del servidor.';
    } else {
        require_once __DIR__ . '/conexion.php';

        $directorio = rtrim($directorio, '\\/');
        if ($directorio === '') {
            $directorio = 'C:\\Respaldo_SQL';
        }

        $consultaDirectorio = sqlsrv_query(
            $conn,
            'EXEC master.dbo.xp_create_subdir ?',
            array($directorio),
            array('QueryTimeout' => 0)
        );

        if ($consultaDirectorio === false) {
            registrarErrorSql('No se pudo preparar el directorio de respaldo en SQL Server');
            $mensajes[] = 'No se pudo crear o comprobar la carpeta en el servidor SQL. Revise sus permisos y los de la cuenta del servicio SQL Server.';
        } else {
            sqlsrv_free_stmt($consultaDirectorio);

            $nombreSeguro = preg_replace('/[^A-Za-z0-9_-]/', '_', trim($baseDatos));
            if ($nombreSeguro === '') {
                $nombreSeguro = 'base_datos';
            }

            $marcaUnica = str_replace('.', '', uniqid('', true));
            $nombreArchivo = $nombreSeguro . '_completo_' . gmdate('Ymd_His') . '_' . $marcaUnica . '.bak';
            $archivoRespaldo = $directorio . '\\' . $nombreArchivo;
            $identificadorDb = '[' . str_replace(']', ']]', trim($baseDatos)) . ']';

            $sqlBackup = 'BACKUP DATABASE ' . $identificadorDb .
                ' TO DISK = ? WITH INIT, CHECKSUM;';

            $consultaBackup = sqlsrv_query(
                $conn,
                $sqlBackup,
                array($archivoRespaldo),
                array('QueryTimeout' => 0)
            );

            if ($consultaBackup === false) {
                registrarErrorSql('Falló el respaldo completo de la base de datos');
                $mensajes[] = 'No se pudo completar el respaldo. Revise el error SQL registrado en el log del servidor.';
                $archivoRespaldo = '';
            } else {
                sqlsrv_free_stmt($consultaBackup);

                $consultaVerificacion = sqlsrv_query(
                    $conn,
                    'RESTORE VERIFYONLY FROM DISK = ? WITH CHECKSUM;',
                    array($archivoRespaldo),
                    array('QueryTimeout' => 0)
                );

                if ($consultaVerificacion === false) {
                    registrarErrorSql('Falló la verificación del archivo de respaldo');
                    $mensajes[] = 'El respaldo se creó, pero SQL Server no pudo verificarlo. No lo considere validado.';
                } else {
                    sqlsrv_free_stmt($consultaVerificacion);
                    $mensajes[] = 'Respaldo completo creado y verificado correctamente.';
                }
            }
        }

        sqlsrv_close($conn);
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Respaldo de base de datos</title>
    <style>
        body {
            max-width: 680px;
            margin: 40px auto;
            padding: 0 16px;
            color: #172033;
            font: 16px Arial, Helvetica, sans-serif;
        }
        form, .mensaje {
            margin-top: 20px;
            padding: 16px;
            border: 1px solid #dce2eb;
            border-radius: 6px;
        }
        label, input {
            display: block;
            width: 100%;
        }
        input {
            box-sizing: border-box;
            margin: 8px 0 16px;
            padding: 10px;
        }
        button {
            padding: 10px 16px;
            color: #fff;
            background: #0d6efd;
            border: 0;
            border-radius: 5px;
            cursor: pointer;
        }
        .mensaje {
            background: #f5f7fa;
        }
    </style>
</head>
<body>
    <h1>Respaldo completo de SQL Server</h1>

    <p>
        Destino: <?= escaparRespaldo($directorio) ?><br>
        Servidor configurado: <?= escaparRespaldo($servidor === false ? 'no configurado' : $servidor) ?><br>
        Base de datos: <?= escaparRespaldo($baseDatos === false ? 'no configurada' : $baseDatos) ?>
    </p>

    <?php foreach ($mensajes as $mensaje): ?>
        <div class="mensaje"><?= escaparRespaldo($mensaje) ?></div>
    <?php endforeach; ?>

    <?php if ($archivoRespaldo !== ''): ?>
        <p>Archivo: <strong><?= escaparRespaldo($archivoRespaldo) ?></strong></p>
    <?php endif; ?>

    <form method="post" action="">
        <input type="hidden" name="csrf" value="<?= escaparRespaldo($_SESSION['respaldo_csrf']) ?>">
        <label for="backup-token">Token de autorización</label>
        <input type="password" id="backup-token" name="backup_token" required autocomplete="off">
        <button type="submit">Crear respaldo completo</button>
    </form>

    <p>
        La carpeta y el archivo se crean en el servidor SQL. La cuenta del servicio
        SQL Server debe tener permiso de escritura en el directorio.
    </p>
</body>
</html>