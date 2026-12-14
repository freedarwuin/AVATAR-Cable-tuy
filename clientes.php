<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Bogota';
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
$sectorFiltro = isset($_GET['sector']) ? trim((string)$_GET['sector']) : '';

if ($estadoFiltro !== '' && $estadoFiltro !== 'Activo' && $estadoFiltro !== 'Inactivo') {
    $estadoFiltro = '';
}

$error = null;
$clientes = array();
$sectores = array();

if ($valorBusqueda !== '' && mb_strlen($valorBusqueda, 'UTF-8') > 100) {
    $error = 'La búsqueda no puede superar 100 caracteres.';
} elseif ($sectorFiltro !== '' && mb_strlen($sectorFiltro, 'UTF-8') > 100) {
    $error = 'El sector no puede superar 100 caracteres.';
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

    $sql = "
        SELECT
            Num_Cliente,
            LTRIM(RTRIM(razonsocial)) AS razonsocial,
            LTRIM(RTRIM(txtsector)) AS txtsector,
            LTRIM(RTRIM(txtciudad)) AS txtciudad,
            Estado_Cliente,
            Estado_Cliente_Internet
        FROM dbo.clientes
        WHERE 1 = 1
    ";

    $parametros = array();

    if ($valorBusqueda !== '') {
        $sql .= "
            AND (
                CAST(Num_Cliente AS NVARCHAR(100)) LIKE ?
                OR razonsocial LIKE ?
                OR txtsector LIKE ?
                OR txtciudad LIKE ?
            )
        ";
        $termino = '%' . $valorBusqueda . '%';
        $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
        $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
        $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
        $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
    }

    if ($estadoFiltro !== '') {
        $sql .= ' AND Estado_Cliente = ?';
        $parametros[] = array($estadoFiltro, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
    }

    if ($sectorFiltro !== '') {
        $sql .= ' AND LTRIM(RTRIM(txtsector)) = ?';
        $parametros[] = array($sectorFiltro, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
    }

    $sql .= "
        ORDER BY
            CASE WHEN ISNUMERIC(LTRIM(RTRIM(CAST(Num_Cliente AS NVARCHAR(100))))) = 1 THEN 0 ELSE 1 END ASC,
            CASE WHEN ISNUMERIC(LTRIM(RTRIM(CAST(Num_Cliente AS NVARCHAR(100))))) = 1
                 THEN CONVERT(BIGINT, LTRIM(RTRIM(CAST(Num_Cliente AS NVARCHAR(100))))) ELSE 0 END ASC,
            Num_Cliente ASC
    ";

    $consulta = sqlsrv_query($conn, $sql, $parametros);
    if ($consulta === false) {
        $errores = sqlsrv_errors();
        error_log('Error SQL al consultar clientes: ' . print_r($errores, true));
        $error = 'Ocurrió un error al consultar los clientes.';
    } else {
        while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
            $clientes[] = $fila;
        }
        sqlsrv_free_stmt($consulta);
    }
}

if (isset($_GET['exportar']) && $_GET['exportar'] === 'excel' && !$error) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="clientes.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo "\xEF\xBB\xBF";

    $archivo = fopen('php://output', 'w');
    fputcsv($archivo, array('Número', 'Razón social', 'Sector', 'Ciudad', 'Estado', 'Estado Internet'), ';');

    foreach ($clientes as $cliente) {
        fputcsv($archivo, array(
            $cliente['Num_Cliente'],
            $cliente['razonsocial'],
            $cliente['txtsector'],
            $cliente['txtciudad'],
            $cliente['Estado_Cliente'],
            $cliente['Estado_Cliente_Internet']
        ), ';');
    }

    fclose($archivo);
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Listado de clientes</title>
</head>
<body>
    <h1>Listado de clientes</h1>

    <?php if ($error): ?>
        <p role="alert"><?= escapar($error) ?></p>
    <?php endif; ?>

    <form method="get">
        <label for="q">Buscar:</label>
        <input id="q" name="q" type="search" maxlength="100"
               value="<?= escapar($valorBusqueda) ?>"
               placeholder="Número, razón social, sector o ciudad">

        <label for="estado">Estado:</label>
        <select id="estado" name="estado">
            <option value=""<?= $estadoFiltro === '' ? ' selected' : '' ?>>Todos</option>
            <option value="Activo"<?= $estadoFiltro === 'Activo' ? ' selected' : '' ?>>Activos</option>
            <option value="Inactivo"<?= $estadoFiltro === 'Inactivo' ? ' selected' : '' ?>>Inactivos</option>
        </select>

        <label for="sector">Sector:</label>
        <select id="sector" name="sector">
            <option value=""<?= $sectorFiltro === '' ? ' selected' : '' ?>>Todos</option>
            <?php foreach ($sectores as $sector): ?>
                <option value="<?= escapar($sector) ?>"<?= $sectorFiltro === $sector ? ' selected' : '' ?>><?= escapar($sector) ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit">Filtrar</button>
        <button type="submit" name="exportar" value="excel">Exportar a Excel</button>
        <a href="clientes.php">Limpiar</a>
    </form>

    <p>Clientes encontrados: <?= count($clientes) ?></p>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr>
                <th>Número</th>
                <th>Razón social</th>
                <th>Sector</th>
                <th>Ciudad</th>
                <th>Estado</th>
                <th>Estado Internet</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($clientes as $cliente): ?>
                <tr>
                    <td><?= escapar($cliente['Num_Cliente']) ?></td>
                    <td><?= escapar($cliente['razonsocial']) ?></td>
                    <td><?= escapar($cliente['txtsector']) ?></td>
                    <td><?= escapar($cliente['txtciudad']) ?></td>
                    <td><?= escapar($cliente['Estado_Cliente']) ?></td>
                    <td><?= escapar($cliente['Estado_Cliente_Internet']) ?></td>
                </tr>
            <?php endforeach; ?>

            <?php if (count($clientes) === 0): ?>
                <tr>
                    <td colspan="6"><?= $error ? 'Sin resultados disponibles.' : 'No se encontraron clientes.' ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</body>
</html>