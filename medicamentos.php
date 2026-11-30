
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

if (empty($_SESSION['csrf_medicamentos'])) {
    $_SESSION['csrf_medicamentos'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_medicamentos'], $_POST['csrf'])
        ) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $nombre = trim($_POST['nombre'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');
        $unidad = $_POST['unidad'] ?? '';
        $contenido = $_POST['contenido'] ?? '';
        $costoEnvase = $_POST['costo_envase'] ?? '';
        $cantidadEnvases = $_POST['cantidad_envases'] ?? '';
        $stockMinimo = $_POST['stock_minimo'] ?? '';
        $codigoLote = trim($_POST['codigo_lote'] ?? '');
        $fechaCompra = $_POST['fecha_compra'] ?? '';
        $fechaCaducidad = $_POST['fecha_caducidad'] ?? '';

        if ($nombre === '') {
            throw new Exception("Escribe el nombre del medicamento.");
        }

        if (!in_array($unidad, ['ml', 'unidad'], true)) {
            throw new Exception("Selecciona una unidad válida.");
        }

        if (
            !is_numeric($contenido) ||
            !is_numeric($costoEnvase) ||
            !is_numeric($cantidadEnvases) ||
            !is_numeric($stockMinimo)
        ) {
            throw new Exception("Verifica los datos numéricos.");
        }

        $contenido = (float)$contenido;
        $costoEnvase = (float)$costoEnvase;
        $cantidadEnvases = (float)$cantidadEnvases;
        $stockMinimo = (float)$stockMinimo;

        if (
            $contenido <= 0 ||
            $cantidadEnvases <= 0 ||
            $costoEnvase <= 0 ||
            $stockMinimo < 0
        ) {
            throw new Exception("El contenido, costo y cantidad de envases deben ser mayores que cero. El stock mínimo no puede ser negativo.");
        }

        if (!$fechaCompra) {
            throw new Exception("Indica la fecha de compra.");
        }

        if (
            $fechaCaducidad !== '' &&
            $fechaCaducidad < $fechaCompra
        ) {
            throw new Exception("La fecha de caducidad no puede ser anterior a la compra.");
        }

        $cantidadInicial = $contenido * $cantidadEnvases;
        $costoUnitario = $costoEnvase / $contenido;

        $conexion->beginTransaction();

        // Crear el medicamento en el catálogo.
        // La existencia real se consultará desde sus lotes.
        $sql = "INSERT INTO Medicamentos
            (Nombre, Descripcion, Unidad_Medida, Existencia,
             Costo_Unitario, Stock_Minimo, Estado)
            VALUES (?, ?, ?, 0, 0, ?, 'Activo')";

        $stmt = $conexion->prepare($sql);
        $stmt->execute([
            $nombre,
            $descripcion !== '' ? $descripcion : null,
            $unidad,
            $stockMinimo
        ]);

        $idMedicamento = $conexion->lastInsertId();

        // Registrar la primera compra como un lote.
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

        // Registrar la entrada inicial del inventario.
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
            'Compra inicial: ' . $cantidadEnvases . ' envase(s)'
        ]);

        $conexion->commit();

        $_SESSION['csrf_medicamentos'] = bin2hex(random_bytes(32));

        $mensaje = "Medicamento y compra inicial registrados correctamente.";
        $tipoMensaje = "exito";

    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}

// Consultar existencias sumando los lotes.
$sql = "SELECT
            m.ID_Medicamento,
            m.Nombre,
            m.Descripcion,
            m.Unidad_Medida,
            m.Stock_Minimo,
            m.Estado,
            COALESCE(SUM(l.Existencia_Actual), 0) AS Existencia_Total,
            COALESCE(SUM(l.Existencia_Actual * l.Costo_Unitario), 0)
                AS Valor_Inventario
        FROM Medicamentos m
        LEFT JOIN Lotes_Medicamentos l
            ON l.ID_Medicamento = m.ID_Medicamento
        GROUP BY
            m.ID_Medicamento,
            m.Nombre,
            m.Descripcion,
            m.Unidad_Medida,
            m.Stock_Minimo,
            m.Estado
        ORDER BY m.Nombre";

$stmt = $conexion->query($sql);
$medicamentos = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Medicamentos | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">

    <h1>Inventario de medicamentos</h1>

    <p>
        Registra medicamentos y sus compras por envase.
        El sistema calculará automáticamente las existencias y el costo unitario.
    </p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">

        <h2>Registrar medicamento y compra inicial</h2>

        <form method="POST">

            <input type="hidden" name="csrf"
                value="<?= e($_SESSION['csrf_medicamentos']) ?>">

            <label>Nombre del medicamento</label>
            <input type="text" name="nombre" maxlength="150" required>

            <label>Descripción</label>
            <textarea name="descripcion" rows="3"
                placeholder="Ej. Medicamento para desparasitar"></textarea>

            <label>Unidad de control</label>
            <select name="unidad" required>
                <option value="">Seleccionar</option>
                <option value="ml">Mililitros (ml)</option>
                <option value="unidad">Unidades (tabletas, pastillas, piezas)</option>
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
                min="0.001" step="0.001" required
                value="1">

            <label>Stock mínimo</label>
            <input type="number" name="stock_minimo"
                min="0" step="0.001" required value="0">

            <label>Código de lote (opcional)</label>
            <input type="text" name="codigo_lote" maxlength="80">

            <label>Fecha de compra</label>
            <input type="date" name="fecha_compra"
                value="<?= date('Y-m-d') ?>" required>

            <label>Fecha de caducidad (opcional)</label>
            <input type="date" name="fecha_caducidad">

            <button type="submit" class="boton">
                Registrar medicamento y compra
            </button>

        </form>

    </section>

    <section class="veterinaria-historial">

        <h2>Medicamentos registrados</h2>

        <div class="tabla-contenedor">

            <table class="tabla">
                <thead>
                    <tr>
                        <th>Medicamento</th>
                        <th>Unidad</th>
                        <th>Existencia</th>
                        <th>Stock mínimo</th>
                        <th>Valor del inventario</th>
                        <th>Estado</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($medicamentos): ?>

                    <?php foreach ($medicamentos as $med): ?>
                        <?php
                            $bajo = (float)$med['Existencia_Total']
                                <= (float)$med['Stock_Minimo'];
                        ?>

                        <tr>
                            <td>
                                <strong><?= e($med['Nombre']) ?></strong>
                                <br>
                                <small><?= e($med['Descripcion']) ?></small>
                            </td>

                            <td><?= e($med['Unidad_Medida']) ?></td>

                            <td>
                                <?= number_format((float)$med['Existencia_Total'], 3) ?>
                            </td>

                            <td>
                                <?= number_format((float)$med['Stock_Minimo'], 3) ?>
                            </td>

                            <td>
                                $<?= number_format((float)$med['Valor_Inventario'], 2) ?>
                            </td>

                            <td>
                                <?php if ($med['Estado'] !== 'Activo'): ?>
                                    <span class="estado estado-devuelto">Inactivo</span>
                                <?php elseif ($bajo): ?>
                                    <span class="estado estado-pendiente">Existencia baja</span>
                                <?php else: ?>
                                    <span class="estado estado-recibido">Disponible</span>
                                <?php endif; ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6">No hay medicamentos registrados.</td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>

        </div>

    </section>

</main>

</body>
</html>
