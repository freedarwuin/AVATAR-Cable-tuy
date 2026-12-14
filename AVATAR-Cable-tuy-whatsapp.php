<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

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
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('Y-m-d H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatoMoneda($valor)
{
    if (!is_numeric($valor)) {
        $valor = 0;
    }
    return '$ ' . number_format((float)$valor, 2, '.', ',');
}

function normalizarTelefonoWhatsApp($valor)
{
    $digitos = preg_replace('/\D+/', '', (string)$valor);

    if (substr($digitos, 0, 4) === '0058') {
        $digitos = substr($digitos, 2);
    } elseif (strlen($digitos) === 11 && $digitos[0] === '0') {
        $digitos = '58' . substr($digitos, 1);
    } elseif (strlen($digitos) === 10) {
        $digitos = '58' . $digitos;
    }

    return preg_match('/^58[0-9]{10}$/', $digitos) ? $digitos : false;
}

function responderWhatsApp($codigo, $exito, $mensaje)
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('success' => $exito, 'message' => $mensaje));
    exit;
}

$nombreEmpresa = 'Cable Tuy C.A';
$fechaGeneracion = date('d/m/Y H:i:s');
$anioActual = (int)date('Y');
$mesActual = (int)date('n');

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['accion'])
    && $_POST['accion'] === 'enviar_whatsapp'
) {
    if (
        !isset($_SESSION['csrf'], $_POST['csrf'])
        || !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])
    ) {
        responderWhatsApp(403, false, 'Token de seguridad inválido.');
    }

    $telefono = normalizarTelefonoWhatsApp(
        isset($_POST['telefono']) ? $_POST['telefono'] : ''
    );
    $mensaje = trim(isset($_POST['mensaje']) ? (string)$_POST['mensaje'] : '');

    if ($telefono === false || $mensaje === '' || strlen($mensaje) > 4000) {
        responderWhatsApp(400, false, 'Teléfono o mensaje inválido.');
    }

    if (!function_exists('curl_init')) {
        responderWhatsApp(500, false, 'Falta habilitar cURL en PHP.');
    }

    $endpoint = trim((string)getenv('WGA_SEND_URL'));
    $apiKey = (string)getenv('WGA_API_KEY');
    $partesEndpoint = $endpoint !== '' ? parse_url($endpoint) : false;

    if (
        $endpoint === ''
        || $apiKey === ''
        || !is_array($partesEndpoint)
        || !isset($partesEndpoint['scheme'])
        || strtolower($partesEndpoint['scheme']) !== 'https'
    ) {
        responderWhatsApp(500, false, 'Configura WGA_SEND_URL HTTPS y WGA_API_KEY.');
    }

    $endpoint = rtrim($endpoint, '?&');
    $separador = strpos($endpoint, '?') === false ? '?' : '&';
    $url = $endpoint . $separador . http_build_query(array(
        'phone' => $telefono,
        'message' => $mensaje,
        'secret' => md5($apiKey)
    ));

    session_write_close();

    $curl = curl_init($url);
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ));

    $respuesta = curl_exec($curl);
    $errorCurl = curl_error($curl);
    $codigoHttp = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($respuesta === false) {
        error_log('Error al contactar el gateway WhatsApp: ' . $errorCurl);
        responderWhatsApp(502, false, 'No se pudo contactar el gateway.');
    }

    $datos = json_decode($respuesta, true);

    if (
        $codigoHttp < 200
        || $codigoHttp >= 300
        || !is_array($datos)
        || empty($datos['success'])
    ) {
        $detalle = is_array($datos) && isset($datos['message'])
            ? (string)$datos['message']
            : 'El gateway rechazó el envío.';
        responderWhatsApp(502, false, $detalle);
    }

    responderWhatsApp(200, true, 'Mensaje enviado.');
}

$valorBusqueda = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$estadoFiltro = isset($_GET['estado']) ? trim((string)$_GET['estado']) : '';
$vista = isset($_GET['vista']) ? (string)$_GET['vista'] : 'clientes';
$exportarContratosSinNombre = isset($_GET['exportar']) && $_GET['exportar'] === 'sin_nombre';
$reporteRifa = isset($_GET['reporte_rifa']) && $_GET['reporte_rifa'] === '1';
$busquedaRealizada = isset($_GET['buscar']) || isset($_GET['exportar']) || $reporteRifa;

if ($exportarContratosSinNombre) {
    $vista = 'sin_nombre';
}
if ($vista !== 'sin_nombre') {
    $vista = 'clientes';
}
$vistaSinNombre = ($vista === 'sin_nombre');

$operadorMorosidad = isset($_GET['morosidad_operador'])
    ? (string)$_GET['morosidad_operador']
    : '>=';

if (!in_array($operadorMorosidad, array('=', '<=', '>=', '<', '>'), true)) {
    $operadorMorosidad = '>=';
}

$mesesMorosidad = isset($_GET['morosidad_meses'])
    ? (int)$_GET['morosidad_meses']
    : 2;

if ($mesesMorosidad < 0) {
    $mesesMorosidad = 0;
} elseif ($mesesMorosidad > 12) {
    $mesesMorosidad = 12;
}

$sectoresSeleccionados = array();
if (isset($_GET['sector']) && is_array($_GET['sector'])) {
    foreach ($_GET['sector'] as $sectorSeleccionado) {
        $sectorSeleccionado = trim((string)$sectorSeleccionado);
        if ($sectorSeleccionado !== '' && mb_strlen($sectorSeleccionado, 'UTF-8') <= 100) {
            $sectoresSeleccionados[$sectorSeleccionado] = $sectorSeleccionado;
        }
    }
}

if ($vistaSinNombre) {
    $estadoFiltro = 'Inactivo';
} elseif ($estadoFiltro !== '' && $estadoFiltro !== 'Activo' && $estadoFiltro !== 'Inactivo') {
    $estadoFiltro = '';
}

$error = null;
$clientes = array();
$sectores = array();
$totalDeuda = 0;

if ($reporteRifa && ($operadorMorosidad !== '=' || $mesesMorosidad !== 0)) {
    $error = 'El reporte de la rifa solo está disponible con el filtro = 0 meses.';
} elseif ($valorBusqueda !== '' && mb_strlen($valorBusqueda, 'UTF-8') > 100) {
    $error = 'La búsqueda no puede superar 100 caracteres.';
} elseif (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    $consultaSectores = sqlsrv_query(
        $conn,
        "SELECT DISTINCT LTRIM(RTRIM(txtsector)) AS sector
         FROM dbo.clientes
         WHERE txtsector IS NOT NULL AND LTRIM(RTRIM(txtsector)) <> ''
         ORDER BY LTRIM(RTRIM(txtsector)) ASC"
    );

    if ($consultaSectores !== false) {
        while ($filaSector = sqlsrv_fetch_array($consultaSectores, SQLSRV_FETCH_ASSOC)) {
            $sectores[] = $filaSector['sector'];
        }
        sqlsrv_free_stmt($consultaSectores);
    }

    if ($busquedaRealizada) {
        $sql = "
            SELECT
                c.Num_Cliente,
                LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                LTRIM(RTRIM(c.txtsector)) AS txtsector,
                LTRIM(RTRIM(c.txtciudad)) AS txtciudad,
                LTRIM(RTRIM(c.Telefono_Habitacion)) AS Telefono_Habitacion,
                c.Estado_Cliente,
                c.Estado_Cliente_Internet,
                ISNULL(d.Deuda, 0) AS Deuda,
                ISNULL(m.MesesMorosos, 0) AS MesesMorosos,
                mp.MesesPendientes
            FROM dbo.clientes AS c
            OUTER APPLY (
                SELECT ROUND(SUM(n.notsaldo), 2) AS Deuda
                FROM dbo.notasmensuales AS n
                WHERE n.Num_Cliente = c.Num_Cliente
                  AND ISNULL(n.notsaldo, 0) > 0.01
                  AND (n.notanulada IS NULL OR n.notanulada = 0)
                  AND (
                      n.notfching IS NULL
                      OR NOT (
                          YEAR(n.notfching) = ?
                          AND MONTH(n.notfching) = ?
                      )
                  )
            ) AS d
            OUTER APPLY (
                SELECT COUNT(*) AS MesesMorosos
                FROM dbo.notasmensuales AS n
                WHERE n.Num_Cliente = c.Num_Cliente
                  AND ISNULL(n.notsaldo, 0) > 0.01
                  AND (n.notanulada IS NULL OR n.notanulada = 0)
                  AND (
                      n.notfching IS NULL
                      OR NOT (
                          YEAR(n.notfching) = ?
                          AND MONTH(n.notfching) = ?
                      )
                  )
            ) AS m
            OUTER APPLY (
                SELECT STUFF(
                    (
                        SELECT
                            ', ' +
                            CASE p.Mes
                                WHEN 1 THEN 'ENERO'
                                WHEN 2 THEN 'FEBRERO'
                                WHEN 3 THEN 'MARZO'
                                WHEN 4 THEN 'ABRIL'
                                WHEN 5 THEN 'MAYO'
                                WHEN 6 THEN 'JUNIO'
                                WHEN 7 THEN 'JULIO'
                                WHEN 8 THEN 'AGOSTO'
                                WHEN 9 THEN 'SEPTIEMBRE'
                                WHEN 10 THEN 'OCTUBRE'
                                WHEN 11 THEN 'NOVIEMBRE'
                                WHEN 12 THEN 'DICIEMBRE'
                            END + ' ' + CONVERT(VARCHAR(4), p.Anio)
                        FROM (
                            SELECT
                                YEAR(n.notfching) AS Anio,
                                MONTH(n.notfching) AS Mes
                            FROM dbo.notasmensuales AS n
                            WHERE n.Num_Cliente = c.Num_Cliente
                              AND ISNULL(n.notsaldo, 0) > 0.01
                              AND (n.notanulada IS NULL OR n.notanulada = 0)
                              AND n.notfching IS NOT NULL
                              AND NOT (
                                  YEAR(n.notfching) = ?
                                  AND MONTH(n.notfching) = ?
                              )
                            GROUP BY YEAR(n.notfching), MONTH(n.notfching)
                        ) AS p
                        ORDER BY p.Anio, p.Mes
                        FOR XML PATH(''), TYPE
                    ).value('.', 'NVARCHAR(MAX)'),
                    1,
                    2,
                    ''
                ) AS MesesPendientes
            ) AS mp
            WHERE 1 = 1
        ";

        $parametros = array();

        for ($i = 0; $i < 3; $i++) {
            $parametros[] = array(
                $anioActual,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_INT,
                SQLSRV_SQLTYPE_INT
            );
            $parametros[] = array(
                $mesActual,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_INT,
                SQLSRV_SQLTYPE_INT
            );
        }

        if ($vistaSinNombre) {
            $sql .= " AND c.Estado_Cliente = 'Inactivo'
                      AND (c.razonsocial IS NULL OR LTRIM(RTRIM(c.razonsocial)) = '')";
        } else {
            $sql .= " AND (
                c.Estado_Cliente <> 'Inactivo'
                OR c.Estado_Cliente IS NULL
                OR (
                    c.razonsocial IS NOT NULL
                    AND LTRIM(RTRIM(c.razonsocial)) <> ''
                )
            )";
        }

        $operadoresSql = array(
            '=' => '=',
            '<=' => '<=',
            '>=' => '>=',
            '<' => '<',
            '>' => '>'
        );

        $sql .= ' AND ISNULL(m.MesesMorosos, 0) ' .
            $operadoresSql[$operadorMorosidad] . ' ?';

        $parametros[] = array(
            $mesesMorosidad,
            SQLSRV_PARAM_IN,
            SQLSRV_PHPTYPE_INT,
            SQLSRV_SQLTYPE_INT
        );

        if ($reporteRifa) {
            $sql .= "
                AND EXISTS (
                    SELECT 1
                    FROM dbo.notasmensuales AS facturaMesActual
                    WHERE facturaMesActual.Num_Cliente = c.Num_Cliente
                      AND YEAR(facturaMesActual.notfching) = ?
                      AND MONTH(facturaMesActual.notfching) = ?
                      AND ISNULL(facturaMesActual.notsaldo, 0) <= 0.01
                      AND (
                          facturaMesActual.notanulada IS NULL
                          OR facturaMesActual.notanulada = 0
                      )
                )
            ";
            $parametros[] = array(
                $anioActual,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_INT,
                SQLSRV_SQLTYPE_INT
            );
            $parametros[] = array(
                $mesActual,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_INT,
                SQLSRV_SQLTYPE_INT
            );
        }

        if ($valorBusqueda !== '') {
            if (ctype_digit($valorBusqueda)) {
                $sql .= "
                    AND LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100)))) = ?
                ";
                $parametros[] = array(
                    $valorBusqueda,
                    SQLSRV_PARAM_IN,
                    SQLSRV_PHPTYPE_STRING('UTF-8'),
                    SQLSRV_SQLTYPE_NVARCHAR(100)
                );
            } else {
                $sql .= "
                    AND (
                        c.razonsocial LIKE ?
                        OR c.txtsector LIKE ?
                        OR c.txtciudad LIKE ?
                    )
                ";

                $termino = '%' . $valorBusqueda . '%';
                for ($i = 0; $i < 3; $i++) {
                    $parametros[] = array(
                        $termino,
                        SQLSRV_PARAM_IN,
                        SQLSRV_PHPTYPE_STRING('UTF-8'),
                        SQLSRV_SQLTYPE_NVARCHAR('max')
                    );
                }
            }
        }

        if (!$vistaSinNombre && $estadoFiltro !== '') {
            $sql .= ' AND c.Estado_Cliente = ?';
            $parametros[] = array(
                $estadoFiltro,
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_STRING('UTF-8'),
                SQLSRV_SQLTYPE_NVARCHAR('max')
            );
        }

        if (count($sectoresSeleccionados) > 0) {
            $marcadores = array();
            foreach ($sectoresSeleccionados as $sectorSeleccionado) {
                $marcadores[] = '?';
                $parametros[] = array(
                    $sectorSeleccionado,
                    SQLSRV_PARAM_IN,
                    SQLSRV_PHPTYPE_STRING('UTF-8'),
                    SQLSRV_SQLTYPE_NVARCHAR('max')
                );
            }

            $sql .= ' AND LTRIM(RTRIM(c.txtsector)) IN (' .
                implode(', ', $marcadores) . ')';
        }

        $sql .= "
            ORDER BY
                CASE
                    WHEN ISNUMERIC(LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100))))) = 1
                    THEN 0
                    ELSE 1
                END ASC,
                CASE
                    WHEN ISNUMERIC(LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100))))) = 1
                    THEN CONVERT(BIGINT, LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100)))))
                    ELSE 0
                END ASC,
                c.Num_Cliente ASC
        ";

        $consulta = sqlsrv_query($conn, $sql, $parametros);

        if ($consulta === false) {
            $errores = sqlsrv_errors();
            error_log('Error SQL al consultar clientes y deudas: ' . print_r($errores, true));
            $error = 'Ocurrió un error al consultar los clientes.';
        } else {
            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $clientes[] = $fila;
                $totalDeuda += isset($fila['Deuda']) ? (float)$fila['Deuda'] : 0;
            }
            sqlsrv_free_stmt($consulta);
            $totalDeuda = round($totalDeuda, 2);
        }
    }
}

/* Resumen de clientes por cantidad exacta de meses morosos. */
$resumenMorosidad = array_fill(0, 13, 0);
$clientesFueraDeRango = 0;

foreach ($clientes as $cliente) {
    $mesesCliente = isset($cliente['MesesMorosos'])
        ? (int)$cliente['MesesMorosos']
        : 0;

    if ($mesesCliente >= 0 && $mesesCliente <= 12) {
        $resumenMorosidad[$mesesCliente]++;
    } elseif ($mesesCliente > 12) {
        $clientesFueraDeRango++;
    }
}

$totalMesesGrafico = array_sum($resumenMorosidad);

if (
    isset($_GET['exportar']) &&
    ($_GET['exportar'] === 'excel' || $_GET['exportar'] === 'sin_nombre') &&
    !$error
) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');

    $nombreArchivo = $vistaSinNombre
        ? 'contratos_inactivos_sin_nombre.xls'
        : 'clientes.xls';

    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8"><style>';
    echo '@page{size:8.5in 11in;margin:.25in}';
    echo 'body{font-family:Arial,sans-serif}';
    echo 'table{width:100%;border-collapse:collapse;font-size:9pt}';
    echo 'th,td{border:1px solid #666;padding:3px}';
    echo 'thead{display:table-header-group}';
    echo 'tr{page-break-inside:avoid}';
    echo 'h2,h3,p{margin:4px 0}';
    echo '</style></head><body>';

    echo '<h2>' . escapar($nombreEmpresa) . '</h2>';
    echo '<p>Fecha de generación del reporte: ' . escapar($fechaGeneracion) . '</p>';
    echo '<h3>' . ($vistaSinNombre ? 'Contratos inactivos sin nombre' : 'Reporte de clientes') . '</h3>';
    echo '<table><thead><tr>';
    echo '<th>Contrato</th><th>Razón social</th><th>Sector</th>';
    echo '<th>Ciudad</th><th>Estado</th><th>Estado Internet</th>';
    echo '<th>Meses morosos</th><th>Meses pendientes</th><th>Deuda</th>';
    echo '</tr></thead><tbody>';

    foreach ($clientes as $cliente) {
        echo '<tr>';
        echo '<td>' . escapar($cliente['Num_Cliente']) . '</td>';
        echo '<td>' . escapar($cliente['razonsocial']) . '</td>';
        echo '<td>' . escapar($cliente['txtsector']) . '</td>';
        echo '<td>' . escapar($cliente['txtciudad']) . '</td>';
        echo '<td>' . escapar($cliente['Estado_Cliente']) . '</td>';
        echo '<td>' . escapar($cliente['Estado_Cliente_Internet']) . '</td>';
        echo '<td>' . escapar(isset($cliente['MesesMorosos']) ? (int)$cliente['MesesMorosos'] : 0) . '</td>';
        echo '<td>' . escapar(isset($cliente['MesesPendientes']) ? $cliente['MesesPendientes'] : '') . '</td>';
        echo '<td>' . escapar(formatoMoneda(isset($cliente['Deuda']) ? $cliente['Deuda'] : 0)) . '</td>';
        echo '</tr>';
    }

    echo '</tbody><tfoot><tr>';
    echo '<th colspan="8">Total deuda según filtros</th>';
    echo '<th>' . escapar(formatoMoneda($totalDeuda)) . '</th>';
    echo '</tr></tfoot></table></body></html>';
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Listado de clientes - <?= escapar($nombreEmpresa) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .filtros-sectores {
            display: grid;
            grid-template-columns: repeat(4, minmax(160px, 1fr));
            gap: 8px 14px;
            max-height: 240px;
            overflow-y: auto;
            padding: 1rem;
            background: #fff;
            border: 1px solid #dee2e6;
            border-radius: .5rem;
        }
        .filtros-sectores .form-check { min-width: 0; }
        .filtros-sectores .form-check-label { overflow-wrap: anywhere; }
        .seleccionar-todos { font-weight: 600; }
        .table thead th { white-space: nowrap; }

        @media (max-width: 992px) {
            .filtros-sectores { grid-template-columns: repeat(3, minmax(150px, 1fr)); }
        }
        @media (max-width: 768px) {
            .filtros-sectores { grid-template-columns: repeat(2, minmax(140px, 1fr)); }
        }
        @media (max-width: 480px) {
            .filtros-sectores { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <header class="page-header text-white py-4 mb-4 shadow-sm">
        <div class="container">
            <h1 class="h2 mb-1"><?= escapar($nombreEmpresa) ?></h1>
            <p class="mb-1 opacity-75">Listado de clientes y contratos pendientes de asignación</p>
            <small class="opacity-75">Reporte generado: <?= escapar($fechaGeneracion) ?></small>
        </div>
    </header>

    <main class="container pb-5">
        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?= escapar($error) ?></div>
        <?php endif; ?>

        <section class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h2 class="h5 mb-0">Filtros</h2>
            </div>

            <div class="card-body">
                <form method="get" id="formulario-filtros">
                    <input type="hidden" name="buscar" value="1">

                    <div class="row g-3 align-items-end mb-4">
                        <div class="col-12 col-lg-4">
                            <label for="q" class="form-label">Buscar</label>
                            <input
                                id="q"
                                name="q"
                                type="search"
                                class="form-control"
                                maxlength="100"
                                value="<?= escapar($valorBusqueda) ?>"
                                placeholder="Número, razón social, sector o ciudad"
                            >
                            <div class="form-text">Los resultados se actualizan al escribir.</div>
                        </div>

                        <div class="col-12 col-sm-6 col-lg-2">
                            <label for="estado" class="form-label">Estado</label>
                            <select
                                id="estado"
                                name="estado"
                                class="form-select"
                                <?= $vistaSinNombre ? 'disabled' : '' ?>
                            >
                                <option value=""<?= $estadoFiltro === '' ? ' selected' : '' ?>>Todos</option>
                                <option value="Activo"<?= $estadoFiltro === 'Activo' ? ' selected' : '' ?>>Activos</option>
                                <option value="Inactivo"<?= $estadoFiltro === 'Inactivo' ? ' selected' : '' ?>>Inactivos</option>
                            </select>
                            <?php if ($vistaSinNombre): ?>
                                <input type="hidden" name="estado" value="Inactivo">
                            <?php endif; ?>
                        </div>

                        <div class="col-12 col-sm-6 col-lg-3">
                            <label for="vista" class="form-label">Tipo de listado</label>
                            <select id="vista" name="vista" class="form-select">
                                <option value="clientes"<?= !$vistaSinNombre ? ' selected' : '' ?>>
                                    Clientes (sin contratos inactivos sin nombre)
                                </option>
                                <option value="sin_nombre"<?= $vistaSinNombre ? ' selected' : '' ?>>
                                    Contratos inactivos sin nombre
                                </option>
                            </select>
                        </div>

                        <div class="col-12 col-lg-3">
                            <label class="form-label">Meses de morosidad</label>
                            <div class="input-group">
                                <select
                                    id="morosidad_operador"
                                    name="morosidad_operador"
                                    class="form-select"
                                    style="max-width: 90px"
                                    aria-label="Operador de morosidad"
                                >
                                    <?php foreach (array('=', '<=', '>=', '<', '>') as $operador): ?>
                                        <option
                                            value="<?= $operador ?>"
                                            <?= $operadorMorosidad === $operador ? ' selected' : '' ?>
                                        >
                                            <?= $operador ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                                <select
                                    id="morosidad_meses"
                                    name="morosidad_meses"
                                    class="form-select"
                                    aria-label="Cantidad de meses morosos"
                                >
                                    <?php for ($mes = 0; $mes <= 12; $mes++): ?>
                                        <option
                                            value="<?= $mes ?>"
                                            <?= $mesesMorosidad === $mes ? ' selected' : '' ?>
                                        >
                                            <?= $mes ?> <?= $mes === 1 ? 'mes' : 'meses' ?>
                                        </option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <fieldset class="mb-4">
                        <legend class="fs-6 fw-semibold mb-2">Sectores</legend>

                        <div class="mb-2">
                            <label for="buscar-sector" class="form-label">Buscar zona</label>
                            <input
                                type="search"
                                class="form-control form-control-sm"
                                id="buscar-sector"
                                placeholder="Escribe el nombre de una zona..."
                                autocomplete="off"
                            >
                        </div>

                        <div class="form-check seleccionar-todos mb-2">
                            <input type="checkbox" class="form-check-input" id="seleccionar-todos">
                            <label class="form-check-label" for="seleccionar-todos">
                                Seleccionar todas las zonas
                            </label>
                        </div>

                        <div class="filtros-sectores">
                            <?php foreach ($sectores as $indice => $sector): ?>
                                <div class="form-check sector-item">
                                    <input
                                        type="checkbox"
                                        class="form-check-input sector-checkbox"
                                        id="sector-<?= (int)$indice ?>"
                                        name="sector[]"
                                        value="<?= escapar($sector) ?>"
                                        <?= isset($sectoresSeleccionados[$sector]) ? ' checked' : '' ?>
                                    >
                                    <label class="form-check-label" for="sector-<?= (int)$indice ?>">
                                        <?= escapar($sector) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary">Filtrar</button>
                        <?php if ($operadorMorosidad === '=' && $mesesMorosidad === 0): ?>
                            <button
                                type="submit"
                                name="reporte_rifa"
                                value="1"
                                class="btn btn-info"
                            >
                                Ver participantes de la rifa con pago del mes actual
                            </button>
                        <?php endif; ?>
                        <button type="submit" name="exportar" value="excel" class="btn btn-success">
                            Exportar vista a Excel
                        </button>
                        <button type="submit" name="exportar" value="sin_nombre" class="btn btn-warning">
                            Excel de contratos sin nombre
                        </button>
                        <a href="AVATAR-Cable-tuy-whatsapp.php" class="btn btn-outline-secondary">Limpiar filtros</a>
                    </div>
                </form>
            </div>
        </section>

        <?php if (!$busquedaRealizada && !$error): ?>
            <div class="alert alert-info">
                Configura los filtros y pulsa <strong>Filtrar</strong> para ver los resultados.
            </div>
        <?php endif; ?>

        <?php if ($busquedaRealizada || $error): ?>
            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6">
                    <div class="card shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-secondary small">
                                <?= $vistaSinNombre ? 'Contratos inactivos sin nombre' : 'Clientes encontrados' ?>
                            </div>
                            <div class="fs-3 fw-semibold"><?= count($clientes) ?></div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-md-6">
                    <div class="card shadow-sm h-100 border-primary">
                        <div class="card-body">
                            <div class="text-secondary small">Total deuda según filtros</div>
                            <div class="fs-3 fw-bold text-primary">
                                <?= escapar(formatoMoneda($totalDeuda)) ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($busquedaRealizada && !$error): ?>
                <div class="mb-3">
                    <button
                        type="button"
                        class="btn btn-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#modalResumenMorosidad"
                    >
                        Ver torta de morosidad
                    </button>
                </div>

                <div
                    class="modal fade"
                    id="modalResumenMorosidad"
                    tabindex="-1"
                    aria-labelledby="tituloResumenMorosidad"
                    aria-hidden="true"
                >
                    <div class="modal-dialog modal-lg modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h2 class="modal-title fs-5" id="tituloResumenMorosidad">
                                    Distribución de meses morosos
                                </h2>

                                <?php if ($totalMesesGrafico > 0): ?>
                                    <button
                                        type="button"
                                        id="copiar-grafico-morosidad"
                                        class="btn btn-outline-success btn-sm ms-auto me-2"
                                        title="Copiar gráfico como imagen"
                                        aria-label="Copiar gráfico como imagen"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"
                                             viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                             stroke-width="1.8" aria-hidden="true">
                                            <rect x="3" y="4" width="14" height="15" rx="2"></rect>
                                            <circle cx="8" cy="9" r="1.5"></circle>
                                            <path d="m5 16 4-4 3 3 2-2 3 3"></path>
                                            <path d="M17 8h4v12H9v-1"></path>
                                        </svg>
                                    </button>
                                <?php endif; ?>

                                <button
                                    type="button"
                                    class="btn-close"
                                    data-bs-dismiss="modal"
                                    aria-label="Cerrar"
                                ></button>
                            </div>

                            <div class="modal-body">
                                <p class="text-secondary">
                                    Distribución de los clientes que coinciden con los filtros actuales.
                                    Los porcentajes se calculan sobre clientes con 0 a 12 meses morosos.
                                </p>

                                <?php if ($clientesFueraDeRango > 0): ?>
                                    <p class="small text-warning">
                                        <?= (int)$clientesFueraDeRango ?>
                                        cliente(s) con más de 12 meses no están incluidos en la torta.
                                    </p>
                                <?php endif; ?>

                                <?php if ($totalMesesGrafico > 0): ?>
                                    <div class="mx-auto mb-4" style="max-width: 460px;">
                                        <canvas
                                            id="graficoMorosidad"
                                            aria-label="Gráfico de torta de meses morosos"
                                            role="img"
                                        ></canvas>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-info">
                                        No hay clientes entre 0 y 12 meses morosos para mostrar.
                                    </div>
                                <?php endif; ?>

                                <div class="table-responsive">
                                    <table class="table table-sm table-striped align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Meses morosos</th>
                                                <th class="text-end">Clientes</th>
                                                <th class="text-end">Porcentaje</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php for ($mes = 0; $mes <= 12; $mes++): ?>
                                                <?php
                                                $cantidadMes = $resumenMorosidad[$mes];
                                                $porcentajeMes = $totalMesesGrafico > 0
                                                    ? ($cantidadMes / $totalMesesGrafico) * 100
                                                    : 0;
                                                ?>
                                                <tr>
                                                    <td><?= $mes ?> <?= $mes === 1 ? 'mes' : 'meses' ?></td>
                                                    <td class="text-end"><?= $cantidadMes ?></td>
                                                    <td class="text-end">
                                                        <?= number_format($porcentajeMes, 2, ',', '.') ?>%
                                                    </td>
                                                </tr>
                                            <?php endfor; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr class="fw-semibold">
                                                <td>Total incluido en la torta</td>
                                                <td class="text-end"><?= $totalMesesGrafico ?></td>
                                                <td class="text-end">
                                                    <?= $totalMesesGrafico > 0 ? '100,00%' : '0,00%' ?>
                                                </td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>

                                <div
                                    id="estado-copia-morosidad"
                                    class="small text-secondary mt-2"
                                    role="status"
                                    aria-live="polite"
                                ></div>
                            </div>

                            <div class="modal-footer">
                                <button
                                    type="button"
                                    class="btn btn-secondary"
                                    data-bs-dismiss="modal"
                                >
                                    Cerrar
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <section class="card shadow-sm">
                <div class="card-header bg-white py-3">
                    <h2 class="h5 mb-0">
                        <?php if ($reporteRifa): ?>
                            Participantes de la rifa con pago del mes actual
                        <?php else: ?>
                            <?= $vistaSinNombre ? 'Contratos para asignar' : 'Resultados' ?>
                        <?php endif; ?>
                    </h2>
                    <?php if ($reporteRifa): ?>
                        <small class="text-secondary">
                            Clientes con 0 meses vencidos y la factura del mes actual
                            saldada.
                        </small>
                    <?php elseif (!$vistaSinNombre): ?>
                        <small class="text-secondary">
                            Los contratos inactivos sin nombre se muestran aparte.
                        </small>
                    <?php endif; ?>
                </div>

                <div class="card-body border-bottom d-flex align-items-center gap-3">
                    <button type="button" class="btn btn-success" id="enviar-lista-whatsapp">
                        Enviar lista filtrada
                    </button>
                    <input
                        type="hidden"
                        id="csrf-whatsapp"
                        value="<?= escapar($_SESSION['csrf']) ?>"
                    >
                    <span id="estado-whatsapp" role="status" aria-live="polite"></span>
                </div>

                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Contrato</th>
                                <th>Razón social</th>
                                <th>Sector</th>
                                <th>Ciudad</th>
                                <th>Estado</th>
                                <th>Estado Internet</th>
                                <th>Meses morosos</th>
                                <th>Meses pendientes</th>
                                <th class="text-end">Deuda</th>
                                <th>Mensaje</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($clientes as $cliente): ?>
                                <?php
                                $meses = (int)(isset($cliente['MesesMorosos'])
                                    ? $cliente['MesesMorosos']
                                    : 0);

                                if ($meses === 0) {
                                    $claseMorosidad = 'text-bg-success';
                                } elseif ($meses === 1) {
                                    $claseMorosidad = 'text-bg-warning';
                                } elseif ($meses <= 3) {
                                    $claseMorosidad = 'text-bg-danger';
                                } else {
                                    $claseMorosidad = 'text-bg-dark';
                                }

                                $nombreCliente = trim((string)$cliente['razonsocial']);
                                $mesesPendientes = trim((string)(
                                    isset($cliente['MesesPendientes'])
                                        ? $cliente['MesesPendientes']
                                        : ''
                                ));

                                if ($nombreCliente === '') {
                                    $nombreCliente = 'Cliente';
                                }

                                $deuda = isset($cliente['Deuda'])
                                    ? (float)$cliente['Deuda']
                                    : 0;

                                $montoMensaje = number_format($deuda, 2, ',', '.');
                                $montoMensaje = preg_replace('/,00$/', '', $montoMensaje);
                                $primerMesPendiente = '';

                                if ($mesesPendientes !== '') {
                                    $mesesSeparados = explode(',', $mesesPendientes);
                                    $primerMesPendiente = trim($mesesSeparados[0]);
                                    $primerMesPendiente = preg_replace(
                                        '/\s+[0-9]{4}$/',
                                        '',
                                        $primerMesPendiente
                                    );
                                    $primerMesPendiente = ucfirst(strtolower($primerMesPendiente));
                                }

                                $mensajeWhatsApp = '';

                                if ($meses === 1) {
                                    $nombreMesMensaje = $primerMesPendiente !== ''
                                        ? $primerMesPendiente
                                        : 'mes pendiente';

                                    $mensajeWhatsApp =
                                        'Hola *' . $nombreCliente . "*\n\n" .
                                        'CableTuy te RECUERDA que tienes vencida tu cuota del mes de ' .
                                        $nombreMesMensaje . ' $' . $montoMensaje . "\n\n" .
                                        'Lo invitamos a realizar su pago para seguir disfrutando del Servicio' .
                                        "\n\n" .
                                        "Pago móvil Comercio\n" .
                                        "0134\n" .
                                        "RIF. 30.438.1034\n" .
                                        "0412-7549488";
                                } elseif ($meses >= 2) {
                                    $mensajeWhatsApp =
                                        '*Cable Tuy* te informa,' . "\n\n" .
                                        '*Cliente:* ' . $nombreCliente . "\n\n" .
                                        'Que estás para CORTE, porque tienes un SALDO vencido de' . "\n" .
                                        '$ ' . number_format($deuda, 2, '.', '') .
                                        ' (' . $meses . ' ' .
                                        ($meses === 1 ? 'mes' : 'meses') . ").\n\n" .
                                        'EVITA el pago de *$ 10,00*' . "\n" .
                                        'de RECONEXIÓN, efectúa el PAGO MÓVIL o pasa por nuestras oficinas.';
                                }

                                $numeroWhatsApp = normalizarTelefonoWhatsApp(
                                    isset($cliente['Telefono_Habitacion'])
                                        ? $cliente['Telefono_Habitacion']
                                        : ''
                                );
                                ?>
                                <tr>
                                    <td><?= escapar($cliente['Num_Cliente']) ?></td>
                                    <td><?= escapar($cliente['razonsocial']) ?></td>
                                    <td><?= escapar($cliente['txtsector']) ?></td>
                                    <td><?= escapar($cliente['txtciudad']) ?></td>
                                    <td>
                                        <span class="badge <?= $cliente['Estado_Cliente'] === 'Activo'
                                            ? 'text-bg-success'
                                            : 'text-bg-secondary' ?>">
                                            <?= escapar($cliente['Estado_Cliente']) ?>
                                        </span>
                                    </td>
                                    <td><?= escapar($cliente['Estado_Cliente_Internet']) ?></td>
                                    <td>
                                        <span class="badge <?= $claseMorosidad ?>">
                                            <?= $meses ?> <?= $meses === 1 ? 'mes' : 'meses' ?>
                                        </span>
                                    </td>
                                    <td><?= escapar($mesesPendientes !== '' ? $mesesPendientes : '—') ?></td>
                                    <td class="text-end text-nowrap">
                                        <?= escapar(formatoMoneda($deuda)) ?>
                                    </td>
                                    <td>
                                        <?php if ($meses > 0): ?>
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-success copiar-mensaje"
                                                data-mensaje="<?= escapar($mensajeWhatsApp) ?>"
                                            >
                                                Copiar mensaje
                                            </button>
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-success enviar-whatsapp"
                                                data-telefono="<?= escapar(
                                                    $numeroWhatsApp === false ? '' : $numeroWhatsApp
                                                ) ?>"
                                                data-mensaje="<?= escapar($mensajeWhatsApp) ?>"
                                                <?= $numeroWhatsApp === false
                                                    ? 'disabled title="No se encontró un número válido"'
                                                    : '' ?>
                                            >
                                                Enviar WhatsApp
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (count($clientes) === 0): ?>
                                <tr>
                                    <td colspan="10" class="text-center text-secondary py-4">
                                        <?= $error
                                            ? 'Sin resultados disponibles.'
                                            : 'No se encontraron contratos para estos filtros.' ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        (function () {
            var seleccionarTodos = document.getElementById('seleccionar-todos');
            var sectores = document.querySelectorAll('.sector-checkbox');
            var elementosSector = document.querySelectorAll('.sector-item');
            var campoBuscarSector = document.getElementById('buscar-sector');

            var formulario = document.getElementById('formulario-filtros');
            var campoBusqueda = document.getElementById('q');
            var temporizadorBusqueda = null;
            var botonesCopiarMensaje = document.querySelectorAll('.copiar-mensaje');
            var botonesWhatsApp = document.querySelectorAll('.enviar-whatsapp');
            var botonListaWhatsApp = document.getElementById('enviar-lista-whatsapp');
            var estadoWhatsApp = document.getElementById('estado-whatsapp');

            function normalizarTexto(texto) {
                texto = texto.toLowerCase().trim();

                if (typeof texto.normalize === 'function') {
                    texto = texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
                }

                return texto;
            }

            if (campoBuscarSector) {
                campoBuscarSector.addEventListener('input', function () {
                    var busquedaSector = normalizarTexto(campoBuscarSector.value);

                    for (var i = 0; i < elementosSector.length; i++) {
                        var nombreSector = normalizarTexto(elementosSector[i].textContent);

                        elementosSector[i].style.display =
                            nombreSector.indexOf(busquedaSector) !== -1 ? '' : 'none';
                    }
                });
            }

            function mostrarMensajeCopiado(boton) {
                var textoOriginal = boton.textContent;
                boton.textContent = 'Copiado';

                window.setTimeout(function () {
                    boton.textContent = textoOriginal;
                }, 2000);
            }

            function mostrarMensajeParaCopiar(mensaje) {
                window.prompt(
                    'No se pudo copiar automáticamente. Copia el mensaje:',
                    mensaje
                );
            }

            function copiarMensaje(boton) {
                var mensaje = boton.getAttribute('data-mensaje');

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(mensaje).then(function () {
                        mostrarMensajeCopiado(boton);
                    }, function () {
                        mostrarMensajeParaCopiar(mensaje);
                    });

                    return;
                }

                var campoTemporal = document.createElement('textarea');
                campoTemporal.value = mensaje;
                campoTemporal.setAttribute('readonly', 'readonly');
                campoTemporal.style.position = 'fixed';
                campoTemporal.style.left = '-9999px';

                document.body.appendChild(campoTemporal);
                campoTemporal.select();

                var copiado = document.execCommand('copy');
                document.body.removeChild(campoTemporal);

                if (copiado) {
                    mostrarMensajeCopiado(boton);
                } else {
                    mostrarMensajeParaCopiar(mensaje);
                }
            }

            if (seleccionarTodos) {
                function actualizarSeleccionTodos() {
                    var marcados = 0;

                    for (var i = 0; i < sectores.length; i++) {
                        if (sectores[i].checked) {
                            marcados++;
                        }
                    }

                    seleccionarTodos.checked =
                        marcados === sectores.length && sectores.length > 0;

                    seleccionarTodos.indeterminate =
                        marcados > 0 && marcados < sectores.length;
                }

                seleccionarTodos.addEventListener('change', function () {
                    /* Selecciona también las zonas ocultas por el buscador. */
                    for (var i = 0; i < sectores.length; i++) {
                        sectores[i].checked = seleccionarTodos.checked;
                    }

                    seleccionarTodos.indeterminate = false;
                });

                for (var i = 0; i < sectores.length; i++) {
                    sectores[i].addEventListener('change', actualizarSeleccionTodos);
                }

                actualizarSeleccionTodos();
            }

            for (var j = 0; j < botonesCopiarMensaje.length; j++) {
                botonesCopiarMensaje[j].addEventListener('click', function () {
                    copiarMensaje(this);
                });
            }

            function enviarWhatsApp(boton) {
                var cuerpo = 'accion=enviar_whatsapp'
                    + '&csrf=' + encodeURIComponent(
                        document.getElementById('csrf-whatsapp').value
                    )
                    + '&telefono=' + encodeURIComponent(
                        boton.getAttribute('data-telefono')
                    )
                    + '&mensaje=' + encodeURIComponent(
                        boton.getAttribute('data-mensaje')
                    );

                return fetch(window.location.pathname, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                    },
                    body: cuerpo
                }).then(function (respuesta) {
                    return respuesta.json().then(function (datos) {
                        if (!respuesta.ok || !datos.success) {
                            throw new Error(datos.message || 'Falló el envío.');
                        }
                        return datos;
                    });
                });
            }

            for (var k = 0; k < botonesWhatsApp.length; k++) {
                botonesWhatsApp[k].addEventListener('click', function () {
                    var boton = this;
                    boton.disabled = true;
                    boton.textContent = 'Enviando...';

                    enviarWhatsApp(boton).then(function () {
                        boton.dataset.enviado = '1';
                        boton.textContent = 'Enviado';
                        if (estadoWhatsApp) {
                            estadoWhatsApp.textContent = 'Mensaje enviado.';
                        }
                    }).catch(function (error) {
                        boton.disabled = false;
                        boton.textContent = 'Reintentar';
                        if (estadoWhatsApp) {
                            estadoWhatsApp.textContent = error.message;
                        }
                    });
                });
            }

            function esperar(ms) {
                return new Promise(function (resolver) {
                    window.setTimeout(resolver, ms);
                });
            }

            if (botonListaWhatsApp) {
                botonListaWhatsApp.addEventListener('click', async function () {
                    var botones = Array.prototype.slice.call(
                        document.querySelectorAll(
                            '.enviar-whatsapp:not(:disabled):not([data-enviado="1"])'
                        )
                    );

                    if (botones.length === 0) {
                        estadoWhatsApp.textContent =
                            'No hay mensajes listos para enviar en este listado.';
                        return;
                    }

                    if (!window.confirm(
                        'Se enviarán ' + botones.length
                        + ' mensajes del listado, con 30 segundos entre cada uno. ¿Continuar?'
                    )) {
                        return;
                    }

                    botonListaWhatsApp.disabled = true;
                    botones.forEach(function (boton) {
                        boton.disabled = true;
                    });

                    var enviados = 0;
                    var fallidos = 0;

                    for (var i = 0; i < botones.length; i++) {
                        estadoWhatsApp.textContent =
                            'Enviando ' + (i + 1) + ' de ' + botones.length + '...';

                        try {
                            await enviarWhatsApp(botones[i]);
                            botones[i].dataset.enviado = '1';
                            botones[i].textContent = 'Enviado';
                            enviados++;
                        } catch (error) {
                            botones[i].textContent = 'Reintentar';
                            fallidos++;
                        }

                        if (i < botones.length - 1) {
                            await esperar(30000);
                        }
                    }

                    botones.forEach(function (boton) {
                        if (boton.dataset.enviado !== '1') {
                            boton.disabled = false;
                        }
                    });

                    estadoWhatsApp.textContent =
                        'Proceso terminado. Enviados: ' + enviados
                        + '; fallidos: ' + fallidos + '.';
                    botonListaWhatsApp.disabled = false;
                });
            }

            if (campoBusqueda && formulario) {
                campoBusqueda.addEventListener('input', function () {
                    window.clearTimeout(temporizadorBusqueda);
                    temporizadorBusqueda = window.setTimeout(function () {
                        formulario.submit();
                    }, 500);
                });
            }

            var canvas = document.getElementById('graficoMorosidad');
            var modal = document.getElementById('modalResumenMorosidad');
            var botonCopiar = document.getElementById('copiar-grafico-morosidad');
            var estadoCopia = document.getElementById('estado-copia-morosidad');
            var grafico = null;

            if (!canvas || !modal || typeof Chart === 'undefined') {
                return;
            }

            var cantidades = <?= json_encode(array_values($resumenMorosidad)) ?>;
            var total = <?= (int)$totalMesesGrafico ?>;
            var etiquetas = [];
            var colores = [
                '#198754', '#ffc107', '#dc3545', '#fd7e14', '#6f42c1',
                '#0d6efd', '#20c997', '#6610f2', '#d63384', '#0dcaf0',
                '#6c757d', '#495057', '#212529'
            ];

            for (var mes = 0; mes <= 12; mes++) {
                etiquetas.push(mes + (mes === 1 ? ' mes' : ' meses'));
            }

            function mostrarEstadoCopia(texto) {
                if (estadoCopia) {
                    estadoCopia.textContent = texto;
                }
            }

            function descargarImagen(blob) {
                var url = URL.createObjectURL(blob);
                var enlace = document.createElement('a');

                enlace.href = url;
                enlace.download = 'reporte-morosidad.png';
                document.body.appendChild(enlace);
                enlace.click();
                document.body.removeChild(enlace);

                window.setTimeout(function () {
                    URL.revokeObjectURL(url);
                }, 1000);

                mostrarEstadoCopia('Imagen descargada. Puedes adjuntarla en WhatsApp.');
                botonCopiar.disabled = false;
            }

            function copiarImagen(blob) {
                if (
                    navigator.clipboard &&
                    navigator.clipboard.write &&
                    typeof ClipboardItem !== 'undefined'
                ) {
                    try {
                        navigator.clipboard.write([
                            new ClipboardItem({ 'image/png': blob })
                        ]).then(function () {
                            mostrarEstadoCopia(
                                'Imagen copiada. Ya puedes pegarla en WhatsApp.'
                            );
                            botonCopiar.disabled = false;
                        }, function () {
                            descargarImagen(blob);
                        });
                    } catch (error) {
                        descargarImagen(blob);
                    }
                } else {
                    descargarImagen(blob);
                }
            }

            function prepararImagen() {
                if (!grafico) {
                    mostrarEstadoCopia('El gráfico aún no está listo.');
                    botonCopiar.disabled = false;
                    return;
                }

                var imagenGrafico = new Image();

                imagenGrafico.onload = function () {
                    var salida = document.createElement('canvas');
                    var contexto = salida.getContext('2d');

                    salida.width = 1200;
                    salida.height = 760;

                    contexto.fillStyle = '#f5f7fb';
                    contexto.fillRect(0, 0, salida.width, salida.height);

                    contexto.fillStyle = '#0d6efd';
                    contexto.fillRect(0, 0, salida.width, 18);

                    contexto.fillStyle = '#ffffff';
                    contexto.fillRect(35, 45, 1130, 680);
                    contexto.strokeStyle = '#cfe2ff';
                    contexto.lineWidth = 3;
                    contexto.strokeRect(35, 45, 1130, 680);

                    contexto.textAlign = 'center';
                    contexto.fillStyle = '#495057';
                    contexto.font = 'bold 34px Arial, sans-serif';
                    contexto.fillText(
                        'Cable Tuy C.A. | Reporte de morosidad',
                        600,
                        105
                    );

                    contexto.drawImage(imagenGrafico, 55, 135, 560, 520);

                    contexto.textAlign = 'left';
                    contexto.fillStyle = '#495057';
                    contexto.font = 'bold 24px Arial, sans-serif';
                    contexto.fillText('Detalle por meses', 660, 165);

                    contexto.font = '20px Arial, sans-serif';

                    for (var i = 0; i <= 12; i++) {
                        var porcentaje = total > 0
                            ? (cantidades[i] / total * 100).toFixed(2)
                            : '0.00';
                        var y = 210 + (i * 34);

                        contexto.fillStyle = colores[i];
                        contexto.fillRect(660, y - 17, 15, 15);

                        contexto.fillStyle = '#495057';
                        contexto.fillText(
                            etiquetas[i] + ': ' + cantidades[i] +
                                ' cliente(s) — ' + porcentaje + '%',
                            688,
                            y
                        );
                    }

                    salida.toBlob(function (blob) {
                        if (!blob) {
                            mostrarEstadoCopia('No se pudo generar la imagen.');
                            botonCopiar.disabled = false;
                            return;
                        }

                        copiarImagen(blob);
                    }, 'image/png');
                };

                imagenGrafico.onerror = function () {
                    mostrarEstadoCopia('No se pudo preparar el gráfico como imagen.');
                    botonCopiar.disabled = false;
                };

                imagenGrafico.src = grafico.toBase64Image();
            }

            modal.addEventListener('shown.bs.modal', function () {
                if (total <= 0) {
                    return;
                }

                if (!grafico) {
                    grafico = new Chart(canvas, {
                        type: 'pie',
                        data: {
                            labels: etiquetas,
                            datasets: [{
                                data: cantidades,
                                backgroundColor: colores,
                                borderColor: '#ffffff',
                                borderWidth: 2
                            }]
                        },
                        options: {
                            responsive: true,
                            animation: false,
                            plugins: {
                                legend: {
                                    position: 'bottom'
                                },
                                tooltip: {
                                    callbacks: {
                                        label: function (contexto) {
                                            var cantidad = contexto.raw || 0;
                                            var porcentaje = total > 0
                                                ? (cantidad / total * 100).toFixed(2)
                                                : '0.00';

                                            return contexto.label + ': ' +
                                                cantidad + ' cliente(s) (' +
                                                porcentaje + '%)';
                                        }
                                    }
                                }
                            }
                        }
                    });
                } else {
                    grafico.resize();
                }
            });

            if (botonCopiar) {
                botonCopiar.addEventListener('click', function () {
                    if (!grafico) {
                        mostrarEstadoCopia('Abre el gráfico y vuelve a intentar.');
                        return;
                    }

                    botonCopiar.disabled = true;
                    mostrarEstadoCopia('Preparando imagen...');
                    prepararImagen();
                });
            }
        }());
    </script>
</body>
</html>