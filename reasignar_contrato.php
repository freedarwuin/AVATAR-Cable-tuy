<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

session_start();

function crearTokenReasignacion()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

function escaparReasignacion($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('d/m/Y H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function registrarErrorSqlReasignacion($mensaje)
{
    error_log($mensaje . ' ' . print_r(sqlsrv_errors(), true));
}

function paginaReasignacion($valor)
{
    if (!is_scalar($valor)) {
        return 1;
    }

    $pagina = filter_var($valor, FILTER_VALIDATE_INT);
    if ($pagina === false || $pagina < 1 ||
        $pagina > (int)floor((PHP_INT_MAX - 10) / 10) + 1) {
        return 1;
    }

    return (int)$pagina;
}

$camposEditables = array(
    'Nombre1' => array('Primer nombre', 100, 'text'),
    'Nombre2' => array('Segundo nombre', 100, 'text'),
    'Apellido1' => array('Primer apellido', 100, 'text'),
    'Apellido2' => array('Segundo apellido', 100, 'text'),
    'tipocedula' => array('Tipo de identificación', 3, 'text'),
    'Cedula' => array('Cédula', 50, 'text'),
    'NombreJuridico' => array('Nombre jurídico', 255, 'text'),
    'rifrit' => array('Tipo de RIF', 50, 'text'),
    'nrorifrit' => array('Número de RIF', 20, 'text'),
    'razonsocial' => array('Razón social', 400, 'text'),
    'rifced' => array('RIF/Cédula para facturación', 50, 'text'),
    'Cod_Telefono' => array('Código de teléfono', 20, 'text'),
    'Telefono_Habitacion' => array('Teléfono', 100, 'tel'),
    'Cod_Celular' => array('Código de celular', 20, 'text'),
    'Celular' => array('Celular', 50, 'tel'),
    'E_Mail' => array('Correo electrónico', 100, 'email'),
    'dirservicio' => array('Dirección del servicio', 800, 'textarea'),
    'dirfiscal' => array('Dirección fiscal', 800, 'textarea'),
    'txtciudad' => array('Ciudad', 50, 'text'),
    'txtsector' => array('Sector', 100, 'text'),
    'txtcalle' => array('Calle', 100, 'text'),
    'txttipovivienda' => array('Tipo de vivienda', 50, 'text'),
    'txttipoedificio' => array('Tipo de edificio', 50, 'text'),
    'txtnrovivienda' => array('Número de vivienda', 50, 'text'),
    'txtnomedificio' => array('Nombre del edificio', 100, 'text'),
    'txtpiso' => array('Piso', 50, 'text'),
    'txttiposubome' => array('Tipo de subunidad', 50, 'text'),
    'txtnrosubhome' => array('Número de subunidad', 50, 'text'),
    'txtrefsubhome' => array('Referencia de subunidad', 200, 'text'),
    'txtrefhome' => array('Referencia de vivienda', 300, 'text')
);

if (!isset($_SESSION['csrf_reasignacion_contrato'])) {
    try {
        $_SESSION['csrf_reasignacion_contrato'] = crearTokenReasignacion();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$error = null;
$mensaje = null;
$clientesInactivos = array();
$erroresCampos = array();
$valoresEnviados = array();
$clienteSeleccionado = null;
$pagina = paginaReasignacion(isset($_REQUEST['pagina']) ? $_REQUEST['pagina'] : null);
$numeroClienteSeleccionado = null;

$valorClienteSeleccionado = isset($_REQUEST['num_cliente']) && is_scalar($_REQUEST['num_cliente'])
    ? $_REQUEST['num_cliente']
    : false;

if ($valorClienteSeleccionado !== false) {
    $numeroClienteSeleccionado = filter_var($valorClienteSeleccionado, FILTER_VALIDATE_INT);

    if ($numeroClienteSeleccionado === false || $numeroClienteSeleccionado <= 0) {
        $numeroClienteSeleccionado = null;
        $error = 'El número de cliente no es válido.';
    }
}

if (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $numeroClienteSeleccionado !== null) {
        $tokenRecibido = isset($_POST['csrf']) && is_scalar($_POST['csrf'])
            ? (string)$_POST['csrf']
            : '';

        $tokenValido = function_exists('hash_equals')
            ? hash_equals($_SESSION['csrf_reasignacion_contrato'], $tokenRecibido)
            : $_SESSION['csrf_reasignacion_contrato'] === $tokenRecibido;

        if (!$tokenValido) {
            $error = 'El formulario venció o no es válido. Recarga la página e inténtalo de nuevo.';
        } else {
            foreach ($camposEditables as $campo => $configuracion) {
                if (!isset($_POST[$campo]) || !is_scalar($_POST[$campo])) {
                    $erroresCampos[$campo] = 'El valor enviado no es válido.';
                    continue;
                }

                $valor = trim((string)$_POST[$campo]);
                $valoresEnviados[$campo] = $valor;

                if (mb_strlen($valor, 'UTF-8') > $configuracion[1]) {
                    $erroresCampos[$campo] =
                        'No puede superar ' . $configuracion[1] . ' caracteres.';
                }
            }

            if (count($erroresCampos) > 0) {
                $error = 'Corrige los campos marcados antes de guardar.';
            } else {
                $asignaciones = array();
                $parametros = array();

                foreach ($camposEditables as $campo => $configuracion) {
                    $asignaciones[] = '[' . $campo . '] = NULLIF(?, \'\')';
                    $parametros[] = $valoresEnviados[$campo];
                }

                $parametros[] = (int)$numeroClienteSeleccionado;

                $sqlActualizar = 'UPDATE dbo.clientes SET ' .
                    implode(', ', $asignaciones) .
                    " WHERE Num_Cliente = ?
                        AND Estado_Cliente = N'Inactivo'
                        AND Numero_Contrato IS NOT NULL";

                $actualizacion = sqlsrv_query($conn, $sqlActualizar, $parametros);

                if ($actualizacion === false) {
                    registrarErrorSqlReasignacion('Error al actualizar los datos del cliente:');
                    $error = 'No se pudieron guardar los datos del cliente.';
                } elseif (sqlsrv_rows_affected($actualizacion) !== 1) {
                    $error = 'No se encontró un cliente inactivo con contrato asignado para actualizar.';
                    sqlsrv_free_stmt($actualizacion);
                } else {
                    sqlsrv_free_stmt($actualizacion);
                    $mensaje = 'Los datos del cliente fueron actualizados. No se modificaron pagos, recibos ni facturas.';
                }
            }
        }
    }

    if ($numeroClienteSeleccionado !== null) {
        $columnasDetalle = array_merge(
            array('Num_Cliente', 'Numero_Contrato'),
            array_keys($camposEditables)
        );

        $columnasDetalleSql = array();
        foreach ($columnasDetalle as $columna) {
            $columnasDetalleSql[] = '[' . $columna . ']';
        }

        $sqlDetalle = 'SELECT ' . implode(', ', $columnasDetalleSql) . '
            FROM dbo.clientes
            WHERE Num_Cliente = ?
              AND Estado_Cliente = N\'Inactivo\'
              AND Numero_Contrato IS NOT NULL';

        $consultaDetalle = sqlsrv_query(
            $conn,
            $sqlDetalle,
            array((int)$numeroClienteSeleccionado)
        );

        if ($consultaDetalle === false) {
            registrarErrorSqlReasignacion('Error al consultar el cliente seleccionado:');
            if (!$error) {
                $error = 'No se pudieron cargar los datos del cliente seleccionado.';
            }
        } else {
            $clienteSeleccionado = sqlsrv_fetch_array(
                $consultaDetalle,
                SQLSRV_FETCH_ASSOC
            );
            sqlsrv_free_stmt($consultaDetalle);

            if ($clienteSeleccionado === null) {
                $error = 'No se encontró un cliente inactivo con contrato asignado.';
                $numeroClienteSeleccionado = null;
            } elseif (count($valoresEnviados) > 0) {
                foreach ($valoresEnviados as $campo => $valor) {
                    $clienteSeleccionado[$campo] = $valor;
                }
            }
        }
    }

    $inicio = ($pagina - 1) * 10 + 1;
    $fin = $inicio + 10;

    $sqlClientes = 'WITH ClientesPaginados AS (
            SELECT
                Num_Cliente,
                Numero_Contrato,
                Nombre1,
                Apellido1,
                razonsocial,
                ROW_NUMBER() OVER (ORDER BY Numero_Contrato, Num_Cliente) AS NumeroFila
            FROM dbo.clientes
            WHERE Estado_Cliente = N\'Inactivo\'
              AND Numero_Contrato IS NOT NULL
        )
        SELECT Num_Cliente, Numero_Contrato, Nombre1, Apellido1, razonsocial, NumeroFila
        FROM ClientesPaginados
        WHERE NumeroFila BETWEEN ? AND ?
        ORDER BY NumeroFila';

    $consultaClientes = sqlsrv_query($conn, $sqlClientes, array($inicio, $fin));

    if ($consultaClientes === false) {
        registrarErrorSqlReasignacion('Error al consultar contratos inactivos:');
        if (!$error) {
            $error = 'No se pudieron cargar los clientes inactivos con contrato.';
        }
    } else {
        while ($fila = sqlsrv_fetch_array($consultaClientes, SQLSRV_FETCH_ASSOC)) {
            $clientesInactivos[] = $fila;
        }
        sqlsrv_free_stmt($consultaClientes);
    }
}

$hayPaginaSiguiente = count($clientesInactivos) > 10;
if ($hayPaginaSiguiente) {
    array_pop($clientesInactivos);
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestionar contratos inactivos - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php require_once __DIR__ . '/menu.php'; ?>

<main class="container pb-5">
    <header class="mb-4">
        <h1 class="h2">Gestionar clientes inactivos con contrato</h1>
        <p class="text-secondary mb-0">
            Se muestran 10 contratos por página. Selecciona un cliente para cargar y editar sus datos.
            No se cambian el número de cliente, el contrato ni los registros de pagos.
        </p>
    </header>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <?= escaparReasignacion($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($mensaje): ?>
        <div class="alert alert-success" role="status">
            <?= escaparReasignacion($mensaje) ?>
        </div>
    <?php endif; ?>

    <?php if ($clienteSeleccionado !== null): ?>
        <?php $idFormulario = 'editar-' . (int)$clienteSeleccionado['Num_Cliente']; ?>
        <section class="card shadow-sm mb-4">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0">
                    Contrato <?= escaparReasignacion($clienteSeleccionado['Numero_Contrato']) ?>
                    <span class="text-secondary">
                        | Cliente <?= escaparReasignacion($clienteSeleccionado['Num_Cliente']) ?>
                    </span>
                </h2>
                <a class="btn btn-outline-secondary btn-sm"
                   href="reasignar_contrato.php?pagina=<?= (int)$pagina ?>">Volver al listado</a>
            </div>

            <div class="card-body">
                <form id="<?= escaparReasignacion($idFormulario) ?>"
                      method="post"
                      action="reasignar_contrato.php">
                    <input type="hidden" name="csrf"
                           value="<?= escaparReasignacion($_SESSION['csrf_reasignacion_contrato']) ?>">
                    <input type="hidden" name="num_cliente"
                           value="<?= escaparReasignacion($clienteSeleccionado['Num_Cliente']) ?>">
                    <input type="hidden" name="pagina" value="<?= (int)$pagina ?>">

                    <div class="row g-3">
                        <?php foreach ($camposEditables as $campo => $configuracion): ?>
                            <?php
                            $valorCampo = isset($clienteSeleccionado[$campo])
                                ? (string)$clienteSeleccionado[$campo]
                                : '';
                            $idCampo = $idFormulario . '-' . $campo;
                            ?>

                            <div class="<?= $configuracion[2] === 'textarea'
                                ? 'col-12 col-md-6'
                                : 'col-12 col-sm-6 col-lg-4' ?>">
                                <label class="form-label" for="<?= escaparReasignacion($idCampo) ?>">
                                    <?= escaparReasignacion($configuracion[0]) ?>
                                </label>

                                <?php if ($configuracion[2] === 'textarea'): ?>
                                    <textarea
                                        class="form-control <?= isset($erroresCampos[$campo]) ? 'is-invalid' : '' ?>"
                                        id="<?= escaparReasignacion($idCampo) ?>"
                                        name="<?= escaparReasignacion($campo) ?>"
                                        maxlength="<?= (int)$configuracion[1] ?>"
                                        rows="2"
                                    ><?= escaparReasignacion($valorCampo) ?></textarea>
                                <?php else: ?>
                                    <input
                                        class="form-control <?= isset($erroresCampos[$campo]) ? 'is-invalid' : '' ?>"
                                        id="<?= escaparReasignacion($idCampo) ?>"
                                        name="<?= escaparReasignacion($campo) ?>"
                                        type="<?= escaparReasignacion($configuracion[2]) ?>"
                                        value="<?= escaparReasignacion($valorCampo) ?>"
                                        maxlength="<?= (int)$configuracion[1] ?>"
                                    >
                                <?php endif; ?>

                                <?php if (isset($erroresCampos[$campo])): ?>
                                    <div class="invalid-feedback">
                                        <?= escaparReasignacion($erroresCampos[$campo]) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="mt-4">
                        <button type="submit" class="btn btn-primary">
                            Guardar datos del cliente
                        </button>
                    </div>
                </form>
            </div>

            <div class="card-footer bg-white small text-secondary">
                Se conserva el Num_Cliente y el Numero_Contrato.
                Los pagos anteriores no se modifican; los reportes que consulten los datos actuales del cliente
                podrían mostrar la información actualizada.
            </div>
        </section>
    <?php endif; ?>

    <?php if (count($clientesInactivos) > 0): ?>
        <div class="card shadow-sm">
            <div class="table-responsive">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Contrato</th>
                            <th scope="col">Cliente</th>
                            <th scope="col">Nombre / Razón social</th>
                            <th scope="col"><span class="visually-hidden">Acción</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($clientesInactivos as $cliente): ?>
                            <?php
                            $nombreCliente = trim(
                                (string)$cliente['Nombre1'] . ' ' . (string)$cliente['Apellido1']
                            );

                            if ($nombreCliente === '') {
                                $nombreCliente = isset($cliente['razonsocial'])
                                    ? trim((string)$cliente['razonsocial'])
                                    : '';
                            }
                            ?>
                            <tr>
                                <td><?= escaparReasignacion($cliente['Numero_Contrato']) ?></td>
                                <td><?= escaparReasignacion($cliente['Num_Cliente']) ?></td>
                                <td><?= escaparReasignacion($nombreCliente) ?></td>
                                <td class="text-end">
                                    <a class="btn btn-primary btn-sm"
                                       href="reasignar_contrato.php?pagina=<?= (int)$pagina ?>&amp;num_cliente=<?= rawurlencode((string)$cliente['Num_Cliente']) ?>">
                                        Gestionar
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <nav class="mt-3" aria-label="Paginación de contratos">
            <ul class="pagination justify-content-center">
                <li class="page-item<?= $pagina <= 1 ? ' disabled' : '' ?>">
                    <?php if ($pagina <= 1): ?>
                        <span class="page-link">Anterior</span>
                    <?php else: ?>
                        <a class="page-link"
                           href="reasignar_contrato.php?pagina=<?= (int)($pagina - 1) ?>">Anterior</a>
                    <?php endif; ?>
                </li>

                <li class="page-item disabled">
                    <span class="page-link">Página <?= (int)$pagina ?></span>
                </li>

                <li class="page-item<?= !$hayPaginaSiguiente ? ' disabled' : '' ?>">
                    <?php if (!$hayPaginaSiguiente): ?>
                        <span class="page-link">Siguiente</span>
                    <?php else: ?>
                        <a class="page-link"
                           href="reasignar_contrato.php?pagina=<?= (int)($pagina + 1) ?>">Siguiente</a>
                    <?php endif; ?>
                </li>
            </ul>
        </nav>
    <?php elseif (!$error): ?>
        <div class="alert alert-info">
            No hay clientes inactivos con contratos asignados.
        </div>
    <?php endif; ?>
</main>
</body>
</html>