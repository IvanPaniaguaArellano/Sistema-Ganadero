<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

$idRol = (int)($_SESSION['id_rol'] ?? 0);
if (!in_array($idRol, [1, 2, 3, 4], true)) {
    http_response_code(403);
    exit("No tienes permiso para registrar la alimentación.");
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_alimentacion'])) {
    $_SESSION['csrf_alimentacion'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

$corrales = [];
$corralesPorId = [];

try {
    $stmtCorrales = $conexion->query("
        SELECT
            c.ID_Corral,
            c.Nombre,
            (
                SELECT COUNT(*)
                FROM Asignacion_Corral ac
                INNER JOIN Compra_Bobinos cb
                    ON cb.Num_Arete = ac.Num_Arete
                WHERE ac.ID_Corral = c.ID_Corral
                  AND ac.Fecha_Salida IS NULL
                  AND cb.Estado_Recepcion = 'Recibido'
            ) AS Animales,
            COALESCE((
                SELECT SUM(cb.Peso)
                FROM Asignacion_Corral ac
                INNER JOIN Compra_Bobinos cb
                    ON cb.Num_Arete = ac.Num_Arete
                WHERE ac.ID_Corral = c.ID_Corral
                  AND ac.Fecha_Salida IS NULL
                  AND cb.Estado_Recepcion = 'Recibido'
            ), 0) AS Peso_Total_Kg
        FROM Corrales c
        WHERE c.Estado = 'Activo'
        ORDER BY c.ID_Corral
    ");
    $filasCorrales = $stmtCorrales ? $stmtCorrales->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($filasCorrales as $fila) {
        $idC = (int)($fila['ID_Corral'] ?? 0);
        if ($idC <= 0) {
            continue;
        }
        $nombreC = (string)($fila['Nombre'] ?? ('Corral #' . $idC));
        $animalesC = (int)($fila['Animales'] ?? 0);
        $pesoC = (float)($fila['Peso_Total_Kg'] ?? 0);
        $racionDiaria = $pesoC * 0.03;

        $item = [
            'ID_Corral'       => $idC,
            'Nombre'          => $nombreC,
            'Animales'        => $animalesC,
            'Peso_Total_Kg'   => $pesoC,
            'Racion_Diaria_Kg'=> $racionDiaria,
            'Racion_Manana_Kg'=> $racionDiaria * 0.60,
            'Racion_Tarde_Kg' => $racionDiaria * 0.40,
        ];
        $corrales[] = $item;
        $corralesPorId[$idC] = $item;
    }
} catch (Throwable $eCorrales) {
    $mensaje = "Error al cargar corrales: " . $eCorrales->getMessage();
    $tipoMensaje = "error";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_alimentacion'], $_POST['csrf'])) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $idCorral = filter_var($_POST['id_corral'] ?? '', FILTER_VALIDATE_INT);
        $idProduccion = filter_var($_POST['id_produccion'] ?? '', FILTER_VALIDATE_INT);
        $turno = $_POST['turno'] ?? '';
        $observaciones = trim($_POST['observaciones'] ?? '');
        $idUsuarioActual = (int)$_SESSION['id_usuario'];
        $fechaHoy = date('Y-m-d');

        if (!$idCorral || !isset($corralesPorId[$idCorral])) {
            throw new Exception("Selecciona un corral válido.");
        }

        if (!$idProduccion || !in_array($turno, ['Mañana', 'Tarde'], true)) {
            throw new Exception("Selecciona un lote de alimento y el turno (Mañana o Tarde).");
        }

        $conexion->beginTransaction();

        $stmtDup = $conexion->prepare("
            SELECT ID_Alimentacion
            FROM Registro_Alimentacion_Corral
            WHERE ID_Corral = ? AND Fecha_Operacion = ? AND Turno = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmtDup->execute([$idCorral, $fechaHoy, $turno]);
        if ($stmtDup->fetch()) {
            throw new Exception("Bloqueado: el corral '{$corralesPorId[$idCorral]['Nombre']}' ya recibió comida en el turno de la {$turno} hoy ({$fechaHoy}). Solo se permite 1 vez por turno al día.");
        }

        $racionDiaria = (float)$corralesPorId[$idCorral]['Racion_Diaria_Kg'];
        $cantidadKg = ($turno === 'Mañana') ? ($racionDiaria * 0.60) : ($racionDiaria * 0.40);

        if ($cantidadKg <= 0) {
            throw new Exception("El corral seleccionado no tiene peso registrado en Compra_Bobinos para calcular el 3% diario.");
        }

        $stmtProd = $conexion->prepare("
            SELECT ID_Produccion, Existencia_Actual_Kg, Estado
            FROM Dietas_Producidas
            WHERE ID_Produccion = ?
            FOR UPDATE
        ");
        $stmtProd->execute([$idProduccion]);
        $loteProd = $stmtProd->fetch(PDO::FETCH_ASSOC);

        if (!$loteProd || $loteProd['Estado'] !== 'Disponible') {
            throw new Exception("El lote de alimento seleccionado no está disponible.");
        }

        $existenciaActual = (float)$loteProd['Existencia_Actual_Kg'];
        if ($existenciaActual + 0.0001 < $cantidadKg) {
            throw new Exception("Alimento insuficiente en el lote. Requerido: " . number_format($cantidadKg, 3) . " kg, Disponible: " . number_format($existenciaActual, 3) . " kg.");
        }

        $nuevaExistencia = $existenciaActual - $cantidadKg;
        $nuevoEstado = $nuevaExistencia <= 0.0001 ? 'Agotado' : 'Disponible';

        $stmtUpd = $conexion->prepare("
            UPDATE Dietas_Producidas
            SET Existencia_Actual_Kg = ?, Estado = ?
            WHERE ID_Produccion = ?
        ");
        $stmtUpd->execute([$nuevaExistencia, $nuevoEstado, $idProduccion]);

        $stmtIns = $conexion->prepare("
            INSERT INTO Registro_Alimentacion_Corral (ID_Corral, ID_Produccion, ID_Usuario, Cantidad_Kg, Turno, Fecha_Operacion, Observaciones)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtIns->execute([
            $idCorral,
            $idProduccion,
            $idUsuarioActual,
            $cantidadKg,
            $turno,
            $fechaHoy,
            $observaciones !== '' ? $observaciones : null
        ]);

        $conexion->commit();
        $_SESSION['csrf_alimentacion'] = bin2hex(random_bytes(32));

        $mensaje = "Alimentación registrada en turno <strong>" . e($turno) . "</strong>: se sirvieron <strong>" . number_format($cantidadKg, 3) . " kg</strong> al corral <strong>" . e($corralesPorId[$idCorral]['Nombre']) . "</strong>.";
        $tipoMensaje = "exito";
    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}

$lotesDisponibles = [];
try {
    $lotesDisponibles = $conexion->query("
        SELECT dp.ID_Produccion, d.Nombre_Dieta, b.Nombre AS Bodega, dp.Existencia_Actual_Kg
        FROM Dietas_Producidas dp
        INNER JOIN Dietas d ON d.ID_Dieta = dp.ID_Dieta
        INNER JOIN Bodegas b ON b.ID_Bodega = dp.ID_Bodega
        WHERE dp.Estado = 'Disponible' AND dp.Existencia_Actual_Kg > 0
        ORDER BY dp.Fecha_Produccion DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $eLotes) {
    // Sin lotes disponibles por error de consulta
}

$historialAlimentacion = [];
try {
    $historialAlimentacion = $conexion->query("
        SELECT rac.ID_Alimentacion, rac.Fecha_Hora, rac.Fecha_Operacion, c.Nombre AS Corral,
               d.Nombre_Dieta, b.Nombre AS Bodega, rac.Cantidad_Kg, rac.Turno,
               rac.Observaciones, u.nombre_completo AS Usuario
        FROM Registro_Alimentacion_Corral rac
        INNER JOIN Corrales c ON c.ID_Corral = rac.ID_Corral
        INNER JOIN Dietas_Producidas dp ON dp.ID_Produccion = rac.ID_Produccion
        INNER JOIN Dietas d ON d.ID_Dieta = dp.ID_Dieta
        INNER JOIN Bodegas b ON b.ID_Bodega = dp.ID_Bodega
        INNER JOIN usuarios u ON u.id_usuario = rac.ID_Usuario
        ORDER BY rac.Fecha_Hora DESC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $eHist) {
    // Sin historial por error de consulta
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alimentación de Corrales | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Alimentación diaria de corrales</h1>
    <p>Ración diaria = <strong>3% del peso total del corral</strong> (desde <code>Compra_Bobinos.Peso</code>). Reparto: <strong>60% Mañana</strong> y <strong>40% Tarde</strong>, máximo 1 vez por turno al día por corral.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= $mensaje ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>Registrar comida de corral</h2>
        <form method="POST" id="formAlimentar">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_alimentacion']) ?>">

            <label>Corral *</label>
            <select name="id_corral" id="id_corral" required onchange="calcularRacion()">
                <option value="">Selecciona un corral</option>
                <?php foreach ($corrales as $c): ?>
                    <option
                        value="<?= (int)$c['ID_Corral'] ?>"
                        data-manana="<?= number_format((float)$c['Racion_Manana_Kg'], 3, '.', '') ?>"
                        data-tarde="<?= number_format((float)$c['Racion_Tarde_Kg'], 3, '.', '') ?>"
                    >
                        <?= e($c['Nombre']) ?> (<?= (int)$c['Animales'] ?> animales | <?= number_format((float)$c['Peso_Total_Kg'], 2) ?> kg)
                    </option>
                <?php endforeach; ?>
            </select>

            <label>Lote de Alimento Producido *</label>
            <select name="id_produccion" required>
                <option value="">Selecciona lote</option>
                <?php foreach ($lotesDisponibles as $ld): ?>
                    <option value="<?= (int)($ld['ID_Produccion'] ?? 0) ?>">
                        <?= e($ld['Nombre_Dieta'] ?? '') ?> | Bodega: <?= e($ld['Bodega'] ?? '') ?> | Disponible: <?= number_format((float)($ld['Existencia_Actual_Kg'] ?? 0), 2) ?> kg
                    </option>
                <?php endforeach; ?>
            </select>

            <label>Turno *</label>
            <select name="turno" id="turno" required onchange="calcularRacion()">
                <option value="">Selecciona turno</option>
                <option value="Mañana">Mañana (60% del 3%)</option>
                <option value="Tarde">Tarde (40% del 3%)</option>
            </select>

            <label>Cantidad calculada a servir (kg)</label>
            <input type="text" id="cantidad_calculada" readonly value="0.000">

            <label>Observaciones (opcional)</label>
            <textarea name="observaciones" rows="2"></textarea>

            <button type="submit" class="boton">Servir y descontar</button>
        </form>
    </section>

    <script>
    function calcularRacion() {
        const selCorral = document.getElementById('id_corral');
        const selTurno = document.getElementById('turno');
        const out = document.getElementById('cantidad_calculada');
        const opt = selCorral.options[selCorral.selectedIndex];

        if (!opt || !opt.value || !selTurno.value) {
            out.value = '0.000';
            return;
        }

        out.value = selTurno.value === 'Mañana' ? opt.dataset.manana : opt.dataset.tarde;
    }
    </script>

    <section class="veterinaria-historial">
        <h2>Historial de alimentación</h2>
        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Fecha Día</th>
                        <th>Hora Registro</th>
                        <th>Corral</th>
                        <th>Dieta</th>
                        <th>Bodega</th>
                        <th>Cantidad (kg)</th>
                        <th>Turno</th>
                        <th>Registró</th>
                        <th>Observaciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($historialAlimentacion): ?>
                        <?php foreach ($historialAlimentacion as $ha): ?>
                            <tr>
                                <td><?= e($ha['Fecha_Operacion'] ?? '') ?></td>
                                <td><?= e($ha['Fecha_Hora'] ?? '') ?></td>
                                <td><strong><?= e($ha['Corral'] ?? '') ?></strong></td>
                                <td><?= e($ha['Nombre_Dieta'] ?? '') ?></td>
                                <td><?= e($ha['Bodega'] ?? '') ?></td>
                                <td><strong><?= number_format((float)($ha['Cantidad_Kg'] ?? 0), 3) ?> kg</strong></td>
                                <td><?= e($ha['Turno'] ?? '') ?></td>
                                <td><?= e($ha['Usuario'] ?? '') ?></td>
                                <td><?= e($ha['Observaciones'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="9">Sin registros aún.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>