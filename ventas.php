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
$tienePermiso = in_array($idRol, [1, 2, 3, 4], true) || in_array($rolNombre, $rolesPermitidos, true);

if (!$tienePermiso) {
    http_response_code(403);
    exit("No tienes permiso para operar ventas.");
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_ventas'])) {
    $_SESSION['csrf_ventas'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';
$ultimoFolioGenerado = '';

$corrales = $conexion->query("
    SELECT ID_Corral, Nombre
    FROM Corrales
    WHERE Estado = 'Activo'
    ORDER BY ID_Corral
")->fetchAll(PDO::FETCH_ASSOC);

$compradoresUpp = [];
try {
    $stmtComp = $conexion->prepare("
        SELECT UPP, Nombre, RazonSocial, Domicilio, Localidad, Municipio, Estado
        FROM PROVEDORES
        WHERE UPP <> '000000000001'
        ORDER BY UPP ASC
    ");
    $stmtComp->execute();
    $compradoresUpp = $stmtComp->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $eComp) {
    error_log("No se pudo cargar compradores desde PROVEDORES: " . $eComp->getMessage());
}

function obtenerDietasConCosto(PDO $conexion): array {
    $resultado = [];
    try {
        $dietas = $conexion->query("
            SELECT ID_Dieta, Nombre_Dieta
            FROM Dietas
            WHERE Estado = 'Activa'
            ORDER BY ID_Dieta DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($dietas as $d) {
            $idDieta = (int)$d['ID_Dieta'];
            $nombreDieta = (string)($d['Nombre_Dieta'] ?? ('Dieta #' . $idDieta));

            $stmtIng = $conexion->prepare("
                SELECT
                    dd.Cantidad,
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
                WHERE dd.ID_Dieta = ?
            ");
            $stmtIng->execute([$idDieta]);

            $costoTon = 0.0;
            $kgTotales = 0.0;
            foreach ($stmtIng->fetchAll(PDO::FETCH_ASSOC) as $ing) {
                $cant = (float)$ing['Cantidad'];
                $unit = (float)$ing['Costo_Unitario'];
                $costoTon += ($cant * $unit);
                $kgTotales += $cant;
            }

            $divisor = $kgTotales > 0 ? $kgTotales : 1000.0;
            $costoPorKg = $costoTon / $divisor;

            $resultado[] = [
                'ID_Dieta'       => $idDieta,
                'Nombre'         => $nombreDieta,
                'Costo_Tonelada' => round($costoTon, 2),
                'Costo_Por_Kg'   => round($costoPorKg, 4),
            ];
        }
    } catch (Throwable $eDieta) {
        error_log("No se pudieron calcular costos de dietas en ventas.php: " . $eDieta->getMessage());
    }
    return $resultado;
}

function obtenerCostosMedicamentoPorArete(PDO $conexion): array {
    $costos = [];
    try {
        $stmt = $conexion->query("
            SELECT
                Num_Arete,
                COALESCE(SUM(Cantidad_Aplicada * Costo_Unitario_Referencia), 0) AS Costo_Med
            FROM Aplicaciones_Medicamentos
            GROUP BY Num_Arete
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $arete = (string)($fila['Num_Arete'] ?? '');
            if ($arete !== '') {
                $costos[$arete] = round((float)($fila['Costo_Med'] ?? 0), 2);
            }
        }
    } catch (Throwable $eMed) {
        error_log("No se pudo calcular Costo_Medicamento desde Aplicaciones_Medicamentos: " . $eMed->getMessage());
    }
    return $costos;
}

function obtenerDiasEnCorralPorArete(PDO $conexion): array {
    $diasPorArete = [];
    try {
        $stmt = $conexion->query("
            SELECT
                Num_Arete,
                COALESCE(
                    SUM(
                        GREATEST(
                            0,
                            DATEDIFF(COALESCE(DATE(Fecha_Salida), CURDATE()), DATE(Fecha_Entrada))
                        )
                    ),
                    0
                ) AS Dias_Corral
            FROM Asignacion_Corral
            GROUP BY Num_Arete
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $arete = (string)($fila['Num_Arete'] ?? '');
            if ($arete !== '') {
                $diasPorArete[$arete] = max(0, (int)($fila['Dias_Corral'] ?? 0));
            }
        }
    } catch (Throwable $eCorral) {
        error_log("No se pudieron calcular días en corral: " . $eCorral->getMessage());
    }
    return $diasPorArete;
}

$dietasConCosto = obtenerDietasConCosto($conexion);
$dietaPredeterminada = $dietasConCosto[0] ?? [
    'ID_Dieta'       => 0,
    'Nombre'         => 'Sin dieta registrada',
    'Costo_Tonelada' => 0.00,
    'Costo_Por_Kg'   => 0.0000,
];

function consultarBobinosDisponiblesVenta(PDO $conexion, float $costoPorKgAlimento): array {
    $stmt = $conexion->query("
        SELECT
            cb.*,
            ac.ID_Corral,
            c.Nombre AS Nombre_Corral,
            DATEDIFF(CURDATE(), DATE(cb.Fecha_Recepcion)) AS Dias_Transcurridos
        FROM Compra_Bobinos cb
        LEFT JOIN Asignacion_Corral ac
            ON ac.Num_Arete = cb.Num_Arete AND ac.Fecha_Salida IS NULL
        LEFT JOIN Corrales c
            ON c.ID_Corral = ac.ID_Corral
        WHERE COALESCE(cb.Bloqueado_Veterinaria, 0) = 0
          AND cb.Estado_Recepcion = 'Recibido'
          AND cb.Estado_Recepcion <> 'Vendido'
          AND DATEDIFF(CURDATE(), DATE(cb.Fecha_Recepcion)) >= 3
        ORDER BY cb.En_Engorda DESC, cb.Num_Arete ASC
    ");

    $costosMedPorArete = obtenerCostosMedicamentoPorArete($conexion);
    $diasEnCorralPorArete = obtenerDiasEnCorralPorArete($conexion);
    $evaluados = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $arete = (string)($b['Num_Arete'] ?? '');
        $diasRecepcion = max(0, (int)($b['Dias_Transcurridos'] ?? 0));
        $diasCorral = $diasEnCorralPorArete[$arete] ?? $diasRecepcion;

        $pesoKg = (float)($b['Peso'] ?? 0);
        $consumoDiarioKg = $pesoKg * 0.03;
        $costoAlimentoAuto = round(($consumoDiarioKg * $costoPorKgAlimento) * $diasCorral, 2);

        $b['Disponible_Venta'] = true;
        $b['Dias_Corral'] = $diasCorral;
        $b['Consumo_Diario_Kg'] = round($consumoDiarioKg, 2);
        $b['Costo_Alimento_Auto'] = $costoAlimentoAuto;
        $b['Costo_Medicamento_Auto'] = $costosMedPorArete[$arete] ?? 0.00;
        $evaluados[] = $b;
    }

    return $evaluados;
}

$bobinosEvaluados = consultarBobinosDisponiblesVenta($conexion, (float)$dietaPredeterminada['Costo_Por_Kg']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_ventas'], $_POST['csrf'])) {
            throw new Exception("Solicitud no válida. Actualiza la página.");
        }

        $aretesSeleccionados = $_POST['aretes'] ?? [];
        if (!is_array($aretesSeleccionados) || empty($aretesSeleccionados)) {
            throw new Exception("Selecciona al menos un número de arete para vender.");
        }

        $modalidadRaw = trim($_POST['modalidad_venta'] ?? 'Pie');
        $modalidadVenta = ($modalidadRaw === 'Canaleta') ? 'Canaleta' : 'Pie';
        // Regla logística: Canaleta va a Rastro; De pie va a Rancho.
        $destinoVenta = ($modalidadVenta === 'Canaleta') ? 'Rastro' : 'Rancho';

        $compradorUpp = trim($_POST['comprador_upp'] ?? '');
        $compradorNombre = trim($_POST['comprador_nombre'] ?? '');
        $compradorDomicilio = trim($_POST['comprador_domicilio'] ?? '');
        $guiaReemo = trim($_POST['guia_reemo'] ?? '');
        $margenPct = is_numeric($_POST['margen_pct'] ?? '') ? (float)$_POST['margen_pct'] : 15.0;

        if ($compradorUpp === '') {
            throw new Exception("Selecciona la UPP del comprador/destino.");
        }

        $stmtCompSel = $conexion->prepare("
            SELECT Nombre, RazonSocial, Domicilio, Localidad, Municipio, Estado
            FROM PROVEDORES
            WHERE UPP = ?
            LIMIT 1
        ");
        $stmtCompSel->execute([$compradorUpp]);
        $compBD = $stmtCompSel->fetch(PDO::FETCH_ASSOC);

        if ($compradorNombre === '' && $compBD) {
            $compradorNombre = trim((string)($compBD['Nombre'] ?? ''));
        }
        if ($compradorDomicilio === '' && $compBD) {
            $domPartes = array_filter([
                $compBD['Domicilio'] ?? '',
                $compBD['Localidad'] ?? '',
                $compBD['Municipio'] ?? '',
                $compBD['Estado'] ?? '',
            ], fn($v) => trim((string)$v) !== '');
            $compradorDomicilio = implode(', ', $domPartes);
        }

        if ($compradorNombre === '') {
            throw new Exception("No se encontró el nombre del comprador para la UPP seleccionada.");
        }

        $folioVenta = 'VTA-' . date('Ymd-His') . '-' . rand(10, 99);
        $idUsuario = (int)$_SESSION['id_usuario'];
        $costosMedPorArete = obtenerCostosMedicamentoPorArete($conexion);
        $diasEnCorralPorArete = obtenerDiasEnCorralPorArete($conexion);
        $costoKgDefault = (float)$dietaPredeterminada['Costo_Por_Kg'];

        $conexion->beginTransaction();

        $totalVendidos = 0;
        $totalImporteVenta = 0.0;
        $totalGanancia = 0.0;

        foreach ($aretesSeleccionados as $areteRaw) {
            $arete = trim((string)$areteRaw);
            if ($arete === '') {
                continue;
            }

            $stmtLock = $conexion->prepare("
                SELECT *, DATEDIFF(CURDATE(), DATE(Fecha_Recepcion)) AS Dias_Transcurridos
                FROM Compra_Bobinos
                WHERE Num_Arete = ?
                FOR UPDATE
            ");
            $stmtLock->execute([$arete]);
            $animal = $stmtLock->fetch(PDO::FETCH_ASSOC);

            if (!$animal) {
                throw new Exception("El arete {$arete} no existe en Compra_Bobinos.");
            }

            if (($animal['Estado_Recepcion'] ?? '') === 'Vendido') {
                throw new Exception("El arete {$arete} ya fue marcado como Vendido.");
            }

            if ((int)($animal['Bloqueado_Veterinaria'] ?? 0) === 1) {
                throw new Exception("Restricción: el arete {$arete} está bloqueado por veterinaria por medicación.");
            }

            $diasRec = max(0, (int)($animal['Dias_Transcurridos'] ?? 0));
            if (($animal['Estado_Recepcion'] ?? '') !== 'Recibido' || $diasRec < 3) {
                throw new Exception("Restricción: el arete {$arete} aún no cumple los 3 días de espera desde su recepción.");
            }

            $pesoLlegada = (float)($animal['Peso'] ?? 0);
            $pesoVentaInput = $_POST['peso_venta'][$arete] ?? $pesoLlegada;
            $pesoVenta = is_numeric($pesoVentaInput) && (float)$pesoVentaInput > 0 ? (float)$pesoVentaInput : $pesoLlegada;

            $pesoCanalInput = $_POST['peso_canal'][$arete] ?? '';
            $pesoCanal = ($modalidadVenta === 'Canaleta')
                ? (is_numeric($pesoCanalInput) && (float)$pesoCanalInput > 0 ? (float)$pesoCanalInput : $pesoVenta)
                : null;

            $kgFacturables = ($modalidadVenta === 'Canaleta') ? (float)$pesoCanal : $pesoVenta;

            $precioCompra = (float)($animal['Precio_Compra'] ?? 0);
            $diasCorral = $diasEnCorralPorArete[$arete] ?? $diasRec;
            $costoAlimAuto = round((($pesoLlegada * 0.03) * $costoKgDefault) * $diasCorral, 2);
            $costoAlimento = (isset($_POST['costo_alimento'][$arete]) && is_numeric($_POST['costo_alimento'][$arete]))
                ? max(0.0, (float)$_POST['costo_alimento'][$arete])
                : $costoAlimAuto;

            $costoMedAuto = (float)($costosMedPorArete[$arete] ?? 0.0);
            $costoMedicamento = (isset($_POST['costo_medicamento'][$arete]) && is_numeric($_POST['costo_medicamento'][$arete]))
                ? max(0.0, (float)$_POST['costo_medicamento'][$arete])
                : $costoMedAuto;

            $dineroInvertido = $precioCompra + $costoAlimento + $costoMedicamento;
            $sugeridoKg = $kgFacturables > 0 ? round(($dineroInvertido * (1 + ($margenPct / 100.0))) / $kgFacturables, 2) : 0.0;

            $precioKgInput = $_POST['precio_kg'][$arete] ?? '';
            if (!is_numeric($precioKgInput) || (float)$precioKgInput <= 0) {
                throw new Exception("Ingresa un precio por kilo válido para el arete {$arete} (sugerido: $" . number_format($sugeridoKg, 2) . "/kg).");
            }
            $precioKgVenta = round((float)$precioKgInput, 2);
            $precioVenta = round($kgFacturables * $precioKgVenta, 2);
            $ganancia = round($precioVenta - $dineroInvertido, 2);

            $stmtCorral = $conexion->prepare("
                SELECT ID_Corral
                FROM Asignacion_Corral
                WHERE Num_Arete = ? AND Fecha_Salida IS NULL
                LIMIT 1
            ");
            $stmtCorral->execute([$arete]);
            $idCorralOrigen = $stmtCorral->fetchColumn() ?: null;

            $stmtInsVenta = $conexion->prepare("
                INSERT INTO Ventas_Bobinos (
                    Folio_Venta, Num_Arete, Sexo, Castrado, Edad, ID_Corral_Origen,
                    Comprador_Nombre, Comprador_Domicilio, Comprador_UPP, Guia_REEMO,
                    Modalidad_Venta, Destino_Venta, Peso_Canal, Precio_Kg_Venta,
                    Peso_Llegada, Peso_Venta, Precio_Compra, Costo_Alimento, Costo_Medicamento,
                    Dinero_Invertido, Precio_Venta, Ganancia, Estado, ID_Usuario
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Vendido', ?)
            ");
            $stmtInsVenta->execute([
                $folioVenta,
                $arete,
                $animal['Sexo'] ?? null,
                (int)($animal['Castrado'] ?? 0),
                $animal['edad'] ?? null,
                $idCorralOrigen,
                $compradorNombre,
                $compradorDomicilio !== '' ? $compradorDomicilio : null,
                $compradorUpp,
                $guiaReemo !== '' ? $guiaReemo : null,
                $modalidadVenta,
                $destinoVenta,
                $pesoCanal,
                $precioKgVenta,
                $pesoLlegada,
                $pesoVenta,
                $precioCompra,
                $costoAlimento,
                $costoMedicamento,
                $dineroInvertido,
                $precioVenta,
                $ganancia,
                $idUsuario
            ]);

            $stmtSalida = $conexion->prepare("
                UPDATE Asignacion_Corral
                SET Fecha_Salida = NOW()
                WHERE Num_Arete = ? AND Fecha_Salida IS NULL
            ");
            $stmtSalida->execute([$arete]);

            $stmtMarcarVendido = $conexion->prepare("
                UPDATE Compra_Bobinos
                SET Estado_Recepcion = 'Vendido',
                    En_Engorda = 0
                WHERE Num_Arete = ?
            ");
            $stmtMarcarVendido->execute([$arete]);

            $totalVendidos++;
            $totalImporteVenta += $precioVenta;
            $totalGanancia += $ganancia;
        }

        if ($totalVendidos === 0) {
            throw new Exception("No se concretó ninguna venta.");
        }

        $modalidadEtiqueta = ($modalidadVenta === 'Canaleta') ? 'En canaleta (Rastro)' : 'De pie (Rancho)';

        try {
            $stmtAct = $conexion->prepare("
                INSERT INTO actividad (id_usuario, accion, descripcion)
                VALUES (?, ?, ?)
            ");
            $stmtAct->execute([
                $idUsuario,
                "Venta de ganado",
                "Folio {$folioVenta} [{$modalidadEtiqueta}]: {$totalVendidos} bobino(s) a {$compradorNombre} ({$compradorUpp}) por $" . number_format($totalImporteVenta, 2)
            ]);
        } catch (PDOException $eAct) {
            error_log("No se pudo registrar actividad de venta: " . $eAct->getMessage());
        }

        $conexion->commit();
        $_SESSION['csrf_ventas'] = bin2hex(random_bytes(32));
        $ultimoFolioGenerado = $folioVenta;
        $mensaje = "Venta registrada con folio <strong>" . e($folioVenta) . "</strong> (" . e($modalidadEtiqueta) . "): {$totalVendidos} bobino(s) por <strong>$" . number_format($totalImporteVenta, 2) . "</strong> (Ganancia: <strong>$" . number_format($totalGanancia, 2) . "</strong>).";
        $tipoMensaje = "exito";
        $bobinosEvaluados = consultarBobinosDisponiblesVenta($conexion, (float)$dietaPredeterminada['Costo_Por_Kg']);
    } catch (PDOException $exPdo) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        error_log("Error SQL en ventas.php: " . $exPdo->getMessage());
        $mensaje = "Error de base de datos al procesar la venta.";
        $tipoMensaje = "error";
    } catch (Throwable $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ventas y Disponibilidad de Ganado | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Ventas de Ganado Disponible</h1>
    <p>
        Vendedor/Propietario UPP: <strong>000000000001</strong>. Selecciona la modalidad: <strong>De pie</strong> (destino <strong>Rancho</strong>) o <strong>En canaleta</strong> (destino <strong>Rastro</strong>), y el cálculo total se realiza automáticamente por <strong>precio por kilo</strong>.
    </p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= $mensaje ?>
            <?php if ($ultimoFolioGenerado !== ''): ?>
                <br><a href="contrato_venta_pdf.php?folio=<?= urlencode($ultimoFolioGenerado) ?>" target="_blank" class="boton" style="margin-top: 8px; display: inline-block;">Generar / Imprimir Contrato PDF</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>Registrar Venta por Número de Arete</h2>

        <div style="margin-bottom: 14px; display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
            <label for="filtro_corral" style="margin: 0;">Corral:</label>
            <select id="filtro_corral" onchange="filtrarYSeleccionar()">
                <option value="">-- Todos los corrales --</option>
                <?php foreach ($corrales as $c): ?>
                    <option value="<?= (int)$c['ID_Corral'] ?>"><?= e($c['Nombre']) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="filtro_engorda" style="margin: 0;">Conjunto:</label>
            <select id="filtro_engorda" onchange="aplicarFiltroVista()">
                <option value="todos">Todos los disponibles</option>
                <option value="engorda">Solo etiqueta Engorda</option>
            </select>

            <label for="dieta_referencia" style="margin: 0;">Dieta base:</label>
            <select id="dieta_referencia" onchange="recalcularAlimentoPorDieta()">
                <?php if (empty($dietasConCosto)): ?>
                    <option value="0" data-ton="0">Sin dieta registrada ($0.00/ton · $0.0000/kg)</option>
                <?php else: ?>
                    <?php foreach ($dietasConCosto as $dc): ?>
                        <option value="<?= (float)$dc['Costo_Por_Kg'] ?>" data-ton="<?= (float)$dc['Costo_Tonelada'] ?>">
                            <?= e($dc['Nombre']) ?> ($<?= number_format((float)$dc['Costo_Tonelada'], 2) ?>/ton · $<?= number_format((float)$dc['Costo_Por_Kg'], 4) ?>/kg)
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>

            <button type="button" class="boton" onclick="limpiarSeleccion()">Limpiar selección</button>
            <a href="engorda.php" class="boton" style="background: #0f766e;">Conjunto Engorda</a>
            <a href="compradores.php" class="boton" style="background: #1e40af;">Registrar UPP</a>
            <a href="historial_ventas.php" class="boton" style="background: #374151;">Historial Ventas</a>
        </div>

        <form method="POST" id="formVentas">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_ventas']) ?>">

            <div class="formulario-grid">
                <div>
                    <label>Modalidad de venta *</label>
                    <select id="modalidad_venta" name="modalidad_venta" required onchange="actualizarDestinoYCalculos()">
                        <option value="Pie">De pie (Destino: Rancho)</option>
                        <option value="Canaleta">En canaleta (Destino: Rastro)</option>
                    </select>
                </div>
                <div>
                    <label>Destino automático</label>
                    <input type="text" id="destino_automatico" value="Rancho" readonly>
                </div>
                <div>
                    <label>UPP del Comprador / Rastro *</label>
                    <select id="comprador_upp" name="comprador_upp" required onchange="autocompletarCompradorPorUpp()">
                        <option value="">-- Seleccionar UPP --</option>
                        <?php foreach ($compradoresUpp as $cu): ?>
                            <?php
                            $domPartes = array_filter([
                                $cu['Domicilio'] ?? '',
                                $cu['Localidad'] ?? '',
                                $cu['Municipio'] ?? '',
                                $cu['Estado'] ?? '',
                            ], fn($v) => trim((string)$v) !== '');
                            $domCompleto = implode(', ', $domPartes);
                            ?>
                            <option
                                value="<?= e($cu['UPP'] ?? '') ?>"
                                data-nombre="<?= e($cu['Nombre'] ?? '') ?>"
                                data-domicilio="<?= e($domCompleto) ?>"
                            >
                                <?= e($cu['UPP'] ?? '') ?> — <?= e($cu['Nombre'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Nombre Comprador / Rastro (automático)</label>
                    <input type="text" id="comprador_nombre" name="comprador_nombre" required readonly placeholder="Se llena al elegir la UPP">
                </div>
                <div>
                    <label>Domicilio / Ubicación (automático)</label>
                    <input type="text" id="comprador_domicilio" name="comprador_domicilio" readonly placeholder="Se llena al elegir la UPP">
                </div>
                <div>
                    <label>Guía de tránsito REEMO</label>
                    <input type="text" name="guia_reemo" placeholder="Folio o guía REEMO">
                </div>
                <div>
                    <label>Margen sugerido para precio/kg (%)</label>
                    <input type="number" id="margen_pct" name="margen_pct" value="15" min="0" step="0.1" oninput="recalcularTodos()">
                </div>
            </div>

            <h3>Ganado Disponible para Venta</h3>
            <div class="tabla-contenedor">
                <table class="tabla">
                    <thead>
                        <tr>
                            <th>Vender</th>
                            <th>Arete / Etiqueta</th>
                            <th>Corral (Días)</th>
                            <th>Peso Pie (kg)</th>
                            <th>Peso Canal (kg)</th>
                            <th>Invertido ($)</th>
                            <th>Sugerido ($/kg)</th>
                            <th>Precio/kg ($)</th>
                            <th>Total Venta ($)</th>
                            <th>Ganancia ($)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($bobinosEvaluados)): ?>
                            <tr><td colspan="10">No hay bovinos disponibles para venta en este momento.</td></tr>
                        <?php else: ?>
                            <?php foreach ($bobinosEvaluados as $b): ?>
                                <?php
                                $arete = (string)$b['Num_Arete'];
                                $idCorral = (int)($b['ID_Corral'] ?? 0);
                                $diasCorral = (int)($b['Dias_Corral'] ?? 0);
                                $pesoLleg = (float)($b['Peso'] ?? 0);
                                $precioComp = (float)($b['Precio_Compra'] ?? 0);
                                $costoAlimInicial = (float)($b['Costo_Alimento_Auto'] ?? 0);
                                $costoMedInicial = (float)($b['Costo_Medicamento_Auto'] ?? 0);
                                $invertidoInicial = $precioComp + $costoAlimInicial + $costoMedInicial;
                                $sugeridoKgInicial = $pesoLleg > 0 ? round(($invertidoInicial * 1.15) / $pesoLleg, 2) : 0.0;
                                $totalInicial = round($pesoLleg * $sugeridoKgInicial, 2);
                                $gananciaInicial = round($totalInicial - $invertidoInicial, 2);
                                $esEngorda = (int)($b['En_Engorda'] ?? 0) === 1;
                                ?>
                                <tr
                                    data-corral="<?= $idCorral ?>"
                                    data-arete="<?= e($arete) ?>"
                                    data-peso="<?= $pesoLleg ?>"
                                    data-dias="<?= $diasCorral ?>"
                                    data-engorda="<?= $esEngorda ? '1' : '0' ?>"
                                >
                                    <td>
                                        <input type="checkbox" class="chk-arete" name="aretes[]" value="<?= e($arete) ?>" onchange="recalcularFila('<?= e($arete) ?>')">
                                    </td>
                                    <td>
                                        <strong><?= e($arete) ?></strong>
                                        <?php if ($esEngorda): ?>
                                            <br><span class="estado estado-recibido">Engorda</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($b['Nombre_Corral'] ?? 'Sin corral') ?> (<?= $diasCorral ?> d)</td>
                                    <td>
                                        <input type="number" step="0.01" min="0.1" id="peso_pie_<?= e($arete) ?>" name="peso_venta[<?= e($arete) ?>]" value="<?= number_format($pesoLleg, 2, '.', '') ?>" style="width: 85px;" oninput="recalcularFila('<?= e($arete) ?>')">
                                    </td>
                                    <td>
                                        <input type="number" step="0.01" min="0.1" id="peso_canal_<?= e($arete) ?>" name="peso_canal[<?= e($arete) ?>]" value="<?= number_format($pesoLleg, 2, '.', '') ?>" style="width: 85px;" oninput="recalcularFila('<?= e($arete) ?>')">
                                    </td>
                                    <td>
                                        <input type="hidden" id="compra_<?= e($arete) ?>" value="<?= number_format($precioComp, 2, '.', '') ?>">
                                        <input type="hidden" id="alim_<?= e($arete) ?>" name="costo_alimento[<?= e($arete) ?>]" value="<?= number_format($costoAlimInicial, 2, '.', '') ?>">
                                        <input type="hidden" id="med_<?= e($arete) ?>" name="costo_medicamento[<?= e($arete) ?>]" value="<?= number_format($costoMedInicial, 2, '.', '') ?>">
                                        <strong id="inv_txt_<?= e($arete) ?>">$<?= number_format($invertidoInicial, 2) ?></strong>
                                    </td>
                                    <td>
                                        <strong id="sug_kg_txt_<?= e($arete) ?>" style="color: #1d4ed8;">$<?= number_format($sugeridoKgInicial, 2) ?>/kg</strong>
                                    </td>
                                    <td>
                                        <input type="number" step="0.01" min="0.01" id="pkg_<?= e($arete) ?>" name="precio_kg[<?= e($arete) ?>]" value="<?= number_format($sugeridoKgInicial, 2, '.', '') ?>" style="width: 85px;" oninput="recalcularTotalFila('<?= e($arete) ?>')">
                                    </td>
                                    <td>
                                        <input type="hidden" id="venta_<?= e($arete) ?>" name="precio_venta[<?= e($arete) ?>]" value="<?= number_format($totalInicial, 2, '.', '') ?>">
                                        <strong id="total_txt_<?= e($arete) ?>">$<?= number_format($totalInicial, 2) ?></strong>
                                    </td>
                                    <td>
                                        <strong id="gan_txt_<?= e($arete) ?>">$<?= number_format($gananciaInicial, 2) ?></strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <button type="submit" class="boton" style="margin-top: 16px;">Confirmar Venta y Trasladar a Historial</button>
        </form>
    </section>
</main>

<script>
function actualizarDestinoYCalculos() {
    const mod = document.getElementById('modalidad_venta')?.value || 'Pie';
    const destInp = document.getElementById('destino_automatico');
    if (destInp) {
        destInp.value = (mod === 'Canaleta') ? 'Rastro' : 'Rancho';
    }
    recalcularTodos();
}

function autocompletarCompradorPorUpp() {
    const sel = document.getElementById('comprador_upp');
    const inpNombre = document.getElementById('comprador_nombre');
    const inpDom = document.getElementById('comprador_domicilio');
    if (!sel || !inpNombre || !inpDom) return;

    const opt = sel.options[sel.selectedIndex];
    inpNombre.value = opt?.dataset?.nombre || '';
    inpDom.value = opt?.dataset?.domicilio || '';
}

function getMargen() {
    const m = parseFloat(document.getElementById('margen_pct').value);
    return isNaN(m) ? 0 : m;
}

function getKgFacturables(arete) {
    const mod = document.getElementById('modalidad_venta')?.value || 'Pie';
    const pesoPie = parseFloat(document.getElementById('peso_pie_' + arete)?.value) || 0;
    const pesoCanal = parseFloat(document.getElementById('peso_canal_' + arete)?.value) || pesoPie;
    return (mod === 'Canaleta') ? pesoCanal : pesoPie;
}

function recalcularAlimentoPorDieta() {
    const selDieta = document.getElementById('dieta_referencia');
    const costoPorKg = parseFloat(selDieta?.value) || 0;

    document.querySelectorAll('tbody tr[data-arete]').forEach(tr => {
        const arete = tr.dataset.arete;
        const peso = parseFloat(tr.dataset.peso) || 0;
        const dias = parseFloat(tr.dataset.dias) || 0;
        const alimInp = document.getElementById('alim_' + arete);

        if (alimInp) {
            const consumoDiarioKg = peso * 0.03;
            const costoTotalAlimento = (consumoDiarioKg * costoPorKg) * dias;
            alimInp.value = costoTotalAlimento.toFixed(2);
            recalcularFila(arete);
        }
    });
}

function recalcularFila(arete) {
    const compra = parseFloat(document.getElementById('compra_' + arete)?.value) || 0;
    const alim = parseFloat(document.getElementById('alim_' + arete)?.value) || 0;
    const med = parseFloat(document.getElementById('med_' + arete)?.value) || 0;
    const invertido = compra + alim + med;
    const kg = getKgFacturables(arete);
    const sugeridoKg = kg > 0 ? ((invertido * (1 + (getMargen() / 100))) / kg) : 0;

    const invTxt = document.getElementById('inv_txt_' + arete);
    const sugKgTxt = document.getElementById('sug_kg_txt_' + arete);
    const pkgInp = document.getElementById('pkg_' + arete);

    if (invTxt) invTxt.textContent = '$' + invertido.toFixed(2);
    if (sugKgTxt) sugKgTxt.textContent = '$' + sugeridoKg.toFixed(2) + '/kg';
    if (pkgInp) pkgInp.value = sugeridoKg.toFixed(2);

    recalcularTotalFila(arete);
}

function recalcularTotalFila(arete) {
    const compra = parseFloat(document.getElementById('compra_' + arete)?.value) || 0;
    const alim = parseFloat(document.getElementById('alim_' + arete)?.value) || 0;
    const med = parseFloat(document.getElementById('med_' + arete)?.value) || 0;
    const invertido = compra + alim + med;
    const kg = getKgFacturables(arete);
    const precioKg = parseFloat(document.getElementById('pkg_' + arete)?.value) || 0;
    const totalVenta = kg * precioKg;
    const ganancia = totalVenta - invertido;

    const ventaHidden = document.getElementById('venta_' + arete);
    const totalTxt = document.getElementById('total_txt_' + arete);
    const ganTxt = document.getElementById('gan_txt_' + arete);

    if (ventaHidden) ventaHidden.value = totalVenta.toFixed(2);
    if (totalTxt) totalTxt.textContent = '$' + totalVenta.toFixed(2);
    if (ganTxt) {
        ganTxt.textContent = '$' + ganancia.toFixed(2);
        ganTxt.style.color = ganancia >= 0 ? '#15803d' : '#b91c1c';
    }
}

function recalcularTodos() {
    document.querySelectorAll('tbody tr[data-arete]').forEach(tr => {
        recalcularFila(tr.dataset.arete);
    });
}

function aplicarFiltroVista() {
    const filtroEngorda = document.getElementById('filtro_engorda')?.value || 'todos';
    const corralId = document.getElementById('filtro_corral')?.value || '';

    document.querySelectorAll('tbody tr[data-arete]').forEach(tr => {
        const esEng = tr.dataset.engorda === '1';
        const coincideEng = (filtroEngorda === 'todos') || (filtroEngorda === 'engorda' && esEng);
        const coincideCorral = (corralId === '') || (tr.dataset.corral === corralId);
        tr.style.display = (coincideEng && coincideCorral) ? '' : 'none';
    });
}

function filtrarYSeleccionar() {
    aplicarFiltroVista();
    const corralId = document.getElementById('filtro_corral')?.value || '';
    document.querySelectorAll('tbody tr[data-corral]').forEach(tr => {
        const chk = tr.querySelector('.chk-arete');
        if (!chk || tr.style.display === 'none') return;
        chk.checked = (corralId !== '' && tr.dataset.corral === corralId);
        recalcularFila(chk.value);
    });
}

function limpiarSeleccion() {
    document.getElementById('filtro_corral').value = '';
    document.getElementById('filtro_engorda').value = 'todos';
    aplicarFiltroVista();
    document.querySelectorAll('.chk-arete').forEach(chk => {
        chk.checked = false;
    });
}

document.addEventListener('DOMContentLoaded', function () {
    autocompletarCompradorPorUpp();
    actualizarDestinoYCalculos();
});
</script>
</body>
</html>