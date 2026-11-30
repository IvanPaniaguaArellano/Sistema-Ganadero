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

$ventas = $conexion->query("
    SELECT *
    FROM Ventas_Bobinos
    ORDER BY Fecha_Venta DESC, ID_Venta DESC
    LIMIT 200
")->fetchAll(PDO::FETCH_ASSOC);

$totalInvertido = 0.0;
$totalVendido = 0.0;
$totalGanancia = 0.0;
foreach ($ventas as $v) {
    $totalInvertido += (float)($v['Dinero_Invertido'] ?? 0);
    $totalVendido += (float)($v['Precio_Venta'] ?? 0);
    $totalGanancia += (float)($v['Ganancia'] ?? 0);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Ventas | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Historial de Ventas de Ganado</h1>
    <p>
        Invertido total: <strong>$<?= number_format($totalInvertido, 2) ?></strong> |
        Vendido total: <strong>$<?= number_format($totalVendido, 2) ?></strong> |
        Ganancia total: <strong>$<?= number_format($totalGanancia, 2) ?></strong>
    </p>
    <div style="margin-bottom: 14px;">
        <a href="ventas.php" class="boton">Nueva Venta</a>
    </div>

    <div class="tabla-contenedor">
        <table class="tabla">
            <thead>
                <tr>
                    <th>Folio</th>
                    <th>Fecha Venta</th>
                    <th>Arete</th>
                    <th>Comprador</th>
                    <th>Peso Llegada (kg)</th>
                    <th>Peso Venta (kg)</th>
                    <th>Dinero Invertido ($)</th>
                    <th>Precio Venta ($)</th>
                    <th>Ganancia ($)</th>
                    <th>Contrato PDF</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($ventas): ?>
                    <?php foreach ($ventas as $v): ?>
                        <?php $gan = (float)($v['Ganancia'] ?? 0); ?>
                        <tr>
                            <td><strong><?= e($v['Folio_Venta']) ?></strong></td>
                            <td><?= e($v['Fecha_Venta']) ?></td>
                            <td><strong><?= e($v['Num_Arete']) ?></strong></td>
                            <td><?= e($v['Comprador_Nombre']) ?></td>
                            <td><?= number_format((float)($v['Peso_Llegada'] ?? 0), 2) ?></td>
                            <td><?= number_format((float)($v['Peso_Venta'] ?? 0), 2) ?></td>
                            <td>$<?= number_format((float)($v['Dinero_Invertido'] ?? 0), 2) ?></td>
                            <td><strong>$<?= number_format((float)($v['Precio_Venta'] ?? 0), 2) ?></strong></td>
                            <td style="color: <?= $gan >= 0 ? '#15803d' : '#b91c1c' ?>; font-weight: bold;">
                                $<?= number_format($gan, 2) ?>
                            </td>
                            <td>
                                <a href="contrato_venta_pdf.php?folio=<?= urlencode($v['Folio_Venta']) ?>" target="_blank" class="boton" style="padding: 4px 10px; font-size: 0.8rem;">PDF Contrato</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="10">No hay ventas registradas aún.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>