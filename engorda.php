<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

date_default_timezone_set('America/Mexico_City');

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

$idRol = (int)($_SESSION['id_rol'] ?? 0);
$rolNombre = trim((string)($_SESSION['rol'] ?? ''));
$rolesPermitidos = ['Propietario', 'Administrador', 'Veterinario', 'Empleado'];

if (!in_array($idRol, [1, 2, 3, 4], true) && !in_array($rolNombre, $rolesPermitidos, true)) {
    http_response_code(403);
    exit('No tienes permiso para acceder al módulo de engorda.');
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_engorda'])) {
    $_SESSION['csrf_engorda'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

function moverBovinoACorralEngorda(
    PDO $conexion,
    string $arete,
    int $idDestino,
    float $precioCompra,
    string $sexo
): void {
    $stmtDest = $conexion->prepare("
        SELECT *
        FROM Corrales
        WHERE ID_Corral = ?
          AND Estado = 'Activo'
        FOR UPDATE
    ");
    $stmtDest->execute([$idDestino]);
    $destino = $stmtDest->fetch(PDO::FETCH_ASSOC);

    if (!$destino) {
        throw new Exception("El corral de destino no existe o no está activo.");
    }

    $stmtOcup = $conexion->prepare("
        SELECT COUNT(*)
        FROM Asignacion_Corral
        WHERE ID_Corral = ?
          AND Fecha_Salida IS NULL
    ");
    $stmtOcup->execute([$idDestino]);
    $ocupacion = (int)$stmtOcup->fetchColumn();

    $stmtAct = $conexion->prepare("
        SELECT ID_Corral
        FROM Asignacion_Corral
        WHERE Num_Arete = ?
          AND Fecha_Salida IS NULL
        LIMIT 1
        FOR UPDATE
    ");
    $stmtAct->execute([$arete]);
    $idActual = $stmtAct->fetchColumn();

    if ($idActual !== false && (int)$idActual === $idDestino) {
        return;
    }

    if ($ocupacion >= (int)$destino['Capacidad']) {
        throw new Exception("El corral '{$destino['Nombre']}' ya alcanzó su capacidad máxima.");
    }

    if ($destino['Genero_Actual'] !== null && $destino['Genero_Actual'] !== $sexo) {
        throw new Exception("El corral '{$destino['Nombre']}' no admite animales de sexo '{$sexo}'.");
    }

    if ($destino['Genero_Actual'] !== null && $destino['Precio_Ocupacion'] !== null) {
        if (abs((float)$destino['Precio_Ocupacion'] - $precioCompra) > 5.00) {
            throw new Exception("El precio/kg del corral '{$destino['Nombre']}' difiere en más de $5.00 respecto al bovino {$arete}.");
        }
    }

    if ($idActual !== false) {
        $stmtCerrar = $conexion->prepare("
            UPDATE Asignacion_Corral
            SET Fecha_Salida = NOW()
            WHERE Num_Arete = ?
              AND Fecha_Salida IS NULL
        ");
        $stmtCerrar->execute([$arete]);

        $stmtRest = $conexion->prepare("
            SELECT COUNT(*)
            FROM Asignacion_Corral
            WHERE ID_Corral = ?
              AND Fecha_Salida IS NULL
        ");
        $stmtRest->execute([(int)$idActual]);

        if ((int)$stmtRest->fetchColumn() === 0) {
            $stmtLimpiar = $conexion->prepare("
                UPDATE Corrales
                SET Genero_Actual = NULL,
                    Precio_Ocupacion = NULL
                WHERE ID_Corral = ?
            ");
            $stmtLimpiar->execute([(int)$idActual]);
        }
    }

    if ($ocupacion === 0) {
        $stmtSetCorral = $conexion->prepare("
            UPDATE Corrales
            SET Genero_Actual = ?,
                Precio_Ocupacion = ?
            WHERE ID_Corral = ?
        ");
        $stmtSetCorral->execute([$sexo, $precioCompra, $idDestino]);
    }

    $stmtIns = $conexion->prepare("
        INSERT INTO Asignacion_Corral (
            Num_Arete,
            ID_Corral,
            Observaciones
        ) VALUES (?, ?, 'Traslado a corral de engorda')
    ");
    $stmtIns->execute([$arete, $idDestino]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_engorda'], $_POST['csrf'])) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $accion = $_POST['accion'] ?? 'asignar_engorda';
        $aretes = $_POST['aretes'] ?? [];

        if (!is_array($aretes) || empty($aretes)) {
            throw new Exception("Selecciona al menos un bovino.");
        }

        $idCorralDestino = !empty($_POST['id_corral_destino']) ? (int)$_POST['id_corral_destino'] : null;
        $fechaInicioEngorda = trim($_POST['fecha_inicio_engorda'] ?? date('Y-m-d'));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaInicioEngorda)) {
            $fechaInicioEngorda = date('Y-m-d');
        }

        $conexion->beginTransaction();
        $procesados = 0;

        foreach ($aretes as $areteRaw) {
            $arete = trim((string)$areteRaw);
            if ($arete === '') {
                continue;
            }

            $stmtBov = $conexion->prepare("
                SELECT b.Num_Arete, b.Sexo, b.Estado_Recepcion, b.Bloqueado_Veterinaria, g.Precio_Kg
                FROM Compra_Bobinos b
                LEFT JOIN GuiaTransito g ON g.No_Reemo = b.No_Reemo
                WHERE b.Num_Arete = ?
                FOR UPDATE
            ");
            $stmtBov->execute([$arete]);
            $bov = $stmtBov->fetch(PDO::FETCH_ASSOC);

            if (!$bov) {
                throw new Exception("No se encontró el arete {$arete}.");
            }

            if ($bov['Estado_Recepcion'] === 'Vendido') {
                throw new Exception("El arete {$arete} ya está vendido.");
            }

            if ((int)($bov['Bloqueado_Veterinaria'] ?? 0) === 1) {
                throw new Exception("El arete {$arete} está bloqueado por veterinaria.");
            }

            if ($accion === 'quitar_engorda') {
                $stmtUpd = $conexion->prepare("
                    UPDATE Compra_Bobinos
                    SET En_Engorda = 0,
                        Fecha_Inicio_Engorda = NULL
                    WHERE Num_Arete = ?
                ");
                $stmtUpd->execute([$arete]);
            } else {
                $stmtUpd = $conexion->prepare("
                    UPDATE Compra_Bobinos
                    SET En_Engorda = 1,
                        Fecha_Inicio_Engorda = COALESCE(Fecha_Inicio_Engorda, ?)
                    WHERE Num_Arete = ?
                ");
                $stmtUpd->execute([$fechaInicioEngorda, $arete]);

                if ($idCorralDestino !== null) {
                    moverBovinoACorralEngorda(
                        $conexion,
                        $arete,
                        $idCorralDestino,
                        (float)($bov['Precio_Kg'] ?? 0),
                        (string)($bov['Sexo'] ?? 'M')
                    );
                }
            }

            $procesados++;
        }

        if ($procesados === 0) {
            throw new Exception("No se actualizó ningún bovino.");
        }

        $conexion->commit();
        $_SESSION['csrf_engorda'] = bin2hex(random_bytes(32));
        $mensaje = ($accion === 'quitar_engorda')
            ? "Se retiró la etiqueta de engorda a {$procesados} bovino(s)."
            : "Se etiquetaron {$procesados} bovino(s) para engorda" . ($idCorralDestino !== null ? " y se trasladaron al corral seleccionado." : ".");
        $tipoMensaje = 'exito';
    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        $mensaje = $ex->getMessage();
        $tipoMensaje = 'error';
    }
}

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

$bovinos = $conexion->query("
    SELECT
        b.Num_Arete,
        b.Sexo,
        b.edad,
        b.Peso,
        b.Precio_Compra,
        b.Estado_Recepcion,
        b.Bloqueado_Veterinaria,
        b.En_Engorda,
        b.Fecha_Inicio_Engorda,
        ac.ID_Corral,
        c.Nombre AS Nombre_Corral
    FROM Compra_Bobinos b
    LEFT JOIN Asignacion_Corral ac
        ON ac.Num_Arete = b.Num_Arete AND ac.Fecha_Salida IS NULL
    LEFT JOIN Corrales c
        ON c.ID_Corral = ac.ID_Corral
    WHERE b.Estado_Recepcion = 'Recibido'
      AND b.Estado_Recepcion <> 'Vendido'
    ORDER BY b.En_Engorda DESC, b.Num_Arete ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conjunto para Engorda | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Conjunto de Bovinos para Engorda</h1>
    <p>
        Selecciona un conjunto de bovinos recibidos para asignarles la etiqueta de <strong>Engorda</strong> y moverlos a un corral distinto.
    </p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>"><?= e($mensaje) ?></div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>Asignar Etiqueta de Engorda y Mover a Corral</h2>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_engorda']) ?>">

            <div class="formulario-grid">
                <div>
                    <label>Corral de destino (opcional)</label>
                    <select name="id_corral_destino">
                        <option value="">-- Mantener corral actual --</option>
                        <?php foreach ($corrales as $cor): ?>
                            <?php $disp = max(0, (int)$cor['Capacidad'] - (int)$cor['Ocupacion']); ?>
                            <option value="<?= (int)$cor['ID_Corral'] ?>">
                                <?= e($cor['Nombre']) ?> (<?= e($cor['Tipo']) ?> · Libres: <?= $disp ?>/<?= (int)$cor['Capacidad'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Fecha de inicio de engorda</label>
                    <input type="date" name="fecha_inicio_engorda" value="<?= e(date('Y-m-d')) ?>">
                </div>
            </div>

            <div style="margin-bottom: 12px; display: flex; gap: 10px; flex-wrap: wrap;">
                <button type="submit" name="accion" value="asignar_engorda" class="boton">
                    Etiquetar para Engorda y Trasladar
                </button>
                <button type="submit" name="accion" value="quitar_engorda" class="boton" style="background: #6b7280;">
                    Quitar Etiqueta de Engorda
                </button>
                <a href="ventas.php" class="boton" style="background: #15803d;">Ir a Ventas</a>
            </div>

            <div class="tabla-contenedor">
                <table class="tabla">
                    <thead>
                        <tr>
                            <th>Sel.</th>
                            <th>Arete</th>
                            <th>Etiqueta</th>
                            <th>Inicio Engorda</th>
                            <th>Corral Actual</th>
                            <th>Sexo / Edad</th>
                            <th>Peso (kg)</th>
                            <th>Compra ($)</th>
                            <th>Bloqueo Vet.</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($bovinos)): ?>
                            <tr><td colspan="9">No hay bovinos recibidos disponibles.</td></tr>
                        <?php else: ?>
                            <?php foreach ($bovinos as $b): ?>
                                <?php $bloq = (int)($b['Bloqueado_Veterinaria'] ?? 0) === 1; ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" name="aretes[]" value="<?= e($b['Num_Arete']) ?>" <?= $bloq ? 'disabled' : '' ?>>
                                    </td>
                                    <td><strong><?= e($b['Num_Arete']) ?></strong></td>
                                    <td>
                                        <?php if ((int)($b['En_Engorda'] ?? 0) === 1): ?>
                                            <span class="estado estado-recibido">Engorda</span>
                                        <?php else: ?>
                                            <span class="estado estado-pendiente">Sin etiqueta</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($b['Fecha_Inicio_Engorda'] ?? '-') ?></td>
                                    <td><?= e($b['Nombre_Corral'] ?? 'Sin corral') ?></td>
                                    <td><?= e($b['Sexo'] ?? '-') ?> / <?= (int)($b['edad'] ?? 0) ?> m</td>
                                    <td><?= number_format((float)($b['Peso'] ?? 0), 2) ?></td>
                                    <td>$<?= number_format((float)($b['Precio_Compra'] ?? 0), 2) ?></td>
                                    <td><?= $bloq ? 'Bloqueado' : 'Libre' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </form>
    </section>
</main>
</body>
</html>