<?php
/* Compatible con PHP 5.6. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

session_start();

function crearTokenCsrfRifa()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }

    return bin2hex($bytes);
}

function escaparRifa($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('Y-m-d H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }

    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function responderRifaJson($estado, $respuesta)
{
    http_response_code($estado);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($respuesta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
}

function obtenerParticipantesRifa($conn, $anioActual, $mesActual)
{
    $sql = "
        SELECT
            c.Num_Cliente,
            LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
            LTRIM(RTRIM(c.txtsector)) AS txtsector,
            ISNULL(m.MesesMorosos, 0) AS MesesMorosos
        FROM dbo.clientes AS c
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
        WHERE c.Estado_Cliente = 'Activo'
          AND ISNULL(m.MesesMorosos, 0) = 0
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

    $parametros = array($anioActual, $mesActual);
    $consulta = sqlsrv_query($conn, $sql, $parametros);
    if ($consulta === false) {
        error_log('Error SQL al consultar participantes de la rifa: ' . print_r(sqlsrv_errors(), true));
        return false;
    }

    $participantes = array();
    while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
        $numero = trim((string)$fila['Num_Cliente']);
        $nombre = isset($fila['razonsocial']) ? trim((string)$fila['razonsocial']) : '';
        if ($nombre === '') {
            $nombre = 'Contrato ' . $numero;
        }

        $participantes[] = array(
            'numero' => $numero,
            'nombre' => $nombre,
            'sector' => isset($fila['txtsector']) ? trim((string)$fila['txtsector']) : '',
            'mesesMorosos' => (int)$fila['MesesMorosos']
        );
    }
    sqlsrv_free_stmt($consulta);

    return $participantes;
}

function indiceAleatorioSeguro($cantidad)
{
    if ($cantidad < 1) {
        throw new InvalidArgumentException('No hay participantes disponibles.');
    }

    $rango = 4294967296;
    $limite = $rango - fmod($rango, $cantidad);

    do {
        $fuerte = false;
        $bytes = openssl_random_pseudo_bytes(4, $fuerte);
        if ($bytes === false || !$fuerte) {
            throw new RuntimeException('No se pudo generar un resultado aleatorio seguro.');
        }

        $valor = 0;
        for ($i = 0; $i < 4; $i++) {
            $valor = ($valor * 256) + ord($bytes[$i]);
        }
    } while ($valor >= $limite);

    return (int)fmod($valor, $cantidad);
}

if (!isset($_SESSION['csrf_rifa'])) {
    try {
        $_SESSION['csrf_rifa'] = crearTokenCsrfRifa();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el sorteo de forma segura.');
    }
}

$anioActual = (int)date('Y');
$mesActual = (int)date('n');
$periodoRifa = date('Y-m');
$error = null;
$participantes = array();
$ganadoresAnteriores = array();

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['accion'])
    && $_POST['accion'] === 'limpiar'
) {
    if (
        !isset($_POST['csrf'])
        || !hash_equals($_SESSION['csrf_rifa'], (string)$_POST['csrf'])
    ) {
        responderRifaJson(403, array(
            'ok' => false,
            'mensaje' => 'La sesión expiró. Recarga la página e inténtalo de nuevo.'
        ));
    }

    $_SESSION['rifa_ganadores'][$periodoRifa] = array();
    responderRifaJson(200, array(
        'ok' => true,
        'mensaje' => 'Resultados limpiados.'
    ));
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['accion']) &&
    $_POST['accion'] === 'sortear'
) {
    if (
        !isset($_POST['csrf']) ||
        !hash_equals($_SESSION['csrf_rifa'], (string)$_POST['csrf'])
    ) {
        responderRifaJson(403, array('ok' => false, 'mensaje' => 'La sesión expiró. Recarga la página e inténtalo de nuevo.'));
    }

    if (
        !isset($_POST['cantidad']) ||
        !preg_match('/^[1-9][0-9]*$/', (string)$_POST['cantidad'])
    ) {
        responderRifaJson(400, array('ok' => false, 'mensaje' => 'Indica una cantidad válida de premios.'));
    }

    if (!function_exists('sqlsrv_query')) {
        error_log('La extensión SQLSRV no está disponible.');
        responderRifaJson(500, array('ok' => false, 'mensaje' => 'La extensión SQLSRV no está disponible en el servidor.'));
    }

    require_once __DIR__ . '/conexion.php';
    $participantesActuales = obtenerParticipantesRifa($conn, $anioActual, $mesActual);
    if ($participantesActuales === false) {
        responderRifaJson(500, array('ok' => false, 'mensaje' => 'Ocurrió un error al consultar los participantes.'));
    }

    if (
        !isset($_SESSION['rifa_ganadores']) ||
        !is_array($_SESSION['rifa_ganadores']) ||
        !isset($_SESSION['rifa_ganadores'][$periodoRifa])
    ) {
        $_SESSION['rifa_ganadores'] = array($periodoRifa => array());
    }

    $ganadoresAnteriores = $_SESSION['rifa_ganadores'][$periodoRifa];
    $idsGanadores = array();
    $premiosGanadores = array();
    $numerosPremios = array();
    $contadorPremioSesion = 0;
    foreach ($ganadoresAnteriores as $numeroGanador) {
        $contadorPremioSesion++;
        if (is_array($numeroGanador) && isset($numeroGanador['numero'])) {
            $numero = (string)$numeroGanador['numero'];
            $premiosGanadores[$numero] = isset($numeroGanador['premio'])
                ? (string)$numeroGanador['premio']
                : '';
            $numerosPremios[$numero] = isset($numeroGanador['numero_premio'])
                ? (int)$numeroGanador['numero_premio']
                : $contadorPremioSesion;
        } else {
            $numero = (string)$numeroGanador;
            $premiosGanadores[$numero] = '';
            $numerosPremios[$numero] = 0;
        }
        $idsGanadores['cliente:' . $numero] = true;
    }

    $disponibles = array();
    foreach ($participantesActuales as $participante) {
        if (!isset($idsGanadores['cliente:' . $participante['numero']])) {
            $disponibles[] = $participante;
        }
    }

    $cantidadPremios = (int)$_POST['cantidad'];
    if ($cantidadPremios > count($disponibles)) {
        responderRifaJson(400, array(
            'ok' => false,
            'mensaje' => 'Solo quedan ' . count($disponibles) . ' participante(s) disponible(s) para premios.'
        ));
    }

    $nombresPremios = array();
    for ($i = 1; $i <= $cantidadPremios; $i++) {
        $clavePremio = 'premio_' . $i;
        if (
            !isset($_POST[$clavePremio]) ||
            trim((string)$_POST[$clavePremio]) === ''
        ) {
            responderRifaJson(400, array(
                'ok' => false,
                'mensaje' => 'Escribe el nombre o descripción del premio ' . $i . '.'
            ));
        }

        $nombrePremio = trim((string)$_POST[$clavePremio]);
        if (mb_strlen($nombrePremio, 'UTF-8') > 100) {
            responderRifaJson(400, array(
                'ok' => false,
                'mensaje' => 'El nombre del premio ' . $i . ' no puede superar 100 caracteres.'
            ));
        }
        $nombresPremios[] = $nombrePremio;
    }

    try {
        $ganadores = array();
        for ($i = 0; $i < $cantidadPremios; $i++) {
            $indice = indiceAleatorioSeguro(count($disponibles));
            $ganador = $disponibles[$indice];
            $ganador['premio'] = $nombresPremios[$i];
            $ganador['numero_premio'] = $i + 1;
            $ganadores[] = $ganador;
            array_splice($disponibles, $indice, 1);
        }
    } catch (Exception $e) {
        error_log('Error al sortear ganadores: ' . $e->getMessage());
        responderRifaJson(500, array('ok' => false, 'mensaje' => 'No se pudo completar el sorteo de forma segura.'));
    }

    foreach ($ganadores as $ganador) {
        $_SESSION['rifa_ganadores'][$periodoRifa][] = array(
            'numero' => $ganador['numero'],
            'premio' => $ganador['premio'],
            'numero_premio' => $ganador['numero_premio']
        );
    }

    responderRifaJson(200, array(
        'ok' => true,
        'participantes' => array_values(array_filter($participantesActuales, function ($participante) use ($idsGanadores) {
            return !isset($idsGanadores['cliente:' . $participante['numero']]);
        })),
        'ganadores' => $ganadores
    ));
}

if (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';
    $participantes = obtenerParticipantesRifa($conn, $anioActual, $mesActual);
    if ($participantes === false) {
        $error = 'Ocurrió un error al consultar los participantes.';
        $participantes = array();
    }
}

if (
    !isset($_SESSION['rifa_ganadores']) ||
    !is_array($_SESSION['rifa_ganadores']) ||
    !isset($_SESSION['rifa_ganadores'][$periodoRifa])
) {
    $_SESSION['rifa_ganadores'] = array($periodoRifa => array());
}
$ganadoresAnteriores = $_SESSION['rifa_ganadores'][$periodoRifa];
$idsGanadores = array();
$premiosGanadores = array();
$numerosPremios = array();
foreach ($ganadoresAnteriores as $numeroGanador) {
    if (is_array($numeroGanador) && isset($numeroGanador['numero'])) {
        $numero = (string)$numeroGanador['numero'];
        $premiosGanadores[$numero] = isset($numeroGanador['premio'])
            ? (string)$numeroGanador['premio']
            : '';
        $numerosPremios[$numero] = isset($numeroGanador['numero_premio'])
            ? (int)$numeroGanador['numero_premio']
            : 0;
    } else {
        $numero = (string)$numeroGanador;
        $premiosGanadores[$numero] = '';
        $numerosPremios[$numero] = 0;
    }
    $idsGanadores['cliente:' . $numero] = true;
}
$participantesDisponibles = array();
foreach ($participantes as $participante) {
    if (!isset($idsGanadores['cliente:' . $participante['numero']])) {
        $participantesDisponibles[] = $participante;
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rifa de clientes - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .wheel-frame { position: relative; max-width: 560px; margin: 0 auto; }
        .wheel-container { width: 100%; height: 500px; min-height: 360px; }
        .wheel-container canvas {
            display: block;
            width: 100% !important;
            height: 100% !important;
        }
        .wheel-pointer {
            position: absolute;
            z-index: 2;
            top: 50%;
            right: -2px;
            width: 0;
            height: 0;
            border-top: 20px solid transparent;
            border-bottom: 20px solid transparent;
            border-right: 36px solid #dc3545;
            transform: translateY(-50%);
            filter: drop-shadow(0 2px 2px rgba(0, 0, 0, .35));
        }
        .winner-card { min-height: 84px; }
        .table thead th { white-space: nowrap; }
        @media (max-width: 576px) {
            .wheel-container { height: 360px; }
            .wheel-pointer { border-top-width: 15px; border-bottom-width: 15px; border-right-width: 27px; }
        }
    </style>
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <header class="page-header text-white py-4 mb-4 shadow-sm">
        <div class="container">
            <h1 class="h2 mb-1">Rifa de clientes</h1>
            <p class="fw-bold fs-5 mb-1">¡Mucha suerte!</p>
            <p class="mb-1 opacity-75">Participan clientes activos con 0 meses de morosidad.</p>
            <small class="opacity-75">Participantes consultados: <?= count($participantes) ?></small>
        </div>
    </header>

    <main class="container pb-5">
        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?= escaparRifa($error) ?></div>
        <?php else: ?>
            <div class="row g-4">
                <section class="col-12 col-lg-7" aria-labelledby="tituloSorteo">
                    <div class="card shadow-sm h-100">
                        <div class="card-header bg-white py-3">
                            <h2 class="h5 mb-0" id="tituloSorteo">Sorteo</h2>
                        </div>
                        <div class="card-body">
                            <div class="wheel-frame">
                                <span class="wheel-pointer" aria-hidden="true"></span>
                                <div
                                    id="rueda"
                                    class="wheel-container"
                                    role="img"
                                    aria-label="Ruleta de participantes elegibles"
                                ></div>
                            </div>

                            <form id="formulario-sorteo" class="row g-3 align-items-end mt-2">
                                <input type="hidden" name="csrf" value="<?= escaparRifa($_SESSION['csrf_rifa']) ?>">
                                <div class="col-12 col-sm-5">
                                    <label for="cantidad-premios" class="form-label">Cantidad de premios</label>
                                    <input
                                        type="number"
                                        class="form-control"
                                        id="cantidad-premios"
                                        name="cantidad"
                                        min="1"
                                        max="<?= count($participantesDisponibles) ?>"
                                        value="<?= count($participantesDisponibles) > 0 ? '1' : '0' ?>"
                                        <?= count($participantesDisponibles) === 0 ? 'disabled' : '' ?>
                                        required
                                    >
                                </div>
                                <div class="col-12 col-sm-7">
                                    <button
                                        type="submit"
                                        class="btn btn-primary w-100"
                                        id="boton-sortear"
                                        <?= count($participantesDisponibles) === 0 ? 'disabled' : '' ?>
                                    >
                                        Sortear premios
                                    </button>
                                </div>
                                <div class="col-12" id="lista-premios"></div>
                            </form>
                            <p class="form-text mt-2 mb-0">
                                Cada cliente puede ganar una sola vez durante esta sesión de rifa.
                            </p>
                            <div id="estado-sorteo" class="mt-3" role="status" aria-live="polite"></div>
                        </div>
                    </div>
                </section>

                <section class="col-12 col-lg-5" aria-labelledby="tituloGanadores">
                    <div class="card shadow-sm h-100">
                        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center gap-2">
                            <h2 class="h5 mb-0" id="tituloGanadores">Resultados del sorteo</h2>
                            <div class="d-flex flex-wrap gap-2 justify-content-end">
                                <button type="button" class="btn btn-outline-primary btn-sm" id="boton-copiar-foto">
                                    Copiar foto
                                </button>
                                <button type="button" class="btn btn-outline-success btn-sm" id="boton-descargar-foto">
                                    Descargar foto
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm" id="boton-limpiar">
                                    Limpiar resultados
                                </button>
                            </div>
                        </div>
                        <div class="card-body" id="tarjeta-resultados">
                            <ol id="lista-ganadores" class="list-group list-group-numbered">
                                <?php foreach ($participantes as $participante): ?>
                                    <?php if (isset($idsGanadores['cliente:' . $participante['numero']])): ?>
                                        <li class="list-group-item winner-card">
                                            <strong><?= escaparRifa($participante['nombre']) ?></strong>
                                            <div class="small text-secondary">
                                                Contrato <?= escaparRifa($participante['numero']) ?> - Ganador de esta sesión
                                                <?php if (isset($premiosGanadores[$participante['numero']]) && $premiosGanadores[$participante['numero']] !== ''): ?>
                                                    <br>Premio <?= (int)$numerosPremios[$participante['numero']] ?>:
                                                    <?= escaparRifa($premiosGanadores[$participante['numero']]) ?>
                                                <?php endif; ?>
                                            </div>
                                        </li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ol>
                            <?php if (count($ganadoresAnteriores) === 0): ?>
                                <p id="sin-ganadores" class="text-secondary mb-0">
                                    Los ganadores aparecerán aquí al realizar el sorteo.
                                </p>
                            <?php else: ?>
                                <p id="sin-ganadores" class="text-secondary mb-0 d-none">
                                    Los ganadores aparecerán aquí al realizar el sorteo.
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>

            <section class="card shadow-sm mt-4" aria-labelledby="tituloParticipantes">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0" id="tituloParticipantes">Participantes elegibles</h2>
                    <span class="badge text-bg-primary" id="contador-participantes">
                        <?= count($participantesDisponibles) ?> disponibles
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-striped table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Contrato</th>
                                <th scope="col">Razón social</th>
                                <th scope="col">Sector</th>
                                <th scope="col">Estado</th>
                                <th scope="col">Meses morosos</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($participantes) === 0): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-secondary py-4">
                                        No hay clientes activos que cumplan los criterios de la rifa.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($participantes as $participante): ?>
                                    <?php $yaGano = isset($idsGanadores['cliente:' . $participante['numero']]); ?>
                                    <tr>
                                        <td><?= escaparRifa($participante['numero']) ?></td>
                                        <td><?= escaparRifa($participante['nombre']) ?></td>
                                        <td><?= escaparRifa($participante['sector'] !== '' ? $participante['sector'] : '-') ?></td>
                                        <td><span class="badge text-bg-success">Activo</span></td>
                                        <td>
                                            <?= (int)$participante['mesesMorosos'] ?>
                                            <?= $yaGano ? ' - Ganador' : '' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <?php if (!$error): ?>
        <script>
            (function () {
            var participantes = <?= json_encode($participantesDisponibles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?> || [];
            var formulario = document.getElementById('formulario-sorteo');
            var cantidadPremios = document.getElementById('cantidad-premios');
            var botonSortear = document.getElementById('boton-sortear');
            var estadoSorteo = document.getElementById('estado-sorteo');
            var listaGanadores = document.getElementById('lista-ganadores');
            var contadorParticipantes = document.getElementById('contador-participantes');
            var sinGanadores = document.getElementById('sin-ganadores');
            var listaPremios = document.getElementById('lista-premios');
            var contenedorRueda = document.getElementById('rueda');
            var botonLimpiar = document.getElementById('boton-limpiar');
            var botonCopiarFoto = document.getElementById('boton-copiar-foto');
            var botonDescargarFoto = document.getElementById('boton-descargar-foto');
            var colores = ['#0d6efd', '#198754', '#ffc107', '#dc3545', '#6610f2', '#20c997'];
            var rotacionActual = 0;
            var animacionActiva = false;
            var canvas = document.createElement('canvas');
            var contexto = canvas.getContext('2d');
            var logoRifa = new Image();
            var logoDisponible = false;

            logoRifa.onload = function () {
                logoDisponible = true;
                dibujarRueda();
            };
            logoRifa.src = 'logo.png';

            contenedorRueda.appendChild(canvas);

            function normalizarAngulo(angulo) {
                angulo = angulo % 360;
                return angulo < 0 ? angulo + 360 : angulo;
            }

            function redimensionarCanvas() {
                var ratio = window.devicePixelRatio || 1;
                var ancho = contenedorRueda.clientWidth;
                var alto = contenedorRueda.clientHeight;
                if (ancho < 1 || alto < 1) return;
                canvas.width = Math.round(ancho * ratio);
                canvas.height = Math.round(alto * ratio);
                canvas.style.width = ancho + 'px';
                canvas.style.height = alto + 'px';
                contexto.setTransform(ratio, 0, 0, ratio, 0, 0);
                dibujarRueda();
            }

            function dibujarRueda() {
                if (!contexto || participantes.length === 0) return;

                var ancho = canvas.clientWidth;
                var alto = canvas.clientHeight;
                var centroX = ancho / 2;
                var centroY = alto / 2;
                var radio = Math.max(40, Math.min(ancho, alto) * 0.46);
                var cantidad = participantes.length;
                var anguloSegmento = 360 / cantidad;

                contexto.clearRect(0, 0, ancho, alto);
                contexto.save();
                contexto.translate(centroX, centroY);
                contexto.rotate((rotacionActual * Math.PI) / 180);

                for (var i = 0; i < cantidad; i++) {
                    var inicio = (i * anguloSegmento * Math.PI) / 180;
                    var fin = ((i + 1) * anguloSegmento * Math.PI) / 180;

                    contexto.beginPath();
                    contexto.moveTo(0, 0);
                    contexto.arc(0, 0, radio, inicio, fin);
                    contexto.closePath();
                    contexto.fillStyle = colores[i % colores.length];
                    contexto.fill();
                    contexto.strokeStyle = '#ffffff';
                    contexto.lineWidth = cantidad > 100 ? 0.35 : 1;
                    contexto.stroke();

                    if (cantidad <= 40) {
                        var centro = (((i + 0.5) * anguloSegmento) * Math.PI) / 180;
                        contexto.save();
                        contexto.rotate(centro);
                        contexto.textAlign = 'right';
                        contexto.textBaseline = 'middle';
                        contexto.fillStyle = i % 2 === 0 ? '#ffffff' : '#212529';
                        contexto.font = '600 14px Arial';
                        contexto.fillText(participantes[i].nombre + ' [' + participantes[i].numero + ']', radio - 12, 0, radio * 0.68);
                        contexto.restore();
                    } else if (cantidad <= 80) {
                        var centroPequeno = (((i + 0.5) * anguloSegmento) * Math.PI) / 180;
                        contexto.save();
                        contexto.rotate(centroPequeno);
                        contexto.textAlign = 'right';
                        contexto.textBaseline = 'middle';
                        contexto.fillStyle = '#ffffff';
                        contexto.font = '600 11px Arial';
                        contexto.fillText(participantes[i].numero, radio - 8, 0, radio * 0.55);
                        contexto.restore();
                    }
                }

                contexto.beginPath();
                contexto.arc(0, 0, Math.max(18, radio * 0.12), 0, Math.PI * 2);
                contexto.fillStyle = '#ffffff';
                contexto.fill();
                contexto.strokeStyle = '#0d6efd';
                contexto.lineWidth = 4;
                contexto.stroke();
                contexto.restore();

                if (logoDisponible) {
                    var diametroLogo = Math.max(44, radio * 0.24);
                    var escala = Math.min(
                        diametroLogo / logoRifa.naturalWidth,
                        diametroLogo / logoRifa.naturalHeight
                    );
                    var anchoLogo = logoRifa.naturalWidth * escala;
                    var altoLogo = logoRifa.naturalHeight * escala;

                    contexto.save();
                    contexto.beginPath();
                    contexto.arc(centroX, centroY, diametroLogo / 2, 0, Math.PI * 2);
                    contexto.clip();
                    contexto.drawImage(
                        logoRifa,
                        centroX - anchoLogo / 2,
                        centroY - altoLogo / 2,
                        anchoLogo,
                        altoLogo
                    );
                    contexto.restore();
                }
            }

            function animarGanador(indiceGanador) {
                return new Promise(function (resolver) {
                    if (participantes.length === 0) {
                        resolver();
                        return;
                    }

                    var cantidad = participantes.length;
                    var anguloSegmento = 360 / cantidad;
                    var anguloCentro = indiceGanador * anguloSegmento + anguloSegmento / 2;
                    var destino = normalizarAngulo(-anguloCentro);
                    var actual = normalizarAngulo(rotacionActual);
                    var diferencia = normalizarAngulo(destino - actual);
                    var rotacionDestino = rotacionActual + 5 * 360 + diferencia;
                    var inicio = performance.now();
                    var duracion = 4200;
                    animacionActiva = true;
                    var rotacionInicial = rotacionActual;

                    function paso(tiempo) {
                        var progreso = Math.min(1, (tiempo - inicio) / duracion);
                        var suavizado = 1 - Math.pow(1 - progreso, 3);
                        rotacionActual = rotacionInicial + (rotacionDestino - rotacionInicial) * suavizado;
                        dibujarRueda();

                        if (progreso < 1) {
                            window.requestAnimationFrame(paso);
                        } else {
                            rotacionActual = rotacionDestino;
                            animacionActiva = false;
                            dibujarRueda();
                            resolver();
                        }
                    }

                    window.requestAnimationFrame(paso);
                });
            }

            function mostrarError(mensaje) {
                estadoSorteo.className = 'alert alert-danger mt-3';
                estadoSorteo.textContent = mensaje;
            }

            function actualizarControles() {
                contadorParticipantes.textContent = participantes.length + ' disponible(s)';
                cantidadPremios.max = participantes.length;
                if (participantes.length === 0) {
                    cantidadPremios.value = '0';
                    cantidadPremios.disabled = true;
                    botonSortear.disabled = true;
                    estadoSorteo.className = 'alert alert-info mt-3';
                    estadoSorteo.textContent = 'Ya no quedan participantes disponibles en esta sesión.';
                } else {
                    cantidadPremios.disabled = false;
                    botonSortear.disabled = false;
                    if (parseInt(cantidadPremios.value, 10) > participantes.length) {
                        cantidadPremios.value = String(participantes.length);
                    }
                }
            }

            function actualizarCamposPremios() {
                var cantidad = parseInt(cantidadPremios.value, 10);
                var maximo = parseInt(cantidadPremios.max, 10) || 0;
                var valoresGuardados = {};

                if (listaPremios) {
                    listaPremios.querySelectorAll('input').forEach(function (entrada) {
                        valoresGuardados[entrada.name] = entrada.value;
                    });
                }

                if (!cantidad || cantidad < 1) {
                    cantidad = 1;
                }
                if (maximo > 0 && cantidad > maximo) {
                    cantidad = maximo;
                    cantidadPremios.value = String(cantidad);
                }

                listaPremios.innerHTML = '';

                var fila = document.createElement('div');
                fila.className = 'row g-2';

                for (var i = 1; i <= cantidad; i++) {
                    var columna = document.createElement('div');
                    var etiqueta = document.createElement('label');
                    var entrada = document.createElement('input');

                    columna.className = 'col-12 col-md-6';
                    etiqueta.className = 'form-label';
                    etiqueta.htmlFor = 'premio-' + i;
                    etiqueta.textContent = 'Nombre del premio ' + i;
                    entrada.type = 'text';
                    entrada.className = 'form-control';
                    entrada.id = 'premio-' + i;
                    entrada.name = 'premio_' + i;
                    entrada.maxLength = 100;
                    entrada.required = true;
                    entrada.placeholder = 'Ejemplo: Primer premio';
                    if (valoresGuardados[entrada.name]) {
                        entrada.value = valoresGuardados[entrada.name];
                    }

                    columna.appendChild(etiqueta);
                    columna.appendChild(entrada);
                    fila.appendChild(columna);
                }

                listaPremios.appendChild(fila);
            }

            cantidadPremios.addEventListener('input', actualizarCamposPremios);
            cantidadPremios.addEventListener('change', actualizarCamposPremios);

            botonLimpiar.addEventListener('click', function () {
                if (!window.confirm('¿Deseas limpiar todos los resultados del sorteo actual?')) {
                    return;
                }

                botonLimpiar.disabled = true;

                var datos = new FormData();
                datos.append('accion', 'limpiar');
                datos.append(
                    'csrf',
                    formulario.querySelector('[name="csrf"]').value
                );

                fetch('rifa.php', {
                    method: 'POST',
                    body: datos,
                    credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                }).then(function (respuesta) {
                    return respuesta.json();
                }).then(function (contenido) {
                    if (!contenido.ok) {
                        throw new Error(
                            contenido.mensaje ||
                            'No se pudieron limpiar los resultados.'
                        );
                    }
                    window.location.reload();
                }).catch(function (error) {
                    botonLimpiar.disabled = false;
                    estadoSorteo.className = 'alert alert-danger mt-3';
                    estadoSorteo.textContent = error.message;
                });
            });

            function esperar(ms) {
                return new Promise(function (resolver) {
                    window.setTimeout(resolver, ms);
                });
            }

            function agregarGanador(ganador, numeroPremio) {
                var elemento = document.createElement('li');
                var nombre = document.createElement('strong');
                var detalle = document.createElement('div');
                elemento.className = 'list-group-item winner-card';
                nombre.textContent = ganador.nombre;
                detalle.className = 'small text-secondary';
                detalle.textContent = 'Contrato ' + ganador.numero + ' - Premio ' + numeroPremio;
                if (ganador.premio) {
                    var descripcion = document.createElement('span');
                    descripcion.textContent = ' - ' + ganador.premio;
                    detalle.appendChild(descripcion);
                }
                elemento.appendChild(nombre);
                elemento.appendChild(detalle);
                listaGanadores.appendChild(elemento);
                sinGanadores.classList.add('d-none');
            }

            function obtenerGanadoresImagen() {
                var elementos = listaGanadores.querySelectorAll('li');
                var ganadores = [];

                for (var i = 0; i < elementos.length; i++) {
                    ganadores.push({
                        nombre: elementos[i].querySelector('strong')
                            ? elementos[i].querySelector('strong').textContent
                            : '',
                        detalle: elementos[i].querySelector('.small')
                            ? elementos[i].querySelector('.small').textContent
                            : ''
                    });
                }

                return ganadores;
            }

            function ajustarTexto(contexto, texto, anchoMaximo) {
                var palabras = texto.split(' ');
                var lineas = [];
                var linea = '';

                for (var i = 0; i < palabras.length; i++) {
                    var prueba = linea ? linea + ' ' + palabras[i] : palabras[i];
                    if (contexto.measureText(prueba).width <= anchoMaximo) {
                        linea = prueba;
                    } else {
                        if (linea) lineas.push(linea);
                        linea = palabras[i];
                    }
                }

                if (linea) lineas.push(linea);
                return lineas;
            }

            function generarImagenGanadores() {
                return new Promise(function (resolver, rechazar) {
                    var ganadores = obtenerGanadoresImagen();

                    if (ganadores.length === 0) {
                        rechazar(new Error('No hay ganadores para crear la foto.'));
                        return;
                    }

                    var escala = 2;
                    var margen = 60;
                    var ancho = 1080;
                    var alto = 260 + ganadores.length * 145;
                    var canvasFoto = document.createElement('canvas');
                    var contextoFoto = canvasFoto.getContext('2d');

                    canvasFoto.width = ancho * escala;
                    canvasFoto.height = alto * escala;
                    contextoFoto.scale(escala, escala);

                    contextoFoto.fillStyle = '#f5f7fb';
                    contextoFoto.fillRect(0, 0, ancho, alto);

                    contextoFoto.fillStyle = '#0d6efd';
                    contextoFoto.fillRect(0, 0, ancho, 180);

                    var logo = new Image();
                    logo.onload = function () {
                        contextoFoto.drawImage(logo, margen, 35, 110, 110);
                        finalizarFoto();
                    };
                    logo.onerror = function () {
                        finalizarFoto();
                    };
                    logo.src = 'logo.png';

                    function finalizarFoto() {
                        contextoFoto.fillStyle = '#ffffff';
                        contextoFoto.textAlign = 'left';
                        contextoFoto.font = '700 48px Arial';
                        contextoFoto.fillText('Resultados del sorteo', 190, 82);

                        contextoFoto.font = '700 24px Arial';
                        contextoFoto.fillText('¡Mucha suerte!', 190, 125);

                        var y = 220;
                        contextoFoto.font = '700 28px Arial';

                        for (var i = 0; i < ganadores.length; i++) {
                            var color = i % 2 === 0 ? '#ffffff' : '#eef4ff';
                            contextoFoto.fillStyle = color;
                            contextoFoto.fillRect(margen, y - 55, ancho - margen * 2, 120);

                            contextoFoto.fillStyle = '#0d6efd';
                            contextoFoto.beginPath();
                            contextoFoto.arc(margen + 48, y, 30, 0, Math.PI * 2);
                            contextoFoto.fill();
                            contextoFoto.fillStyle = '#ffffff';
                            contextoFoto.textAlign = 'center';
                            contextoFoto.font = '700 24px Arial';
                            contextoFoto.fillText(String(i + 1), margen + 48, y + 8);

                            contextoFoto.textAlign = 'left';
                            contextoFoto.fillStyle = '#212529';
                            contextoFoto.font = '700 28px Arial';

                            var nombreLineas = ajustarTexto(
                                contextoFoto,
                                ganadores[i].nombre,
                                ancho - margen * 2 - 150
                            );
                            contextoFoto.fillText(
                                nombreLineas[0] || '',
                                margen + 100,
                                y - 12
                            );

                            contextoFoto.fillStyle = '#6c757d';
                            contextoFoto.font = '22px Arial';
                            var detalleLineas = ajustarTexto(
                                contextoFoto,
                                ganadores[i].detalle,
                                ancho - margen * 2 - 150
                            );
                            contextoFoto.fillText(
                                detalleLineas[0] || '',
                                margen + 100,
                                y + 26
                            );

                            y += 145;
                        }

                        resolver(canvasFoto);
                    }
                });
            }

            function descargarLienzo(canvasFoto) {
                var enlace = document.createElement('a');
                enlace.download =
                    'ganadores-rifa-' +
                    new Date().toISOString().slice(0, 10) +
                    '.png';
                enlace.href = canvasFoto.toDataURL('image/png');
                document.body.appendChild(enlace);
                enlace.click();
                enlace.remove();
            }

            botonDescargarFoto.addEventListener('click', function () {
                botonDescargarFoto.disabled = true;
                estadoSorteo.className = 'alert alert-info mt-3';
                estadoSorteo.textContent = 'Preparando la foto...';

                generarImagenGanadores().then(function (canvasFoto) {
                    descargarLienzo(canvasFoto);
                    estadoSorteo.className = 'alert alert-success mt-3';
                    estadoSorteo.textContent = 'Foto descargada.';
                }).catch(function (error) {
                    mostrarError(error.message);
                }).finally(function () {
                    botonDescargarFoto.disabled = false;
                });
            });

            botonCopiarFoto.addEventListener('click', function () {
                botonCopiarFoto.disabled = true;
                estadoSorteo.className = 'alert alert-info mt-3';
                estadoSorteo.textContent = 'Preparando la foto...';

                generarImagenGanadores().then(function (canvasFoto) {
                    return new Promise(function (resolver, rechazar) {
                        canvasFoto.toBlob(function (blob) {
                            if (!blob) {
                                rechazar(new Error('No se pudo generar la imagen.'));
                                return;
                            }

                            if (
                                navigator.clipboard &&
                                window.ClipboardItem &&
                                navigator.clipboard.write
                            ) {
                                navigator.clipboard.write([
                                    new ClipboardItem({
                                        'image/png': blob
                                    })
                                ]).then(resolver).catch(rechazar);
                            } else {
                                rechazar(new Error(
                                    'El navegador no permite copiar imágenes directamente. Usa Descargar foto.'
                                ));
                            }
                        }, 'image/png');
                    });
                }).then(function () {
                    estadoSorteo.className = 'alert alert-success mt-3';
                    estadoSorteo.textContent = 'Foto copiada al portapapeles.';
                }).catch(function (error) {
                    mostrarError(error.message);
                }).finally(function () {
                    botonCopiarFoto.disabled = false;
                });
            });

            redimensionarCanvas();
            actualizarControles();
            actualizarCamposPremios();

            if (window.ResizeObserver) {
                new ResizeObserver(redimensionarCanvas).observe(contenedorRueda);
            } else {
                window.addEventListener('resize', redimensionarCanvas);
            }

            formulario.addEventListener('submit', function (evento) {
                evento.preventDefault();
                if (animacionActiva || !formulario.reportValidity()) {
                    return;
                }

                var datos = new FormData(formulario);
                datos.append('accion', 'sortear');
                botonSortear.disabled = true;
                cantidadPremios.disabled = true;
                estadoSorteo.className = 'alert alert-info mt-3';
                estadoSorteo.textContent = 'Preparando el sorteo...';

                fetch('rifa.php', {
                    method: 'POST',
                    body: datos,
                    credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                }).then(function (respuesta) {
                    return respuesta.json().then(function (contenido) {
                        if (!respuesta.ok || !contenido.ok) {
                            throw new Error(contenido.mensaje || 'Ocurrió un error al realizar el sorteo.');
                        }
                        return contenido;
                    });
                }).then(function (contenido) {
                    var secuencia = Promise.resolve();
                    contenido.ganadores.forEach(function (ganador, indice) {
                        secuencia = secuencia.then(function () {
                            var indiceGanador = participantes.findIndex(function (participante) {
                                return participante.numero === ganador.numero;
                            });
                            if (indiceGanador < 0) {
                                throw new Error('No se pudo ubicar al ganador en la rueda.');
                            }
                            estadoSorteo.textContent =
                                'Sorteando ' +
                                ganador.premio +
                                ' (' +
                                (indice + 1) +
                                ' de ' +
                                contenido.ganadores.length +
                                ')...';
                            return animarGanador(indiceGanador).then(function () {
                                agregarGanador(ganador, indice + 1);
                                participantes.splice(indiceGanador, 1);
                                dibujarRueda();
                            });
                        });
                    });
                    return secuencia;
                }).then(function () {
                    actualizarControles();
                    if (participantes.length > 0) {
                        estadoSorteo.className = 'alert alert-success mt-3';
                        estadoSorteo.textContent = 'Sorteo completado. Los resultados se muestran a la derecha.';
                    }
                }).catch(function (error) {
                    mostrarError(error.message);
                    actualizarControles();
                }).finally(function () {
                    botonSortear.disabled = participantes.length === 0;
                    if (participantes.length > 0) {
                        cantidadPremios.disabled = false;
                    }
                });
            });
            }());
        </script>
    <?php endif; ?>
</body>
</html>
