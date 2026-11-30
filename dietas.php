<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

$idRol = (int)($_SESSION['id_rol'] ?? 0);
$rolNombre = trim((string)($_SESSION['rol'] ?? ''));

$rolesPermitidos = ['Propietario', 'Administrador', 'Veterinario', 'Empleado'];
if (!in_array($idRol, [1, 2, 3, 4], true) && !in_array($rolNombre, $rolesPermitidos, true)) {
    http_response_code(403);
    exit("No tienes permiso para acceder a dietas.");
}

$dietasPermitidas = ['Inicio', 'Desarrollo', 'Engorda'];

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function obtenerIdBodegaPredeterminada(PDO $conexion): ?int {
    try {
        $stmt = $conexion->query("SELECT ID_Bodega FROM Bodegas ORDER BY ID_Bodega ASC LIMIT 1");
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) {
            return (int)$val;
        }
    } catch (Throwable $eBod) {
        error_log("No se pudo consultar Bodegas: " . $eBod->getMessage());
    }
    return null;
}

if (empty($_SESSION['csrf_dietas'])) {
    $_SESSION['csrf_dietas'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

// Alimentos activos con existencia actual y costo unitario promedio ponderado
$alimentos = $conexion->query("
    SELECT
        a.ID_Alimento,
        a.Nombre,
        a.Unidad_Medida,
        COALESCE(SUM(CASE WHEN l.Estado = 'Disponible' THEN l.Existencia_Actual ELSE 0 END), 0) AS Existencia,
        COALESCE(
            NULLIF(
                SUM(CASE WHEN l.Estado = 'Disponible' AND l.Existencia_Actual > 0 THEN l.Existencia_Actual * l.Costo_Unitario ELSE 0 END) /
                NULLIF(SUM(CASE WHEN l.Estado = 'Disponible' AND l.Existencia_Actual > 0 THEN l.Existencia_Actual ELSE 0 END), 0),
                0
            ),
            (
                SELECT l2.Costo_Unitario
                FROM Lotes_Alimentos l2
                WHERE l2.ID_Alimento = a.ID_Alimento
                ORDER BY l2.ID_Lote_Alimento DESC
                LIMIT 1
            ),
            0
        ) AS Costo_Unitario_Ref
    FROM Alimentos a
    LEFT JOIN Lotes_Alimentos l ON l.ID_Alimento = a.ID_Alimento
    WHERE a.Estado = 'Activo'
    GROUP BY a.ID_Alimento, a.Nombre, a.Unidad_Medida
    ORDER BY a.Nombre
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_dietas'], $_POST['csrf'])) {
            throw new Exception("Solicitud no válida.");
        }

        $accion = $_POST['accion'] ?? '';

        if ($accion === 'crear_dieta') {
            $nombre = trim($_POST['nombre'] ?? '');
            $descripcion = trim($_POST['descripcion'] ?? '');
            $alimentosIds = $_POST['alimento_id'] ?? [];
            $cantidades = $_POST['cantidad_kg'] ?? [];

            if (!in_array($nombre, $dietasPermitidas, true)) {
                throw new Exception("Solo se permiten las dietas: Inicio, Desarrollo o Engorda.");
            }

            $items = [];
            $sumaTotal = 0.0;

            for ($i = 0; $i < count($alimentosIds); $i++) {
                $idAlim = (int)($alimentosIds[$i] ?? 0);
                $cant = (float)($cantidades[$i] ?? 0);
                if ($idAlim > 0 && $cant > 0) {
                    if (isset($items[$idAlim])) {
                        $items[$idAlim] += $cant;
                    } else {
                        $items[$idAlim] = $cant;
                    }
                    $sumaTotal += $cant;
                }
            }

            if (empty($items)) {
                throw new Exception("Agrega al menos un alimento con cantidad mayor a 0.");
            }

            if (abs($sumaTotal - 1000.0) > 0.01) {
                throw new Exception("La fórmula de la dieta debe sumar exactamente 1,000 kg (actualmente suma " . number_format($sumaTotal, 2) . " kg).");
            }

            $conexion->beginTransaction();

            $stmtDieta = $conexion->prepare("
                INSERT INTO Dietas (Nombre_Dieta, Descripcion, Estado)
                VALUES (?, ?, 'Activa')
            ");
            $stmtDieta->execute([$nombre, $descripcion ?: null]);
            $idDieta = (int)$conexion->lastInsertId();

            $stmtDet = $conexion->prepare("
                INSERT INTO Detalle_Dieta (ID_Dieta, ID_Alimento, Cantidad)
                VALUES (?, ?, ?)
            ");
            foreach ($items as $idAlim => $cantKg) {
                $stmtDet->execute([$idDieta, $idAlim, $cantKg]);
            }

            $conexion->commit();
            $_SESSION['csrf_dietas'] = bin2hex(random_bytes(32));
            $mensaje = "Dieta '{$nombre}' (1,000 kg) creada correctamente.";
            $tipoMensaje = "exito";
        } elseif ($accion === 'producir_dieta') {
            $idDieta = (int)($_POST['id_dieta'] ?? 0);
            $observaciones = trim($_POST['observaciones'] ?? '');

            if ($idDieta <= 0) {
                throw new Exception("Selecciona una dieta válida.");
            }

            $idBodega = obtenerIdBodegaPredeterminada($conexion);
            if ($idBodega === null) {
                throw new Exception("No hay una bodega registrada en el sistema para asignar la producción de la dieta.");
            }

            $conexion->beginTransaction();

            $stmtDieta = $conexion->prepare("SELECT * FROM Dietas WHERE ID_Dieta = ? AND Estado = 'Activa' FOR UPDATE");
            $stmtDieta->execute([$idDieta]);
            $dieta = $stmtDieta->fetch(PDO::FETCH_ASSOC);

            if (!$dieta) {
                throw new Exception("La dieta no existe o no está activa.");
            }
            $nombreDietaActual = (string)($dieta['Nombre_Dieta'] ?? ('Dieta #' . $idDieta));

            $stmtDet = $conexion->prepare("
                SELECT dd.ID_Alimento, dd.Cantidad, a.Nombre
                FROM Detalle_Dieta dd
                INNER JOIN Alimentos a ON a.ID_Alimento = dd.ID_Alimento
                WHERE dd.ID_Dieta = ?
            ");
            $stmtDet->execute([$idDieta]);
            $detalles = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

            if (empty($detalles)) {
                throw new Exception("La dieta no tiene ingredientes configurados.");
            }

            $costoTotalProduccion = 0.0;

            foreach ($detalles as $det) {
                $idAlim = (int)$det['ID_Alimento'];
                $requerido = (float)$det['Cantidad'];
                $nombreAlim = $det['Nombre'];

                $stmtLotes = $conexion->prepare("
                    SELECT ID_Lote_Alimento, Existencia_Actual, Costo_Unitario
                    FROM Lotes_Alimentos
                    WHERE ID_Alimento = ? AND Estado = 'Disponible' AND Existencia_Actual > 0
                    ORDER BY ID_Lote_Alimento ASC
                    FOR UPDATE
                ");
                $stmtLotes->execute([$idAlim]);
                $lotes = $stmtLotes->fetchAll(PDO::FETCH_ASSOC);

                $disp = 0.0;
                foreach ($lotes as $l) {
                    $disp += (float)$l['Existencia_Actual'];
                }

                if ($disp < $requerido) {
                    throw new Exception("Stock insuficiente de '{$nombreAlim}'. Requerido: {$requerido} kg, Disponible: {$disp} kg.");
                }

                $restantePorDescontar = $requerido;
                foreach ($lotes as $l) {
                    if ($restantePorDescontar <= 0) {
                        break;
                    }
                    $idLote = (int)$l['ID_Lote_Alimento'];
                    $existLote = (float)$l['Existencia_Actual'];
                    $costoUnit = (float)$l['Costo_Unitario'];

                    $tomar = min($existLote, $restantePorDescontar);
                    $nuevoSaldo = $existLote - $tomar;
                    $nuevoEstado = ($nuevoSaldo <= 0.0001) ? 'Agotado' : 'Disponible';

                    $stmtUpd = $conexion->prepare("
                        UPDATE Lotes_Alimentos
                        SET Existencia_Actual = ?, Estado = ?
                        WHERE ID_Lote_Alimento = ?
                    ");
                    $stmtUpd->execute([$nuevoSaldo, $nuevoEstado, $idLote]);

                    try {
                        $stmtMov = $conexion->prepare("
                            INSERT INTO Movimientos_Alimento
                                (ID_Alimento, ID_Lote_Alimento, Tipo_Movimiento, Cantidad_Kg, Motivo, ID_Usuario)
                            VALUES (?, ?, 'Salida', ?, ?, ?)
                        ");
                        $stmtMov->execute([
                            $idAlim,
                            $idLote,
                            $tomar,
                            "Preparación de 1,000 kg de dieta: " . $nombreDietaActual,
                            $_SESSION['id_usuario']
                        ]);
                    } catch (PDOException $eMov) {
                        error_log("Movimientos_Alimento no disponible al preparar dieta: " . $eMov->getMessage());
                    }

                    $costoTotalProduccion += ($tomar * $costoUnit);
                    $restantePorDescontar -= $tomar;
                }
            }

            $stmtProd = $conexion->prepare("
                INSERT INTO Dietas_Producidas
                    (ID_Dieta, ID_Bodega, Cantidad_Producida_Kg, Existencia_Actual_Kg, ID_Usuario, Estado)
                VALUES (?, ?, 1000.000, 1000.000, ?, 'Disponible')
            ");
            $stmtProd->execute([
                $idDieta,
                $idBodega,
                $_SESSION['id_usuario']
            ]);

            $costoPorKgProd = $costoTotalProduccion / 1000.0;

            $conexion->commit();
            $_SESSION['csrf_dietas'] = bin2hex(random_bytes(32));
            $mensaje = "Se prepararon 1,000 kg (1 tonelada) de '" . $nombreDietaActual . "'. Costo total: $" . number_format($costoTotalProduccion, 2) . " ($" . number_format($costoPorKgProd, 2) . "/kg).";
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

$dietas = $conexion->query("SELECT * FROM Dietas WHERE Estado = 'Activa' ORDER BY ID_Dieta DESC")->fetchAll(PDO::FETCH_ASSOC);

$costosDietas = [];
foreach ($dietas as $d) {
    $idDieta = (int)$d['ID_Dieta'];
    $stmtIng = $conexion->prepare("
        SELECT
            dd.ID_Alimento,
            dd.Cantidad,
            a.Nombre,
            COALESCE(
                NULLIF(
                    (
                        SELECT SUM(l.Existencia_Actual * l.Costo_Unitario) / NULLIF(SUM(l.Existencia_Actual), 0)
                        FROM Lotes_Alimentos l
                        WHERE l.ID_Alimento = dd.ID_Alimento AND l.Estado = 'Disponible' AND l.Existencia_Actual > 0
                    ),
                    0
                ),
                (
                    SELECT l2.Costo_Unitario
                    FROM Lotes_Alimentos l2
                    WHERE l2.ID_Alimento = dd.ID_Alimento
                    ORDER BY l2.ID_Lote_Alimento DESC
                    LIMIT 1
                ),
                0
            ) AS Costo_Unitario
        FROM Detalle_Dieta dd
        INNER JOIN Alimentos a ON a.ID_Alimento = dd.ID_Alimento
        WHERE dd.ID_Dieta = ?
    ");
    $stmtIng->execute([$idDieta]);
    $ingredientes = $stmtIng->fetchAll(PDO::FETCH_ASSOC);

    $costoTonelada = 0.0;
    $kgTotales = 0.0;
    $resumenTexto = [];

    foreach ($ingredientes as $ing) {
        $cantKg = (float)$ing['Cantidad'];
        $cUnit = (float)$ing['Costo_Unitario'];
        $costoTonelada += ($cantKg * $cUnit);
        $kgTotales += $cantKg;
        $resumenTexto[] = $ing['Nombre'] . " (" . number_format($cantKg, 2) . " kg × $" . number_format($cUnit, 2) . ")";
    }

    $divisorKg = $kgTotales > 0 ? $kgTotales : 1000.0;
    $costoPorKg = $costoTonelada / $divisorKg;

    $costosDietas[$idDieta] = [
        'nombre'         => (string)($d['Nombre_Dieta'] ?? ('Dieta #' . $idDieta)),
        'costo_tonelada' => round($costoTonelada, 2),
        'costo_por_kg'   => round($costoPorKg, 4),
        'detalle_texto'  => implode(', ', $resumenTexto),
    ];
}

$lotesDieta = $conexion->query("
    SELECT dp.*, u.nombre_completo
    FROM Dietas_Producidas dp
    INNER JOIN usuarios u ON u.id_usuario = dp.ID_Usuario
    ORDER BY dp.Fecha_Produccion DESC
    LIMIT 30
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dietas y Preparación (1,000 kg) | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Dietas y Preparación en Bloques de 1,000 kg (1 Tonelada)</h1>
    <p>Cada dieta se formula para <strong>1,000 kg</strong>. El sistema calcula el costo por tonelada, el costo por <strong>1 kg</strong> y el consumo diario del <strong>3%</strong> del peso vivo por bovino.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>"><?= e($mensaje) ?></div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>1. Crear Nueva Dieta (Total = 1,000 kg)</h2>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_dietas']) ?>">
            <input type="hidden" name="accion" value="crear_dieta">

            <div class="formulario-grid">
                <div>
                    <label>Tipo de dieta *</label>
                    <select name="nombre" required>
                        <option value="">-- Seleccionar --</option>
                        <?php foreach ($dietasPermitidas as $opcionDieta): ?>
                            <option value="<?= e($opcionDieta) ?>"><?= e($opcionDieta) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Descripción</label>
                    <input type="text" name="descripcion" placeholder="Etapa o características">
                </div>
            </div>

            <h3>Ingredientes de la fórmula (deben sumar 1,000 kg)</h3>
            <div id="contenedor-ingredientes">
                <div class="formulario-grid fila-ingrediente">
                    <div>
                        <label>Alimento</label>
                        <select name="alimento_id[]" class="sel-alim" onchange="actualizarSuma()" required>
                            <option value="">-- Seleccionar --</option>
                            <?php foreach ($alimentos as $a): ?>
                                <option value="<?= (int)$a['ID_Alimento'] ?>" data-costo="<?= (float)$a['Costo_Unitario_Ref'] ?>">
                                    <?= e($a['Nombre']) ?> (Disp: <?= number_format((float)$a['Existencia'], 2) ?> kg | Ref: $<?= number_format((float)$a['Costo_Unitario_Ref'], 2) ?>/kg)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Cantidad (kg)</label>
                        <input type="number" name="cantidad_kg[]" class="inp-kg" step="0.01" min="0.01" max="1000" oninput="actualizarSuma()" required>
                    </div>
                </div>
            </div>

            <p>
                <strong>Suma actual: <span id="suma_actual">0.00</span> / 1,000.00 kg</strong>
                &nbsp;|&nbsp;
                <strong>Costo estimado 1 tonelada: $<span id="costo_ton_est">0.00</span></strong>
                &nbsp;|&nbsp;
                <strong>Costo por 1 kg: $<span id="costo_kg_est">0.0000</span></strong>
            </p>
            <button type="button" class="boton" style="background:#374151;" onclick="agregarIngrediente()">+ Agregar otro ingrediente</button>
            <button type="submit" class="boton">Guardar Dieta de 1,000 kg</button>
        </form>
    </section>

    <section class="formulario-admin">
        <h2>2. Costos por Tonelada, por Kilo y Calculadora del 3% por Bovino</h2>
        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Dieta</th>
                        <th>Fórmula (1,000 kg)</th>
                        <th>Costo 1 Tonelada (1,000 kg)</th>
                        <th>Costo por 1 kg</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dietas)): ?>
                        <tr><td colspan="4">Aún no hay dietas activas registradas.</td></tr>
                    <?php else: ?>
                        <?php foreach ($dietas as $d): ?>
                            <?php
                            $idD = (int)$d['ID_Dieta'];
                            $cInfo = $costosDietas[$idD] ?? ['nombre' => 'Dieta #' . $idD, 'costo_tonelada' => 0, 'costo_por_kg' => 0, 'detalle_texto' => '-'];
                            ?>
                            <tr>
                                <td><strong><?= e($cInfo['nombre']) ?></strong></td>
                                <td><?= e($cInfo['detalle_texto']) ?></td>
                                <td><strong>$<?= number_format((float)$cInfo['costo_tonelada'], 2) ?></strong></td>
                                <td><strong style="color:#1d4ed8;">$<?= number_format((float)$cInfo['costo_por_kg'], 4) ?> / kg</strong></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <h3 style="margin-top: 16px;">Simulador de Costo de Alimento por Bovino (3% del peso vivo)</h3>
        <div class="formulario-grid">
            <div>
                <label>Seleccionar dieta</label>
                <select id="sim_dieta" onchange="simularCostoBovino()">
                    <?php foreach ($dietas as $d): ?>
                        <?php
                        $idD = (int)$d['ID_Dieta'];
                        $cInfo = $costosDietas[$idD] ?? ['nombre' => 'Dieta #' . $idD, 'costo_tonelada' => 0, 'costo_por_kg' => 0];
                        ?>
                        <option value="<?= (float)$cInfo['costo_por_kg'] ?>" data-ton="<?= (float)$cInfo['costo_tonelada'] ?>">
                            <?= e($cInfo['nombre']) ?> ($<?= number_format((float)$cInfo['costo_tonelada'], 2) ?>/ton · $<?= number_format((float)$cInfo['costo_por_kg'], 4) ?>/kg)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Peso del bovino (kg)</label>
                <input type="number" id="sim_peso" value="350" min="1" step="0.1" oninput="simularCostoBovino()">
            </div>
            <div>
                <label>Días en el corral</label>
                <input type="number" id="sim_dias" value="30" min="0" step="1" oninput="simularCostoBovino()">
            </div>
        </div>
        <p style="margin-top: 8px; line-height: 1.7;">
            Consumo diario (3% peso): <strong><span id="sim_kg_dia">10.50</span> kg/día</strong> &nbsp;|&nbsp;
            Costo diario: <strong>$<span id="sim_costo_dia">0.00</span>/día</strong> &nbsp;|&nbsp;
            Costo acumulado en corral: <strong style="color:#15803d;">$<span id="sim_costo_total">0.00</span></strong>
        </p>
    </section>

    <section class="formulario-admin">
        <h2>3. Preparar / Producir 1,000 kg de Dieta</h2>
        <p>Al producir una dieta, el sistema descuenta automáticamente los kilogramos exactos de los lotes más antiguos en almacén.</p>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_dietas']) ?>">
            <input type="hidden" name="accion" value="producir_dieta">

            <div class="formulario-grid">
                <div>
                    <label>Dieta a preparar (1,000 kg) *</label>
                    <select name="id_dieta" required>
                        <option value="">-- Seleccionar dieta --</option>
                        <?php foreach ($dietas as $d): ?>
                            <?php
                            $idD = (int)$d['ID_Dieta'];
                            $cInfo = $costosDietas[$idD] ?? ['nombre' => 'Dieta #' . $idD, 'costo_tonelada' => 0, 'costo_por_kg' => 0];
                            ?>
                            <option value="<?= $idD ?>">
                                <?= e($cInfo['nombre']) ?> (1,000 kg · $<?= number_format((float)$cInfo['costo_tonelada'], 2) ?>/ton)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Observaciones de mezcla</label>
                    <input type="text" name="observaciones" placeholder="Ej. Mezcla turno matutino">
                </div>
            </div>
            <button type="submit" class="boton">Preparar 1,000 kg y Descontar Almacén</button>
        </form>
    </section>

    <h2>Lotes de Dieta Preparados</h2>
    <div class="tabla-contenedor">
        <table class="tabla">
            <thead>
                <tr>
                    <th>Lote</th>
                    <th>Dieta</th>
                    <th>Fecha</th>
                    <th>Producido (kg)</th>
                    <th>Disponible (kg)</th>
                    <th>Costo 1 Ton</th>
                    <th>Costo / kg</th>
                    <th>Preparó</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lotesDieta as $ld): ?>
                    <?php
                    $idD = (int)$ld['ID_Dieta'];
                    $cInfo = $costosDietas[$idD] ?? ['nombre' => 'Dieta #' . $idD, 'costo_tonelada' => 0, 'costo_por_kg' => 0];
                    ?>
                    <tr>
                        <td>#<?= (int)$ld['ID_Produccion'] ?></td>
                        <td><strong><?= e($cInfo['nombre']) ?></strong></td>
                        <td><?= e($ld['Fecha_Produccion']) ?></td>
                        <td><?= number_format((float)($ld['Cantidad_Producida_Kg'] ?? 0), 2) ?></td>
                        <td><strong><?= number_format((float)($ld['Existencia_Actual_Kg'] ?? 0), 2) ?></strong></td>
                        <td>$<?= number_format((float)$cInfo['costo_tonelada'], 2) ?></td>
                        <td>$<?= number_format((float)$cInfo['costo_por_kg'], 4) ?></td>
                        <td><?= e($ld['nombre_completo']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>

<script>
function actualizarSuma() {
    let totalKg = 0;
    let totalCosto = 0;

    document.querySelectorAll('.fila-ingrediente').forEach(fila => {
        const sel = fila.querySelector('.sel-alim');
        const inp = fila.querySelector('.inp-kg');
        const kg = parseFloat(inp?.value) || 0;
        const costoUnit = parseFloat(sel?.options[sel.selectedIndex]?.dataset?.costo) || 0;

        totalKg += kg;
        totalCosto += (kg * costoUnit);
    });

    const spanKg = document.getElementById('suma_actual');
    spanKg.textContent = totalKg.toFixed(2);
    spanKg.style.color = Math.abs(totalKg - 1000) <= 0.01 ? '#15803d' : '#b91c1c';

    document.getElementById('costo_ton_est').textContent = totalCosto.toFixed(2);
    const costoKg = totalKg > 0 ? (totalCosto / totalKg) : 0;
    document.getElementById('costo_kg_est').textContent = costoKg.toFixed(4);
}

function agregarIngrediente() {
    const cont = document.getElementById('contenedor-ingredientes');
    const primera = cont.querySelector('.fila-ingrediente');
    const clon = primera.cloneNode(true);
    clon.querySelector('select').value = '';
    clon.querySelector('input').value = '';
    cont.appendChild(clon);
    actualizarSuma();
}

function simularCostoBovino() {
    const sel = document.getElementById('sim_dieta');
    if (!sel || sel.options.length === 0) return;

    const costoKg = parseFloat(sel.value) || 0;
    const peso = parseFloat(document.getElementById('sim_peso').value) || 0;
    const dias = parseFloat(document.getElementById('sim_dias').value) || 0;

    const kgDia = peso * 0.03;
    const costoDia = kgDia * costoKg;
    const costoTotal = costoDia * dias;

    document.getElementById('sim_kg_dia').textContent = kgDia.toFixed(2);
    document.getElementById('sim_costo_dia').textContent = costoDia.toFixed(2);
    document.getElementById('sim_costo_total').textContent = costoTotal.toFixed(2);
}

document.addEventListener('DOMContentLoaded', () => {
    actualizarSuma();
    simularCostoBovino();
});
</script>
</body>
</html>