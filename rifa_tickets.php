<?php
/* Hoja de tickets imprimible / guardar como PDF. Compatible con PHP 5.6. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

function escaparTicketRifa($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$porHoja = isset($_GET['por_hoja']) ? (int)$_GET['por_hoja'] : 32;
if ($porHoja < 1 || $porHoja > 32) {
    $porHoja = 32;
}
$columnasPorHoja = $porHoja <= 2 ? 1 : ($porHoja <= 8 ? 2 : ($porHoja <= 12 ? 3 : 4));
$filasPorHoja = (int)ceil($porHoja / $columnasPorHoja);

$anioActual = (int)date('Y');
$mesActual = (int)date('n');
$error = null;
$participantes = array();

if (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    $sql = "
        SELECT
            c.Num_Cliente,
            LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
            LTRIM(RTRIM(c.txtsector)) AS txtsector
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

    $consulta = sqlsrv_query($conn, $sql, array($anioActual, $mesActual));
    if ($consulta === false) {
        error_log('Error SQL al consultar participantes para tickets: ' . print_r(sqlsrv_errors(), true));
        $error = 'Ocurrió un error al consultar los participantes elegibles.';
    } else {
        while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
            $numero = trim((string)$fila['Num_Cliente']);
            $nombre = isset($fila['razonsocial'])
                ? trim((string)$fila['razonsocial'])
                : '';

            if ($nombre === '') {
                $nombre = 'Contrato ' . $numero;
            }

            $participantes[] = array(
                'numero' => $numero,
                'nombre' => $nombre,
                'sector' => isset($fila['txtsector'])
                    ? trim((string)$fila['txtsector'])
                    : ''
            );
        }
        sqlsrv_free_stmt($consulta);
    }
}

$paginas = array_chunk($participantes, $porHoja);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tickets de rifa - Cable Tuy C.A.</title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 20px;
            background: #e9edf3;
            color: #172033;
            font-family: Arial, Helvetica, sans-serif;
        }

        .acciones {
            display: flex;
            justify-content: center;
            gap: 12px;
            margin: 0 auto 20px;
        }

        .acciones button,
        .acciones a {
            border: 0;
            border-radius: 6px;
            padding: 11px 18px;
            color: #fff;
            background: #0d6efd;
            font-size: 15px;
            text-decoration: none;
            cursor: pointer;
        }

        .acciones a {
            background: #6c757d;
        }

        .aviso {
            max-width: 760px;
            margin: 0 auto 18px;
            padding: 12px 16px;
            border-radius: 6px;
            background: #fff;
            text-align: center;
        }

        .pagina {
            display: grid;
            grid-template-columns: repeat(var(--ticket-columnas), minmax(0, 1fr));
            grid-template-rows: repeat(var(--ticket-filas), minmax(0, 1fr));
            gap: 0.16in;
            width: 8in;
            height: 10.5in;
            margin: 0 auto 20px;
            padding: 0.05in;
            background: #fff;
            box-shadow: 0 2px 12px rgba(0, 0, 0, .15);
            page-break-after: always;
            break-after: page;
        }

        .pagina:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .ticket {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-width: 0;
            padding: 0.16in;
            border: 1.5px dashed #5d6778;
            border-radius: 8px;
            overflow: hidden;
        }

        .ticket::after {
            position: absolute;
            right: -17px;
            bottom: -17px;
            width: 50px;
            height: 50px;
            border: 1px solid #dce2eb;
            border-radius: 50%;
            content: '';
        }

        .ticket-cabecera {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-bottom: 7px;
            border-bottom: 1px solid #dce2eb;
        }

        .ticket-cabecera img {
            width: 52px;
            height: 38px;
            object-fit: contain;
        }

        .marca {
            color: #0d6efd;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .04em;
        }

        .subtitulo {
            margin-top: 3px;
            color: #647084;
            font-size: 9px;
        }

        .ticket-datos {
            padding: 7px 0;
        }

        .ticket-nombre {
            display: -webkit-box;
            max-height: 0.66in;
            overflow: hidden;
            color: #172033;
            font-size: 15px;
            font-weight: 700;
            line-height: 1.2;
            overflow-wrap: anywhere;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 3;
        }

        .ticket-numero {
            margin-top: 6px;
            color: #0d6efd;
            font-size: 12px;
            font-weight: 700;
        }

        .ticket-sector {
            margin-top: 4px;
            color: #647084;
            font-size: 10px;
        }

        .ticket-pie {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-top: 6px;
            border-top: 1px solid #dce2eb;
            color: #647084;
            font-size: 9px;
        }

        .numero-ticket {
            font-weight: 700;
        }

        .tickets-compactos .ticket {
            padding: 0.1in;
            border-radius: 5px;
        }

        .tickets-compactos .ticket::after {
            width: 30px;
            height: 30px;
        }

        .tickets-compactos .ticket-cabecera {
            gap: 6px;
            padding-bottom: 4px;
        }

        .tickets-compactos .ticket-cabecera img {
            width: 38px;
            height: 27px;
        }

        .tickets-compactos .marca {
            font-size: 9px;
        }

        .tickets-compactos .subtitulo {
            font-size: 7px;
        }

        .tickets-compactos .ticket-datos {
            padding: 4px 0;
        }

        .tickets-compactos .ticket-nombre {
            max-height: 0.4in;
            font-size: 11px;
            -webkit-line-clamp: 2;
        }

        .tickets-compactos .ticket-numero {
            margin-top: 3px;
            font-size: 9px;
        }

        .tickets-compactos .ticket-sector {
            display: none;
        }

        .tickets-compactos .ticket-pie {
            padding-top: 4px;
            font-size: 7px;
        }

        .vacio {
            grid-column: 1 / -1;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #647084;
            text-align: center;
        }

        @page {
            size: letter portrait;
            margin: 0.25in;
        }

        @media print {
            body {
                padding: 0;
                background: #fff;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .acciones,
            .aviso {
                display: none !important;
            }

            .pagina {
                width: 8in;
                height: 10.5in;
                margin: 0;
                padding: 0.05in;
                box-shadow: none;
            }
        }

        @media screen and (max-width: 850px) {
            .pagina {
                transform: scale(.85);
                transform-origin: top center;
                margin-bottom: -1.5in;
            }
        }
    </style>
</head>
<body>
    <?php if ($error): ?>
        <div class="aviso"><?= escaparTicketRifa($error) ?></div>
    <?php else: ?>
        <div class="acciones">
            <form method="get" action="rifa_tickets.php">
                <label for="por-hoja">Tickets por hoja (máximo 30)</label>
                <input
                    type="number"
                    id="por-hoja"
                    name="por_hoja"
                    min="1"
                    max="32"
                    value="<?= (int)$porHoja ?>"
                    required
                >
                <button type="submit">Aplicar cantidad</button>
            </form>
            <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
            <a href="rifa.php">Volver a la rifa</a>
        </div>
        <div class="aviso">
            <?= count($participantes) ?> tickets elegibles. En el diálogo de impresión,
            selecciona <strong>Guardar como PDF</strong> y papel tamaño <strong>Carta</strong>.
            Se imprimirán <?= (int)$porHoja ?> ticket(s) por hoja.
        </div>

        <?php if (count($participantes) === 0): ?>
            <div class="pagina">
                <div class="vacio">
                    No hay clientes activos con 0 meses de morosidad para generar tickets.
                </div>
            </div>
        <?php else: ?>
            <?php foreach ($paginas as $paginaIndice => $tickets): ?>
                <section
                    class="pagina<?= $porHoja > 12 ? ' tickets-compactos' : '' ?>"
                    style="--ticket-columnas: <?= (int)$columnasPorHoja ?>; --ticket-filas: <?= (int)$filasPorHoja ?>;"
                >
                    <?php foreach ($tickets as $indiceTicket => $ticket): ?>
                        <?php $numeroTicket = ($paginaIndice * $porHoja) + $indiceTicket + 1; ?>
                        <article class="ticket">
                            <header class="ticket-cabecera">
                                <img src="logo.png" alt="Cable Tuy C.A.">
                                <div>
                                    <div class="marca">RIFA 24-12-2026.</div>
                                    <div class="subtitulo">¡Feliz Ganador!</div>
                                </div>
                            </header>

                            <div class="ticket-datos">
                                <div class="ticket-nombre">
                                    <?= escaparTicketRifa($ticket['nombre']) ?>
                                </div>
                                <div class="ticket-numero">
                                    Contrato: <?= escaparTicketRifa($ticket['numero']) ?>
                                </div>
                                <?php if ($ticket['sector'] !== ''): ?>
                                    <div class="ticket-sector">
                                        Sector: <?= escaparTicketRifa($ticket['sector']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <footer class="ticket-pie">
                                <span>Participante elegible</span>
                                <span class="numero-ticket">
                                    Ticket <?= (int)$numeroTicket ?>
                                </span>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php endif; ?>
</body>
</html>
