<?php
/* Compatible con PHP 5.6. Pone en cero una factura y su recibo asociado. */

$remoto = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
if (!in_array($remoto, array('127.0.0.1', '::1'), true)) {
    http_response_code(403);
    die('Esta página solo se puede usar desde el mismo servidor.');
}

session_start();

function escaparAnulacion($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('d/m/Y H:i:s');
    }

    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crearTokenAnulacion()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);

    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }

    return bin2hex($bytes);
}

function consultarAnulacion($conexion, $sql, $parametros, $mensajeError)
{
    $consulta = sqlsrv_query($conexion, $sql, $parametros);

    if ($consulta === false) {
        error_log($mensajeError . ': ' . print_r(sqlsrv_errors(), true));
        throw new RuntimeException($mensajeError);
    }

    return $consulta;
}

function obtenerFilasAnulacion($conexion, $sql, $parametros, $mensajeError)
{
    $consulta = consultarAnulacion(
        $conexion,
        $sql,
        $parametros,
        $mensajeError
    );

    $filas = array();

    while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
        $filas[] = $fila;
    }

    sqlsrv_free_stmt($consulta);
    return $filas;
}

function validarTokenAnulacion()
{
    if (!isset($_POST['csrf']) ||
        !isset($_SESSION['csrf_anulacion_factura']) ||
        !hash_equals(
            $_SESSION['csrf_anulacion_factura'],
            (string)$_POST['csrf']
        )) {
        throw new RuntimeException(
            'El formulario venció o no es válido. Recarga la página.'
        );
    }
}

function expresionNombreClienteAnulacion()
{
    return "
        COALESCE(
            NULLIF(LTRIM(RTRIM(c.razonsocial)), ''),
            NULLIF(LTRIM(RTRIM(
                ISNULL(c.Nombre1, '') + ' ' +
                ISNULL(c.Nombre2, '') + ' ' +
                ISNULL(c.Apellido1, '') + ' ' +
                ISNULL(c.Apellido2, '')
            )), ''),
            'Sin nombre'
        )
    ";
}

/*
 * Valida la asociación factura-recibo y obtiene los datos del cliente.
 * También comprueba que la factura y el recibo correspondan al mismo cliente.
 */
function obtenerFacturaRecibo($conexion, $numeroNota, $numeroRecibo)
{
    $sql = "
        SELECT TOP (2)
               nc.notnro,
               nc.Num_Cliente,
               c.Numero_Contrato,
               " . expresionNombreClienteAnulacion() . " AS Cliente,
               nc.nrocontrol,
               nc.nrocontrolimp,
               nc.nottotmonto,
               nc.notsaldo,
               r.Numero_Recibo,
               r.Num_Cliente AS Num_Cliente_Recibo,
               r.Fecha_Ingreso,
               r.Monto_Recibo
        FROM dbo.notascobro AS nc WITH (UPDLOCK, HOLDLOCK)
        INNER JOIN dbo.recibos AS r WITH (UPDLOCK, HOLDLOCK)
            ON r.Numero_Recibo = ?
        LEFT JOIN dbo.clientes AS c
            ON c.Num_Cliente = nc.Num_Cliente
        WHERE LTRIM(RTRIM(
                  CAST(nc.notnro AS NVARCHAR(100))
              )) = ?
          AND r.Num_Cliente = nc.Num_Cliente
          AND EXISTS (
              SELECT 1
              FROM dbo.notasrecibos AS nr WITH (UPDLOCK, HOLDLOCK)
              WHERE nr.Numero_Recibo = r.Numero_Recibo
                AND nr.Numero_Documento = nc.notnro
          )
    ";

    $filas = obtenerFilasAnulacion(
        $conexion,
        $sql,
        array($numeroRecibo, $numeroNota),
        'No se pudo validar la factura y el recibo'
    );

    if (count($filas) !== 1) {
        throw new RuntimeException(
            'La factura no existe, el recibo no existe o no pertenecen '
            . 'al mismo cliente.'
        );
    }

    return $filas[0];
}

/*
 * La guía pone en cero el recibo completo. Solo se permite si ese recibo
 * está vinculado a una sola factura en notasrecibos.
 */
function validarReciboExclusivo($conexion, $numeroRecibo, $numeroNota)
{
    $sql = "
        SELECT COUNT(DISTINCT Numero_Documento) AS CantidadDocumentos,
               MAX(CASE
                   WHEN LTRIM(RTRIM(
                       CAST(Numero_Documento AS NVARCHAR(100))
                   )) = ? THEN 1
                   ELSE 0
               END) AS CoincideFactura
        FROM dbo.notasrecibos WITH (UPDLOCK, HOLDLOCK)
        WHERE Numero_Recibo = ?
    ";

    $filas = obtenerFilasAnulacion(
        $conexion,
        $sql,
        array($numeroNota, $numeroRecibo),
        'No se pudo verificar si el recibo pertenece a una sola factura'
    );

    if (count($filas) !== 1 ||
        (int)$filas[0]['CantidadDocumentos'] !== 1 ||
        (int)$filas[0]['CoincideFactura'] !== 1) {
        throw new RuntimeException(
            'Operación bloqueada: el recibo está asociado a más de una '
            . 'factura o no coincide con la factura seleccionada.'
        );
    }
}

function obtenerResumenTabla(
    $conexion,
    $tabla,
    $columna,
    $filtro,
    $parametros
) {
    $sql = "
        SELECT COUNT(*) AS Cantidad,
               ISNULL(
                   SUM(CAST(ISNULL(" . $columna . ", 0) AS DECIMAL(18, 2))),
                   0
               ) AS Total
        FROM " . $tabla . "
        WHERE " . $filtro;

    $filas = obtenerFilasAnulacion(
        $conexion,
        $sql,
        $parametros,
        'No se pudo preparar la vista previa de los cambios'
    );

    return $filas[0];
}

function actualizarAnulacion(
    $conexion,
    $sql,
    $parametros,
    $mensajeError
) {
    $consulta = consultarAnulacion(
        $conexion,
        $sql,
        $parametros,
        $mensajeError
    );

    $filasAfectadas = sqlsrv_rows_affected($consulta);
    sqlsrv_free_stmt($consulta);

    if ($filasAfectadas === false) {
        throw new RuntimeException($mensajeError);
    }

    return $filasAfectadas;
}

function contarValoresNoCero($conexion, $sql, $parametros)
{
    $filas = obtenerFilasAnulacion(
        $conexion,
        $sql,
        $parametros,
        'No se pudieron verificar los valores después de la actualización'
    );

    return isset($filas[0]['Cantidad'])
        ? (int)$filas[0]['Cantidad']
        : 0;
}

$error = null;
$mensaje = null;
$coincidencias = array();
$factura = null;
$resumen = array();
$fase = 'buscar';
$transaccionActiva = false;
$modoBusqueda = isset($_GET['modo']) ? (string)$_GET['modo'] : 'control';
$terminoBusqueda = isset($_GET['termino'])
    ? trim((string)$_GET['termino'])
    : '';

if (!isset($_SESSION['csrf_anulacion_factura'])) {
    try {
        $_SESSION['csrf_anulacion_factura'] = crearTokenAnulacion();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$accion = isset($_POST['accion']) ? (string)$_POST['accion'] : '';

try {
    require_once __DIR__ . '/conexion.php';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        validarTokenAnulacion();

        $numeroNota = isset($_POST['notnro'])
            ? trim((string)$_POST['notnro'])
            : '';

        $numeroRecibo = isset($_POST['numero_recibo'])
            ? trim((string)$_POST['numero_recibo'])
            : '';

        if ($numeroNota === '' || strlen($numeroNota) > 100 ||
            $numeroRecibo === '' || strlen($numeroRecibo) > 100) {
            throw new RuntimeException(
                'La factura o el recibo seleccionado no es válido.'
            );
        }

        $factura = obtenerFacturaRecibo(
            $conn,
            $numeroNota,
            $numeroRecibo
        );

        validarReciboExclusivo($conn, $numeroRecibo, $numeroNota);

        if ($accion === 'previsualizar') {
            $fase = 'previsualizar';

            $resumen = array(
                array(
                    'tabla' => 'notascobro',
                    'descripcion' => 'Total y saldo de la factura',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.notascobro',
                        'nottotmonto',
                        'notnro = ?',
                        array($numeroNota)
                    )
                ),
                array(
                    'tabla' => 'detnotascobro',
                    'descripcion' => 'Detalles de la factura',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.detnotascobro',
                        'subtotal',
                        'notnro = ?',
                        array($numeroNota)
                    )
                ),
                array(
                    'tabla' => 'impuestonotcobro',
                    'descripcion' => 'Impuestos de la factura',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.impuestonotcobro',
                        'montoimpuesto',
                        'notnro = ?',
                        array($numeroNota)
                    )
                ),
                array(
                    'tabla' => 'notasrecibos',
                    'descripcion' => 'Aplicación de la factura al recibo',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.notasrecibos',
                        'Monto_Aplicado',
                        'Numero_Recibo = ? AND Numero_Documento = ?',
                        array($numeroRecibo, $numeroNota)
                    )
                ),
                array(
                    'tabla' => 'detrecibos',
                    'descripcion' => 'Detalles del recibo completo',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.detrecibos',
                        'Monto_Parcial',
                        'Numero_Recibo = ?',
                        array($numeroRecibo)
                    )
                ),
                array(
                    'tabla' => 'recibos',
                    'descripcion' => 'Total del recibo',
                    'datos' => obtenerResumenTabla(
                        $conn,
                        'dbo.recibos',
                        'Monto_Recibo',
                        'Numero_Recibo = ?',
                        array($numeroRecibo)
                    )
                )
            );
        } elseif ($accion === 'ejecutar') {
            if (sqlsrv_begin_transaction($conn) === false) {
                throw new RuntimeException(
                    'No se pudo iniciar la transacción.'
                );
            }
            $transaccionActiva = true;

            // Volver a validar dentro de la transacción antes de modificar.
            $factura = obtenerFacturaRecibo(
                $conn,
                $numeroNota,
                $numeroRecibo
            );
            validarReciboExclusivo($conn, $numeroRecibo, $numeroNota);

            $afectadasFactura = actualizarAnulacion(
                $conn,
                'UPDATE dbo.notascobro
                 SET nottotmonto = 0, notsaldo = 0
                 WHERE notnro = ?',
                array($numeroNota),
                'No se pudo poner en cero la factura'
            );

            if ($afectadasFactura !== 1) {
                throw new RuntimeException(
                    'No se modificó exactamente una factura. '
                    . 'Se cancelaron los cambios.'
                );
            }

            actualizarAnulacion(
                $conn,
                'UPDATE dbo.detnotascobro
                 SET subtotal = 0
                 WHERE notnro = ?',
                array($numeroNota),
                'No se pudieron poner en cero los detalles de la factura'
            );

            actualizarAnulacion(
                $conn,
                'UPDATE dbo.impuestonotcobro
                 SET montoimpuesto = 0
                 WHERE notnro = ?',
                array($numeroNota),
                'No se pudieron poner en cero los impuestos de la factura'
            );

            $afectadasAplicacion = actualizarAnulacion(
                $conn,
                'UPDATE dbo.notasrecibos
                 SET Monto_Aplicado = 0
                 WHERE Numero_Recibo = ?
                   AND Numero_Documento = ?',
                array($numeroRecibo, $numeroNota),
                'No se pudo poner en cero la aplicación del recibo'
            );

            if ($afectadasAplicacion < 1) {
                throw new RuntimeException(
                    'No se encontró la aplicación de esa factura en el '
                    . 'recibo. Se cancelaron los cambios.'
                );
            }

            actualizarAnulacion(
                $conn,
                'UPDATE dbo.detrecibos
                 SET Monto_Parcial = 0
                 WHERE Numero_Recibo = ?',
                array($numeroRecibo),
                'No se pudieron poner en cero los detalles del recibo'
            );

            $afectadasRecibo = actualizarAnulacion(
                $conn,
                'UPDATE dbo.recibos
                 SET Monto_Recibo = 0
                 WHERE Numero_Recibo = ?',
                array($numeroRecibo),
                'No se pudo poner en cero el recibo'
            );

            if ($afectadasRecibo !== 1) {
                throw new RuntimeException(
                    'No se modificó exactamente un recibo. '
                    . 'Se cancelaron los cambios.'
                );
            }

            $verificaciones = array(
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.notascobro
                     WHERE notnro = ?
                       AND (ISNULL(nottotmonto, 0) <> 0
                            OR ISNULL(notsaldo, 0) <> 0)',
                    array($numeroNota)
                ),
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.detnotascobro
                     WHERE notnro = ?
                       AND ISNULL(subtotal, 0) <> 0',
                    array($numeroNota)
                ),
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.impuestonotcobro
                     WHERE notnro = ?
                       AND ISNULL(montoimpuesto, 0) <> 0',
                    array($numeroNota)
                ),
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.notasrecibos
                     WHERE Numero_Recibo = ?
                       AND Numero_Documento = ?
                       AND ISNULL(Monto_Aplicado, 0) <> 0',
                    array($numeroRecibo, $numeroNota)
                ),
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.detrecibos
                     WHERE Numero_Recibo = ?
                       AND ISNULL(Monto_Parcial, 0) <> 0',
                    array($numeroRecibo)
                ),
                array(
                    'SELECT COUNT(*) AS Cantidad
                     FROM dbo.recibos
                     WHERE Numero_Recibo = ?
                       AND ISNULL(Monto_Recibo, 0) <> 0',
                    array($numeroRecibo)
                )
            );

            foreach ($verificaciones as $verificacion) {
                if (contarValoresNoCero(
                    $conn,
                    $verificacion[0],
                    $verificacion[1]
                ) !== 0) {
                    throw new RuntimeException(
                        'La verificación encontró valores distintos de cero. '
                        . 'Se cancelaron los cambios.'
                    );
                }
            }

            if (sqlsrv_commit($conn) === false) {
                throw new RuntimeException(
                    'No se pudo confirmar la transacción.'
                );
            }

            $transaccionActiva = false;
            $fase = 'completado';
            $mensaje = 'La factura y su recibo quedaron en cero.';
            $factura = null;
        } else {
            throw new RuntimeException('La acción solicitada no es válida.');
        }
    } elseif (isset($_GET['buscar'])) {
        if (!in_array($modoBusqueda, array('control', 'recibo'), true)) {
            throw new RuntimeException('Selecciona un tipo de búsqueda válido.');
        }

        if ($terminoBusqueda === '' || strlen($terminoBusqueda) > 100) {
            throw new RuntimeException(
                'Escribe un control o número de recibo válido.'
            );
        }

        if ($modoBusqueda === 'control') {
            $sqlBusqueda = "
                SELECT DISTINCT TOP (100)
                       nc.notnro,
                       nc.Num_Cliente,
                       c.Numero_Contrato,
                       " . expresionNombreClienteAnulacion() . " AS Cliente,
                       nc.nrocontrol,
                       nc.nrocontrolimp,
                       r.Numero_Recibo,
                       r.Fecha_Ingreso,
                       r.Monto_Recibo
                FROM dbo.notascobro AS nc
                INNER JOIN dbo.notasrecibos AS nr
                    ON nr.Numero_Documento = nc.notnro
                INNER JOIN dbo.recibos AS r
                    ON r.Numero_Recibo = nr.Numero_Recibo
                   AND r.Num_Cliente = nc.Num_Cliente
                LEFT JOIN dbo.clientes AS c
                    ON c.Num_Cliente = nc.Num_Cliente
                WHERE (
                    CAST(nc.nrocontrol AS NVARCHAR(255)) LIKE ?
                    OR CAST(nc.nrocontrolimp AS NVARCHAR(255)) LIKE ?
                )
                ORDER BY nc.notnro DESC
            ";

            $parametrosBusqueda = array(
                '%' . $terminoBusqueda . '%',
                '%' . $terminoBusqueda . '%'
            );
        } else {
            $sqlBusqueda = "
                SELECT DISTINCT TOP (100)
                       nc.notnro,
                       nc.Num_Cliente,
                       c.Numero_Contrato,
                       " . expresionNombreClienteAnulacion() . " AS Cliente,
                       nc.nrocontrol,
                       nc.nrocontrolimp,
                       r.Numero_Recibo,
                       r.Fecha_Ingreso,
                       r.Monto_Recibo
                FROM dbo.recibos AS r
                INNER JOIN dbo.notasrecibos AS nr
                    ON nr.Numero_Recibo = r.Numero_Recibo
                INNER JOIN dbo.notascobro AS nc
                    ON nc.notnro = nr.Numero_Documento
                   AND nc.Num_Cliente = r.Num_Cliente
                LEFT JOIN dbo.clientes AS c
                    ON c.Num_Cliente = nc.Num_Cliente
                WHERE LTRIM(RTRIM(
                          CAST(r.Numero_Recibo AS NVARCHAR(100))
                      )) = ?
                ORDER BY nc.notnro DESC
            ";

            $parametrosBusqueda = array($terminoBusqueda);
        }

        $coincidencias = obtenerFilasAnulacion(
            $conn,
            $sqlBusqueda,
            $parametrosBusqueda,
            'Ocurrió un error al buscar facturas y recibos'
        );

        if (!$coincidencias) {
            $error = 'No se encontraron facturas asociadas con ese dato.';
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

    $error = $e->getMessage();
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Poner factura y recibo en cero</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
</head>
<body>
<?php require_once __DIR__ . '/menu.php'; ?>

<main class="container py-4">
    <h1 class="h3 mb-3">Poner factura y recibo en cero</h1>

    <div class="alert alert-warning">
        Esta operación pone en cero los montos de la factura y su recibo
        asociado. No elimina registros. Solo se permite si el recibo está
        asociado a una sola factura.
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert">
            <?= escaparAnulacion($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($mensaje !== null): ?>
        <div class="alert alert-success" role="status">
            <?= escaparAnulacion($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="card mb-4">
        <div class="card-body">
            <h2 class="h5">Buscar factura y recibo</h2>

            <form method="get"
                  action="anular_factura_recibo.php"
                  class="row g-3 align-items-end">
                <div class="col-12 col-md-4">
                    <label for="modo" class="form-label">Buscar por</label>
                    <select class="form-select" id="modo" name="modo" required>
                        <option value="control"
                            <?= $modoBusqueda === 'control' ? 'selected' : '' ?>>
                            Número de control o serie
                        </option>
                        <option value="recibo"
                            <?= $modoBusqueda === 'recibo' ? 'selected' : '' ?>>
                            Número de recibo
                        </option>
                    </select>
                </div>

                <div class="col-12 col-md-5">
                    <label for="termino" class="form-label">
                        Control, serie o recibo
                    </label>
                    <input type="text"
                           class="form-control"
                           id="termino"
                           name="termino"
                           maxlength="100"
                           value="<?= escaparAnulacion($terminoBusqueda) ?>"
                           required>
                </div>

                <div class="col-auto">
                    <button type="submit"
                            name="buscar"
                            value="1"
                            class="btn btn-primary">
                        Buscar
                    </button>
                </div>
            </form>

            <?php if ($coincidencias): ?>
                <hr>
                <h2 class="h5">Selecciona la factura y el recibo exactos</h2>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead>
                        <tr>
                            <th>Factura (notnro)</th>
                            <th>Control</th>
                            <th>Control impreso</th>
                            <th>N.º cliente</th>
                            <th>Cliente</th>
                            <th>N.º contrato</th>
                            <th>N.º recibo</th>
                            <th>Fecha de ingreso</th>
                            <th>Monto del recibo</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($coincidencias as $fila): ?>
                            <tr>
                                <td><?= escaparAnulacion($fila['notnro']) ?></td>
                                <td><?= escaparAnulacion($fila['nrocontrol']) ?></td>
                                <td><?= escaparAnulacion($fila['nrocontrolimp']) ?></td>
                                <td><?= escaparAnulacion($fila['Num_Cliente']) ?></td>
                                <td><?= escaparAnulacion($fila['Cliente']) ?></td>
                                <td><?= escaparAnulacion($fila['Numero_Contrato']) ?></td>
                                <td><?= escaparAnulacion($fila['Numero_Recibo']) ?></td>
                                <td><?= escaparAnulacion($fila['Fecha_Ingreso']) ?></td>
                                <td><?= escaparAnulacion($fila['Monto_Recibo']) ?></td>
                                <td>
                                    <form method="post"
                                          action="anular_factura_recibo.php"
                                          class="m-0">
                                        <input type="hidden"
                                               name="csrf"
                                               value="<?= escaparAnulacion(
                                                   $_SESSION['csrf_anulacion_factura']
                                               ) ?>">
                                        <input type="hidden"
                                               name="accion"
                                               value="previsualizar">
                                        <input type="hidden"
                                               name="notnro"
                                               value="<?= escaparAnulacion($fila['notnro']) ?>">
                                        <input type="hidden"
                                               name="numero_recibo"
                                               value="<?= escaparAnulacion(
                                                   $fila['Numero_Recibo']
                                               ) ?>">
                                        <button type="submit"
                                                class="btn btn-sm btn-outline-primary">
                                            Revisar
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($fase === 'previsualizar' && $factura): ?>
                <hr>
                <h2 class="h5">Vista previa: revisa antes de confirmar</h2>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <tbody>
                        <tr>
                            <th>Factura (notnro)</th>
                            <td><?= escaparAnulacion($factura['notnro']) ?></td>
                            <th>Control</th>
                            <td><?= escaparAnulacion($factura['nrocontrol']) ?></td>
                        </tr>
                        <tr>
                            <th>N.º cliente</th>
                            <td><?= escaparAnulacion($factura['Num_Cliente']) ?></td>
                            <th>Cliente</th>
                            <td><?= escaparAnulacion($factura['Cliente']) ?></td>
                        </tr>
                        <tr>
                            <th>N.º contrato</th>
                            <td><?= escaparAnulacion($factura['Numero_Contrato']) ?></td>
                            <th>N.º recibo</th>
                            <td><?= escaparAnulacion($factura['Numero_Recibo']) ?></td>
                        </tr>
                        <tr>
                            <th>Fecha de ingreso</th>
                            <td><?= escaparAnulacion($factura['Fecha_Ingreso']) ?></td>
                            <th>Monto del recibo</th>
                            <td><?= escaparAnulacion($factura['Monto_Recibo']) ?></td>
                        </tr>
                        </tbody>
                    </table>
                </div>

                <div class="alert alert-danger">
                    Se pondrán en cero todos los detalles del recibo. Confirma
                    que el cliente, el contrato, la factura y el recibo sean
                    los correctos.
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <thead>
                        <tr>
                            <th>Tabla</th>
                            <th>Registros</th>
                            <th>Total actual de la columna</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($resumen as $item): ?>
                            <tr>
                                <td>
                                    <code><?= escaparAnulacion($item['tabla']) ?></code>
                                    — <?= escaparAnulacion($item['descripcion']) ?>
                                </td>
                                <td><?= escaparAnulacion($item['datos']['Cantidad']) ?></td>
                                <td><?= escaparAnulacion($item['datos']['Total']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <form method="post"
                      action="anular_factura_recibo.php"
                      onsubmit="return confirm('¿Confirmas poner en cero esta factura y todo el recibo asociado?');">
                    <input type="hidden"
                           name="csrf"
                           value="<?= escaparAnulacion(
                               $_SESSION['csrf_anulacion_factura']
                           ) ?>">
                    <input type="hidden" name="accion" value="ejecutar">
                    <input type="hidden"
                           name="notnro"
                           value="<?= escaparAnulacion($factura['notnro']) ?>">
                    <input type="hidden"
                           name="numero_recibo"
                           value="<?= escaparAnulacion(
                               $factura['Numero_Recibo']
                           ) ?>">
                    <button type="submit" class="btn btn-danger">
                        Confirmar y poner en cero
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>