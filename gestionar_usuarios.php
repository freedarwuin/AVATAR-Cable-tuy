<?php
$adminUsuario = getenv('USERS_ADMIN_USER');
$adminClave = getenv('USERS_ADMIN_PASSWORD');

if ($adminUsuario === false || $adminUsuario === '' ||
    $adminClave === false || $adminClave === '') {
    http_response_code(503);
    die('Falta configurar el acceso administrativo.');
}

$https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' &&
    strtolower((string)$_SERVER['HTTPS']) !== 'off';
$remoto = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
$esLocal = in_array($remoto, array('127.0.0.1', '::1'), true);

if (!$https && !$esLocal) {
    http_response_code(403);
    die('Esta página requiere HTTPS.');
}

$usuarioEnviado = isset($_SERVER['PHP_AUTH_USER'])
    ? (string)$_SERVER['PHP_AUTH_USER'] : '';
$claveEnviada = isset($_SERVER['PHP_AUTH_PW'])
    ? (string)$_SERVER['PHP_AUTH_PW'] : '';

$autenticado = $usuarioEnviado !== '' &&
    $claveEnviada !== '' &&
    hash_equals($adminUsuario, $usuarioEnviado) &&
    hash_equals($adminClave, $claveEnviada);

if (!$autenticado) {
    header('WWW-Authenticate: Basic realm="Administracion de usuarios"');
    http_response_code(401);
    die('Acceso administrativo requerido.');
}

session_start();

function escapar($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crearTokenCsrf()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$error = null;
$mensaje = null;
$usuarios = array();
$transaccionActiva = false;

require_once __DIR__ . '/conexion.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])) {
            throw new RuntimeException('El formulario venció. Recarga la página.');
        }

        $seleccionados = isset($_POST['usuarios']) ? $_POST['usuarios'] : array();
        if (!is_array($seleccionados)) {
            throw new RuntimeException('La selección de usuarios no es válida.');
        }

        $codigos = array();
        foreach ($seleccionados as $codigo) {
            if (!is_string($codigo) && !is_numeric($codigo)) {
                throw new RuntimeException('Uno de los códigos seleccionados no es válido.');
            }

            $codigo = trim((string)$codigo);
            if ($codigo === '' || strlen($codigo) > 100) {
                throw new RuntimeException('Uno de los códigos seleccionados no es válido.');
            }
            $codigos[$codigo] = $codigo;
        }
        $codigos = array_values($codigos);

        if (count($codigos) === 0) {
            throw new RuntimeException('Selecciona al menos un usuario activo.');
        }
        if (count($codigos) > 500) {
            throw new RuntimeException('Selecciona como máximo 500 usuarios a la vez.');
        }

        if (sqlsrv_begin_transaction($conn) === false) {
            throw new RuntimeException('No se pudo iniciar la transacción.');
        }
        $transaccionActiva = true;

        $marcadores = array_fill(0, count($codigos), '?');
        $sql = 'UPDATE [dbo].[usuarios]
                SET [estado_usuario] = ?
                WHERE RTRIM([estado_usuario]) = ?
                  AND [Codigo_Usuario] IN (' . implode(', ', $marcadores) . ')';

        $parametros = array_merge(
            array('Inactivo', 'Activo'),
            $codigos
        );

        $actualizacion = sqlsrv_query($conn, $sql, $parametros);
        if ($actualizacion === false) {
            throw new RuntimeException('No se pudieron deshabilitar los usuarios.');
        }

        $filas = sqlsrv_rows_affected($actualizacion);
        if ($filas === false || $filas < 0) {
            throw new RuntimeException('No se pudo verificar el resultado.');
        }

        if (sqlsrv_commit($conn) === false) {
            throw new RuntimeException('No se pudo confirmar la operación.');
        }
        $transaccionActiva = false;

        $mensaje = sprintf('Se deshabilitaron %d usuario(s).', $filas);
    } catch (Exception $e) {
        if ($transaccionActiva) {
            sqlsrv_rollback($conn);
        }
        error_log($e->getMessage());
        if (function_exists('sqlsrv_errors')) {
            error_log(print_r(sqlsrv_errors(), true));
        }
        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Ocurrió un error. Revisa el log del servidor.';
    }
}

try {
    $sqlListado = 'SELECT [Codigo_Usuario], [Nombre_Apellido], [estado_usuario]
                   FROM [dbo].[usuarios]
                   ORDER BY [Nombre_Apellido], [Codigo_Usuario]';
    $consulta = sqlsrv_query($conn, $sqlListado);

    if ($consulta === false) {
        throw new RuntimeException('No se pudo cargar el listado de usuarios.');
    }

    while (true) {
        $fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC);
        if ($fila === null) {
            break;
        }
        if ($fila === false) {
            throw new RuntimeException('Error al leer el listado de usuarios.');
        }
        $usuarios[] = $fila;
    }
} catch (Exception $e) {
    error_log($e->getMessage());
    if (function_exists('sqlsrv_errors')) {
        error_log(print_r(sqlsrv_errors(), true));
    }
    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'No se pudo cargar el listado de usuarios.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestionar usuarios</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <main class="container pb-5">
        <h1 class="h2 mb-4">Gestionar usuarios</h1>
        <p>Selecciona cuentas activas para deshabilitarlas. No se borran registros ni contraseñas.</p>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?= escapar($error) ?></div>
        <?php endif; ?>

        <?php if ($mensaje): ?>
            <div class="alert alert-success" role="status"><?= escapar($mensaje) ?></div>
        <?php endif; ?>

        <form method="post"
              onsubmit="return confirm('¿Deshabilitar los usuarios seleccionados?');">
            <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">

            <div class="table-responsive">
                <table class="table table-striped align-middle">
                    <thead>
                        <tr>
                            <th>
                                <input type="checkbox" id="seleccionar-todos"
                                       aria-label="Seleccionar todos los usuarios activos">
                            </th>
                            <th>Código</th>
                            <th>Nombre</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($usuarios as $fila): ?>
                            <?php $activo = trim((string)$fila['estado_usuario']) === 'Activo'; ?>
                            <tr>
                                <td>
                                    <?php if ($activo): ?>
                                        <input type="checkbox" class="usuario-seleccion"
                                               name="usuarios[]"
                                               value="<?= escapar($fila['Codigo_Usuario']) ?>"
                                               aria-label="Seleccionar usuario">
                                    <?php endif; ?>
                                </td>
                                <td><?= escapar($fila['Codigo_Usuario']) ?></td>
                                <td><?= escapar($fila['Nombre_Apellido']) ?></td>
                                <td><?= escapar(trim((string)$fila['estado_usuario'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <button type="submit" class="btn btn-warning">
                Deshabilitar seleccionados
            </button>
        </form>
    </main>

    <script>
    document.getElementById('seleccionar-todos').addEventListener('change', function () {
        var casillas = document.querySelectorAll('.usuario-seleccion');
        for (var i = 0; i < casillas.length; i++) {
            casillas[i].checked = this.checked;
        }
    });
    </script>
</body>
</html>