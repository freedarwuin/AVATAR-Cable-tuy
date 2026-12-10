<?php
/* Compatible con PHP 5.6.30. */
session_start();

function crearTokenCsrf()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

function escapar($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ejecutarSqlsrv($conexion, $sql, $parametros)
{
    $sentencia = sqlsrv_query($conexion, $sql, $parametros);
    if ($sentencia === false) {
        throw new RuntimeException('Error al consultar la base de datos.');
    }
    return $sentencia;
}

$tablas = array(
    'notascobro' => array('tabla' => 'notascobro', 'clave' => 'notnro'),
    'recibos' => array('tabla' => 'recibos', 'clave' => 'Numero_Recibo')
);
$error = null;
$mensaje = null;
$resultados = array();
$busqueda = '';
if (isset($_POST['busqueda'])) {
    $busqueda = trim((string)$_POST['busqueda']);
} elseif (isset($_GET['q'])) {
    $busqueda = trim((string)$_GET['q']);
}

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$transaccionActiva = false;

try {
    require_once __DIR__ . '/conexion.php';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar'])) {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])) {
            throw new RuntimeException('La sesión del formulario no es válida. Recarga la página.');
        }
        if ($busqueda === '' || mb_strlen($busqueda, 'UTF-8') > 100) {
            throw new RuntimeException('Escribe un identificador válido antes de eliminar.');
        }
        if (sqlsrv_begin_transaction($conn) === false) {
            throw new RuntimeException('No se pudo iniciar la transacción.');
        }
        $transaccionActiva = true;
        $eliminados = array();

        foreach ($tablas as $nombre => $config) {
            $seleccionados = isset($_POST[$nombre]) ? $_POST[$nombre] : array();
            if (!is_array($seleccionados) || count($seleccionados) === 0) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $idsSolicitados = array();
            foreach ($seleccionados as $id) {
                $id = (string)$id;
                if (preg_match('/^\d{1,18}$/', $id)) {
                    $idsSolicitados[$id] = $id;
                }
            }
            if (!$idsSolicitados) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $tablaSql = '[dbo].[' . str_replace(']', ']]', $config['tabla']) . ']';
            $claveSql = '[' . str_replace(']', ']]', $config['clave']) . ']';
            $sqlVerificar = 'SELECT TOP (100) ' . $claveSql
                . ' FROM ' . $tablaSql
                . ' WHERE CAST([nrocontrolimp] AS NVARCHAR(255)) LIKE ? ORDER BY ' . $claveSql;
            $verificar = ejecutarSqlsrv($conn, $sqlVerificar, array('%' . $busqueda . '%'));
            $idsVisibles = array();
            while ($fila = sqlsrv_fetch_array($verificar, SQLSRV_FETCH_NUMERIC)) {
                $idsVisibles[] = (string)$fila[0];
            }

            $idsAEliminar = array_values(array_intersect(array_values($idsSolicitados), $idsVisibles));
            if (!$idsAEliminar) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $marcadores = array_fill(0, count($idsAEliminar), '?');
            $parametros = $idsAEliminar;
            $parametros[] = '%' . $busqueda . '%';
            $sqlEliminar = 'DELETE FROM ' . $tablaSql
                . ' WHERE ' . $claveSql . ' IN (' . implode(', ', $marcadores) . ')'
                . ' AND CAST([nrocontrolimp] AS NVARCHAR(255)) LIKE ?';
            $eliminar = ejecutarSqlsrv($conn, $sqlEliminar, $parametros);
            $eliminados[$nombre] = sqlsrv_rows_affected($eliminar);
        }

        if (sqlsrv_commit($conn) === false) {
            throw new RuntimeException('No se pudo confirmar la eliminación.');
        }
        $transaccionActiva = false;
        $mensaje = sprintf(
            'Eliminación completada: %d registro(s) de notascobro y %d de recibos.',
            isset($eliminados['notascobro']) ? $eliminados['notascobro'] : 0,
            isset($eliminados['recibos']) ? $eliminados['recibos'] : 0
        );
    }

    if ($busqueda !== '') {
        if (mb_strlen($busqueda, 'UTF-8') > 100) {
            throw new RuntimeException('La búsqueda no puede superar 100 caracteres.');
        }
        foreach ($tablas as $nombre => $config) {
            $tablaSql = '[dbo].[' . str_replace(']', ']]', $config['tabla']) . ']';
            $claveSql = '[' . str_replace(']', ']]', $config['clave']) . ']';
            $sql = 'SELECT TOP (100) ' . $claveSql . ' AS [id], '
                . 'CAST([nrocontrolimp] AS NVARCHAR(255)) AS [control] '
                . 'FROM ' . $tablaSql
                . ' WHERE CAST([nrocontrolimp] AS NVARCHAR(255)) LIKE ?'
                . ' ORDER BY ' . $claveSql;
            $consulta = ejecutarSqlsrv($conn, $sql, array('%' . $busqueda . '%'));
            $resultados[$nombre] = array();
            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $resultados[$nombre][] = $fila;
            }
        }
    }
} catch (Exception $e) {
    if ($transaccionActiva && isset($conn)) {
        sqlsrv_rollback($conn);
    }
    error_log($e->getMessage());
    if (function_exists('sqlsrv_errors')) {
        error_log(print_r(sqlsrv_errors(), true));
    }
    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Ocurrió un error. Revisa el log del servidor o la conexión a la base de datos.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Buscar factura anulada</title>
</head>
<body>
    <h1>Buscar factura anulada</h1>

    <?php if ($error): ?>
        <p role="alert"><?= escapar($error) ?></p>
    <?php endif; ?>

    <?php if ($mensaje): ?>
        <p><?= escapar($mensaje) ?></p>
    <?php endif; ?>

    <p>
        <strong>Referencia de la factura:</strong><br>
        Factura: 044072 · CÓDIGO: 049208 · N.º fiscal: 1FC7002467 · Fecha: 30/11/2026
    </p>

    <form method="get">
        <label for="q">Número de control, factura o identificador fiscal:</label>
        <input id="q" name="q" maxlength="100"
               value="<?= escapar($busqueda) ?>" required>
        <button type="submit">Buscar</button>
    </form>

    <?php if ($busqueda !== '' && $resultados && !$error): ?>
        <form method="post" onsubmit="return confirm('¿Confirmas eliminar únicamente los registros seleccionados? Verifica que la factura no fue enviada ni aceptada fiscalmente.');">
            <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
            <input type="hidden" name="busqueda" value="<?= escapar($busqueda) ?>">

            <?php foreach (array('notascobro' => 'Notas de cobro', 'recibos' => 'Recibos') as $nombre => $titulo): ?>
                <h2><?= escapar($titulo) ?></h2>

                <?php if (empty($resultados[$nombre])): ?>
                    <p>No se encontraron coincidencias.</p>
                <?php else: ?>
                    <table border="1" cellpadding="6">
                        <thead>
                            <tr>
                                <th>Seleccionar</th>
                                <th>ID</th>
                                <th>Número de control</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resultados[$nombre] as $fila): ?>
                                <tr>
                                    <td>
                                        <input type="checkbox"
                                               name="<?= escapar($nombre) ?>[]"
                                               value="<?= escapar($fila['id']) ?>">
                                    </td>
                                    <td><?= escapar($fila['id']) ?></td>
                                    <td><?= escapar($fila['control']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endforeach; ?>

            <p><button type="submit" name="eliminar" value="1">Eliminar seleccionados</button></p>
        </form>
    <?php endif; ?>
</body>
</html>

