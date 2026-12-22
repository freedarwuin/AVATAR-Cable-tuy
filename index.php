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

function escaparXmlExcel($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function celdaTextoExcel($referencia, $valor)
{
    return '<c r="' . $referencia . '" t="inlineStr"><is><t xml:space="preserve">' .
        escaparXmlExcel($valor) . '</t></is></c>';
}

function celdaNumeroExcel($referencia, $valor)
{
    return '<c r="' . $referencia . '"><v>' . (int)$valor . '</v></c>';
}

function crearArchivoZipExcel($archivos)
{
    if (!function_exists('gzdeflate')) {
        throw new RuntimeException('La extensión zlib es necesaria para generar el archivo Excel.');
    }

    $zip = '';
    $directorioCentral = '';
    $fechaDos = (int)date('d') | ((int)date('m') << 5) | (((int)date('Y') - 1980) << 9);
    $horaDos = ((int)date('H') << 11) | ((int)date('i') << 5) | (int)(date('s') / 2);

    foreach ($archivos as $nombre => $contenido) {
        $nombre = str_replace('\\', '/', $nombre);
        $datosComprimidos = gzdeflate($contenido);
        if ($datosComprimidos === false) {
            throw new RuntimeException('No se pudo comprimir el archivo Excel.');
        }

        $crc = crc32($contenido);
        $longitudNombre = strlen($nombre);
        $longitudComprimida = strlen($datosComprimidos);
        $longitudOriginal = strlen($contenido);
        $desplazamiento = strlen($zip);

        $zip .= pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            8,
            $horaDos,
            $fechaDos,
            $crc,
            $longitudComprimida,
            $longitudOriginal,
            $longitudNombre,
            0
        );
        $zip .= $nombre . $datosComprimidos;

        $directorioCentral .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            8,
            $horaDos,
            $fechaDos,
            $crc,
            $longitudComprimida,
            $longitudOriginal,
            $longitudNombre,
            0,
            0,
            0,
            0,
            0,
            $desplazamiento
        );
        $directorioCentral .= $nombre;
    }

    $cantidadArchivos = count($archivos);
    $zip .= $directorioCentral;
    $zip .= pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        $cantidadArchivos,
        $cantidadArchivos,
        strlen($directorioCentral),
        strlen($zip) - strlen($directorioCentral),
        0
    );

    return $zip;
}

function crearExcelPagosConstantes($meses, $clientesPorMes, $mejoresClientes)
{
    $filasDetalle = array();
    $conteosMensuales = array();

    foreach ($meses as $claveMes => $nombreMes) {
        $conteosMensuales[$claveMes] = isset($clientesPorMes[$claveMes])
            ? count($clientesPorMes[$claveMes])
            : 0;

        if (!empty($clientesPorMes[$claveMes])) {
            foreach ($clientesPorMes[$claveMes] as $cliente) {
                $filasDetalle[] = array(
                    $nombreMes,
                    $cliente['contrato'],
                    $cliente['nombre']
                );
            }
        }
    }

    $ultimaFilaDetalle = count($filasDetalle) + 1;
    if ($ultimaFilaDetalle < 2) {
        $ultimaFilaDetalle = 2;
    }

    $filasResumen = '<row r="1">' .
        celdaTextoExcel('A1', 'Mes') .
        celdaTextoExcel('B1', 'Clientes con pago') .
        '</row>';
    $indice = 2;
    foreach ($meses as $claveMes => $nombreMes) {
        $conteo = isset($conteosMensuales[$claveMes])
            ? $conteosMensuales[$claveMes]
            : 0;
        $filasResumen .= '<row r="' . $indice . '">' .
            celdaTextoExcel('A' . $indice, $nombreMes) .
            '<c r="B' . $indice . '"><f>COUNTIF(\'Pagos por mes\'!$A$2:$A$' .
            $ultimaFilaDetalle . ',A' . $indice . ')</f><v>' . $conteo . '</v></c>' .
            '</row>';
        $indice++;
    }

    $filasPagos = '<row r="1">' .
        celdaTextoExcel('A1', 'Mes') .
        celdaTextoExcel('B1', 'Contrato') .
        celdaTextoExcel('C1', 'Cliente') .
        '</row>';
    $indice = 2;
    foreach ($filasDetalle as $filaDetalle) {
        $filasPagos .= '<row r="' . $indice . '">' .
            celdaTextoExcel('A' . $indice, $filaDetalle[0]) .
            celdaTextoExcel('B' . $indice, $filaDetalle[1]) .
            celdaTextoExcel('C' . $indice, $filaDetalle[2]) .
            '</row>';
        $indice++;
    }

    $filasRanking = '<row r="1">' .
        celdaTextoExcel('A1', 'Puesto') .
        celdaTextoExcel('B1', 'Contrato') .
        celdaTextoExcel('C1', 'Cliente') .
        celdaTextoExcel('D1', 'Meses puntuales') .
        '</row>';
    $indice = 2;
    foreach ($mejoresClientes as $puesto => $mejorCliente) {
        $filasRanking .= '<row r="' . $indice . '">' .
            celdaNumeroExcel('A' . $indice, $puesto + 1) .
            celdaTextoExcel('B' . $indice, $mejorCliente['Num_Cliente']) .
            celdaTextoExcel('C' . $indice, $mejorCliente['razonsocial']) .
            celdaNumeroExcel('D' . $indice, $mejorCliente['MesesPuntuales']) .
            '</row>';
        $indice++;
    }

    $xml = array();
    $xml['[Content_Types].xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
        '<Default Extension="xml" ContentType="application/xml"/>' .
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
        '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
        '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
        '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
        '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>' .
        '<Override PartName="/xl/charts/chart1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>' .
        '</Types>';
    $xml['_rels/.rels'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
        '</Relationships>';
    $xml['xl/workbook.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
        '<sheets><sheet name="Resumen" sheetId="1" r:id="rId1"/>' .
        '<sheet name="Pagos por mes" sheetId="2" r:id="rId2"/>' .
        '<sheet name="Top 10" sheetId="3" r:id="rId3"/></sheets>' .
        '<calcPr calcId="0" fullCalcOnLoad="1" forceFullCalc="1"/>' .
        '</workbook>';
    $xml['xl/_rels/workbook.xml.rels'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' .
        '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>' .
        '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>' .
        '</Relationships>';
    $xml['xl/worksheets/sheet1.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
        '<sheetData>' . $filasResumen . '</sheetData><drawing r:id="rId1"/></worksheet>';
    $xml['xl/worksheets/_rels/sheet1.xml.rels'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>' .
        '</Relationships>';
    $xml['xl/worksheets/sheet2.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
        '<sheetData>' . $filasPagos . '</sheetData></worksheet>';
    $xml['xl/worksheets/sheet3.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
        '<sheetData>' . $filasRanking . '</sheetData></worksheet>';
    $xml['xl/drawings/drawing1.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
        '<xdr:twoCellAnchor><xdr:from><xdr:col>3</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>' .
        '<xdr:to><xdr:col>12</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>20</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>' .
        '<xdr:graphicFrame><xdr:nvGraphicFramePr><xdr:cNvPr id="2" name="Gráfico de pagos constantes"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>' .
        '<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">' .
        '<c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="rId1"/>' .
        '</a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor></xdr:wsDr>';
    $xml['xl/drawings/_rels/drawing1.xml.rels'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="../charts/chart1.xml"/>' .
        '</Relationships>';
    $xml['xl/charts/chart1.xml'] =
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">' .
        '<c:lang val="es-VE"/><c:chart><c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr/></a:pPr><a:r><a:rPr lang="es-VE" b="1" sz="1400"/><a:t>Clientes constantes por mes</a:t></a:r><a:endParaRPr lang="es-VE"/></a:p></c:rich></c:tx></c:title>' .
        '<c:plotArea><c:layout/><c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>' .
        '<c:ser><c:idx val="0"/><c:order val="0"/><c:tx><c:strRef><c:f>\'Resumen\'!$B$1</c:f></c:strRef></c:tx>' .
        '<c:cat><c:strRef><c:f>\'Resumen\'!$A$2:$A$13</c:f></c:strRef></c:cat>' .
        '<c:val><c:numRef><c:f>\'Resumen\'!$B$2:$B$13</c:f></c:numRef></c:val></c:ser>' .
        '<c:gapWidth val="80"/><c:axId val="12345601"/><c:axId val="12345602"/></c:barChart>' .
        '<c:catAx><c:axId val="12345601"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:tickLblPos val="nextTo"/><c:crossAx val="12345602"/><c:crosses val="autoZero"/></c:catAx>' .
        '<c:valAx><c:axId val="12345602"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:majorGridlines/><c:numFmt formatCode="0" sourceLinked="0"/><c:tickLblPos val="nextTo"/><c:crossAx val="12345601"/><c:crosses val="autoZero"/><c:crossesAt val="0"/></c:valAx>' .
        '</c:plotArea><c:legend><c:legendPos val="b"/><c:layout/></c:legend><c:plotVisOnly val="1"/></c:chart><c:printSettings><c:headerFooter/><c:pageMargins b="0.75" l="0.7" r="0.7" t="0.75" header="0.3" footer="0.3"/></c:printSettings></c:chartSpace>';

    return crearArchivoZipExcel($xml);
}

$nombreEmpresa = 'Cable Tuy C.A';
$fechaGeneracion = date('d/m/Y H:i:s');
$anioActual = (int)date('Y');
$mesActual = (int)date('n');
$exportarConstantesExcel =
    isset($_GET['exportar_constantes']) && $_GET['exportar_constantes'] === 'excel';
$reporteConstantes =
    (isset($_GET['reporte_constantes']) && $_GET['reporte_constantes'] === '1')
    || $exportarConstantesExcel;

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$valorBusqueda = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$estadoFiltro = isset($_GET['estado']) ? trim((string)$_GET['estado']) : '';
$vista = isset($_GET['vista']) ? (string)$_GET['vista'] : 'clientes';
$exportarContratosSinNombre = isset($_GET['exportar']) && $_GET['exportar'] === 'sin_nombre';
$reporteRifa = isset($_GET['reporte_rifa']) && $_GET['reporte_rifa'] === '1';
$busquedaRealizada = isset($_GET['buscar']) || isset($_GET['exportar']) || $reporteRifa || $reporteConstantes;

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
$clientesConstantes = array();
$clientesConstantesPorMes = array();
$mejoresClientesAnuales = array();
$mesesReporteConstantes = array();
$inicioReporteConstantes = new DateTime('first day of this month');
$inicioReporteConstantes->modify('-11 months');
$finReporteConstantes = new DateTime('first day of next month');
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
for ($i = 0; $i < 12; $i++) {
    $fechaMesReporte = clone $inicioReporteConstantes;
    $fechaMesReporte->modify('+' . $i . ' months');
    $claveMesReporte = $fechaMesReporte->format('Y-m');
    $mesesReporteConstantes[$claveMesReporte] =
        $nombresMeses[(int)$fechaMesReporte->format('n')] . ' ' .
        $fechaMesReporte->format('Y');
    $clientesConstantesPorMes[$claveMesReporte] = array();
}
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

    if ($busquedaRealizada && !$reporteConstantes) {
        $sql = "
            SELECT
                c.Num_Cliente,
                LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                LTRIM(RTRIM(c.txtsector)) AS txtsector,
                LTRIM(RTRIM(c.txtciudad)) AS txtciudad,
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

    if ($reporteConstantes) {
        $sqlConstantes = "
            WITH pagosPorMes AS (
                SELECT
                    n.Num_Cliente,
                    DATEADD(
                        MONTH,
                        DATEDIFF(MONTH, 0, MAX(n.notfching)),
                        0
                    ) AS Mes
                FROM dbo.notasmensuales AS n
                WHERE n.notfching >= ?
                  AND n.notfching < ?
                  AND n.notsaldo IS NOT NULL
                  AND n.notsaldo <= 0.01
                  AND (n.notanulada IS NULL OR n.notanulada = 0)
                GROUP BY
                    n.Num_Cliente,
                    YEAR(n.notfching),
                    MONTH(n.notfching)
            ),
            clientesConstantes AS (
                SELECT Num_Cliente
                FROM pagosPorMes
                GROUP BY Num_Cliente
                HAVING COUNT(*) = 12
            )
            SELECT
                c.Num_Cliente,
                LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                CONVERT(CHAR(7), p.Mes, 120) AS MesClave
            FROM clientesConstantes AS cc
            INNER JOIN pagosPorMes AS p
                ON p.Num_Cliente = cc.Num_Cliente
            INNER JOIN dbo.clientes AS c
                ON c.Num_Cliente = cc.Num_Cliente
            ORDER BY p.Mes, c.Num_Cliente
        ";

        $parametrosConstantes = array(
            array(
                $inicioReporteConstantes->format('Y-m-d'),
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_STRING('UTF-8'),
                SQLSRV_SQLTYPE_DATE
            ),
            array(
                $finReporteConstantes->format('Y-m-d'),
                SQLSRV_PARAM_IN,
                SQLSRV_PHPTYPE_STRING('UTF-8'),
                SQLSRV_SQLTYPE_DATE
            )
        );

        $consultaConstantes = sqlsrv_query($conn, $sqlConstantes, $parametrosConstantes);

        if ($consultaConstantes === false) {
            $errores = sqlsrv_errors();
            error_log(
                'Error SQL al consultar clientes con pagos constantes: ' .
                print_r($errores, true)
            );
            $error = 'Ocurrió un error al consultar los pagos constantes.';
        } else {
            while ($filaConstante = sqlsrv_fetch_array($consultaConstantes, SQLSRV_FETCH_ASSOC)) {
                $claveMes = trim($filaConstante['MesClave']);
                $clienteConstante = array(
                    'contrato' => trim((string)$filaConstante['Num_Cliente']),
                    'nombre' => trim((string)$filaConstante['razonsocial'])
                );
                $clientesConstantesPorMes[$claveMes][] = $clienteConstante;
                $clientesConstantes[$clienteConstante['contrato']] = $clienteConstante;
            }
            sqlsrv_free_stmt($consultaConstantes);
        }

        if (!$error) {
            $sqlMejoresClientes = "
                WITH facturasMensuales AS (
                    SELECT
                        dn.notnro,
                        dn.notnromensual,
                        SUM(
                            ROUND(
                                ISNULL(dn.subtotal, 0)
                                + ISNULL(dn.subtotal, 0)
                                    * ISNULL(dn.porcimpuesto, 0) / 100.0
                                - ISNULL(dn.dsctosubtotal, 0)
                                - ISNULL(dn.ncrsubtotal, 0),
                                2
                            )
                        ) AS MontoFactura
                    FROM dbo.detnotascobro AS dn
                    GROUP BY dn.notnro, dn.notnromensual
                ),
                pagosPorFactura AS (
                    SELECT
                        nm.Num_Cliente,
                        nm.notnromensual,
                        YEAR(nm.notfching) AS Anio,
                        MONTH(nm.notfching) AS Mes,
                        fm.MontoFactura,
                        SUM(ISNULL(nr.Monto_Aplicado, 0)) AS MontoPagado
                    FROM dbo.recibos AS r
                    INNER JOIN dbo.notasrecibos AS nr
                        ON nr.Numero_Recibo = r.Numero_Recibo
                    INNER JOIN facturasMensuales AS fm
                        ON fm.notnro = nr.Numero_Documento
                    INNER JOIN dbo.notasmensuales AS nm
                        ON nm.notnromensual = fm.notnromensual
                    WHERE r.estadorecibo = 'V'
                      AND r.Fecha_Ingreso >= ?
                      AND r.Fecha_Ingreso < ?
                      AND nm.notfching >= ?
                      AND nm.notfching < ?
                      AND YEAR(r.Fecha_Ingreso) = YEAR(nm.notfching)
                      AND MONTH(r.Fecha_Ingreso) = MONTH(nm.notfching)
                      AND (nm.notanulada IS NULL OR nm.notanulada = 0)
                    GROUP BY
                        nm.Num_Cliente,
                        nm.notnromensual,
                        YEAR(nm.notfching),
                        MONTH(nm.notfching),
                        fm.MontoFactura
                    HAVING SUM(ISNULL(nr.Monto_Aplicado, 0)) + 0.01 >= fm.MontoFactura
                ),
                pagosPuntualesPorMes AS (
                    SELECT DISTINCT Num_Cliente, Anio, Mes
                    FROM pagosPorFactura
                )
                SELECT TOP (10)
                    c.Num_Cliente,
                    LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                    COUNT(*) AS MesesPuntuales
                FROM pagosPuntualesPorMes AS p
                INNER JOIN dbo.clientes AS c
                    ON c.Num_Cliente = p.Num_Cliente
                GROUP BY c.Num_Cliente, c.razonsocial
                ORDER BY COUNT(*) DESC, c.Num_Cliente ASC
            ";

            $parametrosMejoresClientes = array(
                $inicioReporteConstantes->format('Y-m-d'),
                $finReporteConstantes->format('Y-m-d'),
                $inicioReporteConstantes->format('Y-m-d'),
                $finReporteConstantes->format('Y-m-d')
            );
            $consultaMejoresClientes = sqlsrv_query(
                $conn,
                $sqlMejoresClientes,
                $parametrosMejoresClientes
            );

            if ($consultaMejoresClientes === false) {
                $errores = sqlsrv_errors();
                error_log(
                    'Error SQL al consultar el ranking anual de clientes: ' .
                    print_r($errores, true)
                );
                $error = 'Ocurrió un error al consultar el resumen anual de clientes.';
            } else {
                while ($filaMejorCliente = sqlsrv_fetch_array(
                    $consultaMejoresClientes,
                    SQLSRV_FETCH_ASSOC
                )) {
                    $mejoresClientesAnuales[] = $filaMejorCliente;
                }
                sqlsrv_free_stmt($consultaMejoresClientes);
            }
        }
    }
}

if ($exportarConstantesExcel && !$error) {
    try {
        $contenidoExcel = crearExcelPagosConstantes(
            $mesesReporteConstantes,
            $clientesConstantesPorMes,
            $mejoresClientesAnuales
        );
        $finPeriodoConstantes = clone $finReporteConstantes;
        $finPeriodoConstantes->modify('-1 day');
        $nombreArchivo = 'pagos_constantes_' .
            $inicioReporteConstantes->format('Ymd') . '_' .
            $finPeriodoConstantes->format('Ymd') . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Content-Length: ' . strlen($contenidoExcel));
        echo $contenidoExcel;
        exit;
    } catch (Exception $e) {
        error_log('Error al generar el Excel de pagos constantes: ' . $e->getMessage());
        $error = 'No se pudo generar el archivo Excel. Verifica que zlib esté habilitado en PHP.';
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
                        <a href="index.php" class="btn btn-outline-secondary">Limpiar filtros</a>
                    </div>
                </form>
                <a
                    href="index.php?reporte_constantes=1"
                    class="btn btn-outline-primary mt-3"
                >
                    Reporte de pagos constantes (12 meses)
                </a>
            </div>
        </section>

        <?php if ($reporteConstantes && !$error): ?>
            <?php
            $finPeriodoConstantes = clone $finReporteConstantes;
            $finPeriodoConstantes->modify('-1 day');
            ?>
            <section class="card shadow-sm" id="reporte-pagos-constantes">
                <div class="card-header bg-white py-3">
                    <h2 class="h5 mb-1">Clientes con pagos constantes</h2>
                    <div class="small text-secondary">
                        Periodo: <?= escapar($inicioReporteConstantes->format('m/Y')) ?>
                        a <?= escapar($finPeriodoConstantes->format('m/Y')) ?>.
                        Se considera constante al cliente con una factura saldada
                        en cada uno de los 12 meses.
                    </div>
                </div>
                <div class="card-body">
                    <p class="fw-semibold">
                        Clientes constantes encontrados: <?= count($clientesConstantes) ?>
                    </p>
                    <?php if (count($clientesConstantes) === 0): ?>
                        <div class="alert alert-info mb-3">
                            No se encontraron clientes con pagos en los 12 meses del periodo.
                        </div>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-2 mb-3" data-html2canvas-ignore="true">
                        <button
                            type="button"
                            id="copiar-grafico-constantes"
                            class="btn btn-outline-success"
                        >
                            Copiar gráfico como imagen
                        </button>
                        <a
                            href="index.php?reporte_constantes=1&amp;exportar_constantes=excel"
                            class="btn btn-success"
                        >
                            Descargar Excel con gráfico editable
                        </a>
                    </div>
                    <div style="height: 420px;">
                        <canvas
                            id="graficoPagosConstantes"
                            aria-label="Cantidad mensual de clientes con pagos constantes"
                            role="img"
                        ></canvas>
                    </div>
                    <div
                        id="estado-copia-constantes"
                        class="small text-secondary mt-2"
                        role="status"
                        aria-live="polite"
                        data-html2canvas-ignore="true"
                    ></div>
                    <p class="small text-secondary mb-0">
                        Pasa el cursor sobre una barra para ver los números de contrato
                        y los nombres de los clientes que pagaron ese mes.
                    </p>

                    <div class="mt-4">
                        <h3 class="h6">Top 10 del periodo de 12 meses</h3>
                        <p class="small text-secondary">
                            Ordenados por cantidad de meses con la factura saldada y un
                            recibo válido registrado dentro del mismo mes de emisión.
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped align-middle">
                                <thead>
                                    <tr>
                                        <th>Puesto</th>
                                        <th>Contrato</th>
                                        <th>Cliente</th>
                                        <th class="text-end">Meses puntuales</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($mejoresClientesAnuales as $indiceMejor => $mejorCliente): ?>
                                        <tr>
                                            <td><?= $indiceMejor + 1 ?></td>
                                            <td><?= escapar($mejorCliente['Num_Cliente']) ?></td>
                                            <td><?= escapar($mejorCliente['razonsocial']) ?></td>
                                            <td class="text-end">
                                                <?= (int)$mejorCliente['MesesPuntuales'] ?> de 12
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if (count($mejoresClientesAnuales) === 0): ?>
                                        <tr>
                                            <td colspan="4" class="text-center text-secondary">
                                                No hay clientes con pagos puntuales en este periodo.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$busquedaRealizada && !$error): ?>
            <div class="alert alert-info">
                Configura los filtros y pulsa <strong>Filtrar</strong> para ver los resultados.
            </div>
        <?php endif; ?>

        <?php if (($busquedaRealizada || $error) && !$reporteConstantes): ?>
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
    <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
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

            var canvasPagosConstantes = document.getElementById('graficoPagosConstantes');
            var botonCopiarPagosConstantes =
                document.getElementById('copiar-grafico-constantes');
            var estadoCopiaPagosConstantes =
                document.getElementById('estado-copia-constantes');
            var graficoPagosConstantes = null;

            if (canvasPagosConstantes && typeof Chart !== 'undefined') {
                var etiquetasPagosConstantes = <?= json_encode(
                    array_values($mesesReporteConstantes),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                ) ?>;
                var clientesPorMesConstantes = <?= json_encode(
                    array_values($clientesConstantesPorMes),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                ) ?>;
                var cantidadesPagosConstantes = [];

                for (var mesConstante = 0; mesConstante < clientesPorMesConstantes.length; mesConstante++) {
                    cantidadesPagosConstantes.push(clientesPorMesConstantes[mesConstante].length);
                }

                graficoPagosConstantes = new Chart(canvasPagosConstantes, {
                    type: 'bar',
                    data: {
                        labels: etiquetasPagosConstantes,
                        datasets: [{
                            label: 'Clientes constantes que pagaron',
                            data: cantidadesPagosConstantes,
                            backgroundColor: 'rgba(13, 110, 253, 0.7)',
                            borderColor: '#0d6efd',
                            borderWidth: 1,
                            maxBarThickness: 48
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: {
                            x: {
                                title: {
                                    display: true,
                                    text: 'Mes'
                                }
                            },
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    precision: 0
                                },
                                title: {
                                    display: true,
                                    text: 'Clientes'
                                }
                            }
                        },
                        plugins: {
                            tooltip: {
                                callbacks: {
                                    label: function (contexto) {
                                        var clientesMes =
                                            clientesPorMesConstantes[contexto.dataIndex] || [];
                                        var lineas = [
                                            clientesMes.length +
                                            ' cliente(s) con pago constante'
                                        ];

                                        for (var i = 0; i < clientesMes.length; i++) {
                                            var cliente = clientesMes[i];
                                            lineas.push(
                                                'Contrato ' + cliente.contrato +
                                                ' — ' + (cliente.nombre || 'Sin nombre')
                                            );
                                        }

                                        return lineas;
                                    }
                                }
                            }
                        }
                    }
                });
            }

            function descargarGraficoPagosConstantes(blob) {
                var url = URL.createObjectURL(blob);
                var enlace = document.createElement('a');
                enlace.href = url;
                enlace.download = 'grafico_pagos_constantes.png';
                document.body.appendChild(enlace);
                enlace.click();
                document.body.removeChild(enlace);
                window.setTimeout(function () {
                    URL.revokeObjectURL(url);
                }, 1000);
                estadoCopiaPagosConstantes.textContent =
                    'No se pudo copiar al portapapeles; se descargó el gráfico como PNG.';
                botonCopiarPagosConstantes.disabled = false;
            }

            function copiarImagenPagosConstantes(blob) {
                if (
                    navigator.clipboard &&
                    navigator.clipboard.write &&
                    typeof ClipboardItem !== 'undefined'
                ) {
                    navigator.clipboard.write([
                        new ClipboardItem({ 'image/png': blob })
                    ]).then(function () {
                        estadoCopiaPagosConstantes.textContent =
                            'Reporte copiado como imagen, sin los botones.';
                        botonCopiarPagosConstantes.disabled = false;
                    }, function () {
                        descargarGraficoPagosConstantes(blob);
                    });
                } else {
                    descargarGraficoPagosConstantes(blob);
                }
            }

            if (botonCopiarPagosConstantes) {
                botonCopiarPagosConstantes.addEventListener('click', function () {
                    var reportePagosConstantes =
                        document.getElementById('reporte-pagos-constantes');

                    if (
                        !graficoPagosConstantes ||
                        !reportePagosConstantes ||
                        typeof html2canvas === 'undefined'
                    ) {
                        estadoCopiaPagosConstantes.textContent =
                            'No se pudo preparar la imagen del reporte.';
                        return;
                    }

                    botonCopiarPagosConstantes.disabled = true;
                    estadoCopiaPagosConstantes.textContent =
                        'Preparando imagen del reporte...';

                    html2canvas(reportePagosConstantes, {
                        backgroundColor: '#ffffff',
                        scale: 2,
                        useCORS: true
                    }).then(function (canvasReporte) {
                        canvasReporte.toBlob(function (blob) {
                            if (!blob) {
                                estadoCopiaPagosConstantes.textContent =
                                    'No se pudo generar la imagen del reporte.';
                                botonCopiarPagosConstantes.disabled = false;
                                return;
                            }

                            copiarImagenPagosConstantes(blob);
                        }, 'image/png');
                    }).catch(function () {
                        estadoCopiaPagosConstantes.textContent =
                            'No se pudo preparar la imagen del reporte.';
                        botonCopiarPagosConstantes.disabled = false;
                    });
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