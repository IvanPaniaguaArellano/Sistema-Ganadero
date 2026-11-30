<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$paginaActual = basename($_SERVER["PHP_SELF"]);

$nombre = $_SESSION["nombre"] ?? "Usuario";
$rolRaw = trim((string)($_SESSION["rol"] ?? ""));
$idRol = (int)($_SESSION["id_rol"] ?? 0);

// Respaldo mutuo entre id_rol y nombre de puesto
$mapaIdPorRol = [
    "Propietario"   => 1,
    "Administrador" => 2,
    "Veterinario"   => 3,
    "Empleado"      => 4,
    "Almacenista"   => 5,
    "Recepcionista" => 6,
    "Ventas"        => 7,
];
$mapaRolPorId = array_flip($mapaIdPorRol);

if ($idRol === 0 && isset($mapaIdPorRol[$rolRaw])) {
    $idRol = $mapaIdPorRol[$rolRaw];
}
if ($rolRaw === "" && isset($mapaRolPorId[$idRol])) {
    $rolRaw = $mapaRolPorId[$idRol];
}
$rol = $rolRaw !== "" ? $rolRaw : "Empleado";

// Puestos / permisos
$esPropietario   = ($idRol === 1 || $rol === "Propietario");
$esAdministrador = ($idRol === 2 || $rol === "Administrador");
$esVeterinario   = ($idRol === 3 || $rol === "Veterinario");
$esEmpleado      = ($idRol === 4 || $rol === "Empleado");
$esAlmacenista   = ($idRol === 5 || $rol === "Almacenista");
$esRecepcionista = ($idRol === 6 || $rol === "Recepcionista");
$esVentas        = ($idRol === 7 || $rol === "Ventas");

$esAdminOPropietario = ($esPropietario || $esAdministrador);
$puedeVerCatalogoGanado = ($esAdminOPropietario || $esVeterinario || $esRecepcionista || $esVentas || $esEmpleado);
$puedeVerRecepcionYCorrales = ($esAdminOPropietario || $esVeterinario || $esRecepcionista || $esEmpleado);
$puedeVerAlmacen = ($esAdminOPropietario || $esAlmacenista || $esVeterinario || $esEmpleado);
$puedeVerVentasYEngorda = ($esAdminOPropietario || $esVentas || $esEmpleado);
?>

<header class="sg-header">

    <div class="sg-header-superior">

        <a href="panel.php" class="sg-marca">
            <span class="sg-logo">🐄</span>
            <span>SistemaGanadero</span>
        </a>

        <div class="sg-usuario">

            <span>
                <?= htmlspecialchars($nombre, ENT_QUOTES, "UTF-8") ?>
            </span>

            <span class="sg-rol">
                <?= htmlspecialchars($rol, ENT_QUOTES, "UTF-8") ?>
            </span>

            <a href="logout.php" class="sg-cerrar">
                Cerrar sesión
            </a>

        </div>

    </div>

    <nav class="sg-menu">

        <a href="panel.php"
           class="<?= $paginaActual === 'panel.php' ? 'activo' : '' ?>">
            Inicio
        </a>

        <?php if ($esAdminOPropietario): ?>
            <a href="proveedores.php"
               class="<?= $paginaActual === 'proveedores.php' ? 'activo' : '' ?>">
                Proveedores
            </a>

            <a href="guias_transito.php"
               class="<?= $paginaActual === 'guias_transito.php' ? 'activo' : '' ?>">
                Guías de tránsito
            </a>
        <?php endif; ?>

        <?php if ($puedeVerCatalogoGanado): ?>
            <a href="bovinos.php"
               class="<?= $paginaActual === 'bovinos.php' ? 'activo' : '' ?>">
                Bovinos
            </a>
        <?php endif; ?>

        <?php if ($puedeVerRecepcionYCorrales): ?>
            <a href="recepcion.php"
               class="<?= $paginaActual === 'recepcion.php' ? 'activo' : '' ?>">
                Recepción de bovinos
            </a>

            <a href="corrales.php"
               class="<?= $paginaActual === 'corrales.php' ? 'activo' : '' ?>">
                Corrales
            </a>

            <a href="asignar_corral.php"
               class="<?= $paginaActual === 'asignar_corral.php' ? 'activo' : '' ?>">
                Asignación de corrales
            </a>
        <?php endif; ?>

        <?php if ($esAdminOPropietario || $esVeterinario || $esRecepcionista || $esEmpleado): ?>
            <a href="reportes_veterinarios.php"
               class="<?= $paginaActual === 'reportes_veterinarios.php' ? 'activo' : '' ?>">
                Reportes veterinarios
            </a>
        <?php endif; ?>

        <?php if ($esPropietario || $esVeterinario): ?>
            <a href="panel_veterinario.php"
               class="<?= $paginaActual === 'panel_veterinario.php' ? 'activo' : '' ?>">
                Panel veterinario
            </a>
        <?php endif; ?>

        <?php if ($esAdminOPropietario || $esVeterinario): ?>
            <a href="historial_veterinario.php"
               class="<?= $paginaActual === 'historial_veterinario.php' ? 'activo' : '' ?>">
                Historial veterinario
            </a>
        <?php endif; ?>

        <?php if ($esAdminOPropietario): ?>
            <a href="usuarios.php"
               class="<?= $paginaActual === 'usuarios.php' ? 'activo' : '' ?>">
                Usuarios
            </a>

            <a href="actividad.php"
               class="<?= $paginaActual === 'actividad.php' ? 'activo' : '' ?>">
                Actividad
            </a>
        <?php endif; ?>

        <?php if ($esAdminOPropietario || $esVeterinario || $esAlmacenista): ?>
            <a href="medicamentos.php"
               class="<?= $paginaActual === 'medicamentos.php' ? 'activo' : '' ?>">
                Medicamentos
            </a>
        <?php endif; ?>

        <?php if ($esAdminOPropietario || $esAlmacenista): ?>
            <a href="compras_medicamentos.php"
               class="<?= $paginaActual === 'compras_medicamentos.php' ? 'activo' : '' ?>">
                Compra de medicamentos
            </a>
        <?php endif; ?>

        <?php if ($puedeVerAlmacen): ?>
            <a href="alimentos.php"
               class="<?= $paginaActual === 'alimentos.php' ? 'activo' : '' ?>">
                Almacén de alimentos
            </a>

            <a href="dietas.php"
               class="<?= $paginaActual === 'dietas.php' ? 'activo' : '' ?>">
                Dietas y alimentación
            </a>

            <a href="alimentar_corrales.php"
               class="<?= $paginaActual === 'alimentar_corrales.php' ? 'activo' : '' ?>">
                Alimentación corrales
            </a>
        <?php endif; ?>

        <?php if ($puedeVerVentasYEngorda): ?>
            <a href="engorda.php"
               class="<?= $paginaActual === 'engorda.php' ? 'activo' : '' ?>">
                Engorda
            </a>

            <a href="compradores.php"
               class="<?= $paginaActual === 'compradores.php' ? 'activo' : '' ?>">
                Compradores
            </a>

            <a href="ventas.php"
               class="<?= $paginaActual === 'ventas.php' ? 'activo' : '' ?>">
                Ventas
            </a>

            <a href="historial_ventas.php"
               class="<?= $paginaActual === 'historial_ventas.php' ? 'activo' : '' ?>">
                Historial de ventas
            </a>
        <?php endif; ?>

    </nav>

</header>