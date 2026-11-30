<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

$mensaje = '';
$tipo_mensaje = '';

// Registrar una guía de tránsito
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $no_reemo = trim($_POST['no_reemo'] ?? '');
    $upp = trim($_POST['upp'] ?? '');
    $fecha_compra = trim($_POST['fecha_compra'] ?? '');
    $cantidad_animales = filter_var(
        $_POST['cantidad_animales'] ?? null,
        FILTER_VALIDATE_INT
    );
    $precio_kg = filter_var(
        $_POST['precio_kg'] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    // Validaciones
    if (
        $no_reemo === '' ||
        !preg_match('/^[a-zA-Z0-9]{1,10}$/', $no_reemo) ||
        $upp === '' ||
        $fecha_compra === '' ||
        $cantidad_animales === false ||
        $cantidad_animales === null ||
        $cantidad_animales < 1 ||
        $precio_kg === false ||
        $precio_kg === null ||
        $precio_kg <= 0
    ) {
        $mensaje = 'Verifica los datos. La cantidad debe ser mayor que cero y el precio por kilogramo también.';
        $tipo_mensaje = 'error';
    } else {
        // Verificar que la fecha sea válida
        $fecha = DateTime::createFromFormat('!Y-m-d', $fecha_compra);
        $errores_fecha = DateTime::getLastErrors();

        $fecha_valida = $fecha !== false
            && $fecha->format('Y-m-d') === $fecha_compra
            && (
                $errores_fecha === false ||
                (
                    $errores_fecha['warning_count'] === 0 &&
                    $errores_fecha['error_count'] === 0
                )
            );

        if (!$fecha_valida) {
            $mensaje = 'La fecha de compra no es válida.';
            $tipo_mensaje = 'error';
        } else {
            try {
                $sql = "INSERT INTO GuiaTransito (
                    No_Reemo,
                    UPP,
                    fecha_compra,
                    Cantidad_Animales,
                    Precio_Kg
                ) VALUES (?, ?, ?, ?, ?)";

                $stmt = $conexion->prepare($sql);
                $stmt->execute([
                    $no_reemo,
                    $upp,
                    $fecha_compra,
                    $cantidad_animales,
                    $precio_kg
                ]);

                $mensaje = 'Guía de tránsito registrada correctamente.';
                $tipo_mensaje = 'exito';
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $mensaje = 'No se pudo registrar la guía. Verifica que el número de guía no esté repetido y que el proveedor exista.';
                } else {
                    $mensaje = 'Ocurrió un error al registrar la guía. Verifica que las columnas Cantidad_Animales y Precio_Kg existan en la base de datos.';
                }

                $tipo_mensaje = 'error';
            }
        }
    }
}

// Consultar proveedores
$stmtProveedores = $conexion->query(
    "SELECT UPP, Nombre, RazonSocial, Domicilio, Localidad, Municipio, Estado FROM PROVEDORES ORDER BY Nombre"
);
$proveedores = $stmtProveedores->fetchAll(PDO::FETCH_ASSOC);

// Consultar guías y progreso de registro
$sqlGuias = "
    SELECT
        g.No_Reemo,
        g.UPP,
        p.Nombre AS Nombre_Proveedor,
        p.RazonSocial,
        g.fecha_compra,
        g.Cantidad_Animales,
        g.Precio_Kg,
        COUNT(b.Num_Arete) AS Animales_Registrados,
        GREATEST(
            CAST(g.Cantidad_Animales AS SIGNED) - COUNT(b.Num_Arete),
            0
        ) AS Pendientes
    FROM GuiaTransito g
    LEFT JOIN PROVEDORES p
        ON p.UPP = g.UPP
    LEFT JOIN Compra_Bobinos b
        ON b.No_Reemo = g.No_Reemo
    GROUP BY
        g.No_Reemo,
        g.UPP,
        p.Nombre,
        p.RazonSocial,
        g.fecha_compra,
        g.Cantidad_Animales,
        g.Precio_Kg
    ORDER BY g.fecha_compra DESC
";

$stmtGuias = $conexion->query($sqlGuias);
$guias = $stmtGuias->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guías de tránsito | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Guías de tránsito</h1>
    <p>Registra las guías de compra y consulta el avance del registro de bovinos.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="estado <?= $tipo_mensaje === 'exito' ? 'estado-recibido' : 'estado-devuelto' ?>">
            <?= htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>Registrar guía de tránsito</h2>

        <form method="POST" action="guias_transito.php">
            <div class="campo">
                <label for="no_reemo">Número de guía</label>
                <input
                    type="text"
                    id="no_reemo"
                    name="no_reemo"
                    maxlength="10"
                    pattern="[a-zA-Z0-9]{1,10}"
                    required
                    value="<?= htmlspecialchars($_POST['no_reemo'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <div class="campo">
                <label for="upp">Proveedor (UPP)</label>
                <select id="upp" name="upp" required onchange="mostrarDatosProveedor()">
                    <option value="">Selecciona un proveedor</option>
                    <?php foreach ($proveedores as $proveedor): ?>
                        <?php
                        $ubicacion = implode(', ', array_filter([
                            $proveedor['Domicilio'] ?? '',
                            $proveedor['Localidad'] ?? '',
                            $proveedor['Municipio'] ?? '',
                            $proveedor['Estado'] ?? '',
                        ]));
                        ?>
                        <option
                            value="<?= htmlspecialchars($proveedor['UPP'], ENT_QUOTES, 'UTF-8') ?>"
                            data-razon="<?= htmlspecialchars($proveedor['RazonSocial'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                            data-ubicacion="<?= htmlspecialchars($ubicacion, ENT_QUOTES, 'UTF-8') ?>"
                            <?= (($_POST['upp'] ?? '') === $proveedor['UPP']) ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($proveedor['Nombre'], ENT_QUOTES, 'UTF-8') ?>
                            (<?= htmlspecialchars($proveedor['UPP'], ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <small id="info_proveedor_guia" style="display:block; margin-top:4px; color:#4b5563;"></small>
            </div>

            <div class="campo">
                <label for="fecha_compra">Fecha de compra</label>
                <input
                    type="date"
                    id="fecha_compra"
                    name="fecha_compra"
                    required
                    value="<?= htmlspecialchars($_POST['fecha_compra'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <div class="campo">
                <label for="cantidad_animales">Cantidad esperada de animales</label>
                <input
                    type="number"
                    id="cantidad_animales"
                    name="cantidad_animales"
                    min="1"
                    step="1"
                    required
                    value="<?= htmlspecialchars($_POST['cantidad_animales'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <div class="campo">
                <label for="precio_kg">Precio por kilogramo (MXN)</label>
                <input
                    type="number"
                    id="precio_kg"
                    name="precio_kg"
                    min="0.01"
                    step="0.01"
                    required
                    value="<?= htmlspecialchars($_POST['precio_kg'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <button type="submit" class="boton">Registrar guía</button>
        </form>
    </section>

    <section>
        <h2>Guías registradas</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Número de guía</th>
                        <th>Proveedor</th>
                        <th>Fecha de compra</th>
                        <th>Animales esperados</th>
                        <th>Registrados</th>
                        <th>Pendientes</th>
                        <th>Precio por kg</th>
                        <th>Avance</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($guias)): ?>
                        <tr>
                            <td colspan="8">No hay guías registradas.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($guias as $guia): ?>
                            <?php
                                $esperados = (int) $guia['Cantidad_Animales'];
                                $registrados = (int) $guia['Animales_Registrados'];
                                $pendientes = (int) $guia['Pendientes'];

                                $avance = $esperados > 0
                                    ? min(100, round(($registrados / $esperados) * 100))
                                    : 0;
                            ?>
                            <tr>
                                <td><?= htmlspecialchars($guia['No_Reemo'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?= htmlspecialchars($guia['Nombre_Proveedor'] ?? $guia['UPP'], ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td><?= htmlspecialchars($guia['fecha_compra'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= $esperados ?></td>
                                <td><?= $registrados ?></td>
                                <td><?= $pendientes ?></td>
                                <td>
                                    $<?= number_format((float) $guia['Precio_Kg'], 2) ?>
                                </td>
                                <td>
                                    <?= $avance ?>%
                                    <progress value="<?= $avance ?>" max="100"></progress>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script>
function mostrarDatosProveedor() {
    const sel = document.getElementById('upp');
    const info = document.getElementById('info_proveedor_guia');
    if (!sel || !info) return;
    const opt = sel.options[sel.selectedIndex];
    const razon = opt?.dataset?.razon || '';
    const ubic = opt?.dataset?.ubicacion || '';
    if (razon || ubic) {
        info.textContent = 'Razón social: ' + (razon || '-') + ' | Ubicación: ' + (ubic || '-');
    } else {
        info.textContent = '';
    }
}
document.addEventListener('DOMContentLoaded', mostrarDatosProveedor);
</script>

</body>
</html>