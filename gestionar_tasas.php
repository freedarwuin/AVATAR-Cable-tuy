<?php
/* Formulario web para revisar y actualizar tasas de AVATAR.
 * Compatible con PHP 5.6 y SQLSRV.
 */

$adminUsuario = getenv('USERS_ADMIN_USER');
$adminClave = getenv('USERS_ADMIN_PASSWORD');

if ($adminUsuario === false || $adminUsuario === '' ||
    $adminClave === false || $adminClave === '') {
    http_response_code(503);
    die('Falta configurar el acceso administrativo.');
}

$https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' &&
    strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoto = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
$esLocal = in_array($remoto, array('127.0.0.1', '::1'), true);

if (!$https && !$esLocal) {
    http_response_code(403);
    die('Esta página requiere HTTPS.');
}

$usuarioEnviado = isset($_SERVER['PHP_AUTH_USER'])
    ? (string) $_SERVER['PHP_AUTH_USER'] : '';
$claveEnviada = isset($_SERVER['PHP_AUTH_PW'])
    ? (string) $_SERVER['PHP_AUTH_PW'] : '';

$autenticado = $usuarioEnviado !== '' &&
    $claveEnviada !== '' &&
    hash_equals($adminUsuario, $usuarioEnviado) &&
    hash_equals($adminClave, $claveEnviada);

if (!$autenticado) {
    header('WWW-Authenticate: Basic realm="Administrar tasa AVATAR"');
    http_response_code(401);
    die('Acceso administrativo requerido.');
}

session_start();

function escaparTasa($valor)
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crearCsrfTasa()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);

    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar el token de seguridad.');
    }

    return bin2hex($bytes);
}

function consultarTasa($conn, $sql, $parametros)
{
    $consulta = sqlsrv_query($conn, $sql, $parametros);

    if ($consulta === false) {
        throw new RuntimeException('No se pudo consultar la base de datos.');
    }

    return $consulta;
}

function obtenerFilasTasa($conn, $sql, $parametros)
{
    $consulta = consultarTasa($conn, $sql, $parametros);
    $filas = array();

    while (($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) !== null) {
        if ($fila === false) {
            sqlsrv_free_stmt($consulta);
            throw new RuntimeException('Error leyendo datos de la base de datos.');
        }
        $filas[] = $fila;
    }

    sqlsrv_free_stmt($consulta);
    return $filas;
}

function obtenerTasaApi()
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión cURL de PHP no está habilitada.');
    }

    $caFile = 'C:/AppServ/php5/extras/ssl/cacert.pem';

    if (!is_file($caFile) || !is_readable($caFile)) {
        throw new RuntimeException(
            'PHP no encuentra o no puede leer el certificado CA: ' . $caFile
        );
    }

    $curl = curl_init('https://ve.dolarapi.com/v1/dolares/oficial');
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => $caFile,
        CURLOPT_HTTPHEADER => array('Accept: application/json')
    ));

    $respuesta = curl_exec($curl);
    $errorCurl = curl_error($curl);
    $codigoHttp = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($respuesta === false) {
        throw new RuntimeException('Error consultando DolarAPI: ' . $errorCurl);
    }
    if ($codigoHttp < 200 || $codigoHttp >= 300) {
        throw new RuntimeException('DolarAPI respondió con HTTP ' . $codigoHttp . '.');
    }

    $datos = json_decode($respuesta, true);
    if (!is_array($datos) || json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('DolarAPI devolvió una respuesta inválida.');
    }

    if (isset($datos[0]) && is_array($datos[0])) {
        $datos = $datos[0];
    }

    if (isset($datos['promedio']) && is_numeric($datos['promedio'])) {
        $tasa = (float) $datos['promedio'];
    } elseif (isset($datos['venta']) && is_numeric($datos['venta'])) {
        $tasa = (float) $datos['venta'];
    } else {
        throw new RuntimeException('La API no devolvió una tasa numérica.');
    }

    if ($tasa <= 0) {
        throw new RuntimeException('La tasa recibida no es válida.');
    }

    if (!empty($datos['fechaActualizacion'])) {
        $fechaFuente = $datos['fechaActualizacion'];
    } elseif (!empty($datos['fecha'])) {
        $fechaFuente = $datos['fecha'];
    } else {
        throw new RuntimeException('La API no devolvió la fecha de la tasa.');
    }

    try {
        $fechaObjeto = new DateTime(
            $fechaFuente,
            new DateTimeZone('America/Caracas')
        );
    } catch (Exception $e) {
        throw new RuntimeException('La fecha recibida de la API no es válida.');
    }

    $fechaObjeto->setTimezone(new DateTimeZone('America/Caracas'));

    return array(
        'tasa' => $tasa,
        'fecha' => $fechaObjeto->format('Y-m-d'),
        'fecha_sql' => $fechaObjeto->format('Y-m-d') . ' 00:00:00'
    );
}

function filasParaFecha($conn, $codMoneda, $fechaSql)
{
    $sql = "
        SELECT numcambio, valorcambio
        FROM dbo.monedavalorcambio
        WHERE codmoneda = ?
          AND CONVERT(date, fechavigencia) = CONVERT(date, ?)
        ORDER BY numcambio DESC
    ";

    return obtenerFilasTasa($conn, $sql, array($codMoneda, $fechaSql));
}

function guardarConProcedimiento($conn, $procedimiento, $tasa, $fechaSql, $codMoneda)
{
    global $transaccionActiva;

    if (sqlsrv_begin_transaction($conn) === false) {
        throw new RuntimeException('No se pudo iniciar la transacción SQL.');
    }
    $transaccionActiva = true;

    $sql = "
        EXEC dbo." . $procedimiento . "
            @valorNuevo = ?,
            @fechaCambio = ?,
            @codmoneda = ?
    ";

    $actualizacion = sqlsrv_query(
        $conn,
        $sql,
        array($tasa, $fechaSql, $codMoneda)
    );

    if ($actualizacion === false) {
        throw new RuntimeException('AVATAR no pudo guardar la tasa.');
    }

    sqlsrv_free_stmt($actualizacion);

    if (sqlsrv_commit($conn) === false) {
        throw new RuntimeException('No se pudo confirmar la transacción SQL.');
    }

    $transaccionActiva = false;
}

if (!isset($_SESSION['csrf_tasa'])) {
    try {
        $_SESSION['csrf_tasa'] = crearCsrfTasa();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$codMoneda = 1; // dbo.monedas: 1 = Bs.
$error = null;
$mensaje = null;
$api = null;
$registroApi = null;
$historial = array();
$pendienteEdicion = isset($_SESSION['tasa_edicion_pendiente'])
    ? $_SESSION['tasa_edicion_pendiente'] : null;
$transaccionActiva = false;

try {
    require_once __DIR__ . '/conexion.php';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_tasa'], (string) $_POST['csrf'])) {
            throw new RuntimeException('El formulario venció. Recarga la página.');
        }

        $accion = isset($_POST['accion']) ? (string) $_POST['accion'] : '';

        if ($accion === 'confirmar_api') {
            if (!isset($_SESSION['tasa_api_pendiente'])) {
                throw new RuntimeException('No hay una tasa pendiente de confirmar.');
            }

            // Consulta otra vez para no guardar una vista previa que haya cambiado.
            $apiActual = obtenerTasaApi();
            $apiPendiente = $_SESSION['tasa_api_pendiente'];

            if ($apiActual['fecha'] !== $apiPendiente['fecha'] ||
                round($apiActual['tasa'], 6) !== round($apiPendiente['tasa'], 6)) {
                $_SESSION['tasa_api_pendiente'] = $apiActual;
                $api = $apiActual;
                $mensaje = 'La tasa de la API cambió. Revisa la nueva vista previa antes de confirmar.';
            } else {
                if ($apiActual['fecha'] > date('Y-m-d')) {
                    throw new RuntimeException('La API devolvió una fecha futura.');
                }

                $sqlUltima = "
                    SELECT CONVERT(varchar(10), MAX(fechavigencia), 23) AS ultima_fecha
                    FROM dbo.monedavalorcambio
                    WHERE codmoneda = ?
                ";
                $filasUltima = obtenerFilasTasa(
                    $conn,
                    $sqlUltima,
                    array($codMoneda)
                );
                $ultimaFecha = isset($filasUltima[0]['ultima_fecha'])
                    ? trim((string) $filasUltima[0]['ultima_fecha']) : '';

                if ($ultimaFecha !== '' && $apiActual['fecha'] < $ultimaFecha) {
                    throw new RuntimeException(
                        'La fecha de la API es anterior a la última tasa registrada.'
                    );
                }

                $existentes = filasParaFecha(
                    $conn,
                    $codMoneda,
                    $apiActual['fecha_sql']
                );

                if (count($existentes) > 1) {
                    throw new RuntimeException(
                        'Hay varios registros para esa fecha; no se modificó nada.'
                    );
                }

                if (count($existentes) === 1 &&
                    round((float) $existentes[0]['valorcambio'], 6) ===
                    round($apiActual['tasa'], 6)) {
                    $mensaje = 'La tasa ya coincide. No hubo cambios.';
                } else {
                    $procedimiento = count($existentes) === 1
                        ? 'sp_modificar_cambio_moneda'
                        : 'sp_ingresar_cambio_moneda';

                    guardarConProcedimiento(
                        $conn,
                        $procedimiento,
                        $apiActual['tasa'],
                        $apiActual['fecha_sql'],
                        $codMoneda
                    );

                    $mensaje = count($existentes) === 1
                        ? 'La tasa de esa fecha fue corregida.'
                        : 'La tasa fue insertada correctamente.';
                }

                unset($_SESSION['tasa_api_pendiente']);
                $api = $apiActual;
            }
        } elseif ($accion === 'preparar_edicion') {
            $numeroCambio = isset($_POST['numcambio'])
                ? trim((string) $_POST['numcambio']) : '';
            $tasaNueva = isset($_POST['tasa_nueva'])
                ? trim((string) $_POST['tasa_nueva']) : '';

            if (!ctype_digit($numeroCambio)) {
                throw new RuntimeException('El registro seleccionado no es válido.');
            }
            if (!preg_match('/\A\d+(?:\.\d{1,6})?\z/', $tasaNueva) ||
                (float) $tasaNueva <= 0) {
                throw new RuntimeException('Escribe una tasa válida usando punto decimal.');
            }

            $sqlRegistro = "
                SELECT numcambio, valorcambio,
                       CONVERT(varchar(10), fechavigencia, 23) AS fecha
                FROM dbo.monedavalorcambio
                WHERE numcambio = ? AND codmoneda = ?
            ";
            $filasRegistro = obtenerFilasTasa(
                $conn,
                $sqlRegistro,
                array((int) $numeroCambio, $codMoneda)
            );

            if (count($filasRegistro) !== 1) {
                throw new RuntimeException('No se encontró exactamente un registro para editar.');
            }

            $fechaSql = $filasRegistro[0]['fecha'] . ' 00:00:00';
            $filasFecha = filasParaFecha($conn, $codMoneda, $fechaSql);

            if (count($filasFecha) !== 1) {
                throw new RuntimeException(
                    'Hay más de un registro para esa fecha; no se modificó nada.'
                );
            }

            $_SESSION['tasa_edicion_pendiente'] = array(
                'numcambio' => (int) $filasRegistro[0]['numcambio'],
                'fecha' => $filasRegistro[0]['fecha'],
                'anterior' => (float) $filasRegistro[0]['valorcambio'],
                'nueva' => (float) $tasaNueva
            );

            $pendienteEdicion = $_SESSION['tasa_edicion_pendiente'];
        } elseif ($accion === 'confirmar_edicion') {
            if (!isset($_SESSION['tasa_edicion_pendiente'])) {
                throw new RuntimeException('No hay una corrección pendiente de confirmar.');
            }

            $pendienteEdicion = $_SESSION['tasa_edicion_pendiente'];
            $sqlRegistro = "
                SELECT numcambio, valorcambio,
                       CONVERT(varchar(10), fechavigencia, 23) AS fecha
                FROM dbo.monedavalorcambio
                WHERE numcambio = ? AND codmoneda = ?
            ";
            $filasRegistro = obtenerFilasTasa(
                $conn,
                $sqlRegistro,
                array($pendienteEdicion['numcambio'], $codMoneda)
            );

            if (count($filasRegistro) !== 1 ||
                $filasRegistro[0]['fecha'] !== $pendienteEdicion['fecha'] ||
                round((float) $filasRegistro[0]['valorcambio'], 6) !==
                round($pendienteEdicion['anterior'], 6)) {
                throw new RuntimeException(
                    'El registro cambió desde la vista previa. Vuelve a revisar.'
                );
            }

            $filasFecha = filasParaFecha(
                $conn,
                $codMoneda,
                $pendienteEdicion['fecha'] . ' 00:00:00'
            );

            if (count($filasFecha) !== 1) {
                throw new RuntimeException(
                    'Hay más de un registro para esa fecha; no se modificó nada.'
                );
            }

            guardarConProcedimiento(
                $conn,
                'sp_modificar_cambio_moneda',
                $pendienteEdicion['nueva'],
                $pendienteEdicion['fecha'] . ' 00:00:00',
                $codMoneda
            );

            unset($_SESSION['tasa_edicion_pendiente']);
            $pendienteEdicion = null;
            $mensaje = 'La tasa histórica fue corregida.';
        } elseif ($accion === 'cancelar_edicion') {
            unset($_SESSION['tasa_edicion_pendiente']);
            $pendienteEdicion = null;
            $mensaje = 'Corrección cancelada; no se modificó la base de datos.';
        } else {
            throw new RuntimeException('Acción no válida.');
        }
    }

    if ($api === null) {
        $api = obtenerTasaApi();
    }
    $_SESSION['tasa_api_pendiente'] = $api;

    $filasApi = filasParaFecha($conn, $codMoneda, $api['fecha_sql']);
    if (count($filasApi) > 1) {
        throw new RuntimeException(
            'Hay varios registros para la fecha de la API; no se puede actualizar automáticamente.'
        );
    }
    if (count($filasApi) === 1) {
        $registroApi = $filasApi[0];
    }

    $sqlHistorial = "
        SELECT TOP (20)
            numcambio,
            CONVERT(varchar(10), fechavigencia, 23) AS fecha,
            valorcambio
        FROM dbo.monedavalorcambio
        WHERE codmoneda = ?
        ORDER BY fechavigencia DESC, numcambio DESC
    ";
    $historial = obtenerFilasTasa($conn, $sqlHistorial, array($codMoneda));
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
        : 'Ocurrió un error. Revisa el log del servidor.';
}

if (isset($conn)) {
    sqlsrv_close($conn);
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrar tasa BCV</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <main class="container pb-5">
        <h1 class="h2 mb-4">Revisar y administrar tasa BCV</h1>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?= escaparTasa($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($mensaje): ?>
            <div class="alert alert-info" role="status">
                <?= escaparTasa($mensaje) ?>
            </div>
        <?php endif; ?>

        <?php if ($api): ?>
            <section class="card mb-4">
                <div class="card-body">
                    <h2 class="h5">Vista previa de la API oficial</h2>
                    <p class="mb-1">Fecha: <strong><?= escaparTasa($api['fecha']) ?></strong></p>
                    <p class="mb-3">Tasa nueva: <strong><?= escaparTasa(number_format($api['tasa'], 6, '.', '')) ?> Bs.</strong></p>

                    <?php if ($registroApi): ?>
                        <p>Tasa actualmente guardada para esa fecha:
                            <strong><?= escaparTasa(number_format((float) $registroApi['valorcambio'], 6, '.', '')) ?> Bs.</strong>
                        </p>
                    <?php else: ?>
                        <p>No hay registro guardado para esta fecha; al confirmar se insertará uno.</p>
                    <?php endif; ?>

                    <?php if (!$pendienteEdicion &&
                        (!$registroApi ||
                         round((float) $registroApi['valorcambio'], 6) !== round($api['tasa'], 6))): ?>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= escaparTasa($_SESSION['csrf_tasa']) ?>">
                            <input type="hidden" name="accion" value="confirmar_api">
                            <button type="submit" class="btn btn-primary">
                                Confirmar y guardar tasa de la API
                            </button>
                        </form>
                    <?php elseif ($registroApi &&
                        round((float) $registroApi['valorcambio'], 6) === round($api['tasa'], 6)): ?>
                        <div class="alert alert-success mb-0">
                            La tasa de esta fecha ya coincide con la API. No hace falta guardarla.
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendienteEdicion): ?>
            <section class="card border-warning mb-4">
                <div class="card-body">
                    <h2 class="h5">Confirmar corrección histórica</h2>
                    <p>Fecha: <strong><?= escaparTasa($pendienteEdicion['fecha']) ?></strong></p>
                    <p>Valor actual: <strong><?= escaparTasa(number_format($pendienteEdicion['anterior'], 6, '.', '')) ?></strong></p>
                    <p>Valor nuevo: <strong><?= escaparTasa(number_format($pendienteEdicion['nueva'], 6, '.', '')) ?></strong></p>

                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= escaparTasa($_SESSION['csrf_tasa']) ?>">
                        <input type="hidden" name="accion" value="confirmar_edicion">
                        <button type="submit" class="btn btn-warning">Confirmar corrección</button>
                    </form>

                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= escaparTasa($_SESSION['csrf_tasa']) ?>">
                        <input type="hidden" name="accion" value="cancelar_edicion">
                        <button type="submit" class="btn btn-secondary">Cancelar</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <h2 class="h5">Historial de tasas</h2>

        <?php if (!$historial): ?>
            <p>No se encontraron tasas registradas.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped align-middle">
                    <thead>
                        <tr>
                            <th>Nro. cambio</th>
                            <th>Fecha</th>
                            <th>Tasa registrada</th>
                            <th>Corregir tasa</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historial as $fila): ?>
                            <tr>
                                <td><?= escaparTasa($fila['numcambio']) ?></td>
                                <td><?= escaparTasa($fila['fecha']) ?></td>
                                <td><?= escaparTasa(number_format((float) $fila['valorcambio'], 6, '.', '')) ?> Bs.</td>
                                <td>
                                    <?php if (!$pendienteEdicion): ?>
                                        <form method="post" class="d-flex gap-2">
                                            <input type="hidden" name="csrf" value="<?= escaparTasa($_SESSION['csrf_tasa']) ?>">
                                            <input type="hidden" name="accion" value="preparar_edicion">
                                            <input type="hidden" name="numcambio" value="<?= escaparTasa($fila['numcambio']) ?>">
                                            <input type="number" name="tasa_nueva"
                                                   class="form-control form-control-sm"
                                                   min="0.000001" step="0.000001"
                                                   value="<?= escaparTasa(number_format((float) $fila['valorcambio'], 6, '.', '')) ?>"
                                                   required>
                                            <button type="submit" class="btn btn-sm btn-outline-primary">
                                                Revisar
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">Confirma o cancela la corrección pendiente.</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>