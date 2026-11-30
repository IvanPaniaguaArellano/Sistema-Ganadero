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
    exit("No tienes permiso para acceder a proveedores.");
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_proveedores'])) {
    $_SESSION['csrf_proveedores'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_proveedores'], $_POST['csrf'])) {
            throw new Exception("Solicitud no válida.");
        }

        $upp = trim($_POST['upp'] ?? '');
        $nombre = trim($_POST['nombre'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $correo = trim($_POST['correo'] ?? '');
        $razonSocial = trim($_POST['razon_social'] ?? '');
        $domicilio = trim($_POST['domicilio'] ?? '');
        $localidad = trim($_POST['localidad'] ?? '');
        $municipio = trim($_POST['municipio'] ?? '');
        $estado = trim($_POST['estado'] ?? '');

        if ($upp === '' || $nombre === '') {
            throw new Exception("Ingresa la UPP y el nombre del proveedor o propietario.");
        }

        if (mb_strlen($upp) > 12) {
            throw new Exception("La UPP no puede exceder 12 caracteres.");
        }

        $razonSocial = $razonSocial !== '' ? $razonSocial : 'Rancho';
        $domicilio = $domicilio !== '' ? $domicilio : 'calle';
        $localidad = $localidad !== '' ? $localidad : 'Yuriria';
        $municipio = $municipio !== '' ? $municipio : 'Yuriria';
        $estado = $estado !== '' ? $estado : 'Guanajuato';

        $stmt = $conexion->prepare("
            INSERT INTO PROVEDORES (
                UPP, Nombre, RazonSocial, Domicilio, Localidad, Municipio, Estado, Telefono, Correo
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                Nombre = VALUES(Nombre),
                RazonSocial = VALUES(RazonSocial),
                Domicilio = VALUES(Domicilio),
                Localidad = VALUES(Localidad),
                Municipio = VALUES(Municipio),
                Estado = VALUES(Estado),
                Telefono = VALUES(Telefono),
                Correo = VALUES(Correo)
        ");
        $stmt->execute([
            $upp,
            $nombre,
            $razonSocial,
            $domicilio,
            $localidad,
            $municipio,
            $estado,
            $telefono !== '' ? $telefono : null,
            $correo !== '' ? $correo : null,
        ]);

        $_SESSION['csrf_proveedores'] = bin2hex(random_bytes(32));
        $mensaje = "Proveedor con UPP '{$upp}' guardado correctamente.";
        $tipoMensaje = "exito";
    } catch (Throwable $ex) {
        $mensaje = $ex->getMessage();
        $tipoMensaje = "error";
    }
}

$proveedores = $conexion->query("
    SELECT *
    FROM PROVEDORES
    ORDER BY UPP ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Proveedores | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>

<main class="contenedor">
    <h1>Proveedores y Registro de Propietario</h1>
    <p>Registra aquí a tus proveedores de ganado o insumos —incluyendo al <strong>propietario</strong>— para reutilizar sus datos de ubicación y razón social en el sistema y en los contratos.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>"><?= e($mensaje) ?></div>
    <?php endif; ?>

    <section class="formulario-admin">
        <h2>Registrar / Actualizar Proveedor o Propietario</h2>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_proveedores']) ?>">

            <div class="formulario-grid">
                <div>
                    <label>UPP (máx. 12 caracteres) *</label>
                    <input type="text" name="upp" maxlength="12" required placeholder="Ej. 11035001201">
                </div>
                <div>
                    <label>Nombre completo / Proveedor *</label>
                    <input type="text" name="nombre" maxlength="100" required placeholder="Ej. Nombre del Propietario o Proveedor">
                </div>
                <div>
                    <label>Razón Social</label>
                    <input type="text" name="razon_social" maxlength="150" value="Rancho" placeholder="Rancho">
                </div>
                <div>
                    <label>Domicilio</label>
                    <input type="text" name="domicilio" maxlength="255" value="calle" placeholder="calle">
                </div>
                <div>
                    <label>Localidad</label>
                    <input type="text" name="localidad" maxlength="120" value="Yuriria" placeholder="Yuriria">
                </div>
                <div>
                    <label>Municipio</label>
                    <input type="text" name="municipio" maxlength="120" value="Yuriria" placeholder="Yuriria">
                </div>
                <div>
                    <label>Estado</label>
                    <input type="text" name="estado" maxlength="120" value="Guanajuato" placeholder="Guanajuato">
                </div>
                <div>
                    <label>Teléfono</label>
                    <input type="text" name="telefono" maxlength="30" placeholder="Teléfono">
                </div>
                <div>
                    <label>Correo</label>
                    <input type="email" name="correo" maxlength="120" placeholder="correo@ejemplo.com">
                </div>
            </div>

            <button type="submit" class="boton">Guardar Proveedor</button>
        </form>
    </section>

    <h2>Proveedores Registrados</h2>
    <div class="tabla-contenedor">
        <table class="tabla">
            <thead>
                <tr>
                    <th>UPP</th>
                    <th>Nombre</th>
                    <th>Razón Social</th>
                    <th>Domicilio</th>
                    <th>Localidad</th>
                    <th>Municipio</th>
                    <th>Estado</th>
                    <th>Teléfono</th>
                    <th>Correo</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($proveedores)): ?>
                    <tr><td colspan="9">No hay proveedores registrados.</td></tr>
                <?php else: ?>
                    <?php foreach ($proveedores as $p): ?>
                        <tr>
                            <td><strong><?= e($p['UPP'] ?? '') ?></strong></td>
                            <td><?= e($p['Nombre'] ?? '') ?></td>
                            <td><?= e($p['RazonSocial'] ?? '-') ?></td>
                            <td><?= e($p['Domicilio'] ?? '-') ?></td>
                            <td><?= e($p['Localidad'] ?? '-') ?></td>
                            <td><?= e($p['Municipio'] ?? '-') ?></td>
                            <td><?= e($p['Estado'] ?? '-') ?></td>
                            <td><?= e($p['Telefono'] ?? '-') ?></td>
                            <td><?= e($p['Correo'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>