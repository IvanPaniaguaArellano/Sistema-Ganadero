
<?php
session_start();

require_once 'config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

date_default_timezone_set('America/Mexico_City');

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_tratamientos'])) {
    $_SESSION['csrf_tratamientos'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

/* Registrar tratamiento */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_tratamientos'], $_POST['csrf'])
        ) {
            throw new Exception('La sesión del formulario expiró. Actualiza la página.');
        }

        $arete = trim($_POST['num_arete'] ?? '');
        $idMedicamento = (int)($_POST['id_medicamento'] ?? 0);
        $idReporte = !empty($_POST['id_reporte'])
            ? (int)$_POST['id_reporte']
            : null;

        $nombre = trim($_POST['nombre_tratamiento'] ?? '');
        $dosis = trim($_POST['dosis'] ?? '');
        $frecuencia = trim($_POST['frecuencia'] ?? '');
        $via = trim($_POST['via_administracion'] ?? '');
        $indicaciones = trim($_POST['indicaciones'] ?? '');
        $fechaInicio = $_POST['fecha_inicio'] ?? '';
        $fechaFin = !empty($_POST['fecha_fin']) ? $_POST['fecha_fin'] : null;
        $estado = $_POST['estado'] ?? 'Activo';
        $observaciones = trim($_POST['observaciones'] ?? '');

        if (
            $arete === '' ||
            $idMedicamento <= 0 ||
            $nombre === '' ||
            $fechaInicio === ''
        ) {
            throw new Exception('Completa los campos obligatorios.');
        }

        if (!in_array($estado, ['Activo', 'Finalizado', 'Suspendido'], true)) {
            throw new Exception('El estado seleccionado no es válido.');
        }

        if ($fechaFin !== null && $fechaFin < $fechaInicio) {
            throw new Exception('La fecha de finalización no puede ser anterior al inicio.');
        }

        $conexion->beginTransaction();

        // Verificar que el bovino exista y haya sido recibido.
        $consultaBovino = $conexion->prepare("
            SELECT Num_Arete
            FROM Compra_Bobinos
            WHERE Num_Arete = ?
              AND Estado_Recepcion = 'Recibido'
            FOR UPDATE
        ");
        $consultaBovino->execute([$arete]);

        if (!$consultaBovino->fetch()) {
            throw new Exception('El arete no existe o el bovino no ha sido recibido.');
        }

        // Verificar medicamento.
        $consultaMedicamento = $conexion->prepare("
            SELECT ID_Medicamento
            FROM Medicamentos
            WHERE ID_Medicamento = ?
              AND Estado = 'Activo'
        ");
        $consultaMedicamento->execute([$idMedicamento]);

        if (!$consultaMedicamento->fetch()) {
            throw new Exception('El medicamento seleccionado no está disponible.');
        }

        // Verificar reporte y que corresponda al mismo bovino.
        if ($idReporte !== null) {
            $consultaReporte = $conexion->prepare("
                SELECT ID_Reporte
                FROM Reportes_Veterinarios
                WHERE ID_Reporte = ?
                  AND Num_Arete = ?
            ");
            $consultaReporte->execute([$idReporte, $arete]);

            if (!$consultaReporte->fetch()) {
                throw new Exception('El reporte no corresponde al arete seleccionado.');
            }
        }

        // Registrar tratamiento.
        $insertar = $conexion->prepare("
            INSERT INTO Tratamientos (
                Num_Arete,
                ID_Reporte,
                ID_Medicamento,
                ID_Usuario,
                Nombre_Tratamiento,
                Dosis,
                Frecuencia,
                Via_Administracion,
                Indicaciones,
                Fecha_Inicio,
                Fecha_Fin,
                Estado,
                Observaciones
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $insertar->execute([
            $arete,
            $idReporte,
            $idMedicamento,
            $_SESSION['id_usuario'],
            $nombre,
            $dosis ?: null,
            $frecuencia ?: null,
            $via ?: null,
            $indicaciones ?: null,
            $fechaInicio,
            $fechaFin,
            $estado,
            $observaciones ?: null
        ]);

        // Si existe un reporte pendiente, pasa a seguimiento.
        if ($idReporte !== null && $estado === 'Activo') {
            $actualizarReporte = $conexion->prepare("
                UPDATE Reportes_Veterinarios
                SET Estado = 'En seguimiento'
                WHERE ID_Reporte = ?
                  AND Estado = 'Pendiente'
            ");
            $actualizarReporte->execute([$idReporte]);
        }

        $conexion->commit();

        $mensaje = 'Tratamiento registrado correctamente.';
        $tipoMensaje = 'exito';

    } catch (Exception $error) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $mensaje = $error->getMessage();
        $tipoMensaje = 'error';
    }
}

/* Bovinos recibidos */
$bovinos = $conexion->query("
    SELECT Num_Arete
    FROM Compra_Bobinos
    WHERE Estado_Recepcion = 'Recibido'
    ORDER BY Num_Arete
")->fetchAll(PDO::FETCH_ASSOC);

/* Medicamentos activos */
$medicamentos = $conexion->query("
    SELECT ID_Medicamento, Nombre, Unidad_Medida
    FROM Medicamentos
    WHERE Estado = 'Activo'
    ORDER BY Nombre
")->fetchAll(PDO::FETCH_ASSOC);

/* Reportes veterinarios */
$reportes = $conexion->query("
    SELECT
        r.ID_Reporte,
        r.Num_Arete,
        r.Fecha_Reporte,
        r.Tipo_Reporte,
        r.Gravedad,
        r.Estado
    FROM Reportes_Veterinarios r
    ORDER BY r.Fecha_Reporte DESC
")->fetchAll(PDO::FETCH_ASSOC);

/* Historial de tratamientos */
$tratamientos = $conexion->query("
    SELECT
        t.ID_Tratamiento,
        t.Num_Arete,
        t.Nombre_Tratamiento,
        t.Dosis,
        t.Frecuencia,
        t.Fecha_Inicio,
        t.Fecha_Fin,
        t.Estado,
        m.Nombre AS Nombre_Medicamento,
        u.nombre_completo AS Usuario_Registro
    FROM Tratamientos t
    INNER JOIN Medicamentos m
        ON t.ID_Medicamento = m.ID_Medicamento
    INNER JOIN usuarios u
        ON t.ID_Usuario = u.id_usuario
    ORDER BY t.Fecha_Registro DESC
")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tratamientos veterinarios</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include 'includes/header.php'; ?>

<main class="contenedor">

    <h1>Tratamientos veterinarios</h1>
    <p>Registro y seguimiento de tratamientos aplicados al ganado.</p>

    <?php if ($mensaje): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">

        <h2>Registrar tratamiento</h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf"
                value="<?= e($_SESSION['csrf_tratamientos']) ?>"
            >

            <div class="veterinaria-formulario">

                <div>
                    <label>Arete del bovino *</label>
                    <select name="num_arete" id="num_arete" required>
                        <option value="">Seleccionar bovino</option>

                        <?php foreach ($bovinos as $bovino): ?>
                            <option value="<?= e($bovino['Num_Arete']) ?>">
                                <?= e($bovino['Num_Arete']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Reporte veterinario relacionado</label>
                    <select name="id_reporte" id="id_reporte">
                        <option value="">Sin reporte relacionado</option>

                        <?php foreach ($reportes as $reporte): ?>
                            <option
                                value="<?= e($reporte['ID_Reporte']) ?>"
                                data-arete="<?= e($reporte['Num_Arete']) ?>"
                            >
                                #<?= e($reporte['ID_Reporte']) ?>
                                - <?= e($reporte['Num_Arete']) ?>
                                - <?= e($reporte['Tipo_Reporte']) ?>
                                (<?= e($reporte['Estado']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Medicamento *</label>
                    <select name="id_medicamento" required>
                        <option value="">Seleccionar medicamento</option>

                        <?php foreach ($medicamentos as $medicamento): ?>
                            <option value="<?= e($medicamento['ID_Medicamento']) ?>">
                                <?= e($medicamento['Nombre']) ?>
                                (<?= e($medicamento['Unidad_Medida']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Nombre del tratamiento *</label>
                    <input
                        type="text"
                        name="nombre_tratamiento"
                        maxlength="150"
                        required
                    >
                </div>

                <div>
                    <label>Dosis</label>
                    <input
                        type="text"
                        name="dosis"
                        maxlength="100"
                        placeholder="Ej. 10 ml"
                    >
                </div>

                <div>
                    <label>Frecuencia</label>
                    <input
                        type="text"
                        name="frecuencia"
                        maxlength="150"
                        placeholder="Ej. Cada 24 horas"
                    >
                </div>

                <div>
                    <label>Vía de administración</label>
                    <input
                        type="text"
                        name="via_administracion"
                        maxlength="100"
                        placeholder="Ej. Oral, intramuscular"
                    >
                </div>

                <div>
                    <label>Fecha de inicio *</label>
                    <input
                        type="date"
                        name="fecha_inicio"
                        value="<?= date('Y-m-d') ?>"
                        required
                    >
                </div>

                <div>
                    <label>Fecha de finalización</label>
                    <input type="date" name="fecha_fin">
                </div>

                <div>
                    <label>Estado</label>
                    <select name="estado">
                        <option value="Activo">Activo</option>
                        <option value="Finalizado">Finalizado</option>
                        <option value="Suspendido">Suspendido</option>
                    </select>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Indicaciones</label>
                    <textarea
                        name="indicaciones"
                        rows="3"
                        placeholder="Instrucciones para el tratamiento"
                    ></textarea>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Observaciones</label>
                    <textarea
                        name="observaciones"
                        rows="3"
                    ></textarea>
                </div>

            </div>

            <button type="submit" class="boton">
                Registrar tratamiento
            </button>

        </form>
    </section>

    <section class="veterinaria-historial">

        <h2>Historial de tratamientos</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Arete</th>
                        <th>Tratamiento</th>
                        <th>Medicamento</th>
                        <th>Dosis</th>
                        <th>Frecuencia</th>
                        <th>Inicio</th>
                        <th>Fin</th>
                        <th>Estado</th>
                        <th>Registró</th>
                    </tr>
                </thead>

                <tbody>
                    <?php if (count($tratamientos) > 0): ?>

                        <?php foreach ($tratamientos as $tratamiento): ?>
                            <tr>
                                <td><?= e($tratamiento['ID_Tratamiento']) ?></td>
                                <td><?= e($tratamiento['Num_Arete']) ?></td>
                                <td><?= e($tratamiento['Nombre_Tratamiento']) ?></td>
                                <td><?= e($tratamiento['Nombre_Medicamento']) ?></td>
                                <td><?= e($tratamiento['Dosis'] ?? '-') ?></td>
                                <td><?= e($tratamiento['Frecuencia'] ?? '-') ?></td>
                                <td><?= e($tratamiento['Fecha_Inicio']) ?></td>
                                <td><?= e($tratamiento['Fecha_Fin'] ?? '-') ?></td>
                                <td>
                                    <span class="estado">
                                        <?= e($tratamiento['Estado']) ?>
                                    </span>
                                </td>
                                <td><?= e($tratamiento['Usuario_Registro']) ?></td>
                            </tr>
                        <?php endforeach; ?>

                    <?php else: ?>
                        <tr>
                            <td colspan="10">No hay tratamientos registrados.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    </section>

</main>

<script>
// Mostrar únicamente los reportes que correspondan al arete seleccionado.
const selectorArete = document.getElementById('num_arete');
const selectorReporte = document.getElementById('id_reporte');

function filtrarReportes() {
    const arete = selectorArete.value;

    Array.from(selectorReporte.options).forEach(opcion => {
        if (opcion.value === '') {
            opcion.hidden = false;
            return;
        }

        opcion.hidden = opcion.dataset.arete !== arete;

        if (opcion.selected && opcion.hidden) {
            selectorReporte.value = '';
        }
    });
}

selectorArete.addEventListener('change', filtrarReportes);
filtrarReportes();
</script>

</body>
</html>
