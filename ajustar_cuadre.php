<?php
/* Compatible con PHP 5.6.30. Permite editar Monto_Aplicado. */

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

function normalizarMontoAjuste($valor)
{
    $valor = trim((string)$valor);

    if ($valor === '') {
        return null;
    }

    if (strpos($valor, ',') !== false) {
        if (!preg_match(
            '/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D',
            $valor
        )) {
            return null;
        }

        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $valor)) {
        return null;
    }

    $partes = explode('.', $valor, 2);
    $entero = ltrim($partes[0], '0');
    $entero = $entero === '' ? '0' : $entero;

    if (strlen($entero) > 16) {
        return null;
    }

    $decimales = isset($partes[1]) ? $partes[1] : '';

    return $entero . '.' . str_pad($decimales, 2, '0');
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

function consultarAplicacionesAjuste(
    $conexion,
    $numCliente,
    $numeroRecibo
) {
    $sql = "
        SELECT nr.Numero_Documento,
               meses.Anio,
               meses.Mes,
               ISNULL(nr.Monto_Aplicado, 0) AS Monto_Aplicado
        FROM dbo.notasrecibos AS nr
        INNER JOIN (
            SELECT DISTINCT
                   dn.notnro,
                   YEAR(nm.notfching) AS Anio,
                   MONTH(nm.notfching) AS Mes
            FROM dbo.detnotascobro AS dn
            INNER JOIN dbo.notasmensuales AS nm
                ON nm.notnromensual = dn.notnromensual
            WHERE nm.Num_Cliente = ?
        ) AS meses
            ON meses.notnro = nr.Numero_Documento
        WHERE nr.Numero_Recibo = ?
        ORDER BY meses.Anio DESC, meses.Mes, nr.Numero_Documento
    ";

    $consulta = consultarAjuste(
        $conexion,
        $sql,
        array($numCliente, $numeroRecibo),
        'Ocurrió un error al consultar las aplicaciones del recibo'
    );

    $aplicaciones = array();

    while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
        $aplicaciones[] = $fila;
    }

    sqlsrv_free_stmt($consulta);
    return $aplicaciones;
}

$error = null;
$mensaje = null;
$recibos = array();
$recibo = null;
$aplicaciones = array();

$numCliente = isset($_POST['num_cliente'])
    ? trim((string)$_POST['num_cliente'])
    : (isset($_GET['num_cliente']) ? trim((string)$_GET['num_cliente']) : '');

$fechaIngreso = isset($_POST['fecha_ingreso'])
    ? trim((string)$_POST['fecha_ingreso'])
    : (isset($_GET['fecha_ingreso']) ? trim((string)$_GET['fecha_ingreso']) : '');

$numeroRecibo = isset($_POST['numero_recibo'])
    ? trim((string)$_POST['numero_recibo'])
    : '';

$numeroDocumento = isset($_POST['numero_documento'])
    ? trim((string)$_POST['numero_documento'])
    : '';

$montoAplicado = isset($_POST['monto_aplicado'])
    ? normalizarMontoAjuste($_POST['monto_aplicado'])
    : null;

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
        if (($accionFormulario && $numCliente === '') ||
            strlen($numCliente) > 100) {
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
                SELECT r.Numero_Recibo,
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
                WHERE r.estadorecibo = 'V'
            ";

            $parametros = array();

            if ($numCliente !== '') {
                $sqlRecibos .= "
                  AND LTRIM(RTRIM(CAST(r.Num_Cliente AS NVARCHAR(100)))) = ?
                ";
                $parametros[] = $numCliente;
            }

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
                'Ocurrió un error al consultar los recibos'
            );

            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $recibos[] = $fila;
            }

            sqlsrv_free_stmt($consulta);

            if (!$recibos) {
                $error = 'No se encontraron recibos vigentes con los filtros indicados.';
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
            $aplicaciones = consultarAplicacionesAjuste(
                $conn,
                $recibo['Num_Cliente'],
                $recibo['Numero_Recibo']
            );
        } elseif ($guardar) {
            if ($numeroRecibo === '' || strlen($numeroRecibo) > 100 ||
                $numeroDocumento === '' || strlen($numeroDocumento) > 100) {
                throw new RuntimeException(
                    'Selecciona un documento válido.'
                );
            }

            if ($montoAplicado === null) {
                throw new RuntimeException(
                    'Indica un monto válido con máximo dos decimales.'
                );
            }

            if (sqlsrv_begin_transaction($conn) === false) {
                throw new RuntimeException(
                    'No se pudo iniciar la transacción.'
                );
            }
            $transaccionActiva = true;

            $sqlMontoActual = "
                SELECT TOP (2)
                       CAST(ISNULL(nr.Monto_Aplicado, 0)
                           AS DECIMAL(18, 2)) AS Monto_Actual
                FROM dbo.notasrecibos AS nr
                INNER JOIN dbo.recibos AS r
                    ON r.Numero_Recibo = nr.Numero_Recibo
                WHERE nr.Numero_Recibo = ?
                  AND nr.Numero_Documento = ?
                  AND LTRIM(RTRIM(
                      CAST(r.Num_Cliente AS NVARCHAR(100))
                  )) = ?
                  AND r.estadorecibo = 'V'
                  AND EXISTS (
                      SELECT 1
                      FROM dbo.detnotascobro AS dn
                      INNER JOIN dbo.notasmensuales AS nm
                          ON nm.notnromensual = dn.notnromensual
                      WHERE dn.notnro = nr.Numero_Documento
                        AND nm.Num_Cliente = r.Num_Cliente
                  )
            ";

            $consultaMontoActual = consultarAjuste(
                $conn,
                $sqlMontoActual,
                array($numeroRecibo, $numeroDocumento, $numCliente),
                'No se pudo validar la aplicación seleccionada'
            );
            $filasMontoActual = array();

            while ($fila = sqlsrv_fetch_array(
                $consultaMontoActual,
                SQLSRV_FETCH_ASSOC
            )) {
                $filasMontoActual[] = $fila;
            }

            sqlsrv_free_stmt($consultaMontoActual);

            if (count($filasMontoActual) !== 1) {
                throw new RuntimeException(
                    'El documento no pertenece a una aplicación vigente '
                    . 'del recibo seleccionado.'
                );
            }

            $montoAnterior = $filasMontoActual[0]['Monto_Actual'];

            $sqlActualizar = "
                UPDATE nr
                SET Monto_Aplicado = CAST(? AS DECIMAL(18, 2))
                FROM dbo.notasrecibos AS nr
                WHERE nr.Numero_Recibo = ?
                  AND nr.Numero_Documento = ?
                  AND ISNULL(nr.Monto_Aplicado, 0)
                      = CAST(? AS DECIMAL(18, 2))
                  AND EXISTS (
                      SELECT 1
                      FROM dbo.recibos AS r
                      WHERE r.Numero_Recibo = nr.Numero_Recibo
                        AND LTRIM(RTRIM(
                            CAST(r.Num_Cliente AS NVARCHAR(100))
                        )) = ?
                        AND r.estadorecibo = 'V'
                        AND EXISTS (
                            SELECT 1
                            FROM dbo.detnotascobro AS dn
                            INNER JOIN dbo.notasmensuales AS nm
                                ON nm.notnromensual = dn.notnromensual
                            WHERE dn.notnro = nr.Numero_Documento
                              AND nm.Num_Cliente = r.Num_Cliente
                        )
                  )
            ";

            $actualizar = consultarAjuste(
                $conn,
                $sqlActualizar,
                array(
                    $montoAplicado,
                    $numeroRecibo,
                    $numeroDocumento,
                    $montoAnterior,
                    $numCliente
                ),
                'No se pudo actualizar el monto aplicado'
            );

            if (sqlsrv_rows_affected($actualizar) !== 1) {
                throw new RuntimeException(
                    'No se actualizó: la aplicación cambió o dejó de '
                    . 'pertenecer al recibo seleccionado.'
                );
            }

            sqlsrv_free_stmt($actualizar);

            if (sqlsrv_commit($conn) === false) {
                throw new RuntimeException(
                    'No se pudo confirmar la actualización.'
                );
            }
            $transaccionActiva = false;

            $mensaje = 'Monto aplicado actualizado a '
                . formatoMontoAjuste($montoAplicado)
                . ' para el documento ' . $numeroDocumento
                . ' del recibo ' . $numeroRecibo . '.';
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

$nombresMeses = array(
    1 => 'Enero',
    2 => 'Febrero',
    3 => 'Marzo',
    4 => 'Abril',
    5 => 'Mayo',
    6 => 'Junio',
    7 => 'Julio',
    8 => 'Agosto',
    9 => 'Septiembre',
    10 => 'Octubre',
    11 => 'Noviembre',
    12 => 'Diciembre'
);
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
        Esta página permite editar el monto aplicado de cada documento
        asociado al recibo seleccionado. No modifica el recibo ni sus
        detalles de pago.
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
                        Número de cliente (opcional)
                    </label>
                    <input type="text"
                           class="form-control"
                           id="num_cliente"
                           name="num_cliente"
                           value="<?= escaparAjuste($numCliente) ?>"
                           maxlength="100">
                    <div class="form-text">
                        Déjalo vacío para buscar entre todos los clientes.
                    </div>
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
                            <th>Cliente</th>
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
                                <td><?= escaparAjuste($filaRecibo['Num_Cliente']) ?></td>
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
                                               value="<?= escaparAjuste(
                                                   $filaRecibo['Num_Cliente']
                                               ) ?>">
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

                <h3 class="h6 mt-4">Aplicaciones del recibo</h3>

                <?php if ($aplicaciones): ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <thead>
                        <tr>
                            <th>Mes</th>
                            <th>Documento</th>
                            <th>Monto aplicado</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($aplicaciones as $aplicacion): ?>
                            <tr>
                                <td>
                                    <?= escaparAjuste(
                                        $nombresMeses[(int)$aplicacion['Mes']]
                                        . ' ' . $aplicacion['Anio']
                                    ) ?>
                                </td>
                                <td>
                                    <?= escaparAjuste(
                                        $aplicacion['Numero_Documento']
                                    ) ?>
                                </td>
                                <td>
                                    <form method="post"
                                          action="ajustar_cuadre.php"
                                          class="row g-2 align-items-center"
                                          onsubmit="return confirm('¿Confirmas cambiar el monto aplicado de este documento?');">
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
                                                   $recibo['Numero_Recibo']
                                               ) ?>">
                                        <input type="hidden"
                                               name="numero_documento"
                                               value="<?= escaparAjuste(
                                                   $aplicacion['Numero_Documento']
                                               ) ?>">
                                        <div class="col-auto">
                                            <label class="visually-hidden"
                                                   for="monto_aplicado_<?= escaparAjuste(
                                                       $aplicacion['Numero_Documento']
                                                   ) ?>">
                                                Monto aplicado
                                            </label>
                                            <input type="text"
                                                   class="form-control form-control-sm"
                                                   id="monto_aplicado_<?= escaparAjuste(
                                                       $aplicacion['Numero_Documento']
                                                   ) ?>"
                                                   name="monto_aplicado"
                                                   value="<?= escaparAjuste(
                                                       formatoMontoAjuste(
                                                           $aplicacion['Monto_Aplicado']
                                                       )
                                                   ) ?>"
                                                   inputmode="decimal"
                                                   maxlength="22"
                                                   required>
                                        </div>
                                        <div class="col-auto">
                                            <button type="submit"
                                                    name="guardar"
                                                    value="1"
                                                    class="btn btn-sm btn-primary">
                                                Guardar monto
                                            </button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div class="alert alert-info">
                        Este recibo no tiene aplicaciones disponibles para editar.
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>