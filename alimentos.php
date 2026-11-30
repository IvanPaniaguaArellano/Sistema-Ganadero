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

if (empty($_SESSION['csrf_alimentos'])) {
    $_SESSION['csrf_alimentos'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_alimentos'], $_POST['csrf'])
        ) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $accion = $_POST['accion'] ?? '';

        if ($accion === 'nuevo_alimento') {
            $nombre = trim($_POST['nombre'] ?? '');
            $descripcion = trim($_POST['descripcion'] ?? '');
            $idBodega = filter_var($_POST['id_bodega'] ?? '', FILTER_VALIDATE_INT);
            $cantidadKg = $_POST['cantidad_kg'] ?? '';
            $costoTotalCompra = $_POST['costo_total'] ?? '';
            $stockMinimo = $_POST['stock_minimo'] ?? '';
            $codigoLote = trim($_POST['codigo_lote'] ?? '');
            $fechaCompra = $_POST['fecha_compra'] ?? '';
            $fechaCaducidad = $_POST['fecha_caducidad'] ?? '';

            if ($nombre === '' || !$idBodega) {
                throw new Exception("Escribe el nombre del alimento y selecciona una bodega.");
            }

            if (!is_numeric($cantidadKg) || !is_numeric($costoTotalCompra) || !is_numeric($stockMinimo)) {
                throw new Exception("Verifica los datos numéricos.");
            }

            $cantidadKg = (float)$cantidadKg;
            $costoTotalCompra = (float)$costoTotalCompra;
            $stockMinimo = (float)$stockMinimo;

            if ($cantidadKg <= 0 || $costoTotalCompra <= 0 || $stockMinimo < 0) {
                throw new Exception("La cantidad y el costo deben ser mayores que cero.");
            }

            if (!$fechaCompra) {
                throw new Exception("Indica la fecha de compra.");
            }

            $costoUnitarioKg = $costoTotalCompra / $cantidadKg;

            $conexion->beginTransaction();

            $sql = "INSERT INTO Alimentos (Nombre, Descripcion, Unidad_Medida, Existencia, Costo_Unitario, Stock_Minimo, Estado)
                    VALUES (?, ?, 'kg', 0, 0, ?, 'Activo')";
            $stmt = $conexion->prepare($sql);
            $stmt->execute([$nombre, $descripcion !== '' ? $descripcion : null, $stockMinimo]);
            $idAlimento = $conexion->lastInsertId();

            $sqlLote = "INSERT INTO Lotes_Alimentos (ID_Alimento, ID_Bodega, Codigo_Lote, Cantidad_Inicial, Existencia_Actual, Costo_Unitario, Fecha_Compra, Fecha_Caducidad, Estado)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Disponible')";
            $stmtLote = $conexion->prepare($sqlLote);
            $stmtLote->execute([
                $idAlimento,
                $idBodega,
                $codigoLote !== '' ? $codigoLote : null,
                $cantidadKg,
                $cantidadKg,
                $costoUnitarioKg,
                $fechaCompra,
                $fechaCaducidad !== '' ? $fechaCaducidad : null
            ]);

            $conexion->commit();
            $_SESSION['csrf_alimentos'] = bin2hex(random_bytes(32));

            $mensaje = "Alimento y lote de " . number_format($cantidadKg, 3) . " kg registrados correctamente en la bodega.";
            $tipoMensaje = "exito";

        } elseif ($accion === 'agregar_compra') {
            $idAlimento = filter_var($_POST['id_alimento'] ?? '', FILTER_VALIDATE_INT);
            $idBodega = filter_var($_POST['id_bodega'] ?? '', FILTER_VALIDATE_INT);
            $cantidadKg = $_POST['cantidad_kg'] ?? '';
            $costoTotalCompra = $_POST['costo_total'] ?? '';
            $codigoLote = trim($_POST['codigo_lote'] ?? '');
            $fechaCompra = $_POST['fecha_compra'] ?? '';
            $fechaCaducidad = $_POST['fecha_caducidad'] ?? '';

            if (!$idAlimento || !$idBodega) {
                throw new Exception("Selecciona un alimento y una bodega válidos.");
            }

            if (!is_numeric($cantidadKg) || !is_numeric($costoTotalCompra)) {
                throw new Exception("Verifica las cantidades y costos.");
            }

            $cantidadKg = (float)$cantidadKg;
            $costoTotalCompra = (float)$costoTotalCompra;

            if ($cantidadKg <= 0 || $costoTotalCompra <= 0) {
                throw new Exception("Los kilogramos y el costo deben ser mayores que cero.");
            }

            $costoUnitarioKg = $costoTotalCompra / $cantidadKg;

            $conexion->beginTransaction();

            $sqlLote = "INSERT INTO Lotes_Alimentos (ID_Alimento, ID_Bodega, Codigo_Lote, Cantidad_Inicial, Existencia_Actual, Costo_Unitario, Fecha_Compra, Fecha_Caducidad, Estado)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Disponible')";
            $stmtLote = $conexion->prepare($sqlLote);
            $stmtLote->execute([
                $idAlimento,
                $idBodega,
                $codigoLote !== '' ? $codigoLote : null,
                $cantidadKg,
                $cantidadKg,
                $costoUnitarioKg,
                $fechaCompra,
                $fechaCaducidad !== '' ? $fechaCaducidad : null
            ]);

            $conexion->commit();
            $_SESSION['csrf_alimentos'] = bin2hex(random_bytes(32));

            $mensaje = "Compra agregada: se sumaron " . number_format($cantidadKg, 3) . " kg a la bodega seleccionada.";
            $tipoMensaje = "exito";
        }

    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}

//Consultar alimento y bodega
$alimentos = $conexion->query("
    SELECT
        a.ID_Alimento,
        a.Nombre,
        a.Stock_Minimo,
        b.Nombre AS Nombre_Bodega,
        COALESCE(SUM(l.Existencia_Actual), 0) AS Existencia_Kg
    FROM Alimentos a
    LEFT JOIN Lotes_Alimentos l ON l.ID_Alimento = a.ID_Alimento AND l.Estado = 'Disponible'
    LEFT JOIN Bodegas b ON b.ID_Bodega = l.ID_Bodega
    WHERE a.Estado = 'Activo'
    GROUP BY a.ID_Alimento, a.Nombre, a.Stock_Minimo, b.ID_Bodega, b.Nombre
    ORDER BY a.Nombre
")->fetchAll(PDO::FETCH_ASSOC);

$bodegas = $conexion->query("SELECT * FROM Bodegas WHERE Estado = 'Activa' ORDER BY Nombre")->fetchAll(PDO::FETCH_ASSOC);
$listaAlimentosCatalogo = $conexion->query("SELECT * FROM Alimentos WHERE Estado = 'Activo' ORDER BY Nombre")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Almacén de Alimentos | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Almacén de alimentos e insumos</h1>
    <p>Control estricto de materias primas en <strong>kilogramos (kg)</strong> ubicadas por bodega.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <div class="formulario-grid">
        <section class="formulario-admin">
            <h2>Registrar nuevo alimento</h2>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_alimentos']) ?>">
                <input type="hidden" name="accion" value="nuevo_alimento">

                <label>Nombre del alimento *</label>
                <input type="text" name="nombre" maxlength="150" required placeholder="Ej. Sorgo, Trigo">

                <label>Bodega / Almacén *</label>
                <select name="id_bodega" required>
                    <option value="">Selecciona una bodega</option>
                    <?php foreach ($bodegas as $b): ?>
                        <option value="<?= (int)$b['ID_Bodega'] ?>"><?= e($b['Nombre']) ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Cantidad (kg) *</label>
                <input type="number" name="cantidad_kg" min="0.001" step="0.001" required placeholder="Ej. 1000">

                <label>Costo total de compra ($) *</label>
                <input type="number" name="costo_total" min="0.01" step="0.01" required placeholder="Ej. 5000">

                <label>Stock mínimo alerta (kg) *</label>
                <input type="number" name="stock_minimo" min="0" step="0.001" required value="100">

                <label>Código de lote</label>
                <input type="text" name="codigo_lote" maxlength="80">

                <label>Fecha de compra *</label>
                <input type="date" name="fecha_compra" value="<?= date('Y-m-d') ?>" required>

                <label>Fecha de caducidad</label>
                <input type="date" name="fecha_caducidad">

                <button type="submit" class="boton">Registrar alimento</button>
            </form>
        </section>

        <section class="formulario-admin">
            <h2>Reabastecer alimento existente</h2>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_alimentos']) ?>">
                <input type="hidden" name="accion" value="agregar_compra">

                <label>Alimento *</label>
                <select name="id_alimento" required>
                    <option value="">Selecciona un alimento</option>
                    <?php foreach ($listaAlimentosCatalogo as $ac): ?>
                        <option value="<?= (int)$ac['ID_Alimento'] ?>"><?= e($ac['Nombre']) ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Bodega destino *</label>
                <select name="id_bodega" required>
                    <option value="">Selecciona una bodega</option>
                    <?php foreach ($bodegas as $b): ?>
                        <option value="<?= (int)$b['ID_Bodega'] ?>"><?= e($b['Nombre']) ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Cantidad a sumar (kg) *</label>
                <input type="number" name="cantidad_kg" min="0.001" step="0.001" required placeholder="Ej. 500">

                <label>Costo total ($) *</label>
                <input type="number" name="costo_total" min="0.01" step="0.01" required placeholder="Ej. 2500">

                <label>Código de lote</label>
                <input type="text" name="codigo_lote" maxlength="80">

                <label>Fecha de compra *</label>
                <input type="date" name="fecha_compra" value="<?= date('Y-m-d') ?>" required>

                <button type="submit" class="boton">Agregar inventario</button>
            </form>
        </section>
    </div>

    <section class="veterinaria-historial">
        <h2>Existencias actuales por Bodega</h2>
        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Alimento</th>
                        <th>Bodega</th>
                        <th>Existencia Actual</th>
                        <th>Stock Mínimo</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($alimentos): ?>
                        <?php foreach ($alimentos as $al): ?>
                            <?php $alerta = (float)$al['Existencia_Kg'] <= (float)$al['Stock_Minimo']; ?>
                            <tr>
                                <td><strong><?= e($al['Nombre']) ?></strong></td>
                                <td><?= e($al['Nombre_Bodega'] ?? 'Sin asignar') ?></td>
                                <td><strong><?= number_format((float)$al['Existencia_Kg'], 3) ?> kg</strong></td>
                                <td><?= number_format((float)$al['Stock_Minimo'], 3) ?> kg</td>
                                <td>
                                    <?php if ($alerta): ?>
                                        <span class="estado estado-pendiente">Stock bajo</span>
                                    <?php else: ?>
                                        <span class="estado estado-recibido">Disponible</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5">No hay registros en el almacén.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>