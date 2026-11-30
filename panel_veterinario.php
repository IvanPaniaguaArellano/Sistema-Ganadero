<?php
session_start();
require_once 'config/conexion.php';

date_default_timezone_set('America/Mexico_City');

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

$rolActual = $_SESSION['rol'] ?? '';
$idRolActual = (int)($_SESSION['id_rol'] ?? 0);

if ($rolActual === '' && $idRolActual === 1) {
    $rolActual = 'Propietario';
} elseif ($rolActual === '' && $idRolActual === 3) {
    $rolActual = 'Veterinario';
}

if (!in_array($rolActual, ['Propietario', 'Veterinario'], true)) {
    http_response_code(403);
    exit('Acceso denegado. No tienes permisos para consultar este módulo.');
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function calcularDosisIvomecMl(float $pesoKg): float {
    if ($pesoKg <= 0) {
        return 0.0;
    }
    return round($pesoKg / 50.0, 3);
}

if (empty($_SESSION['csrf_veterinaria'])) {
    $_SESSION['csrf_veterinaria'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

/*
=========================================================
FUNCION: TRASLADAR BOVINO ENTRE CORRALES
=========================================================
*/
function trasladarBovino(
    PDO $conexion,
    string $arete,
    int $idDestino,
    float $precioCompra,
    string $sexo,
    ?int $idOrigen
): void {

    $consultaDestino = $conexion->prepare("
        SELECT *
        FROM Corrales
        WHERE ID_Corral = ?
          AND Estado = 'Activo'
        FOR UPDATE
    ");
    $consultaDestino->execute([$idDestino]);
    $destino = $consultaDestino->fetch(PDO::FETCH_ASSOC);

    if (!$destino) {
        throw new Exception('El corral de destino no está disponible.');
    }

    $consultaOcupacion = $conexion->prepare("
        SELECT COUNT(*)
        FROM Asignacion_Corral
        WHERE ID_Corral = ?
          AND Fecha_Salida IS NULL
    ");
    $consultaOcupacion->execute([$idDestino]);
    $ocupacion = (int)$consultaOcupacion->fetchColumn();

    $consultaActual = $conexion->prepare("
        SELECT ID_Corral
        FROM Asignacion_Corral
        WHERE Num_Arete = ?
          AND Fecha_Salida IS NULL
        LIMIT 1
        FOR UPDATE
    ");
    $consultaActual->execute([$arete]);
    $idActual = $consultaActual->fetchColumn();

    if ($idActual !== false && (int)$idActual === $idDestino) {
        return;
    }

    if ($ocupacion >= (int)$destino['Capacidad']) {
        throw new Exception('El corral seleccionado ya alcanzó su capacidad.');
    }

    if (
        $destino['Genero_Actual'] !== null &&
        $destino['Genero_Actual'] !== $sexo
    ) {
        throw new Exception('El corral no admite animales de este sexo.');
    }

    if ($destino['Genero_Actual'] !== null) {
        $precioCorral = (float)$destino['Precio_Ocupacion'];

        if (abs($precioCorral - $precioCompra) > 5.00) {
            throw new Exception(
                'El precio por kilogramo del corral no es compatible. ' .
                'La diferencia máxima permitida es $5.00.'
            );
        }
    }

    // Cerrar asignación anterior.
    if ($idActual !== false) {
        $cerrar = $conexion->prepare("
            UPDATE Asignacion_Corral
            SET Fecha_Salida = NOW()
            WHERE Num_Arete = ?
              AND Fecha_Salida IS NULL
        ");
        $cerrar->execute([$arete]);

        // Limpiar información del corral anterior si quedó vacío.
        $verificarAnterior = $conexion->prepare("
            SELECT COUNT(*)
            FROM Asignacion_Corral
            WHERE ID_Corral = ?
              AND Fecha_Salida IS NULL
        ");
        $verificarAnterior->execute([(int)$idActual]);

        if ((int)$verificarAnterior->fetchColumn() === 0) {
            $limpiar = $conexion->prepare("
                UPDATE Corrales
                SET Genero_Actual = NULL,
                    Precio_Ocupacion = NULL
                WHERE ID_Corral = ?
            ");
            $limpiar->execute([(int)$idActual]);
        }
    }

    // Configurar género y precio del nuevo corral si está vacío.
    if ($ocupacion === 0) {
        $actualizarCorral = $conexion->prepare("
            UPDATE Corrales
            SET Genero_Actual = ?,
                Precio_Ocupacion = ?
            WHERE ID_Corral = ?
        ");
        $actualizarCorral->execute([
            $sexo,
            $precioCompra,
            $idDestino
        ]);
    }

    // Crear nueva asignación.
    $insertar = $conexion->prepare("
        INSERT INTO Asignacion_Corral (
            Num_Arete,
            ID_Corral,
            Observaciones
        ) VALUES (?, ?, 'Movimiento veterinario')
    ");
    $insertar->execute([$arete, $idDestino]);
}

/*
=========================================================
PROCESAR FORMULARIOS
=========================================================
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($rolActual !== 'Veterinario') {
        http_response_code(403);
        exit('Acceso denegado. Estas operaciones son exclusivas del veterinario.');
    }

    try {

        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_veterinaria'], $_POST['csrf'])
        ) {
            throw new Exception('La sesión expiró. Actualiza la página.');
        }

        $accion = $_POST['accion'] ?? '';

        $conexion->beginTransaction();

        /*
        -------------------------------------------------
        ACCION 1: ATENDER REPORTE
        -------------------------------------------------
        */
        if ($accion === 'atender') {

            $idReporte = (int)($_POST['id_reporte'] ?? 0);
            $diagnostico = trim($_POST['diagnostico'] ?? '');
            $indicaciones = trim($_POST['indicaciones'] ?? '');
            $observaciones = trim($_POST['observaciones'] ?? '');

            $idDestino = !empty($_POST['id_corral_destino'])
                ? (int)$_POST['id_corral_destino']
                : null;

            $idMedicamento = !empty($_POST['id_medicamento'])
                ? (int)$_POST['id_medicamento']
                : null;

            $cantidad = !empty($_POST['cantidad_aplicada'])
                ? (float)$_POST['cantidad_aplicada']
                : 0;

            if ($idReporte <= 0 || $diagnostico === '') {
                throw new Exception('Selecciona un reporte y escribe el diagnóstico.');
            }

            $consultaReporte = $conexion->prepare("
                SELECT
                    r.ID_Reporte,
                    r.Num_Arete,
                    r.Estado,
                    b.Sexo,
                    b.Peso,
                    g.Precio_Kg
                FROM Reportes_Veterinarios r
                INNER JOIN Compra_Bobinos b
                    ON b.Num_Arete = r.Num_Arete
                INNER JOIN GuiaTransito g
                    ON g.No_Reemo = b.No_Reemo
                WHERE r.ID_Reporte = ?
                FOR UPDATE
            ");

            $consultaReporte->execute([$idReporte]);
            $reporte = $consultaReporte->fetch(PDO::FETCH_ASSOC);

            if (!$reporte || $reporte['Estado'] !== 'Pendiente') {
                throw new Exception('El reporte no existe o ya fue atendido.');
            }

            $arete = $reporte['Num_Arete'];
            $precioCompra = (float)$reporte['Precio_Kg'];
            $sexo = $reporte['Sexo'];

            // Obtener corral actual.
            $consultaOrigen = $conexion->prepare("
                SELECT ID_Corral
                FROM Asignacion_Corral
                WHERE Num_Arete = ?
                  AND Fecha_Salida IS NULL
                LIMIT 1
                FOR UPDATE
            ");
            $consultaOrigen->execute([$arete]);

            $idOrigenValor = $consultaOrigen->fetchColumn();
            $idOrigen = $idOrigenValor !== false
                ? (int)$idOrigenValor
                : null;

            // Registrar revisión.
            $insertarRevision = $conexion->prepare("
                INSERT INTO Revisiones_Veterinarias (
                    Num_Arete,
                    ID_Reporte,
                    ID_Usuario,
                    ID_Corral_Origen,
                    ID_Corral_Destino,
                    Diagnostico,
                    Indicaciones,
                    Estado,
                    Observaciones
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 'En atención', ?)
            ");

            $insertarRevision->execute([
                $arete,
                $idReporte,
                $_SESSION['id_usuario'],
                $idOrigen,
                $idDestino,
                $diagnostico,
                $indicaciones ?: null,
                $observaciones ?: null
            ]);

            $idRevision = (int)$conexion->lastInsertId();

            // Actualizar reporte.
            $actualizarReporte = $conexion->prepare("
                UPDATE Reportes_Veterinarios
                SET Estado = 'Atendido',
                    Diagnostico = ?
                WHERE ID_Reporte = ?
            ");
            $actualizarReporte->execute([$diagnostico, $idReporte]);

            // Trasladar si el veterinario eligió un corral.
            if ($idDestino !== null) {
                trasladarBovino(
                    $conexion,
                    $arete,
                    $idDestino,
                    $precioCompra,
                    $sexo,
                    $idOrigen
                );
            }

            // Aplicar medicamento usando siempre el lote más viejo (PEPS/FIFO).
            if ($idMedicamento !== null) {

                if ($cantidad <= 0) {
                    throw new Exception('Indica una cantidad válida para el medicamento.');
                }

                $consultaMedicamento = $conexion->prepare("
                    SELECT ID_Medicamento, Nombre, Unidad_Medida
                    FROM Medicamentos
                    WHERE ID_Medicamento = ?
                      AND Estado = 'Activo'
                ");
                $consultaMedicamento->execute([$idMedicamento]);

                $medicamento = $consultaMedicamento->fetch(PDO::FETCH_ASSOC);

                if (!$medicamento) {
                    throw new Exception('El medicamento seleccionado no está activo.');
                }

                // Consultar y bloquear lotes disponibles ordenados del más viejo al más nuevo.
                $consultaLotes = $conexion->prepare("
                    SELECT
                        ID_Lote,
                        Codigo_Lote,
                        Fecha_Compra,
                        Fecha_Caducidad,
                        Existencia_Actual,
                        Costo_Unitario
                    FROM Lotes_Medicamentos
                    WHERE ID_Medicamento = ?
                      AND Existencia_Actual > 0
                      AND Estado = 'Disponible'
                      AND (
                          Fecha_Caducidad IS NULL
                          OR Fecha_Caducidad >= CURDATE()
                      )
                    ORDER BY
                        Fecha_Compra ASC,
                        (Fecha_Caducidad IS NULL) ASC,
                        Fecha_Caducidad ASC,
                        ID_Lote ASC
                    FOR UPDATE
                ");

                $consultaLotes->execute([$idMedicamento]);
                $lotes = $consultaLotes->fetchAll(PDO::FETCH_ASSOC);

                $existencia = 0;

                foreach ($lotes as $lote) {
                    $existencia += (float)$lote['Existencia_Actual'];
                }

                if ($existencia + 0.000001 < $cantidad) {
                    throw new Exception(
                        'Inventario insuficiente. Disponible: ' .
                        number_format($existencia, 3)
                    );
                }

                // Descontar primero de los lotes más viejos.
                $pendiente = $cantidad;
                $detalles = [];
                $costoTotal = 0;

                foreach ($lotes as $lote) {

                    if ($pendiente <= 0.000001) {
                        break;
                    }

                    $disponible = (float)$lote['Existencia_Actual'];
                    $utilizado = min($pendiente, $disponible);
                    $costoUnitario = (float)$lote['Costo_Unitario'];

                    $detalles[] = [
                        'id_lote' => (int)$lote['ID_Lote'],
                        'codigo_lote' => $lote['Codigo_Lote'] ?? ('#' . $lote['ID_Lote']),
                        'existencia' => $disponible,
                        'cantidad' => $utilizado,
                        'costo' => $costoUnitario
                    ];

                    $costoTotal += $utilizado * $costoUnitario;
                    $pendiente -= $utilizado;
                }

                $costoPromedio = $costoTotal / $cantidad;

                $insertarAplicacion = $conexion->prepare("
                    INSERT INTO Aplicaciones_Medicamentos (
                        ID_Revision,
                        ID_Medicamento,
                        Num_Arete,
                        ID_Usuario,
                        Cantidad_Aplicada,
                        Costo_Unitario_Referencia,
                        Fecha_Aplicacion,
                        Observaciones
                    ) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
                ");

                $insertarAplicacion->execute([
                    $idRevision,
                    $idMedicamento,
                    $arete,
                    $_SESSION['id_usuario'],
                    $cantidad,
                    $costoPromedio,
                    $observaciones ?: 'Aplicación durante revisión veterinaria (lote más viejo)'
                ]);

                $idAplicacion = (int)$conexion->lastInsertId();

                $insertarDetalle = $conexion->prepare("
                    INSERT INTO Detalle_Aplicacion_Medicamento (
                        ID_Aplicacion,
                        ID_Lote,
                        Cantidad_Aplicada,
                        Costo_Unitario_Referencia
                    ) VALUES (?, ?, ?, ?)
                ");

                $actualizarLote = $conexion->prepare("
                    UPDATE Lotes_Medicamentos
                    SET Existencia_Actual = ?,
                        Estado = ?
                    WHERE ID_Lote = ?
                ");

                $insertarMovimiento = $conexion->prepare("
                    INSERT INTO Movimientos_Inventario (
                        ID_Medicamento,
                        ID_Lote,
                        ID_Aplicacion,
                        ID_Usuario,
                        Tipo_Movimiento,
                        Cantidad,
                        Costo_Unitario,
                        Descripcion
                    ) VALUES (?, ?, ?, ?, 'Salida', ?, ?, ?)
                ");

                foreach ($detalles as $detalle) {

                    $restante = max(
                        0,
                        $detalle['existencia'] - $detalle['cantidad']
                    );

                    $estadoLote = $restante <= 0.000001
                        ? 'Agotado'
                        : 'Disponible';

                    $insertarDetalle->execute([
                        $idAplicacion,
                        $detalle['id_lote'],
                        $detalle['cantidad'],
                        $detalle['costo']
                    ]);

                    $actualizarLote->execute([
                        $restante,
                        $estadoLote,
                        $detalle['id_lote']
                    ]);

                    $insertarMovimiento->execute([
                        $idMedicamento,
                        $detalle['id_lote'],
                        $idAplicacion,
                        $_SESSION['id_usuario'],
                        $detalle['cantidad'],
                        $detalle['costo'],
                        'Aplicación veterinaria (PEPS lote ' . $detalle['codigo_lote'] . ') al bovino ' . $arete
                    ]);
                }

                // Bloquear venta mientras tenga medicamento activo.
                $bloquear = $conexion->prepare("
                    UPDATE Compra_Bobinos
                    SET Bloqueado_Veterinaria = 1
                    WHERE Num_Arete = ?
                ");
                $bloquear->execute([$arete]);
            }

            $mensaje = 'Revisión veterinaria registrada correctamente.';
            if ($idMedicamento !== null) {
                $mensaje .= ' Medicamento aplicado tomando el lote más viejo e inventario actualizado.';
            }

            $tipoMensaje = 'exito';
        }

        /*
        -------------------------------------------------
        ACCION 2: LIBERAR ANIMAL
        -------------------------------------------------
        */
        elseif ($accion === 'liberar') {

            $idRevision = (int)($_POST['id_revision'] ?? 0);
            $idDestino = (int)($_POST['id_corral_destino'] ?? 0);

            if ($idRevision <= 0 || $idDestino <= 0) {
                throw new Exception('Selecciona la revisión y el corral de destino.');
            }

            $consultaRevision = $conexion->prepare("
                SELECT
                    r.*,
                    b.Sexo,
                    g.Precio_Kg
                FROM Revisiones_Veterinarias r
                INNER JOIN Compra_Bobinos b
                    ON b.Num_Arete = r.Num_Arete
                INNER JOIN GuiaTransito g
                    ON g.No_Reemo = b.No_Reemo
                WHERE r.ID_Revision = ?
                  AND r.Estado <> 'Liberado'
                FOR UPDATE
            ");

            $consultaRevision->execute([$idRevision]);
            $revision = $consultaRevision->fetch(PDO::FETCH_ASSOC);

            if (!$revision) {
                throw new Exception('La revisión ya fue liberada o no existe.');
            }

            trasladarBovino(
                $conexion,
                $revision['Num_Arete'],
                $idDestino,
                (float)$revision['Precio_Kg'],
                $revision['Sexo'],
                $revision['ID_Corral_Origen'] !== null
                    ? (int)$revision['ID_Corral_Origen']
                    : null
            );

            $actualizarRevision = $conexion->prepare("
                UPDATE Revisiones_Veterinarias
                SET Estado = 'Liberado',
                    ID_Corral_Destino = ?,
                    Fecha_Liberacion = NOW()
                WHERE ID_Revision = ?
            ");

            $actualizarRevision->execute([
                $idDestino,
                $idRevision
            ]);

            $otrasRevisiones = $conexion->prepare("
                SELECT COUNT(*)
                FROM Revisiones_Veterinarias
                WHERE Num_Arete = ?
                  AND Estado <> 'Liberado'
                  AND ID_Revision <> ?
            ");

            $otrasRevisiones->execute([
                $revision['Num_Arete'],
                $idRevision
            ]);

            if ((int)$otrasRevisiones->fetchColumn() === 0) {
                $desbloquear = $conexion->prepare("
                    UPDATE Compra_Bobinos
                    SET Bloqueado_Veterinaria = 0
                    WHERE Num_Arete = ?
                ");
                $desbloquear->execute([$revision['Num_Arete']]);
            }

            $mensaje = 'Animal liberado y movimiento de corral registrado.';
            $tipoMensaje = 'exito';
        }

        else {
            throw new Exception('Acción no reconocida.');
        }

        $conexion->commit();
        $_SESSION['csrf_veterinaria'] = bin2hex(random_bytes(32));

    } catch (Exception $error) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $mensaje = $error->getMessage();
        $tipoMensaje = 'error';
    }
}

/*
=========================================================
CONSULTAS PARA MOSTRAR INFORMACION
=========================================================
*/

// Reportes pendientes con peso y dosis calculada de Ivomec.
$reportes = $conexion->query("
    SELECT
        r.ID_Reporte,
        r.Num_Arete,
        r.Sintomas,
        r.Diagnostico,
        r.Fecha_Reporte,
        b.Peso,
        u.nombre_completo AS Usuario
    FROM Reportes_Veterinarios r
    INNER JOIN Compra_Bobinos b
        ON b.Num_Arete = r.Num_Arete
    INNER JOIN usuarios u
        ON u.id_usuario = r.ID_Usuario
    WHERE r.Estado = 'Pendiente'
    ORDER BY r.Fecha_Reporte ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($reportes as &$repItem) {
    $pesoVal = (float)($repItem['Peso'] ?? 0);
    $repItem['Dosis_Ivomec_Ml'] = calcularDosisIvomecMl($pesoVal);
}
unset($repItem);

// Corrales activos.
$corrales = $conexion->query("
    SELECT
        c.ID_Corral,
        c.Nombre,
        c.Capacidad,
        c.Genero_Actual,
        c.Precio_Ocupacion,
        c.Tipo,
        (
            SELECT COUNT(*)
            FROM Asignacion_Corral a
            WHERE a.ID_Corral = c.ID_Corral
              AND a.Fecha_Salida IS NULL
        ) AS Ocupacion
    FROM Corrales c
    WHERE c.Estado = 'Activo'
    ORDER BY c.Nombre
")->fetchAll(PDO::FETCH_ASSOC);

// Medicamentos activos junto con su lote más viejo disponible.
$medicamentos = $conexion->query("
    SELECT
        m.ID_Medicamento,
        m.Nombre,
        m.Unidad_Medida,
        COALESCE((
            SELECT SUM(l.Existencia_Actual)
            FROM Lotes_Medicamentos l
            WHERE l.ID_Medicamento = m.ID_Medicamento
              AND l.Estado = 'Disponible'
              AND (
                  l.Fecha_Caducidad IS NULL
                  OR l.Fecha_Caducidad >= CURDATE()
              )
        ), 0) AS Existencia,
        (
            SELECT COALESCE(l2.Codigo_Lote, CONCAT('#', l2.ID_Lote))
            FROM Lotes_Medicamentos l2
            WHERE l2.ID_Medicamento = m.ID_Medicamento
              AND l2.Existencia_Actual > 0
              AND l2.Estado = 'Disponible'
              AND (
                  l2.Fecha_Caducidad IS NULL
                  OR l2.Fecha_Caducidad >= CURDATE()
              )
            ORDER BY
                l2.Fecha_Compra ASC,
                (l2.Fecha_Caducidad IS NULL) ASC,
                l2.Fecha_Caducidad ASC,
                l2.ID_Lote ASC
            LIMIT 1
        ) AS Lote_Mas_Viejo
    FROM Medicamentos m
    WHERE m.Estado = 'Activo'
    ORDER BY m.Nombre
")->fetchAll(PDO::FETCH_ASSOC);

// Revisiones pendientes de liberación.
$revisiones = $conexion->query("
    SELECT
        r.ID_Revision,
        r.Num_Arete,
        r.Diagnostico,
        r.Fecha_Revision,
        r.Indicaciones,
        r.Estado,
        r.ID_Corral_Origen,
        c.Nombre AS Corral_Origen,
        b.Sexo,
        g.Precio_Kg
    FROM Revisiones_Veterinarias r
    INNER JOIN Compra_Bobinos b
        ON b.Num_Arete = r.Num_Arete
    INNER JOIN GuiaTransito g
        ON g.No_Reemo = b.No_Reemo
    LEFT JOIN Corrales c
        ON c.ID_Corral = r.ID_Corral_Origen
    WHERE r.Estado <> 'Liberado'
    ORDER BY r.Fecha_Revision ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Historial de atenciones.
$historial = $conexion->query("
    SELECT
        r.ID_Revision,
        r.Num_Arete,
        r.Fecha_Revision,
        r.Diagnostico,
        r.Estado,
        r.Fecha_Liberacion,
        u.nombre_completo AS Veterinario,
        (
            SELECT GROUP_CONCAT(
                CONCAT(m.Nombre, ' (', a.Cantidad_Aplicada, ' ', m.Unidad_Medida, ')')
                SEPARATOR ', '
            )
            FROM Aplicaciones_Medicamentos a
            INNER JOIN Medicamentos m
                ON m.ID_Medicamento = a.ID_Medicamento
            WHERE a.ID_Revision = r.ID_Revision
        ) AS Medicamentos
    FROM Revisiones_Veterinarias r
    INNER JOIN usuarios u
        ON u.id_usuario = r.ID_Usuario
    ORDER BY r.Fecha_Revision DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel veterinario</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include 'includes/header.php'; ?>

<main class="contenedor">

    <h1>Panel veterinario</h1>
    <p>Revisión, atención, medicamentos (lote más viejo primero), dosis de Ivomec y control de corrales.</p>

    <?php if ($mensaje): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="veterinaria-historial">

        <h2>Reportes pendientes de atención</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Reporte</th>
                        <th>Arete</th>
                        <th>Peso (kg)</th>
                        <th>Ivomec (1 mL/50 kg)</th>
                        <th>Descripción</th>
                        <th>Fecha</th>
                        <th>Reportó</th>
                    </tr>
                </thead>
                <tbody>

                    <?php if ($reportes): ?>
                        <?php foreach ($reportes as $reporte): ?>
                            <tr>
                                <td>#<?= e($reporte['ID_Reporte']) ?></td>
                                <td><?= e($reporte['Num_Arete']) ?></td>
                                <td><?= number_format((float)($reporte['Peso'] ?? 0), 2) ?> kg</td>
                                <td><strong><?= number_format((float)($reporte['Dosis_Ivomec_Ml'] ?? 0), 2) ?> mL</strong> (SC)</td>
                                <td><?= e($reporte['Sintomas']) ?></td>
                                <td><?= e($reporte['Fecha_Reporte']) ?></td>
                                <td><?= e($reporte['Usuario']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7">No hay reportes pendientes.</td>
                        </tr>
                    <?php endif; ?>

                </tbody>
            </table>
        </div>

    </section>

    <?php if ($rolActual === 'Veterinario'): ?>
    <section class="formulario-admin">

        <h2>Registrar revisión y atención</h2>

        <form method="POST">

            <input type="hidden" name="csrf"
                   value="<?= e($_SESSION['csrf_veterinaria']) ?>">

            <input type="hidden" name="accion" value="atender">

            <div class="veterinaria-formulario">

                <div class="veterinaria-campo-completo">
                    <label>Reporte pendiente *</label>

                    <select name="id_reporte" id="id_reporte" required>
                        <option value="">Seleccionar reporte</option>

                        <?php foreach ($reportes as $reporte): ?>
                            <option
                                value="<?= e($reporte['ID_Reporte']) ?>"
                                data-peso="<?= e($reporte['Peso'] ?? 0) ?>"
                                data-ivomec="<?= e($reporte['Dosis_Ivomec_Ml'] ?? 0) ?>"
                            >
                                #<?= e($reporte['ID_Reporte']) ?>
- Arete <?= e($reporte['Num_Arete']) ?>
(<?= number_format((float)($reporte['Peso'] ?? 0), 2) ?> kg · Ivomec: <?= number_format((float)($reporte['Dosis_Ivomec_Ml'] ?? 0), 2) ?> mL)
- <?= e($reporte['Sintomas']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small id="info_dosis_ivomec" style="display:block; margin-top:4px; color:#1d4ed8; font-weight:bold;"></small>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Diagnóstico veterinario *</label>
                    <textarea
                        name="diagnostico"
                        rows="3"
                        required
                        placeholder="Diagnóstico después de revisar al animal"
                    ></textarea>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Indicaciones</label>
                    <textarea
                        name="indicaciones"
                        rows="2"
                        placeholder="Cuidados y seguimiento necesarios"
                    ></textarea>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Observaciones</label>
                    <textarea
                        name="observaciones"
                        rows="2"
                    ></textarea>
                </div>

                <div class="veterinaria-campo-completo">
                    <h3>Medicamento aplicado (opcional — siempre toma el lote más viejo)</h3>
                    <small>
                        Si no se aplicó medicamento, deja estos campos vacíos.
                    </small>
                </div>

                <div>
                    <label>Medicamento</label>
                    <select name="id_medicamento" id="id_medicamento">
                        <option value="">Sin medicamento</option>

                        <?php foreach ($medicamentos as $medicamento): ?>
                            <option
                                value="<?= e($medicamento['ID_Medicamento']) ?>"
                                data-nombre="<?= e($medicamento['Nombre']) ?>"
                                data-unidad="<?= e($medicamento['Unidad_Medida']) ?>"
                                data-existencia="<?= e($medicamento['Existencia']) ?>"
                                data-lote="<?= e($medicamento['Lote_Mas_Viejo'] ?? 'N/A') ?>"
                            >
                                <?= e($medicamento['Nombre']) ?>
- Existencia:
                                <?= e($medicamento['Existencia']) ?>
                                <?= e($medicamento['Unidad_Medida']) ?>
                                <?php if (!empty($medicamento['Lote_Mas_Viejo'])): ?>
(Lote más viejo: <?= e($medicamento['Lote_Mas_Viejo']) ?>)
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Cantidad aplicada</label>
                    <input
                        type="number"
                        name="cantidad_aplicada"
                        id="cantidad_aplicada"
                        min="0.001"
                        step="0.001"
                    >
                    <small id="unidad_medicamento"></small>
                </div>

                <div class="veterinaria-campo-completo">
                    <h3>Traslado de corral (opcional)</h3>
                    <small>
                        Selecciona un corral únicamente si el animal necesita
                        ser trasladado durante la atención.
                    </small>
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Corral de destino</label>

                    <select name="id_corral_destino">
                        <option value="">Conservar corral actual</option>

                        <?php foreach ($corrales as $corral): ?>
                            <?php if ((int)$corral['Ocupacion'] < (int)$corral['Capacidad']): ?>
                                <option value="<?= e($corral['ID_Corral']) ?>">
                                    <?= e($corral['Nombre']) ?>
- <?= e($corral['Tipo']) ?>
- Ocupación:
                                    <?= e($corral['Ocupacion']) ?>/<?= e($corral['Capacidad']) ?>
                                    <?php if ($corral['Precio_Ocupacion'] !== null): ?>
- $<?= number_format((float)$corral['Precio_Ocupacion'], 2) ?>/kg
                                    <?php else: ?>
- Sin precio asignado
                                    <?php endif; ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>

            <button type="submit" class="boton">
                Guardar revisión y atención
            </button>

        </form>

    </section>
    <?php endif; ?>

    <section class="veterinaria-historial">

        <h2>Animales pendientes de liberación</h2>

        <?php if ($revisiones): ?>

            <?php foreach ($revisiones as $revision): ?>

                <div class="formulario-admin">

                    <h3>
                        Arete: <?= e($revision['Num_Arete']) ?>
                    </h3>

                    <p>
                        <strong>Diagnóstico:</strong>
                        <?= e($revision['Diagnostico']) ?>
                    </p>

                    <p>
                        <strong>Fecha:</strong>
                        <?= e($revision['Fecha_Revision']) ?>
                    </p>

                    <p>
                        <strong>Corral original:</strong>
                        <?= e($revision['Corral_Origen'] ?? 'Sin asignación') ?>
                    </p>

                    <p>
                        <strong>Estado:</strong>
                        <?= e($revision['Estado']) ?>
                    </p>

                    <?php if ($rolActual === 'Veterinario'): ?>
                    <form method="POST">

                        <input type="hidden" name="csrf"
                               value="<?= e($_SESSION['csrf_veterinaria']) ?>">

                        <input type="hidden" name="accion" value="liberar">

                        <input type="hidden" name="id_revision"
                               value="<?= e($revision['ID_Revision']) ?>">

                        <label>Corral al que se autoriza el regreso *</label>

                        <select name="id_corral_destino" required>

                            <option value="">Seleccionar corral</option>

                            <?php foreach ($corrales as $corral): ?>

                                <?php
                                $disponible = (int)$corral['Ocupacion']
                                    < (int)$corral['Capacidad'];

                                $mismoGenero = $corral['Genero_Actual'] === null
                                    || $corral['Genero_Actual'] === $revision['Sexo'];

                                $mismoPrecio = $corral['Precio_Ocupacion'] === null
                                    || abs(
                                        (float)$corral['Precio_Ocupacion'] -
                                        (float)$revision['Precio_Kg']
                                    ) <= 5.00;

                                $esCorralActual = $revision['ID_Corral_Origen'] !== null
                                    && (int)$revision['ID_Corral_Origen'] === (int)$corral['ID_Corral'];

                                $permitido = $disponible && $mismoGenero && $mismoPrecio;
                                ?>

                                <?php if ($permitido || $esCorralActual): ?>
                                    <option value="<?= e($corral['ID_Corral']) ?>">
                                        <?= e($corral['Nombre']) ?>
- $<?= number_format((float)$revision['Precio_Kg'], 2) ?>/kg compra
                                        <?php if ($corral['Precio_Ocupacion'] !== null): ?>
- $<?= number_format((float)$corral['Precio_Ocupacion'], 2) ?>/kg corral
                                        <?php else: ?>
- Corral vacío
                                        <?php endif; ?>
                                    </option>
                                <?php endif; ?>

                            <?php endforeach; ?>

                        </select>

                        <button type="submit" class="boton">
                            Autorizar liberación
                        </button>

                    </form>
                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <p>No hay animales pendientes de liberación.</p>

        <?php endif; ?>

    </section>

    <section class="veterinaria-historial">

        <h2>Historial de revisiones veterinarias</h2>

        <div class="tabla-contenedor">

            <table class="tabla">

                <thead>
                    <tr>
                        <th>Revisión</th>
                        <th>Arete</th>
                        <th>Fecha</th>
                        <th>Diagnóstico</th>
                        <th>Medicamentos aplicados</th>
                        <th>Veterinario</th>
                        <th>Estado</th>
                        <th>Liberación</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($historial): ?>

                        <?php foreach ($historial as $registro): ?>

                            <tr>
                                <td>#<?= e($registro['ID_Revision']) ?></td>
                                <td><?= e($registro['Num_Arete']) ?></td>
                                <td><?= e($registro['Fecha_Revision']) ?></td>
                                <td><?= e($registro['Diagnostico']) ?></td>
                                <td><?= e($registro['Medicamentos'] ?? 'Ninguno') ?></td>
                                <td><?= e($registro['Veterinario']) ?></td>
                                <td><?= e($registro['Estado']) ?></td>
                                <td><?= e($registro['Fecha_Liberacion'] ?? '-') ?></td>
                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8">No hay revisiones registradas.</td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<script>
const selReporte = document.getElementById('id_reporte');
const selMedicamento = document.getElementById('id_medicamento');
const inpCantidad = document.getElementById('cantidad_aplicada');
const infoDosis = document.getElementById('info_dosis_ivomec');
const infoUnidad = document.getElementById('unidad_medicamento');

function actualizarDosisYMedicamento() {
    const optRep = selReporte ? selReporte.options[selReporte.selectedIndex] : null;
    const peso = parseFloat(optRep?.dataset?.peso || '0') || 0;
    const ivomecMl = parseFloat(optRep?.dataset?.ivomec || '0') || 0;

    if (infoDosis) {
        if (optRep && optRep.value !== '') {
            infoDosis.textContent = 'Peso del bovino: ' + peso.toFixed(2) + ' kg | Dosis calculada Ivomec (1 mL/50 kg, SC): ' + ivomecMl.toFixed(2) + ' mL';
        } else {
            infoDosis.textContent = '';
        }
    }

    const optMed = selMedicamento ? selMedicamento.options[selMedicamento.selectedIndex] : null;
    const unidad = optMed?.dataset?.unidad || '';
    const existencia = optMed?.dataset?.existencia || '';
    const loteViejo = optMed?.dataset?.lote || '';
    const nombreMed = (optMed?.dataset?.nombre || '').toLowerCase();

    if (infoUnidad) {
        if (optMed && optMed.value !== '') {
            infoUnidad.textContent = 'Unidad: ' + unidad + ' | Disponible: ' + existencia + ' | Lote más viejo: ' + loteViejo;
        } else {
            infoUnidad.textContent = '';
        }
    }

    if (inpCantidad) {
        inpCantidad.required = Boolean(optMed && optMed.value !== '');
        if (optMed && optMed.value !== '' && nombreMed.includes('ivomec') && ivomecMl > 0) {
            inpCantidad.value = ivomecMl.toFixed(3);
        }
    }
}

if (selReporte) {
    selReporte.addEventListener('change', actualizarDosisYMedicamento);
}
if (selMedicamento) {
    selMedicamento.addEventListener('change', actualizarDosisYMedicamento);
}
</script>

</body>
</html>