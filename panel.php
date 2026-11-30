<?php
session_start();

require_once __DIR__ . "/config/conexion.php";
require_once __DIR__ . "/includes/seguridad.php";

if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

$nombre = $_SESSION["nombre"] ?? "Usuario";
$rolRaw = trim((string)($_SESSION["rol"] ?? ""));
$idRol = (int)($_SESSION["id_rol"] ?? 0);

$mapaRolPorId = [
    1 => "Propietario",
    2 => "Administrador",
    3 => "Veterinario",
    4 => "Empleado",
];
$rol = $rolRaw !== "" ? $rolRaw : ($mapaRolPorId[$idRol] ?? "Empleado");

$esPropietario = ($idRol === 1 || $rol === "Propietario");
$esAdministrador = ($esPropietario || $idRol === 2 || $rol === "Administrador");
$esVeterinario = ($idRol === 3 || $rol === "Veterinario");

$totalUsuarios = 0;
$totalMovimientos = 0;
$totalAnimales = 0;
$totalProveedores = 0;
$totalGuias = 0;
$totalCorrales = 0;
$totalRecibidos = 0;
$totalVentas = 0;

try {
    $totalUsuarios = (int) $conexion
        ->query("SELECT COUNT(*) FROM usuarios WHERE activo = 1")
        ->fetchColumn();
} catch (PDOException $error) {
    error_log("Error al consultar usuarios: " . $error->getMessage());
}

try {
    $totalMovimientos = (int) $conexion
        ->query("SELECT COUNT(*) FROM actividad")
        ->fetchColumn();
} catch (PDOException $error) {
    error_log("Error al consultar actividad: " . $error->getMessage());
}

if ($esAdministrador || $esVeterinario) {
    try {
        $totalAnimales = (int) $conexion
            ->query("SELECT COUNT(*) FROM Compra_Bobinos")
            ->fetchColumn();

        $totalProveedores = (int) $conexion
            ->query("SELECT COUNT(*) FROM PROVEDORES")
            ->fetchColumn();

        $totalGuias = (int) $conexion
            ->query("SELECT COUNT(*) FROM GuiaTransito")
            ->fetchColumn();

        $totalCorrales = (int) $conexion
            ->query("SELECT COUNT(*) FROM Corrales WHERE Estado = 'Activo'")
            ->fetchColumn();

        $totalRecibidos = (int) $conexion
            ->query("SELECT COUNT(*) FROM Compra_Bobinos WHERE Estado_Recepcion = 'Recibido'")
            ->fetchColumn();

        $totalVentas = (int) $conexion
            ->query("SELECT COUNT(*) FROM Ventas_Bobinos")
            ->fetchColumn();
    } catch (PDOException $error) {
        error_log("Error al consultar información ganadera: " . $error->getMessage());
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Panel principal | SistemaGanadero</title>

    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<main class="panel-contenido">
    <div class="contenedor">

        <section class="panel-bienvenida">
            <div>
                <span class="etiqueta">
                    <?= htmlspecialchars($rol, ENT_QUOTES, "UTF-8") ?>
                </span>

                <h1>
                    ¡Bienvenido,
                    <?= htmlspecialchars($nombre, ENT_QUOTES, "UTF-8") ?>!
                </h1>

                <p>
                    Administra las operaciones de tu ganadería
                    desde un solo lugar.
                </p>
            </div>

            <div class="bienvenida-icono" aria-hidden="true">
                🐂
            </div>
        </section>

        <!-- RESUMEN GENERAL -->
        <section class="panel-seccion">
            <div class="seccion-encabezado">
                <div>
                    <h2>Resumen general</h2>
                    <p>Estado actual de la información del sistema.</p>
                </div>
            </div>

            <div class="resumen-grid">

                <?php if ($esAdministrador || $esVeterinario): ?>

                    <article class="resumen-card">
                        <span class="resumen-icono">🐄</span>
                        <div>
                            <p>Bovinos registrados</p>
                            <strong><?= $totalAnimales ?></strong>
                        </div>
                    </article>

                    <article class="resumen-card">
                        <span class="resumen-icono">🐂</span>
                        <div>
                            <p>Bovinos recibidos</p>
                            <strong><?= $totalRecibidos ?></strong>
                        </div>
                    </article>

                    <article class="resumen-card">
                        <span class="resumen-icono">🚚</span>
                        <div>
                            <p>Guías de tránsito</p>
                            <strong><?= $totalGuias ?></strong>
                        </div>
                    </article>

                    <article class="resumen-card">
                        <span class="resumen-icono">🤝</span>
                        <div>
                            <p>Proveedores</p>
                            <strong><?= $totalProveedores ?></strong>
                        </div>
                    </article>

                    <article class="resumen-card">
                        <span class="resumen-icono">🏠</span>
                        <div>
                            <p>Corrales activos</p>
                            <strong><?= $totalCorrales ?></strong>
                        </div>
                    </article>

                    <article class="resumen-card">
                        <span class="resumen-icono">💰</span>
                        <div>
                            <p>Animales vendidos</p>
                            <strong><?= $totalVentas ?></strong>
                        </div>
                    </article>

                <?php endif; ?>

                <article class="resumen-card">
                    <span class="resumen-icono">👥</span>
                    <div>
                        <p>Usuarios activos</p>
                        <strong><?= $totalUsuarios ?></strong>
                    </div>
                </article>

                <article class="resumen-card">
                    <span class="resumen-icono">📋</span>
                    <div>
                        <p>Movimientos registrados</p>
                        <strong><?= $totalMovimientos ?></strong>
                    </div>
                </article>

            </div>
        </section>

        <?php if ($esAdministrador): ?>

            <section class="panel-seccion">
                <div class="seccion-encabezado">
                    <div>
                        <h2>Administración de compras</h2>
                        <p>
                            Registra proveedores, documentos de tránsito
                            y bovinos adquiridos.
                        </p>
                    </div>
                </div>

                <div class="tarjetas">

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🤝</div>
                        <h3>Proveedores</h3>
                        <p>
                            Registra y consulta los proveedores de ganado.
                        </p>
                        <a class="modulo-enlace" href="proveedores.php">
                            Gestionar proveedores →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">📄</div>
                        <h3>Guías de tránsito</h3>
                        <p>
                            Registra documentos de tránsito y datos
                            de procedencia del ganado.
                        </p>
                        <a class="modulo-enlace" href="guias_transito.php">
                            Gestionar guías →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🐄</div>
                        <h3>Registro de bovinos</h3>
                        <p>
                            Registra el arete, sexo, edad y categoría
                            de cada animal.
                        </p>
                        <a class="modulo-enlace" href="bovinos.php">
                            Gestionar bovinos →
                        </a>
                    </article>

                </div>
            </section>

            <section class="panel-seccion">
                <div class="seccion-encabezado">
                    <div>
                        <h2>Control de ganado y comercialización</h2>
                        <p>
                            Administra la recepción, distribución, alimentación
                            y ventas del ganado.
                        </p>
                    </div>
                </div>

                <div class="tarjetas">

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">⚖️</div>
                        <h3>Recepción de bovinos</h3>
                        <p>
                            Registra el peso real, las observaciones
                            y las incidencias de cada animal.
                        </p>
                        <a class="modulo-enlace" href="recepcion.php">
                            Gestionar recepción →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🏠</div>
                        <h3>Corrales</h3>
                        <p>
                            Registra, consulta y administra los corrales,
                            su capacidad y su estado.
                        </p>
                        <a class="modulo-enlace" href="corrales.php">
                            Administrar corrales →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🐂</div>
                        <h3>Asignación de corrales</h3>
                        <p>
                            Asigna bovinos a corrales, cambia su ubicación
                            y consulta el historial.
                        </p>
                        <a class="modulo-enlace" href="asignar_corral.php">
                            Gestionar asignaciones →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🌾</div>
                        <h3>Almacén y alimentación</h3>
                        <p>
                            Controla materias primas, dietas de 1,000 kg
                            y raciones diarias por corral.
                        </p>
                        <a class="modulo-enlace" href="alimentar_corrales.php">
                            Ir a alimentación →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🏷️</div>
                        <h3>Ventas y contratos</h3>
                        <p>
                            Verifica disponibilidad, registra ventas por arete
                            y genera contratos en PDF.
                        </p>
                        <a class="modulo-enlace" href="ventas.php">
                            Gestionar ventas →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🧾</div>
                        <h3>Historial de ventas</h3>
                        <p>
                            Consulta folios, importes, ganancias
                            y contratos emitidos.
                        </p>
                        <a class="modulo-enlace" href="historial_ventas.php">
                            Ver historial →
                        </a>
                    </article>

                </div>
            </section>

            <section class="panel-seccion">
                <div class="seccion-encabezado">
                    <div>
                        <h2>Administración del sistema</h2>
                        <p>
                            Controla los usuarios y supervisa
                            las actividades realizadas.
                        </p>
                    </div>
                </div>

                <div class="tarjetas">

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">👥</div>
                        <h3>Usuarios</h3>
                        <p>
                            Administra las cuentas y los roles
                            de acceso al sistema.
                        </p>
                        <a class="modulo-enlace" href="usuarios.php">
                            Administrar usuarios →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">📋</div>
                        <h3>Bitácora de actividad</h3>
                        <p>
                            Consulta los eventos y movimientos
                            registrados en el sistema.
                        </p>
                        <a class="modulo-enlace" href="actividad.php">
                            Consultar actividad →
                        </a>
                    </article>

                </div>
            </section>

        <?php else: ?>

            <section class="panel-seccion">
                <div class="seccion-encabezado">
                    <div>
                        <h2>Tu espacio de trabajo</h2>
                        <p>
                            Accede a las operaciones disponibles
                            para tu puesto de trabajo.
                        </p>
                    </div>
                </div>

                <div class="tarjetas">

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">⚖️</div>
                        <h3>Recepción de bovinos</h3>
                        <p>
                            Consulta y registra la recepción
                            de los animales.
                        </p>
                        <a class="modulo-enlace" href="recepcion.php">
                            Acceder a recepción →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🐂</div>
                        <h3>Asignación de corrales</h3>
                        <p>
                            Consulta y administra la ubicación
                            de los bovinos.
                        </p>
                        <a class="modulo-enlace" href="asignar_corral.php">
                            Acceder a asignaciones →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🩺</div>
                        <h3>Reportes veterinarios</h3>
                        <p>
                            Registra incidencias y solicita
                            atención veterinaria para los animales.
                        </p>
                        <a class="modulo-enlace" href="reportes_veterinarios.php">
                            Levantar reporte →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🌾</div>
                        <h3>Alimentación de corrales</h3>
                        <p>
                            Registra las raciones de mañana y tarde
                            en los corrales activos.
                        </p>
                        <a class="modulo-enlace" href="alimentar_corrales.php">
                            Registrar comida →
                        </a>
                    </article>

                    <article class="tarjeta tarjeta-modulo">
                        <div class="tarjeta-icono">🏷️</div>
                        <h3>Ventas</h3>
                        <p>
                            Revisa animales disponibles y registra
                            operaciones de venta.
                        </p>
                        <a class="modulo-enlace" href="ventas.php">
                            Ir a ventas →
                        </a>
                    </article>

                </div>
            </section>

        <?php endif; ?>

    </div>
</main>

<footer class="pie">
    <div class="contenedor">
        SistemaGanadero · Gestión y control de operaciones ganaderas
    </div>
</footer>

</body>
</html>