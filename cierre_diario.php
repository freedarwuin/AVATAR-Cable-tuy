<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

function escaparCierre($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('d/m/Y H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatoMonedaCierre($valor)
{
    return number_format(is_numeric($valor) ? (float)$valor : 0, 2, ',', '.');
}

function fechaValidaCierre($fecha)
{
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $fecha, $partes)) {
        return false;
    }
    return checkdate((int)$partes[2], (int)$partes[3], (int)$partes[1]);
}

function expresionRifNormalizadoCierre($columna)
{
    $limpio = "REPLACE(REPLACE(REPLACE(UPPER(LTRIM(RTRIM("
        . $columna
        . "))), ' ', ''), '-', ''), '.', '')";

    return "(CASE
        WHEN LEFT(" . $limpio . ", 1) IN ('V', 'E', 'J', 'G')
        THEN SUBSTRING(" . $limpio . ", 2, 255)
        ELSE " . $limpio . "
    END)";
}

function mesConceptoCierre($fecha)
{
    if ($fecha instanceof DateTimeInterface) {
        $numeroMes = (int)$fecha->format('n');
    } else {
        $marcaTiempo = strtotime((string)$fecha);
        if ($marcaTiempo === false) {
            return '';
        }
        $numeroMes = (int)date('n', $marcaTiempo);
    }

    $meses = array(
        1 => 'ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO',
        'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'
    );

    return isset($meses[$numeroMes]) ? $meses[$numeroMes] : '';
}

function conceptoPagadoCierre($concepto, $codigo, $fechaFactura)
{
    $concepto = trim((string)$concepto);
    if ($concepto === '') {
        $concepto = 'Concepto ' . trim((string)$codigo);
    }

    if (strtolower($concepto) === 'mensualidad') {
        $mes = mesConceptoCierre($fechaFactura);
        if ($mes !== '') {
            $concepto .= ' - ' . $mes;
        }
    }

    return $concepto;
}

$fechaHoy = date('Y-m-d');
$fechaDesde = isset($_GET['fecha_desde']) ? trim((string)$_GET['fecha_desde']) : $fechaHoy;
$fechaHasta = isset($_GET['fecha_hasta']) ? trim((string)$_GET['fecha_hasta']) : $fechaHoy;
$cobradorSeleccionado = isset($_GET['cobrador']) ? trim((string)$_GET['cobrador']) : '';
$numCliente = isset($_GET['num_cliente']) ? trim((string)$_GET['num_cliente']) : '';
$rifCedula = isset($_GET['rif_cedula']) ? trim((string)$_GET['rif_cedula']) : '';

$rifCedulaNormalizado = strtoupper(
    preg_replace('/[^A-Z0-9]/', '', $rifCedula)
);
if (
    $rifCedulaNormalizado !== '' &&
    in_array(substr($rifCedulaNormalizado, 0, 1), array('V', 'E', 'J', 'G'), true)
) {
    $rifCedulaNormalizado = substr($rifCedulaNormalizado, 1);
}

$busquedaRealizada = isset($_GET['generar']) || isset($_GET['exportar']);
$mostrarZonas = !$busquedaRealizada || isset($_GET['mostrar_zonas']);
$exportarExcel = isset($_GET['exportar']) && $_GET['exportar'] === 'excel';
$exportarResumen = isset($_GET['exportar']) && $_GET['exportar'] === 'resumen';

$error = null;
$clientes = array();
$desglosePorRecibo = array();
$cobradores = array();
$totalMontoUsd = 0;
$totalDescuento = 0;
$totalMontoRegistro = 0;

if (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    $consultaCobradores = sqlsrv_query(
        $conn,
        "SELECT codcobrador, nomcobrador
         FROM dbo.cobrador
         ORDER BY nomcobrador ASC, codcobrador ASC"
    );

    if ($consultaCobradores === false) {
        error_log('Error SQL al consultar cobradores: ' . print_r(sqlsrv_errors(), true));
        $error = 'No se pudo cargar la lista de cobradores.';
    } else {
        while ($filaCobrador = sqlsrv_fetch_array($consultaCobradores, SQLSRV_FETCH_ASSOC)) {
            $cobradores[] = $filaCobrador;
        }
        sqlsrv_free_stmt($consultaCobradores);
    }

    if ($busquedaRealizada && !$error) {
        if (!fechaValidaCierre($fechaDesde) || !fechaValidaCierre($fechaHasta)) {
            $error = 'Indica fechas válidas para generar el reporte.';
        } elseif ($fechaDesde > $fechaHasta) {
            $error = 'La fecha desde no puede ser posterior a la fecha hasta.';
        } elseif (strlen($cobradorSeleccionado) > 100) {
            $error = 'El cobrador seleccionado no es válido.';
        } elseif (strlen($numCliente) > 100) {
            $error = 'El número de cliente no es válido.';
        } elseif (strlen($rifCedula) > 100 || ($rifCedula !== '' && $rifCedulaNormalizado === '')) {
            $error = 'El RIF/Cédula no es válido.';
        } else {
            $sql = "
                SELECT r.Numero_Recibo, r.Num_Cliente,
                       LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                       LTRIM(RTRIM(c.rifced)) AS rifced,
                       LTRIM(RTRIM(c.txtsector)) AS deszona,
                       r.Fecha_Ingreso,
                       LTRIM(RTRIM(cob.nomcobrador)) AS cobrador,
                       LTRIM(RTRIM(r.nrocontrol)) AS nrocontrol,
                       ISNULL(moneda.MontoUSD, 0) AS MontoUSD,
                       ISNULL(descuentos.Descuento, 0) AS Descuento,
                       ISNULL(r.Monto_Recibo, 0) AS Monto_Registro
                FROM dbo.recibos AS r
                LEFT JOIN dbo.clientes AS c ON c.Num_Cliente = r.Num_Cliente
                LEFT JOIN dbo.cobrador AS cob ON cob.codcobrador = r.codcobrador
                LEFT JOIN (
                    SELECT Numero_Recibo,
                           SUM(ISNULL(Monto_MExtranjera, 0)) AS MontoUSD
                    FROM dbo.detrecibos
                    GROUP BY Numero_Recibo
                ) AS moneda ON moneda.Numero_Recibo = r.Numero_Recibo
                LEFT JOIN (
                    SELECT nr.Numero_Recibo,
                           SUM(ISNULL(n.notdescto, 0)) AS Descuento
                    FROM dbo.notasrecibos AS nr
                    INNER JOIN dbo.notascobro AS n ON n.notnro = nr.Numero_Documento
                    GROUP BY nr.Numero_Recibo
                ) AS descuentos ON descuentos.Numero_Recibo = r.Numero_Recibo
                WHERE r.Fecha_Ingreso >= CAST(? AS date)
                  AND r.Fecha_Ingreso < DATEADD(day, 1, CAST(? AS date))
                  AND r.estadorecibo = 'V'
            ";

            $parametros = array($fechaDesde, $fechaHasta);

            if ($cobradorSeleccionado !== '') {
                $sql .= ' AND r.codcobrador = ?';
                $parametros[] = $cobradorSeleccionado;
            }
            if ($numCliente !== '') {
                $sql .= ' AND LTRIM(RTRIM(CAST(r.Num_Cliente AS NVARCHAR(100)))) = ?';
                $parametros[] = $numCliente;
            }
            if ($rifCedula !== '') {
                $sql .= ' AND ' . expresionRifNormalizadoCierre('c.rifced') . ' = ?';
                $parametros[] = $rifCedulaNormalizado;
            }

            $sql .= ' ORDER BY r.Fecha_Ingreso, r.Numero_Recibo';
            $consulta = sqlsrv_query($conn, $sql, $parametros);

            if ($consulta === false) {
                error_log('Error SQL al generar el cierre diario: ' . print_r(sqlsrv_errors(), true));
                $error = 'Ocurrió un error al consultar los recibos del cierre.';
            } else {
                while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                    $clientes[] = $fila;
                    $totalMontoUsd += (float)$fila['MontoUSD'];
                    $totalDescuento += (float)$fila['Descuento'];
                    $totalMontoRegistro += (float)$fila['Monto_Registro'];
                }
                sqlsrv_free_stmt($consulta);

                $totalMontoUsd = round($totalMontoUsd, 2);
                $totalDescuento = round($totalDescuento, 2);
                $totalMontoRegistro = round($totalMontoRegistro, 2);
            }

            if (!$error) {
                $sqlDetalle = "
                    SELECT r.Numero_Recibo,
                           nr.Numero_Documento,
                           nr.Monto_Aplicado,
                           nm.notfching AS FechaFactura,
                           dn.lineafactura,
                           dn.codconcep,
                           cp.condesc AS Concepto,
                           dn.subtotal,
                           dn.porcimpuesto AS PorcentajeIVA,
                           ROUND(ISNULL(dn.subtotal, 0)
                               * ISNULL(dn.porcimpuesto, 0) / 100.0, 2) AS MontoIVA,
                           dn.dsctosubtotal,
                           dn.ncrsubtotal,
                           ROUND(ISNULL(dn.subtotal, 0)
                               + (ISNULL(dn.subtotal, 0)
                               * ISNULL(dn.porcimpuesto, 0) / 100.0)
                               - ISNULL(dn.dsctosubtotal, 0)
                               - ISNULL(dn.ncrsubtotal, 0), 2) AS TotalConIVA
                    FROM dbo.recibos AS r
                    INNER JOIN dbo.notasrecibos AS nr
                        ON nr.Numero_Recibo = r.Numero_Recibo
                    INNER JOIN dbo.detnotascobro AS dn
                        ON dn.notnro = nr.Numero_Documento
                    LEFT JOIN dbo.notasmensuales AS nm
                        ON nm.notnromensual = dn.notnromensual
                    LEFT JOIN dbo.conceptospago AS cp
                        ON cp.codconcep = dn.codconcep
                    WHERE r.Fecha_Ingreso >= CAST(? AS date)
                      AND r.Fecha_Ingreso < DATEADD(day, 1, CAST(? AS date))
                      AND r.estadorecibo = 'V'
                ";

                $parametrosDetalle = array($fechaDesde, $fechaHasta);

                if ($cobradorSeleccionado !== '') {
                    $sqlDetalle .= ' AND r.codcobrador = ?';
                    $parametrosDetalle[] = $cobradorSeleccionado;
                }
                if ($numCliente !== '') {
                    $sqlDetalle .= ' AND LTRIM(RTRIM(CAST(r.Num_Cliente AS NVARCHAR(100)))) = ?';
                    $parametrosDetalle[] = $numCliente;
                }
                if ($rifCedula !== '') {
                    $sqlDetalle .= ' AND EXISTS (
                        SELECT 1
                        FROM dbo.clientes AS clienteFiltro
                        WHERE clienteFiltro.Num_Cliente = r.Num_Cliente
                          AND ' . expresionRifNormalizadoCierre('clienteFiltro.rifced') . ' = ?
                    )';
                    $parametrosDetalle[] = $rifCedulaNormalizado;
                }

                $sqlDetalle .= ' ORDER BY r.Numero_Recibo, nr.Numero_Documento, dn.lineafactura';
                $consultaDetalle = sqlsrv_query($conn, $sqlDetalle, $parametrosDetalle);

                if ($consultaDetalle === false) {
                    error_log('Error SQL al consultar desglose de recibos: ' . print_r(sqlsrv_errors(), true));
                    $error = 'Se consultaron los recibos, pero ocurrió un error al cargar el detalle de lo pagado.';
                } else {
                    while ($filaDetalle = sqlsrv_fetch_array($consultaDetalle, SQLSRV_FETCH_ASSOC)) {
                        $numeroRecibo = (string)$filaDetalle['Numero_Recibo'];
                        $numeroDocumento = (string)$filaDetalle['Numero_Documento'];

                        if (!isset($desglosePorRecibo[$numeroRecibo])) {
                            $desglosePorRecibo[$numeroRecibo] = array();
                        }
                        if (!isset($desglosePorRecibo[$numeroRecibo][$numeroDocumento])) {
                            $desglosePorRecibo[$numeroRecibo][$numeroDocumento] = array(
                                'resumen' => $filaDetalle,
                                'conceptos' => array()
                            );
                        }
                        $desglosePorRecibo[$numeroRecibo][$numeroDocumento]['conceptos'][] = $filaDetalle;
                    }
                    sqlsrv_free_stmt($consultaDetalle);
                }
            }
        }
    }
}

/* Exportación resumida: una fila por recibo, conceptos agrupados en una celda. */
if ($exportarResumen && !$error) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="resumen_cierre_diario_' . $fechaDesde . '_' . $fechaHasta . '.xls"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8">';
    echo '<style>body{font-family:Arial,sans-serif}table{border-collapse:collapse;font-size:10pt}';
    echo 'th,td{border:1px solid #666;padding:4px}th{background:#e9ecef}</style>';
    echo '</head><body>';
    echo '<h2>Cable Tuy C.A. - Resumen de cobranza</h2>';
    echo '<p>Desde: ' . escaparCierre($fechaDesde) .
        ' &nbsp; Hasta: ' . escaparCierre($fechaHasta) . '</p>';
    echo '<table><thead><tr>';
    echo '<th>Num Cliente</th><th>Zona</th><th>Razón social</th>';
    echo '<th>Fecha ingreso</th><th>Monto registro</th><th>Concepto pagado</th>';
    echo '</tr></thead><tbody>';

    foreach ($clientes as $cliente) {
        $numeroRecibo = (string)$cliente['Numero_Recibo'];
        $conceptosPagados = array();

        if (isset($desglosePorRecibo[$numeroRecibo])) {
            foreach ($desglosePorRecibo[$numeroRecibo] as $documento) {
                foreach ($documento['conceptos'] as $detalle) {
                    $conceptosPagados[] = conceptoPagadoCierre(
                        $detalle['Concepto'],
                        $detalle['codconcep'],
                        $detalle['FechaFactura']
                    );
                }
            }
        }

        $conceptosPagados = array_values(array_unique($conceptosPagados));
        $conceptoResumen = count($conceptosPagados) > 0
            ? implode(', ', $conceptosPagados)
            : 'Sin detalle de conceptos';

        echo '<tr>';
        echo '<td>' . escaparCierre($cliente['Num_Cliente']) . '</td>';
        echo '<td>' . escaparCierre($cliente['deszona']) . '</td>';
        echo '<td>' . escaparCierre($cliente['razonsocial']) . '</td>';
        echo '<td>' . escaparCierre($cliente['Fecha_Ingreso']) . '</td>';
        echo '<td>' . escaparCierre(formatoMonedaCierre($cliente['Monto_Registro'])) . '</td>';
        echo '<td>' . escaparCierre($conceptoResumen) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></body></html>';
    exit;
}

if ($exportarExcel && !$error) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cierre_diario_' . $fechaDesde . '_' . $fechaHasta . '.xls"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8">
          <style>body{font-family:Arial,sans-serif}table{border-collapse:collapse;font-size:10pt}
          th,td{border:1px solid #666;padding:4px}th{background:#e9ecef}</style>
          </head><body>';
    echo '<h2>Cable Tuy C.A. - Cuadre diario de cobranza</h2>';
    echo '<p>Desde: ' . escaparCierre($fechaDesde) . ' hasta: ' . escaparCierre($fechaHasta);

    if ($numCliente !== '') {
        echo ' | Num Cliente: ' . escaparCierre($numCliente);
    }
    if ($rifCedula !== '') {
        echo ' | RIF/Cédula: ' . escaparCierre($rifCedula);
    }

    echo '</p><table><thead><tr><th>Num Cliente</th>';
    if ($mostrarZonas) {
        echo '<th>Zona</th>';
    }
    echo '<th>Razón social</th><th>RIF/Cédula</th><th>Fecha ingreso</th>';
    echo '<th>Cobrador</th><th>Nro. control</th><th>Monto USD</th>';
    echo '<th>Descuento</th><th>Monto registro</th></tr></thead><tbody>';

    foreach ($clientes as $cliente) {
        echo '<tr><td>' . escaparCierre($cliente['Num_Cliente']) . '</td>';
        if ($mostrarZonas) {
            echo '<td>' . escaparCierre($cliente['deszona']) . '</td>';
        }
        echo '<td>' . escaparCierre($cliente['razonsocial']) . '</td>';
        echo '<td>' . escaparCierre($cliente['rifced']) . '</td>';
        echo '<td>' . escaparCierre($cliente['Fecha_Ingreso']) . '</td>';
        echo '<td>' . escaparCierre($cliente['cobrador']) . '</td>';
        echo '<td>' . escaparCierre($cliente['nrocontrol']) . '</td>';
        echo '<td>' . escaparCierre(formatoMonedaCierre($cliente['MontoUSD'])) . '</td>';
        echo '<td>' . escaparCierre(formatoMonedaCierre($cliente['Descuento'])) . '</td>';
        echo '<td>' . escaparCierre(formatoMonedaCierre($cliente['Monto_Registro'])) . '</td></tr>';

        $numeroRecibo = (string)$cliente['Numero_Recibo'];
        echo '<tr><td colspan="' . ($mostrarZonas ? '10' : '9') . '"><strong>Desglose del recibo '
            . escaparCierre($numeroRecibo) . '</strong>';

        if (!empty($desglosePorRecibo[$numeroRecibo])) {
            foreach ($desglosePorRecibo[$numeroRecibo] as $documento) {
                $resumen = $documento['resumen'];
                echo '<p>Documento ' . escaparCierre($resumen['Numero_Documento'])
                    . ' — Aplicado: ' . escaparCierre(formatoMonedaCierre($resumen['Monto_Aplicado'])) . '</p>';
                echo '<table><thead><tr><th>Línea</th><th>Concepto pagado</th>'
                    . '<th>Subtotal</th><th>% IVA</th><th>IVA</th><th>Descuento</th>'
                    . '<th>Nota de crédito</th><th>Total con IVA</th></tr></thead><tbody>';

                foreach ($documento['conceptos'] as $detalle) {
                    $concepto = conceptoPagadoCierre(
                        $detalle['Concepto'],
                        $detalle['codconcep'],
                        $detalle['FechaFactura']
                    );

                    echo '<tr><td>' . escaparCierre($detalle['lineafactura']) . '</td>'
                        . '<td>' . escaparCierre($concepto) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['subtotal'])) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['PorcentajeIVA'])) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['MontoIVA'])) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['dsctosubtotal'])) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['ncrsubtotal'])) . '</td>'
                        . '<td>' . escaparCierre(formatoMonedaCierre($detalle['TotalConIVA'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        } else {
            echo '<p>Sin detalle de documentos/conceptos asociado.</p>';
        }

        echo '</td></tr>';
    }

    echo '</tbody><tfoot><tr><th colspan="' . ($mostrarZonas ? '7' : '6') . '">Totales recibos</th>'
        . '<th>' . escaparCierre(formatoMonedaCierre($totalMontoUsd)) . '</th>'
        . '<th>' . escaparCierre(formatoMonedaCierre($totalDescuento)) . '</th>'
        . '<th>' . escaparCierre(formatoMonedaCierre($totalMontoRegistro)) . '</th>'
        . '</tr></tfoot></table></body></html>';
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cierre diario de cobranza - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .table thead th { white-space: nowrap; }
        .fila-detalle { background-color: #f8f9fa; }
        .tabla-detalle { font-size: .9rem; }

        @media print {
            @page {
                size: letter landscape;
                margin: 8mm;
            }

            body {
                background: #ffffff !important;
                color: #000000;
                font-size: 9pt;
            }

            .filtros-reporte,
            .resumen-cierre,
            #copiar-total-como-imagen,
            #estado-copia-total,
            .menu,
            .navbar,
            .btn,
            .alert,
            script {
                display: none !important;
            }

            .page-header {
                background: #ffffff !important;
                color: #000000 !important;
                border-bottom: 2px solid #000000;
                box-shadow: none !important;
                margin: 0 0 5mm 0 !important;
                padding: 2mm 0 !important;
            }

            .page-header h1,
            .page-header p {
                color: #000000 !important;
            }

            main {
                width: 100% !important;
                max-width: none !important;
                padding: 0 !important;
            }

            .card,
            .card-header,
            .table-responsive {
                border: 0 !important;
                box-shadow: none !important;
                overflow: visible !important;
            }

            .table {
                width: 100% !important;
                font-size: 8pt;
            }

            .table th,
            .table td {
                padding: 3px !important;
                border: 1px solid #777 !important;
            }

            .table thead {
                display: table-header-group;
            }

            .table tr,
            .fila-detalle,
            .tabla-detalle {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            .tabla-detalle {
                font-size: 7pt;
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/menu.php'; ?>

<header class="page-header text-white py-4 mb-4 shadow-sm">
    <div class="container">
        <h1 class="h2 mb-1">Cable Tuy C.A.</h1>
        <p class="mb-0 opacity-75">Cuadre diario de cobranza</p>
    </div>
</header>

<main class="container pb-5">
    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert"><?= escaparCierre($error) ?></div>
    <?php endif; ?>

    <section class="card shadow-sm mb-4 filtros-reporte">
        <div class="card-header bg-white py-3"><h2 class="h5 mb-0">Filtros del reporte</h2></div>
        <div class="card-body">
            <form method="get" action="cierre_diario.php">
                <input type="hidden" name="generar" value="1">
                <div class="row g-3 align-items-end">
                    <div class="col-12 col-sm-6 col-lg-2">
                        <label for="fecha_desde" class="form-label">Fecha desde</label>
                        <input type="date" class="form-control" id="fecha_desde" name="fecha_desde"
                               value="<?= escaparCierre($fechaDesde) ?>" required>
                    </div>
                    <div class="col-12 col-sm-6 col-lg-2">
                        <label for="fecha_hasta" class="form-label">Fecha hasta</label>
                        <input type="date" class="form-control" id="fecha_hasta" name="fecha_hasta"
                               value="<?= escaparCierre($fechaHasta) ?>" required>
                    </div>
                    <div class="col-12 col-sm-6 col-lg-2">
                        <label for="num_cliente" class="form-label">Num Cliente</label>
                        <input type="text" class="form-control" id="num_cliente" name="num_cliente"
                               value="<?= escaparCierre($numCliente) ?>" maxlength="100" placeholder="Todos">
                    </div>
                    <div class="col-12 col-sm-6 col-lg-2">
                        <label for="rif_cedula" class="form-label">RIF/Cédula</label>
                        <input type="text" class="form-control" id="rif_cedula" name="rif_cedula"
                               value="<?= escaparCierre($rifCedula) ?>" maxlength="100" placeholder="Todos">
                    </div>
                    <div class="col-12 col-lg-3">
                        <label for="cobrador" class="form-label">Cobrador</label>
                        <select class="form-select" id="cobrador" name="cobrador">
                            <option value="">Todos</option>
                            <?php foreach ($cobradores as $filaCobrador): ?>
                                <?php $codigoCobrador = trim((string)$filaCobrador['codcobrador']); ?>
                                <option value="<?= escaparCierre($codigoCobrador) ?>"
                                    <?= $cobradorSeleccionado === $codigoCobrador ? ' selected' : '' ?>>
                                    <?= escaparCierre($filaCobrador['nomcobrador']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-lg-1">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="mostrar_zonas"
                                   name="mostrar_zonas" value="1" <?= $mostrarZonas ? ' checked' : '' ?>>
                            <label class="form-check-label" for="mostrar_zonas">Zonas</label>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button type="submit" class="btn btn-primary">Generar</button>
                    <button type="submit" name="exportar" value="excel" class="btn btn-success">
                        Exportar a Excel
                    </button>
                    <button type="submit" name="exportar" value="resumen" class="btn btn-info">
                        Resumen
                    </button>
                    <?php if ($busquedaRealizada && !$error): ?>
                        <button type="button" id="exportar-pdf" class="btn btn-danger">
                            Exportar a PDF
                        </button>
                    <?php endif; ?>
                    <a href="index.php" class="btn btn-outline-secondary">Volver a clientes</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($busquedaRealizada && !$error): ?>
        <div class="row g-3 mb-3 resumen-cierre">
            <div class="col-12 col-md-4">
                <div class="card shadow-sm"><div class="card-body">
                    <div class="text-secondary small">Recibos vigentes</div>
                    <div class="fs-3 fw-semibold"><?= count($clientes) ?></div>
                </div></div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card shadow-sm"><div class="card-body">
                    <div class="text-secondary small">Total descuento</div>
                    <div class="fs-3 fw-bold"><?= escaparCierre(formatoMonedaCierre($totalDescuento)) ?></div>
                </div></div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card shadow-sm border-primary">
                    <div class="card-body d-flex justify-content-between align-items-center gap-3">
                        <div>
                            <div class="text-secondary small">Total monto registrado</div>
                            <div class="fs-3 fw-bold text-primary">
                                <?= escaparCierre(formatoMonedaCierre($totalMontoRegistro)) ?>
                            </div>
                        </div>
                        <button
                            type="button"
                            id="copiar-total-como-imagen"
                            class="btn btn-outline-success"
                            data-monto="<?= escaparCierre(formatoMonedaCierre($totalMontoRegistro)) ?>"
                            data-periodo="<?= escaparCierre($fechaDesde . ' al ' . $fechaHasta) ?>"
                            title="Copiar total como imagen"
                            aria-label="Copiar total como imagen"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22"
                                 fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                 stroke-width="1.8" aria-hidden="true">
                                <rect x="3" y="4" width="14" height="15" rx="2"></rect>
                                <circle cx="8" cy="9" r="1.5"></circle>
                                <path d="m5 16 4-4 3 3 2-2 3 3"></path>
                                <path d="M17 8h4v12H9v-1"></path>
                            </svg>
                        </button>
                    </div>
                </div>
                <div id="estado-copia-total" class="form-text mt-1" role="status" aria-live="polite"></div>
            </div>
        </div>

        <section class="card shadow-sm">
            <div class="card-header bg-white py-3">
                <h2 class="h5 mb-1">Resultados y desglose de pagos</h2>
                <small class="text-secondary">
                    Desde <?= escaparCierre($fechaDesde) ?> hasta <?= escaparCierre($fechaHasta) ?>
                </small>
            </div>
            <div class="table-responsive">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Num Cliente</th>
                            <?php if ($mostrarZonas): ?><th>Zona</th><?php endif; ?>
                            <th>Razón social</th><th>RIF/Cédula</th><th>Fecha ingreso</th>
                            <th>Cobrador</th><th>Nro. control</th><th>Monto USD</th>
                            <th>Descuento</th><th>Monto registro</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($clientes as $cliente): ?>
                        <tr>
                            <td><?= escaparCierre($cliente['Num_Cliente']) ?></td>
                            <?php if ($mostrarZonas): ?><td><?= escaparCierre($cliente['deszona']) ?></td><?php endif; ?>
                            <td><?= escaparCierre($cliente['razonsocial']) ?></td>
                            <td><?= escaparCierre($cliente['rifced']) ?></td>
                            <td><?= escaparCierre($cliente['Fecha_Ingreso']) ?></td>
                            <td><?= escaparCierre($cliente['cobrador']) ?></td>
                            <td><?= escaparCierre($cliente['nrocontrol']) ?></td>
                            <td><?= escaparCierre(formatoMonedaCierre($cliente['MontoUSD'])) ?></td>
                            <td><?= escaparCierre(formatoMonedaCierre($cliente['Descuento'])) ?></td>
                            <td><?= escaparCierre(formatoMonedaCierre($cliente['Monto_Registro'])) ?></td>
                        </tr>

                        <?php $numeroRecibo = (string)$cliente['Numero_Recibo']; ?>
                        <tr class="fila-detalle">
                            <td colspan="<?= $mostrarZonas ? '10' : '9' ?>">
                                <strong>Desglose de lo pagado — Recibo <?= escaparCierre($numeroRecibo) ?></strong>

                                <?php if (!empty($desglosePorRecibo[$numeroRecibo])): ?>
                                    <?php foreach ($desglosePorRecibo[$numeroRecibo] as $documento): ?>
                                        <?php $resumen = $documento['resumen']; ?>
                                        <div class="mt-2 p-2 bg-white border rounded">
                                            <div>
                                                <strong>Documento <?= escaparCierre($resumen['Numero_Documento']) ?></strong>
                                                | Aplicado en recibo:
                                                <strong><?= escaparCierre(formatoMonedaCierre($resumen['Monto_Aplicado'])) ?></strong>
                                            </div>

                                            <div class="table-responsive mt-2">
                                                <table class="table table-sm table-bordered tabla-detalle mb-0">
                                                    <thead class="table-light">
                                                        <tr>
                                                            <th>Línea</th><th>Concepto pagado</th><th>Subtotal sin IVA</th>
                                                            <th>% IVA</th><th>IVA</th><th>Descuento</th>
                                                            <th>Nota de crédito</th><th>Total con IVA</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                    <?php foreach ($documento['conceptos'] as $detalle): ?>
                                                        <?php
                                                        $concepto = conceptoPagadoCierre(
                                                            $detalle['Concepto'],
                                                            $detalle['codconcep'],
                                                            $detalle['FechaFactura']
                                                        );
                                                        ?>
                                                        <tr>
                                                            <td><?= escaparCierre($detalle['lineafactura']) ?></td>
                                                            <td><?= escaparCierre($concepto) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['subtotal'])) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['PorcentajeIVA'])) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['MontoIVA'])) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['dsctosubtotal'])) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['ncrsubtotal'])) ?></td>
                                                            <td><?= escaparCierre(formatoMonedaCierre($detalle['TotalConIVA'])) ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="small text-secondary mt-1">
                                        Sin detalle de documentos/conceptos asociado.
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!count($clientes)): ?>
                        <tr>
                            <td colspan="<?= $mostrarZonas ? '10' : '9' ?>"
                                class="text-center text-secondary py-4">
                                No se encontraron recibos vigentes para estos filtros.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <th colspan="<?= $mostrarZonas ? '7' : '6' ?>">Totales recibos</th>
                            <th><?= escaparCierre(formatoMonedaCierre($totalMontoUsd)) ?></th>
                            <th><?= escaparCierre(formatoMonedaCierre($totalDescuento)) ?></th>
                            <th><?= escaparCierre(formatoMonedaCierre($totalMontoRegistro)) ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    <?php elseif (!$busquedaRealizada && !$error): ?>
        <div class="alert alert-info">
            Selecciona el rango de fechas y pulsa <strong>Generar</strong> para consultar el cierre diario.
        </div>
    <?php endif; ?>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var botonPdf = document.getElementById('exportar-pdf');

    if (botonPdf) {
        botonPdf.addEventListener('click', function () {
            document.title =
                'Cierre diario <?= escaparCierre($fechaDesde) ?> al <?= escaparCierre($fechaHasta) ?>';
            window.print();
        });
    }

    var boton = document.getElementById('copiar-total-como-imagen');
    var estado = document.getElementById('estado-copia-total');

    if (!boton || !estado) {
        return;
    }

    function mostrarEstado(texto) {
        estado.textContent = texto;
    }

    function descargarImagen(blob) {
        var url = URL.createObjectURL(blob);
        var enlace = document.createElement('a');

        enlace.href = url;
        enlace.download = 'total-monto-registrado.png';
        document.body.appendChild(enlace);
        enlace.click();
        document.body.removeChild(enlace);

        window.setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);

        mostrarEstado('Imagen descargada. Puedes adjuntarla en WhatsApp.');
        boton.disabled = false;
    }

    function generarImagen(logo) {
        var monto = boton.getAttribute('data-monto');
        var periodo = boton.getAttribute('data-periodo');
        var lienzo = document.createElement('canvas');
        var contexto = lienzo.getContext('2d');

        lienzo.width = 1000;
        lienzo.height = 400;

        contexto.fillStyle = '#f5f7fb';
        contexto.fillRect(0, 0, lienzo.width, lienzo.height);

        contexto.fillStyle = '#0d6efd';
        contexto.fillRect(0, 0, lienzo.width, 18);

        contexto.fillStyle = '#ffffff';
        contexto.fillRect(52, 58, 896, 323);
        contexto.strokeStyle = '#cfe2ff';
        contexto.lineWidth = 3;
        contexto.strokeRect(52, 58, 896, 323);

        if (logo && logo.naturalWidth > 0) {
            var maxAnchoLogo = 125;
            var maxAltoLogo = 62;
            var escala = Math.min(
                maxAnchoLogo / logo.naturalWidth,
                maxAltoLogo / logo.naturalHeight
            );
            var anchoLogo = logo.naturalWidth * escala;
            var altoLogo = logo.naturalHeight * escala;

            contexto.drawImage(
                logo,
                922 - anchoLogo,
                72,
                anchoLogo,
                altoLogo
            );
        }

        contexto.textAlign = 'center';
        contexto.textBaseline = 'alphabetic';

        contexto.fillStyle = '#495057';
        contexto.font = 'bold 30px Arial, sans-serif';
        contexto.fillText(
            'Cable Tuy C.A. | Cierre diario de cobranza',
            500,
            140
        );

        contexto.fillStyle = '#6c757d';
        contexto.font = '24px Arial, sans-serif';
        contexto.fillText('Total monto registrado', 500, 205);

        contexto.fillStyle = '#0d6efd';
        var tamanoFuente = 68;
        contexto.font = 'bold ' + tamanoFuente + 'px Arial, sans-serif';

        while (
            contexto.measureText(monto).width > 820 &&
            tamanoFuente > 36
        ) {
            tamanoFuente -= 2;
            contexto.font = 'bold ' + tamanoFuente + 'px Arial, sans-serif';
        }

        contexto.fillText(monto, 500, 290);

        contexto.fillStyle = '#6c757d';
        contexto.font = '22px Arial, sans-serif';
        contexto.fillText('Período: ' + periodo, 500, 340);

        lienzo.toBlob(function (blob) {
            if (!blob) {
                mostrarEstado('No se pudo generar la imagen.');
                boton.disabled = false;
                return;
            }

            if (
                navigator.clipboard &&
                navigator.clipboard.write &&
                typeof ClipboardItem !== 'undefined'
            ) {
                try {
                    navigator.clipboard.write([
                        new ClipboardItem({ 'image/png': blob })
                    ]).then(function () {
                        mostrarEstado(
                            'Imagen copiada. Ya puedes pegarla en WhatsApp.'
                        );
                        boton.disabled = false;
                    }, function () {
                        descargarImagen(blob);
                    });
                } catch (error) {
                    descargarImagen(blob);
                }
            } else {
                descargarImagen(blob);
            }
        }, 'image/png');
    }

    boton.addEventListener('click', function () {
        boton.disabled = true;
        mostrarEstado('Preparando imagen...');

        var logo = new Image();

        logo.onload = function () {
            generarImagen(logo);
        };

        logo.onerror = function () {
            generarImagen(null);
        };

        logo.src = 'logo.png';
    });
}());
</script>
</body>
</html>