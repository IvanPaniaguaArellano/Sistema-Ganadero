
<?php
session_start();
require_once 'config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

if (!in_array($_SESSION['rol'] ?? '', ['Administrador', 'Veterinario'], true)) {
    header('Location: index.php');
    exit;
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

$arete = trim($_GET['arete'] ?? '');
$bovino = null;
$reportes = [];
$revisiones = [];
$aplicaciones = [];
$movimientos = [];
$error = '';

if ($arete !== '') {

    $consulta = $conexion->prepare("
        SELECT
            b.Num_Arete,
            b.Sexo,
            b.edad,
            b.Estado_Recepcion,
            c.Nombre AS Corral_Actual
        FROM Compra_Bobinos b
        LEFT JOIN Asignacion_Corral a
            ON a.Num_Arete = b.Num_Arete
           AND a.Fecha_Salida IS NULL
        LEFT JOIN Corrales c
            ON c.ID_Corral = a.ID_Corral
        WHERE b.Num_Arete = ?
    ");

    $consulta->execute([$arete]);
    $bovino = $consulta->fetch(PDO::FETCH_ASSOC);

    if (!$bovino) {
        $error = 'No existe un bovino con ese número de arete.';
    } else {

        // Reportes.
        $consulta = $conexion->prepare("
            SELECT
                r.ID_Reporte,
                r.Fecha_Reporte,
                r.Sintomas,
                r.Estado,
                u.nombre_completo AS Usuario
            FROM Reportes_Veterinarios r
            INNER JOIN usuarios u
                ON u.id_usuario = r.ID_Usuario
            WHERE r.Num_Arete = ?
            ORDER BY r.Fecha_Reporte DESC
        ");

        $consulta->execute([$arete]);
        $reportes = $consulta->fetchAll(PDO::FETCH_ASSOC);

        // Revisiones veterinarias.
        $consulta = $conexion->prepare("
            SELECT
                r.ID_Revision,
                r.Fecha_Revision,
                r.Diagnostico,
                r.Indicaciones,
                r.Observaciones,
                r.Estado,
                r.Fecha_Liberacion,
                co.Nombre AS Corral_Origen,
                cd.Nombre AS Corral_Destino,
                u.nombre_completo AS Veterinario
            FROM Revisiones_Veterinarias r
            INNER JOIN usuarios u
                ON u.id_usuario = r.ID_Usuario
            LEFT JOIN Corrales co
                ON co.ID_Corral = r.ID_Corral_Origen
            LEFT JOIN Corrales cd
                ON cd.ID_Corral = r.ID_Corral_Destino
            WHERE r.Num_Arete = ?
            ORDER BY r.Fecha_Revision DESC
        ");

        $consulta->execute([$arete]);
        $revisiones = $consulta->fetchAll(PDO::FETCH_ASSOC);

        // Medicamentos aplicados y costos.
        $consulta = $conexion->prepare("
            SELECT
                a.ID_Aplicacion,
                a.ID_Revision,
                a.Fecha_Aplicacion,
                a.Cantidad_Aplicada,
                a.Costo_Unitario_Referencia,
                a.Observaciones,
                m.Nombre AS Medicamento,
                m.Unidad_Medida,
                u.nombre_completo AS Usuario
            FROM Aplicaciones_Medicamentos a
            INNER JOIN Medicamentos m
                ON m.ID_Medicamento = a.ID_Medicamento
            INNER JOIN usuarios u
                ON u.id_usuario = a.ID_Usuario
            WHERE a.Num_Arete = ?
            ORDER BY a.Fecha_Aplicacion DESC
        ");

        $consulta->execute([$arete]);
        $aplicaciones = $consulta->fetchAll(PDO::FETCH_ASSOC);

        // Movimientos de corrales.
        $consulta = $conexion->prepare("
            SELECT
                a.ID_Asignacion,
                a.ID_Corral,
                a.Fecha_Entrada,
                a.Fecha_Salida,
                a.Observaciones,
                c.Nombre AS Corral
            FROM Asignacion_Corral a
            INNER JOIN Corrales c
                ON c.ID_Corral = a.ID_Corral
            WHERE a.Num_Arete = ?
            ORDER BY a.Fecha_Entrada DESC
        ");

        $consulta->execute([$arete]);
        $movimientos = $consulta->fetchAll(PDO::FETCH_ASSOC);
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial veterinario</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include 'includes/header.php'; ?>

<main class="contenedor">

    <h1>Historial veterinario</h1>

    <p>Consulta el historial médico y los movimientos de cada bovino.</p>

    <section class="formulario-admin">

        <h2>Buscar bovino</h2>

        <form method="GET">

            <label>Número de arete</label>

            <input
                type="text"
                name="arete"
                maxlength="10"
                value="<?= e($arete) ?>"
                placeholder="Ej. 1111111111"
                required
            >

            <button type="submit" class="boton">
                Consultar historial
            </button>

        </form>

    </section>

    <?php if ($error): ?>

        <div class="mensaje error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <?php if ($bovino): ?>

        <section class="formulario-admin">

            <h2>Información del bovino</h2>

            <p><strong>Arete:</strong> <?= e($bovino['Num_Arete']) ?></p>

            <p><strong>Sexo:</strong> <?= e($bovino['Sexo']) ?></p>

            <p><strong>Edad:</strong> <?= e($bovino['edad']) ?> meses</p>

            <p><strong>Estado de recepción:</strong>
                <?= e($bovino['Estado_Recepcion']) ?>
            </p>

            <p><strong>Corral actual:</strong>
                <?= e($bovino['Corral_Actual'] ?? 'Sin asignación') ?>
            </p>

        </section>

        <section class="veterinaria-historial">

            <h2>1. Reportes recibidos</h2>

            <div class="tabla-contenedor">
                <table class="tabla">

                    <thead>
                        <tr>
                            <th>Reporte</th>
                            <th>Fecha</th>
                            <th>Descripción</th>
                            <th>Usuario</th>
                            <th>Estado</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($reportes as $reporte): ?>
                            <tr>
                                <td>#<?= e($reporte['ID_Reporte']) ?></td>
                                <td><?= e($reporte['Fecha_Reporte']) ?></td>
                                <td><?= e($reporte['Sintomas']) ?></td>
                                <td><?= e($reporte['Usuario']) ?></td>
                                <td><?= e($reporte['Estado']) ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$reportes): ?>
                            <tr>
                                <td colspan="5">Sin reportes registrados.</td>
                            </tr>
                        <?php endif; ?>

                    </tbody>

                </table>
            </div>

        </section>

        <section class="veterinaria-historial">

            <h2>2. Revisiones veterinarias</h2>

            <div class="tabla-contenedor">
                <table class="tabla">

                    <thead>
                        <tr>
                            <th>Revisión</th>
                            <th>Fecha</th>
                            <th>Diagnóstico</th>
                            <th>Indicaciones</th>
                            <th>Corral origen</th>
                            <th>Corral destino</th>
                            <th>Veterinario</th>
                            <th>Estado</th>
                            <th>Liberación</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($revisiones as $revision): ?>
                            <tr>
                                <td>#<?= e($revision['ID_Revision']) ?></td>
                                <td><?= e($revision['Fecha_Revision']) ?></td>
                                <td><?= e($revision['Diagnostico']) ?></td>
                                <td><?= e($revision['Indicaciones'] ?? '-') ?></td>
                                <td><?= e($revision['Corral_Origen'] ?? '-') ?></td>
                                <td><?= e($revision['Corral_Destino'] ?? '-') ?></td>
                                <td><?= e($revision['Veterinario']) ?></td>
                                <td><?= e($revision['Estado']) ?></td>
                                <td><?= e($revision['Fecha_Liberacion'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$revisiones): ?>
                            <tr>
                                <td colspan="9">Sin revisiones registradas.</td>
                            </tr>
                        <?php endif; ?>

                    </tbody>

                </table>
            </div>

        </section>

        <section class="veterinaria-historial">

            <h2>3. Medicamentos aplicados</h2>

            <div class="tabla-contenedor">
                <table class="tabla">

                    <thead>
                        <tr>
                            <th>Aplicación</th>
                            <th>Revisión</th>
                            <th>Fecha</th>
                            <th>Medicamento</th>
                            <th>Cantidad</th>
                            <th>Unidad</th>
                            <th>Costo unitario</th>
                            <th>Costo total</th>
                            <th>Registró</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($aplicaciones as $aplicacion): ?>

                            <tr>
                                <td>#<?= e($aplicacion['ID_Aplicacion']) ?></td>
                                <td><?= e($aplicacion['ID_Revision'] ?? '-') ?></td>
                                <td><?= e($aplicacion['Fecha_Aplicacion']) ?></td>
                                <td><?= e($aplicacion['Medicamento']) ?></td>
                                <td><?= e($aplicacion['Cantidad_Aplicada']) ?></td>
                                <td><?= e($aplicacion['Unidad_Medida']) ?></td>

                                <td>
                                    $<?= number_format(
                                        (float)$aplicacion['Costo_Unitario_Referencia'],
                                        4
                                    ) ?>
                                </td>

                                <td>
                                    $<?= number_format(
                                        (float)$aplicacion['Cantidad_Aplicada'] *
                                        (float)$aplicacion['Costo_Unitario_Referencia'],
                                        2
                                    ) ?>
                                </td>

                                <td><?= e($aplicacion['Usuario']) ?></td>
                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$aplicaciones): ?>
                            <tr>
                                <td colspan="9">Sin medicamentos aplicados.</td>
                            </tr>
                        <?php endif; ?>

                    </tbody>

                </table>
            </div>

        </section>

        <section class="veterinaria-historial">

            <h2>4. Historial de corrales</h2>

            <div class="tabla-contenedor">
                <table class="tabla">

                    <thead>
                        <tr>
                            <th>Movimiento</th>
                            <th>Corral</th>
                            <th>Fecha de entrada</th>
                            <th>Fecha de salida</th>
                            <th>Observaciones</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($movimientos as $movimiento): ?>
                            <tr>
                                <td>#<?= e($movimiento['ID_Asignacion']) ?></td>
                                <td><?= e($movimiento['Corral']) ?></td>
                                <td><?= e($movimiento['Fecha_Entrada']) ?></td>
                                <td><?= e($movimiento['Fecha_Salida'] ?? 'Actualmente asignado') ?></td>
                                <td><?= e($movimiento['Observaciones'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$movimientos): ?>
                            <tr>
                                <td colspan="5">Sin movimientos registrados.</td>
                            </tr>
                        <?php endif; ?>

                    </tbody>

                </table>
            </div>

        </section>

    <?php endif; ?>

</main>

</body>
</html>
