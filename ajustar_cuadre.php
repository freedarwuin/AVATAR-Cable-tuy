<?php
/* Compatible con PHP 5.6.30. Corrige solo Monto_Aplicado. */

$remoto = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
if (!in_array($remoto, array('127.0.0.1', '::1'), true)) {
    http_response_code(403);
    die('Esta página solo se puede usar desde el mismo servidor.');
}

session_start();

$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

function escaparAjuste($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('d/m/Y H:i:s');
    }

    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatoMontoAjuste($valor)
{
    return number_format((float)$valor, 2, ',', '.');
}

function crearTokenCsrfAjuste()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);

    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }

    return bin2hex($bytes);
}

function consultarAjuste($conexion, $sql, $parametros, $mensajeError)
{
    $consulta = sqlsrv_query($conexion, $sql, $parametros);

    if ($consulta === false) {
        error_log($mensajeError . ': ' . print_r(sqlsrv_errors(), true));
        throw new RuntimeException($mensajeError);
    }

    return $consulta;
}

function anioFechaAjuste($fecha)
{
    if ($fecha instanceof DateTimeInterface) {
        return (int)$fecha->format('Y');
    }

    $marcaTiempo = strtotime((string)$fecha);
    return $marcaTiempo === false ? 0 : (int)date('Y', $marcaTiempo);
}

function consultarAplicacionesMesAjuste(
    $conexion,
    $numCliente,
    $numeroRecibo,
    $anio
) {
    $sql = "
        SELECT meses.Mes,
               SUM(ISNULL(nr.Monto_Aplicado, 0)) AS Monto_Aplicado,
               COUNT(DISTINCT nr.Numero_Documento) AS Documentos
        FROM dbo.notasrecibos AS nr
        INNER JOIN (
            SELECT DISTINCT
                   dn.notnro,
                   MONTH(nm.notfching) AS Mes
            FROM dbo.detnotascobro AS dn
            INNER JOIN dbo.notasmensuales AS nm
                ON nm.notnromensual = dn.notnromensual
            WHERE nm.Num_Cliente = ?
              AND YEAR(nm.notfching) = ?
              AND MONTH(nm.notfching) IN (11, 12)
        ) AS meses
            ON meses.notnro = nr.Numero_Documento
        WHERE nr.Numero_Recibo = ?
        GROUP BY meses.Mes
    ";

    $consulta = consultarAjuste(
        $conexion,
        $sql,
        array($numCliente, $anio, $numeroRecibo),
        'Ocurrió un error al consultar las aplicaciones del recibo'
    );

    $aplicaciones = array(
        11 => array('monto' => 0, 'documentos' => 0),
        12 => array('monto' => 0, 'documentos' => 0)
    );

    while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
        $mes = (int)$fila['Mes'];

        if (isset($aplicaciones[$mes])) {
            $aplicaciones[$mes] = array(
                'monto' => (float)$fila['Monto_Aplicado'],
                'documentos' => (int)$fila['Documentos']
            );
        }
    }

    sqlsrv_free_stmt($consulta);
    return $aplicaciones;
}

$error = null;
$mensaje = null;
$recibos = array();
$recibo = null;
$aplicacionesMes = array(
    11 => array('monto' => 0, 'documentos' => 0),
    12 => array('monto' => 0, 'documentos' => 0)
);

$numCliente = isset($_POST['num_cliente'])
    ? trim((string)$_POST['num_cliente'])
    : (isset($_GET['num_cliente']) ? trim((string)$_GET['num_cliente']) : '');

$fechaIngreso = isset($_POST['fecha_ingreso'])
    ? trim((string)$_POST['fecha_ingreso'])
    : (isset($_GET['fecha_ingreso']) ? trim((string)$_GET['fecha_ingreso']) : '');

$numeroRecibo = isset($_POST['numero_recibo'])
    ? trim((string)$_POST['numero_recibo'])
    : '';

$mesFacturar = isset($_POST['mes_facturar'])
    ? trim((string)$_POST['mes_facturar'])
    : '';

$buscar = isset($_GET['buscar']);
$seleccionar = isset($_POST['seleccionar']);
$guardar = isset($_POST['guardar']);
$accionFormulario = $seleccionar || $guardar;
$transaccionActiva = false;

if (!isset($_SESSION['csrf_ajuste_cuadre'])) {
    try {
        $_SESSION['csrf_ajuste_cuadre'] = crearTokenCsrfAjuste();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

try {
    if ($buscar || $accionFormulario) {
        if ($numCliente === '' || strlen($numCliente) > 100) {
            throw new RuntimeException('Indica un número de cliente válido.');
        }

        if ($buscar && $fechaIngreso !== '' &&
            !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $fechaIngreso)) {
            throw new RuntimeException('Indica una fecha válida.');
        }

        if ($accionFormulario &&
            (!isset($_POST['csrf']) ||
             !hash_equals(
                 $_SESSION['csrf_ajuste_cuadre'],
                 (string)$_POST['csrf']
             ))) {
            throw new RuntimeException(
                'El formulario venció o no es válido. Recarga la página.'
            );
        }

        require_once __DIR__ . '/conexion.php';

        if ($buscar) {
            $sqlRecibos = "
                SELECT TOP (100)
                       r.Numero_Recibo,
                       r.Num_Cliente,
                       LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                       LTRIM(RTRIM(c.rifced)) AS rifced,
                       r.Fecha_Ingreso,
                       LTRIM(RTRIM(r.nrocontrol)) AS nrocontrol,
                       ISNULL(r.Monto_Recibo, 0) AS Monto_Registro,
                       ISNULL(moneda.MontoUSD, 0) AS MontoUSD
                FROM dbo.recibos AS r
                LEFT JOIN dbo.clientes AS c
                    ON c.Num_Cliente = r.Num_Cliente
                LEFT JOIN (
                    SELECT Numero_Recibo,
                           SUM(ISNULL(Monto_MExtranjera, 0)) AS MontoUSD
                    FROM dbo.detrecibos
                    GROUP BY Numero_Recibo
                ) AS moneda
                    ON moneda.Numero_Recibo = r.Numero_Recibo
                WHERE LTRIM(RTRIM(CAST(r.Num_Cliente AS NVARCHAR(100)))) = ?
                  AND r.estadorecibo = 'V'
            ";

            $parametros = array($numCliente);

            // La fecha es opcional: si está vacía, no se filtra.
            if ($fechaIngreso !== '') {
                $sqlRecibos .= "
                  AND r.Fecha_Ingreso >= CAST(? AS date)
                  AND r.Fecha_Ingreso < DATEADD(day, 1, CAST(? AS date))
                ";
                $parametros[] = $fechaIngreso;
                $parametros[] = $fechaIngreso;
            }

            $sqlRecibos .= '
                ORDER BY r.Fecha_Ingreso DESC, r.Numero_Recibo DESC
            ';

            $consulta = consultarAjuste(
                $conn,
                $sqlRecibos,
                $parametros,
                'Ocurrió un error al consultar los recibos del cliente'
            );

            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $recibos[] = $fila;
            }

            sqlsrv_free_stmt($consulta);

            if (!$recibos) {
                $error = 'No se encontraron recibos vigentes para ese cliente';
                if ($fechaIngreso !== '') {
                    $error .= ' en la fecha indicada';
                }
                $error .= '.';
            }
        } elseif ($seleccionar) {
            if ($numeroRecibo === '' || strlen($numeroRecibo) > 100) {
                throw new RuntimeException('Selecciona un recibo válido.');
            }

            $sqlRecibo = "
                SELECT TOP (2)
                       r.Numero_Recibo,
                       r.Num_Cliente,
                       LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                       LTRIM(RTRIM(c.rifced)) AS rifced,
                       r.Fecha_Ingreso,
                       LTRIM(RTRIM(r.nrocontrol)) AS nrocontrol,
                       ISNULL(r.Monto_Recibo, 0) AS Monto_Registro,
                       ISNULL(moneda.MontoUSD, 0) AS MontoUSD
                FROM dbo.recibos AS r
                LEFT JOIN dbo.clientes AS c
                    ON c.Num_Cliente = r.Num_Cliente
                LEFT JOIN (
                    SELECT Numero_Recibo,
                           SUM(ISNULL(Monto_MExtranjera, 0)) AS MontoUSD
                    FROM dbo.detrecibos
                    GROUP BY Numero_Recibo
                ) AS moneda
                    ON moneda.Numero_Recibo = r.Numero_Recibo
                WHERE LTRIM(RTRIM(CAST(r.Num_Cliente AS NVARCHAR(100)))) = ?
                  AND LTRIM(RTRIM(CAST(r.Numero_Recibo AS NVARCHAR(100)))) = ?
                  AND r.estadorecibo = 'V'
            ";

            $consultaRecibo = consultarAjuste(
                $conn,
                $sqlRecibo,
                array($numCliente, $numeroRecibo),
                'Ocurrió un error al consultar el recibo seleccionado'
            );

            $filasRecibo = array();

            while ($fila = sqlsrv_fetch_array(
                $consultaRecibo,
                SQLSRV_FETCH_ASSOC
            )) {
                $filasRecibo[] = $fila;
            }

            sqlsrv_free_stmt($consultaRecibo);

            if (count($filasRecibo) !== 1) {
                throw new RuntimeException(
                    'El recibo no es único, no pertenece al cliente '
                    . 'o ya no está vigente.'
                );
            }

            $recibo = $filasRecibo[0];
            $anioRecibo = anioFechaAjuste($recibo['Fecha_Ingreso']);

            $aplicacionesMes = consultarAplicacionesMesAjuste(
                $conn,
                $recibo['Num_Cliente'],
                $recibo['Numero_Recibo'],
                $anioRecibo
            );
        } elseif ($guardar) {
            if ($numCliente !== '10011' || $numeroRecibo !== '260391') {
                throw new RuntimeException(
                    'Esta corrección solo corresponde al recibo 260391 '
                    . 'del cliente 10011.'
                );
            }

            if (!preg_match('/^[0-9]{4}-(11|12)$/', $mesFacturar)) {
                throw new RuntimeException(
                    'Selecciona un mes disponible.'
                );
            }

            if (sqlsrv_begin_transaction($conn) === false) {
                throw new RuntimeException(
                    'No se pudo iniciar la transacción.'
                );
            }
            $transaccionActiva = true;

            $sqlActualizar = "
                UPDATE dbo.notasrecibos
                SET Monto_Aplicado = CAST(? AS DECIMAL(18, 2))
                WHERE Numero_Recibo = ?
                  AND Numero_Documento = ?
                  AND Monto_Aplicado = CAST(? AS DECIMAL(18, 2))
            ";

            $actualizar = consultarAjuste(
                $conn,
                $sqlActualizar,
                array('8737.91', 260391, 384641, '18133.51'),
                'No se pudo actualizar Monto_Aplicado'
            );

            if (sqlsrv_rows_affected($actualizar) !== 1) {
                throw new RuntimeException(
                    'No se actualizó: la fila no coincide exactamente '
                    . 'con los valores esperados.'
                );
            }

            sqlsrv_free_stmt($actualizar);

            if (sqlsrv_commit($conn) === false) {
                throw new RuntimeException(
                    'No se pudo confirmar la actualización.'
                );
            }
            $transaccionActiva = false;

            $mensaje = 'Monto_Aplicado actualizado a 8.737,91 '
                . 'para el recibo 260391 y el documento 384641.';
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

$meses = array();

if ($aplicacionesMes[11]['documentos'] > 0) {
    $meses[11] = 'Noviembre';
}

if ($aplicacionesMes[12]['documentos'] > 0) {
    $meses[12] = 'Diciembre';
}

$anioRecibo = $recibo
    ? anioFechaAjuste($recibo['Fecha_Ingreso'])
    : (int)date('Y');
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ajustar aplicación - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
</head>
<body>
<?php require_once __DIR__ . '/menu.php'; ?>

<main class="container py-4">
    <h1 class="h3 mb-3">Corrección de aplicación del recibo</h1>

    <div class="alert alert-warning">
        Esta página solo corrige <code>dbo.notasrecibos.Monto_Aplicado</code>
        para el recibo 260391 y el documento 384641.
        No modifica el recibo ni sus detalles de pago.
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert">
            <?= escaparAjuste($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($mensaje !== null): ?>
        <div class="alert alert-success" role="status">
            <?= escaparAjuste($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="card mb-4">
        <div class="card-body">
            <form method="get"
                  action="ajustar_cuadre.php"
                  class="row g-3 align-items-end">
                <div class="col-12 col-md-5">
                    <label for="num_cliente" class="form-label">
                        Número de cliente
                    </label>
                    <input type="text"
                           class="form-control"
                           id="num_cliente"
                           name="num_cliente"
                           value="<?= escaparAjuste($numCliente) ?>"
                           maxlength="100"
                           required>
                </div>

                <div class="col-12 col-md-4">
                    <label for="fecha_ingreso" class="form-label">
                        Fecha de ingreso (opcional)
                    </label>
                    <input type="date"
                           class="form-control"
                           id="fecha_ingreso"
                           name="fecha_ingreso"
                           value="<?= escaparAjuste($fechaIngreso) ?>">
                    <div class="form-text">
                        Déjala vacía para buscar cualquier fecha.
                    </div>
                </div>

                <div class="col-auto">
                    <button type="submit"
                            name="buscar"
                            value="1"
                            class="btn btn-primary">
                        Buscar recibos
                    </button>
                </div>
            </form>

            <?php if ($buscar && $recibos): ?>
                <hr>
                <h2 class="h5">Recibos encontrados</h2>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead>
                        <tr>
                            <th>Recibo</th>
                            <th>Fecha</th>
                            <th>Nro. control</th>
                            <th>Razón social</th>
                            <th>Monto registrado</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recibos as $filaRecibo): ?>
                            <tr>
                                <td><?= escaparAjuste($filaRecibo['Numero_Recibo']) ?></td>
                                <td><?= escaparAjuste($filaRecibo['Fecha_Ingreso']) ?></td>
                                <td><?= escaparAjuste($filaRecibo['nrocontrol']) ?></td>
                                <td><?= escaparAjuste($filaRecibo['razonsocial']) ?></td>
                                <td>
                                    <?= escaparAjuste(
                                        formatoMontoAjuste(
                                            $filaRecibo['Monto_Registro']
                                        )
                                    ) ?>
                                </td>
                                <td>
                                    <form method="post"
                                          action="ajustar_cuadre.php"
                                          class="m-0">
                                        <input type="hidden"
                                               name="csrf"
                                               value="<?= escaparAjuste(
                                                   $_SESSION['csrf_ajuste_cuadre']
                                               ) ?>">
                                        <input type="hidden"
                                               name="num_cliente"
                                               value="<?= escaparAjuste($numCliente) ?>">
                                        <input type="hidden"
                                               name="numero_recibo"
                                               value="<?= escaparAjuste(
                                                   $filaRecibo['Numero_Recibo']
                                               ) ?>">
                                        <input type="hidden"
                                               name="fecha_ingreso"
                                               value="<?= escaparAjuste($fechaIngreso) ?>">
                                        <button type="submit"
                                                name="seleccionar"
                                                value="1"
                                                class="btn btn-sm btn-outline-primary">
                                            Seleccionar
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($recibo): ?>
                <hr>
                <h2 class="h5">Recibo seleccionado</h2>

                <p>
                    <strong>Recibo:</strong>
                    <?= escaparAjuste($recibo['Numero_Recibo']) ?>
                    &nbsp;
                    <strong>Cliente:</strong>
                    <?= escaparAjuste($recibo['Num_Cliente']) ?>
                    &nbsp;
                    <strong>Fecha:</strong>
                    <?= escaparAjuste($recibo['Fecha_Ingreso']) ?>
                </p>

                <h3 class="h6 mt-4">Aplicaciones disponibles</h3>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <thead>
                        <tr>
                            <th>Mes</th>
                            <th>Monto aplicado</th>
                            <th>Documentos</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($meses as $numeroMes => $nombreMes): ?>
                            <tr>
                                <td>
                                    <?= escaparAjuste(
                                        $nombreMes . ' ' . $anioRecibo
                                    ) ?>
                                </td>
                                <td>
                                    <?= escaparAjuste(
                                        formatoMontoAjuste(
                                            $aplicacionesMes[$numeroMes]['monto']
                                        )
                                    ) ?>
                                </td>
                                <td>
                                    <?= escaparAjuste(
                                        $aplicacionesMes[$numeroMes]['documentos']
                                    ) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($meses): ?>
                    <form method="post"
                          action="ajustar_cuadre.php"
                          onsubmit="return confirm('¿Confirmas cambiar únicamente Monto_Aplicado a 8.737,91?');"
                          class="row g-3 align-items-end mt-3">

                        <input type="hidden"
                               name="csrf"
                               value="<?= escaparAjuste(
                                   $_SESSION['csrf_ajuste_cuadre']
                               ) ?>">
                        <input type="hidden"
                               name="num_cliente"
                               value="<?= escaparAjuste($numCliente) ?>">
                        <input type="hidden"
                               name="numero_recibo"
                               value="<?= escaparAjuste($numeroRecibo) ?>">
                        <input type="hidden"
                               name="fecha_ingreso"
                               value="<?= escaparAjuste($fechaIngreso) ?>">

                        <div class="col-12 col-md-6">
                            <label for="mes_facturar" class="form-label">
                                Mes con aplicación disponible
                            </label>
                            <select class="form-select"
                                    id="mes_facturar"
                                    name="mes_facturar"
                                    required>
                                <option value="">Selecciona un mes</option>

                                <?php foreach ($meses as $numeroMes => $nombreMes): ?>
                                    <?php
                                    $valorMes = $anioRecibo
                                        . '-'
                                        . sprintf('%02d', $numeroMes);
                                    ?>

                                    <option value="<?= escaparAjuste($valorMes) ?>"
                                        <?= $mesFacturar === $valorMes
                                            ? ' selected'
                                            : '' ?>>
                                        <?= escaparAjuste(
                                            $nombreMes
                                            . ' ' . $anioRecibo
                                            . ' — '
                                            . formatoMontoAjuste(
                                                $aplicacionesMes[$numeroMes]['monto']
                                            )
                                        ) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if ((string)$recibo['Numero_Recibo'] === '260391' &&
                                  (string)$recibo['Num_Cliente'] === '10011'): ?>
                            <div class="col-12">
                                <div class="alert alert-info mb-0">
                                    Se cambiará únicamente el documento 384641
                                    de 18.133,51 a 8.737,91.
                                </div>
                            </div>

                            <div class="col-12">
                                <button type="submit"
                                        name="guardar"
                                        value="1"
                                        class="btn btn-danger">
                                    Confirmar corrección de la aplicación
                                </button>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>