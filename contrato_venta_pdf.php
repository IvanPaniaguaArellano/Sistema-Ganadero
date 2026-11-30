<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

define('UPP_VENDEDOR_FIJA', '000000000001');

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function obtenerDatosVendedorPorUpp(PDO $conexion, string $uppFija = UPP_VENDEDOR_FIJA): array {
    $fallback = [
        'upp'           => $uppFija,
        'nombre'        => 'Ivan Paniagua Arellano',
        'razon'         => 'Rancho El Rosario',
        'domicilio'     => 'Hidalgo #213',
        'localidad'     => 'Yuriria',
        'municipio'     => 'Yuriria',
        'estado'        => 'Guanajuato',
        'telefono'      => '4451822361',
        'correo'        => 'i.paniaguaarellano@gmail.com',
        'encontrado_bd' => false,
    ];

    try {
        $stmt = $conexion->prepare("
            SELECT *
            FROM PROVEDORES
            WHERE TRIM(UPP) = ?
            LIMIT 1
        ");
        $stmt->execute([trim($uppFija)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return $fallback;
        }

        $nombre = trim((string)($row['Nombre'] ?? $row['nombre'] ?? ''));
        $razon = trim((string)($row['RazonSocial'] ?? $row['Razon_Social'] ?? $row['razon_social'] ?? ''));
        $dom = trim((string)($row['Domicilio'] ?? $row['domicilio'] ?? ''));
        $loc = trim((string)($row['Localidad'] ?? $row['localidad'] ?? ''));
        $mun = trim((string)($row['Municipio'] ?? $row['municipio'] ?? ''));
        $edo = trim((string)($row['Estado'] ?? $row['estado'] ?? ''));
        $tel = trim((string)($row['Telefono'] ?? $row['telefono'] ?? ''));
        $cor = trim((string)($row['Correo'] ?? $row['correo'] ?? ''));

        return [
            'upp'           => trim((string)($row['UPP'] ?? $uppFija)) ?: $uppFija,
            'nombre'        => $nombre !== '' ? $nombre : $fallback['nombre'],
            'razon'         => $razon !== '' ? $razon : $fallback['razon'],
            'domicilio'     => $dom !== '' ? $dom : $fallback['domicilio'],
            'localidad'     => $loc !== '' ? $loc : $fallback['localidad'],
            'municipio'     => $mun !== '' ? $mun : $fallback['municipio'],
            'estado'        => $edo !== '' ? $edo : $fallback['estado'],
            'telefono'      => $tel !== '' ? $tel : $fallback['telefono'],
            'correo'        => $cor !== '' ? $cor : $fallback['correo'],
            'encontrado_bd' => true,
        ];
    } catch (Throwable $eVend) {
        error_log("No se pudo obtener datos del vendedor por UPP {$uppFija}: " . $eVend->getMessage());
        return $fallback;
    }
}

$folio = trim($_GET['folio'] ?? '');
if ($folio === '') {
    exit("Folio de venta no especificado.");
}

$stmt = $conexion->prepare("
    SELECT *
    FROM Ventas_Bobinos
    WHERE Folio_Venta = ?
    ORDER BY ID_Venta ASC
");
$stmt->execute([$folio]);
$animales = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($animales)) {
    exit("No se encontraron registros para el folio: " . e($folio));
}

$primer = $animales[0];
$modalidad = ($primer['Modalidad_Venta'] ?? 'Pie') === 'Canaleta' ? 'En canaleta' : 'De pie';
$destino = !empty($primer['Destino_Venta'])
    ? (string)$primer['Destino_Venta']
    : (($modalidad === 'En canaleta') ? 'Rastro' : 'Rancho');

$totalImporte = 0.0;
foreach ($animales as $a) {
    $totalImporte += (float)($a['Precio_Venta'] ?? 0);
}

$vend = obtenerDatosVendedorPorUpp($conexion, UPP_VENDEDOR_FIJA);
$ubicacionCompleta = implode(', ', array_filter([
    $vend['domicilio'],
    $vend['localidad'],
    $vend['municipio'],
    $vend['estado'],
], fn($v) => trim((string)$v) !== ''));
$ubicacionEncabezado = implode(', ', array_filter([
    $vend['localidad'],
    $vend['municipio'],
    $vend['estado'],
], fn($v) => trim((string)$v) !== ''));

$fechaVenta = strtotime($primer['Fecha_Venta'] ?? 'now');
$dia = date('d', $fechaVenta);
$meses = [
    '01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril',
    '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto',
    '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre'
];
$mes = $meses[date('m', $fechaVenta)] ?? date('m', $fechaVenta);
$anio = date('Y', $fechaVenta);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Contrato de Compraventa - Folio <?= e($folio) ?></title>
    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            color: #111;
            margin: 24px;
            font-size: 12px;
        }
        .barra-acciones {
            margin-bottom: 16px;
            display: flex;
            gap: 10px;
        }
        .btn-pdf {
            background: #1d4ed8;
            color: #fff;
            border: none;
            padding: 8px 16px;
            cursor: pointer;
            border-radius: 4px;
            font-weight: bold;
        }
        .btn-volver {
            background: #e5e7eb;
            color: #111;
            text-decoration: none;
            padding: 8px 14px;
            border-radius: 4px;
            font-weight: bold;
        }
        h1 {
            text-align: center;
            font-size: 17px;
            margin: 0 0 14px 0;
            letter-spacing: 0.5px;
        }
        .encabezado-fecha {
            text-align: right;
            margin-bottom: 12px;
            line-height: 1.7;
        }
        table.contrato {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        table.contrato th, table.contrato td {
            border: 1.5px solid #111;
            padding: 6px 8px;
            vertical-align: top;
        }
        table.contrato th.seccion {
            background: #f3f4f6;
            text-align: center;
            font-size: 12px;
        }
        .rol-col {
            width: 17%;
            font-weight: bold;
            text-align: center;
            vertical-align: middle !important;
        }
        .datos-linea {
            margin-bottom: 4px;
        }
        .datos-linea:last-child {
            margin-bottom: 0;
        }
        .resumen-venta {
            margin-top: 10px;
            line-height: 1.8;
            font-size: 12.5px;
        }
        .firmas {
            margin-top: 38px;
            display: flex;
            justify-content: space-around;
            text-align: center;
            font-weight: bold;
        }
        .firma-box {
            width: 40%;
            border-top: 1.5px solid #111;
            padding-top: 6px;
        }
        .leyenda-legal {
            margin-top: 24px;
            text-align: center;
            font-weight: bold;
            font-size: 11px;
            line-height: 1.5;
        }
        @media print {
            .barra-acciones { display: none; }
            body { margin: 10px; }
        }
    </style>
</head>
<body>

<div class="barra-acciones">
    <button type="button" class="btn-pdf" onclick="window.print()">Guardar / Imprimir PDF</button>
    <a href="ventas.php" class="btn-volver">Volver a Ventas</a>
    <a href="historial_ventas.php" class="btn-volver">Ver Historial de Ventas</a>
</div>

<h1>CONTRATO DE COMPRAVENTA DE GANADO BOVINO</h1>

<div class="encabezado-fecha">
    <div><strong>Folio de venta:</strong> <?= e($folio) ?> &nbsp;|&nbsp; <?= e($ubicacionEncabezado) ?></div>
    <div>a <strong><?= e($dia) ?></strong> de <strong><?= e($mes) ?></strong> de <strong><?= e($anio) ?></strong>.</div>
</div>

<table class="contrato">
    <thead>
        <tr>
            <th colspan="2" class="seccion">IDENTIFICACIÓN DE LAS PARTES Y MODALIDAD</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td class="rol-col">VENDEDOR<br>(PROPIETARIO)</td>
            <td>
                <div class="datos-linea"><strong>UPP:</strong> <?= e($vend['upp']) ?></div>
                <div class="datos-linea"><strong>Nombre:</strong> <?= e($vend['nombre']) ?></div>
                <div class="datos-linea"><strong>Razón Social:</strong> <?= e($vend['razon']) ?></div>
                <div class="datos-linea"><strong>Domicilio / Ubicación:</strong> <?= e($ubicacionCompleta) ?></div>
                <div class="datos-linea"><strong>Teléfono:</strong> <?= e($vend['telefono']) ?> &nbsp;|&nbsp; <strong>Correo:</strong> <?= e($vend['correo']) ?></div>
                <div class="datos-linea"><strong>Folio de venta:</strong> <?= e($folio) ?></div>
            </td>
        </tr>
        <tr>
            <td class="rol-col">COMPRADOR /<br>DESTINO</td>
            <td>
                <div class="datos-linea"><strong>Nombre:</strong> <?= e($primer['Comprador_Nombre'] ?? '') ?></div>
                <div class="datos-linea"><strong>Domicilio:</strong> <?= e($primer['Comprador_Domicilio'] ?? '-') ?></div>
                <div class="datos-linea"><strong>UPP:</strong> <?= e($primer['Comprador_UPP'] ?? '-') ?></div>
                <div class="datos-linea"><strong>Modalidad de venta:</strong> <?= e($modalidad) ?></div>
                <div class="datos-linea"><strong>Destino:</strong> <?= e($destino) ?></div>
            </td>
        </tr>
    </tbody>
</table>

<table class="contrato">
    <thead>
        <tr>
            <th colspan="7" class="seccion">DESCRIPCIÓN DEL GANADO Y CÁLCULO POR KILO</th>
        </tr>
        <tr>
            <th style="width: 6%;">No.</th>
            <th style="width: 18%;">Arete</th>
            <th style="width: 12%;">Sexo</th>
            <th style="width: 15%;">Peso Pie / Canal</th>
            <th style="width: 14%;">Precio / kg</th>
            <th style="width: 14%;">Edad</th>
            <th style="width: 18%;">Importe ($)</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($animales as $idx => $a): ?>
            <?php
            $pesoPie = number_format((float)($a['Peso_Venta'] ?? $a['Peso_Llegada'] ?? 0), 2);
            $pesoCanalTxt = ($modalidad === 'En canaleta' && isset($a['Peso_Canal']) && $a['Peso_Canal'] !== null)
                ? ' / ' . number_format((float)$a['Peso_Canal'], 2) . ' kg canal'
                : '';
            $pkg = number_format((float)($a['Precio_Kg_Venta'] ?? 0), 2);
            ?>
            <tr>
                <td style="text-align: center;"><?= $idx + 1 ?></td>
                <td><strong><?= e($a['Num_Arete']) ?></strong></td>
                <td><?= e($a['Sexo'] ?? '-') ?></td>
                <td><?= $pesoPie ?> kg<?= e($pesoCanalTxt) ?></td>
                <td>$<?= $pkg ?>/kg</td>
                <td><?= e($a['Edad'] ?? '-') ?></td>
                <td><strong>$<?= number_format((float)($a['Precio_Venta'] ?? 0), 2) ?></strong></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<div class="resumen-venta">
    <div><strong>MODALIDAD Y DESTINO:</strong> <?= e($modalidad) ?> — Destino: <?= e($destino) ?></div>
    <div><strong>IMPORTE TOTAL DE LA COMPRAVENTA:</strong> $<?= number_format($totalImporte, 2) ?></div>
    <div><strong>Guía de tránsito REEMO para movilizar el ganado del presente contrato:</strong> <?= e($primer['Guia_REEMO'] ?: '______________________________') ?></div>
</div>

<div class="firmas">
    <div class="firma-box">EL VENDEDOR<br><span style="font-weight:normal;"><?= e($vend['nombre']) ?> — <?= e($vend['razon']) ?> (UPP: <?= e($vend['upp']) ?>)</span></div>
    <div class="firma-box">EL COMPRADOR<br><span style="font-weight:normal;"><?= e($primer['Comprador_Nombre'] ?? '') ?></span></div>
</div>

<div class="leyenda-legal">
    ESTE DOCUMENTO ACREDITA LA PROPIEDAD DEL GANADO POR PARTE DEL COMPRADOR, NO AMPARA LA MOVILIZACIÓN DEL MISMO.
</div>

</body>
</html>