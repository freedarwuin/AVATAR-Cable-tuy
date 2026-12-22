<?php
/* Menú compartido para las páginas del sistema. Compatible con PHP 5.6. */
$paginaActual = basename(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '');
$inicioActivo = ($paginaActual === 'index.php');
$cierreActivo = ($paginaActual === 'cierre_diario.php');
$contratosActivos = ($paginaActual === 'reasignar_contrato.php');
$ajusteActivo = ($paginaActual === 'ajustar_cuadre.php');
$rifaActiva = ($paginaActual === 'rifa.php');
$rifaActiva2 = ($paginaActual === 'rifa_tickets.php');
?>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4" aria-label="Menú principal">
    <div class="container">
        <a class="navbar-brand" href="index.php" aria-label="Cable Tuy C.A. - Inicio">
            <img src="logo.png" alt="Cable Tuy C.A." height="40">
        </a>
        <button class="navbar-toggler" type="button"
                data-bs-toggle="collapse"
                data-bs-target="#menuPrincipal"
                aria-controls="menuPrincipal"
                aria-expanded="false"
                aria-label="Mostrar menú">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="menuPrincipal">
            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link<?= $inicioActivo ? ' active' : '' ?>"
                       href="index.php"<?= $inicioActivo ? ' aria-current="page"' : '' ?>>
                        Clientes
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link<?= $cierreActivo ? ' active' : '' ?>"
                       href="cierre_diario.php"<?= $cierreActivo ? ' aria-current="page"' : '' ?>>
                        Cierre diario
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link<?= $contratosActivos ? ' active' : '' ?>"
                       href="reasignar_contrato.php"<?= $contratosActivos ? ' aria-current="page"' : '' ?>>
                        Gestionar contratos
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link<?= $ajusteActivo ? ' active' : '' ?>"
                       href="ajustar_cuadre.php"<?= $ajusteActivo ? ' aria-current="page"' : '' ?>>
                        Ajustar cuadre
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link<?= $rifaActiva ? ' active' : '' ?>"
                       href="rifa.php"<?= $rifaActiva ? ' aria-current="page"' : '' ?>>
                        Sorteo Rifa
                    </a>
                </li>
				<li class="nav-item">
                    <a class="nav-link<?= $rifaActiva2 ? ' active' : '' ?>"
                       href="rifa_tickets.php"<?= $rifaActiva2 ? ' aria-current="page"' : '' ?>>
                        Participantes rifa manual
                    </a>
                </li>
            </ul>
        </div>
    </div>
</nav>