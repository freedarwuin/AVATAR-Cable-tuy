<?php
/*
 * Consulta la tasa oficial y muestra una vista previa antes de guardarla.
 * Compatible con PHP 5.6 y SQLSRV.
 *
 * Ejecutar manualmente:
 *   php actualizar_tasa_diaria.php
 */

if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit('Este archivo solo se ejecuta desde la línea de comandos.');
}

$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

$codMoneda = 1; // dbo.monedas: 1 = Bs.
$transaccionActiva = false;

try {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión cURL de PHP no está habilitada.');
    }

    $curl = curl_init('https://ve.dolarapi.com/v1/dolares/oficial');
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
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
        throw new RuntimeException('DolarAPI devolvió JSON inválido.');
    }

    if (isset($datos[0]) && is_array($datos[0])) {
        $datos = $datos[0];
    }

    if (isset($datos['promedio']) && is_numeric($datos['promedio'])) {
        $tasaNueva = (float) $datos['promedio'];
    } elseif (isset($datos['venta']) && is_numeric($datos['venta'])) {
        $tasaNueva = (float) $datos['venta'];
    } else {
        throw new RuntimeException('La respuesta no contiene una tasa válida.');
    }

    if ($tasaNueva <= 0) {
        throw new RuntimeException('La tasa recibida debe ser mayor que cero.');
    }

    if (!empty($datos['fechaActualizacion'])) {
        $fechaFuente = $datos['fechaActualizacion'];
    } elseif (!empty($datos['fecha'])) {
        $fechaFuente = $datos['fecha'];
    } else {
        throw new RuntimeException('La respuesta no contiene fecha de actualización.');
    }

    try {
        $fechaObjeto = new DateTime(
            $fechaFuente,
            new DateTimeZone('America/Caracas')
        );
    } catch (Exception $e) {
        throw new RuntimeException('La fecha recibida de DolarAPI no es válida.');
    }

    $fechaObjeto->setTimezone(new DateTimeZone('America/Caracas'));
    $fechaTasa = $fechaObjeto->format('Y-m-d');
    $fechaCambio = $fechaTasa . ' 00:00:00';

    if ($fechaTasa > date('Y-m-d')) {
        throw new RuntimeException('DolarAPI devolvió una fecha futura.');
    }

    require_once __DIR__ . '/conexion.php';

    // Muestra las últimas tasas antes de pedir confirmación.
    $sqlHistorial = "
        SELECT TOP (7)
            numcambio,
            CONVERT(varchar(10), fechavigencia, 23) AS fecha,
            valorcambio
        FROM dbo.monedavalorcambio
        WHERE codmoneda = ?
        ORDER BY fechavigencia DESC, numcambio DESC
    ";

    $consulta = sqlsrv_query($conn, $sqlHistorial, array($codMoneda));
    if ($consulta === false) {
        throw new RuntimeException('No se pudo consultar el historial de tasas.');
    }

    echo "Últimas tasas registradas para moneda {$codMoneda} (Bs.):\n";
    echo "Nro. cambio | Fecha      | Tasa\n";
    echo "------------|------------|-------------\n";

    while (($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) !== null) {
        if ($fila === false) {
            throw new RuntimeException('Error leyendo el historial de tasas.');
        }

        echo str_pad((string) $fila['numcambio'], 12) . '| ' .
             str_pad((string) $fila['fecha'], 11) . '| ' .
             number_format((float) $fila['valorcambio'], 6, '.', '') . "\n";
    }
    sqlsrv_free_stmt($consulta);

    // Impide guardar una fecha anterior a la última tasa registrada.
    $sqlUltimaFecha = "
        SELECT CONVERT(varchar(10), MAX(fechavigencia), 23) AS ultima_fecha
        FROM dbo.monedavalorcambio
        WHERE codmoneda = ?
    ";

    $consulta = sqlsrv_query($conn, $sqlUltimaFecha, array($codMoneda));
    if ($consulta === false) {
        throw new RuntimeException('No se pudo consultar la fecha más reciente.');
    }

    $filaUltima = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($consulta);

    if ($filaUltima === false) {
        throw new RuntimeException('No se pudo leer la fecha más reciente.');
    }

    $ultimaFecha = isset($filaUltima['ultima_fecha'])
        ? trim((string) $filaUltima['ultima_fecha'])
        : '';

    if ($ultimaFecha !== '' && $fechaTasa < $ultimaFecha) {
        throw new RuntimeException(
            'La fecha de la tasa recibida (' . $fechaTasa .
            ') es anterior a la última registrada (' . $ultimaFecha . ').'
        );
    }

    // Revisa si ya existe una tasa para la fecha recibida.
    $sqlFecha = "
        SELECT numcambio, valorcambio
        FROM dbo.monedavalorcambio
        WHERE codmoneda = ?
          AND CONVERT(date, fechavigencia) = CONVERT(date, ?)
        ORDER BY numcambio DESC
    ";

    $consulta = sqlsrv_query(
        $conn,
        $sqlFecha,
        array($codMoneda, $fechaCambio)
    );

    if ($consulta === false) {
        throw new RuntimeException('No se pudo buscar la tasa de esa fecha.');
    }

    $registrosFecha = array();
    while (($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) !== null) {
        if ($fila === false) {
            throw new RuntimeException('Error leyendo la tasa de esa fecha.');
        }
        $registrosFecha[] = $fila;
    }
    sqlsrv_free_stmt($consulta);

    if (count($registrosFecha) > 1) {
        throw new RuntimeException(
            'Hay varios registros para esa fecha; no se modificó nada.'
        );
    }

    echo "\nVista previa de DolarAPI:\n";
    echo "  Fecha de la tasa: " . $fechaTasa . "\n";
    echo "  Tasa oficial:     " . number_format($tasaNueva, 6, '.', '') . " Bs.\n";

    if (count($registrosFecha) === 1) {
        $tasaAnterior = (float) $registrosFecha[0]['valorcambio'];
        echo "  Tasa ya guardada: " .
             number_format($tasaAnterior, 6, '.', '') . " Bs.\n";

        if (round($tasaAnterior, 6) === round($tasaNueva, 6)) {
            echo "\nLa tasa ya coincide. No hay cambios que guardar.\n";
            sqlsrv_close($conn);
            exit(0);
        }

        $procedimiento = 'sp_modificar_cambio_moneda';
        $accion = 'corregir';
    } else {
        echo "  Registro para esta fecha: no existe; se insertaría uno nuevo.\n";
        $procedimiento = 'sp_ingresar_cambio_moneda';
        $accion = 'insertar';
    }

    echo "\nNo se guardará nada sin tu confirmación.\n";
    echo 'Escribe SI para ' . $accion . ' esta tasa: ';

    if (strtoupper(trim(fgets(STDIN))) !== 'SI') {
        echo "Cancelado. No se modificó la base de datos.\n";
        sqlsrv_close($conn);
        exit(0);
    }

    if (sqlsrv_begin_transaction($conn) === false) {
        throw new RuntimeException('No se pudo iniciar la transacción SQL.');
    }
    $transaccionActiva = true;

    $sqlProcedimiento = "
        EXEC dbo." . $procedimiento . "
            @valorNuevo = ?,
            @fechaCambio = ?,
            @codmoneda = ?
    ";

    $actualizacion = sqlsrv_query(
        $conn,
        $sqlProcedimiento,
        array($tasaNueva, $fechaCambio, $codMoneda)
    );

    if ($actualizacion === false) {
        throw new RuntimeException('AVATAR no pudo guardar la tasa.');
    }

    sqlsrv_free_stmt($actualizacion);

    if (sqlsrv_commit($conn) === false) {
        throw new RuntimeException('No se pudo confirmar la transacción SQL.');
    }
    $transaccionActiva = false;

    echo "Tasa {$accion} correctamente.\n";
    sqlsrv_close($conn);
} catch (Exception $e) {
    if ($transaccionActiva && isset($conn)) {
        sqlsrv_rollback($conn);
    }

    error_log($e->getMessage());
    if (function_exists('sqlsrv_errors')) {
        error_log(print_r(sqlsrv_errors(), true));
    }

    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");

    if (isset($conn)) {
        sqlsrv_close($conn);
    }

    exit(1);
}