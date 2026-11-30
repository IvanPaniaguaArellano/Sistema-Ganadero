
<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_compras'])) {
    $_SESSION['csrf_compras'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_compras'], $_POST['csrf'])
        ) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $idMedicamento = filter_var(
            $_POST['id_medicamento'] ?? '',
            FILTER_VALIDATE_INT
        );

        $contenido = $_POST['contenido'] ?? '';
        $costoEnvase = $_POST['costo_envase'] ?? '';
        $cantidadEnvases = $_POST['cantidad_envases'] ?? '';
        $codigoLote = trim($_POST['codigo_lote'] ?? '');
        $fechaCompra = $_POST['fecha_compra'] ?? '';
        $fechaCaducidad = $_POST['fecha_caducidad'] ?? '';

        if (!$idMedicamento) {
            throw new Exception("Selecciona un medicamento.");
        }

        if (
            !is_numeric($contenido) ||
            !is_numeric($costoEnvase) ||
            !is_numeric($cantidadEnvases)
        ) {
            throw new Exception("Verifica las cantidades y los costos.");
        }

        $contenido = (float)$contenido;
        $costoEnvase = (float)$costoEnvase;
        $cantidadEnvases = (float)$cantidadEnvases;

        if (
            $contenido <= 0 ||
            $costoEnvase <= 0 ||
            $cantidadEnvases <= 0
        ) {
            throw new Exception("Los valores de compra deben ser mayores que cero.");
        }

        if (!$fechaCompra) {
            throw new Exception("Indica la fecha de compra.");
        }

        if (
            $fechaCaducidad !== '' &&
            $fechaCaducidad < $fechaCompra
        ) {
            throw new Exception("La caducidad no puede ser anterior a la compra.");
        }

        $conexion->beginTransaction();

        // Obtener el medicamento y verificar que esté activo.
        $sql = "SELECT ID_Medicamento, Unidad_Medida, Estado
                FROM Medicamentos
                WHERE ID_Medicamento = ?
                FOR UPDATE";

        $stmt = $conexion->prepare($sql);
        $stmt->execute([$idMedicamento]);
        $medicamento = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$medicamento || $medicamento['Estado'] !== 'Activo') {
            throw new Exception("El medicamento no existe o está inactivo.");
        }

        $cantidadInicial = $contenido * $cantidadEnvases;
        $costoUnitario = $costoEnvase / $contenido;

        // Crear el nuevo lote.
        $sql = "INSERT INTO Lotes_Medicamentos
            (ID_Medicamento, Codigo_Lote, Contenido_Por_Envase,
             Cantidad_Envases, Cantidad_Inicial, Existencia_Actual,
             Costo_Envase, Costo_Unitario, Fecha_Compra,
             Fecha_Caducidad)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $conexion->prepare($sql);
        $stmt->execute([
            $idMedicamento,
            $codigoLote !== '' ? $codigoLote : null,
            $contenido,
            $cantidadEnvases,
            $cantidadInicial,
            $cantidadInicial,
            $costoEnvase,
            $costoUnitario,
            $fechaCompra,
            $fechaCaducidad !== '' ? $fechaCaducidad : null
        ]);

        $idLote = $conexion->lastInsertId();

        // Registrar la entrada en el historial.
        $sql = "INSERT INTO Movimientos_Inventario
            (ID_Medicamento, ID_Lote, ID_Usuario, Tipo_Movimiento,
             Cantidad, Costo_Unitario, Descripcion)
            VALUES (?, ?, ?, 'Entrada', ?, ?, ?)";

        $stmt = $conexion->prepare($sql);
        $stmt->execute([
            $idMedicamento,
            $idLote,
            $_SESSION['id_usuario'],
            $cantidadInicial,
            $costoUnitario,
            'Compra de ' . $cantidadEnvases . ' envase(s)'
        ]);

        $conexion->commit();

        $_SESSION['csrf_compras'] = bin2hex(random_bytes(32));

        $mensaje = "Compra registrada correctamente. Se agregaron "
            . number_format($cantidadInicial, 3)
            . " "
            . $medicamento['Unidad_Medida']
            . " al inventario.";

        $tipoMensaje = "exito";

    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}

// Consultar medicamentos activos y sus existencias.
$sql = "SELECT
            m.ID_Medicamento,
            m.Nombre,
            m.Unidad_Medida,
            COALESCE(SUM(l.Existencia_Actual), 0) AS Existencia
        FROM Medicamentos m
        LEFT JOIN Lotes_Medicamentos l
            ON l.ID_Medicamento = m.ID_Medicamento
        WHERE m.Estado = 'Activo'
        GROUP BY
            m.ID_Medicamento,
            m.Nombre,
            m.Unidad_Medida
        ORDER BY m.Nombre";

$medicamentos = $conexion->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Consultar historial de compras.
$sql = "SELECT
            l.*,
            m.Nombre,
            m.Unidad_Medida
        FROM Lotes_Medicamentos l
        INNER JOIN Medicamentos m
            ON m.ID_Medicamento = l.ID_Medicamento
        ORDER BY l.Fecha_Registro DESC, l.ID_Lote DESC";

$lotes = $conexion->query($sql)->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Compras de medicamentos | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">

    <h1>Compras de medicamentos</h1>

    <p>
        Registra nuevas compras sin duplicar medicamentos.
        Cada compra genera un lote independiente.
    </p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">

        <h2>Registrar nueva compra</h2>

        <?php if ($medicamentos): ?>

            <form method="POST">

                <input type="hidden" name="csrf"
                    value="<?= e($_SESSION['csrf_compras']) ?>">

                <label>Medicamento</label>

                <select name="id_medicamento" required>
                    <option value="">Seleccionar medicamento</option>

                    <?php foreach ($medicamentos as $med): ?>
                        <option value="<?= e($med['ID_Medicamento']) ?>">
                            <?= e($med['Nombre']) ?>
                            (<?= number_format((float)$med['Existencia'], 3) ?>
                            <?= e($med['Unidad_Medida']) ?> disponibles)
                        </option>
                    <?php endforeach; ?>

                </select>

                <label>Contenido por envase</label>
                <input type="number" name="contenido"
                    min="0.001" step="0.001" required
                    placeholder="Ej. 1000">

                <label>Costo de compra por envase ($)</label>
                <input type="number" name="costo_envase"
                    min="0.01" step="0.01" required
                    placeholder="Ej. 600">

                <label>Cantidad de envases comprados</label>
                <input type="number" name="cantidad_envases"
                    min="0.001" step="0.001" required value="1">

                <label>Código de lote (opcional)</label>
                <input type="text" name="codigo_lote" maxlength="80">

                <label>Fecha de compra</label>
                <input type="date" name="fecha_compra"
                    value="<?= date('Y-m-d') ?>" required>

                <label>Fecha de caducidad (opcional)</label>
                <input type="date" name="fecha_caducidad">

                <button type="submit" class="boton">
                    Registrar compra
                </button>

            </form>

        <?php else: ?>

            <p>No hay medicamentos activos. Registra primero un medicamento.</p>

        <?php endif; ?>

    </section>

    <section class="veterinaria-historial">

        <h2>Historial de compras y lotes</h2>

        <div class="tabla-contenedor">

            <table class="tabla">

                <thead>
                    <tr>
                        <th>Lote</th>
                        <th>Medicamento</th>
                        <th>Contenido</th>
                        <th>Envases</th>
                        <th>Existencia</th>
                        <th>Costo por envase</th>
                        <th>Costo unitario</th>
                        <th>Compra</th>
                        <th>Caducidad</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($lotes): ?>

                    <?php foreach ($lotes as $lote): ?>

                        <tr>
                            <td>
                                <?= e($lote['Codigo_Lote'] ?: $lote['ID_Lote']) ?>
                            </td>

                            <td><?= e($lote['Nombre']) ?></td>

                            <td>
                                <?= number_format((float)$lote['Contenido_Por_Envase'], 3) ?>
                                <?= e($lote['Unidad_Medida']) ?>
                            </td>

                            <td>
                                <?= number_format((float)$lote['Cantidad_Envases'], 3) ?>
                            </td>

                            <td>
                                <?= number_format((float)$lote['Existencia_Actual'], 3) ?>
                            </td>

                            <td>
                                $<?= number_format((float)$lote['Costo_Envase'], 2) ?>
                            </td>

                            <td>
                                $<?= number_format((float)$lote['Costo_Unitario'], 4) ?>
                            </td>

                            <td><?= e($lote['Fecha_Compra']) ?></td>

                            <td><?= e($lote['Fecha_Caducidad'] ?: 'No registrada') ?></td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="9">No hay compras registradas.</td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

</body>
</html>
