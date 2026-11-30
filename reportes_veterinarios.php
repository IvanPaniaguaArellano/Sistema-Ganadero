
<?php
session_start();

require_once 'config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

date_default_timezone_set('America/Mexico_City');

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_reportes'])) {
    $_SESSION['csrf_reportes'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$tipoMensaje = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf_reportes'], $_POST['csrf'])
        ) {
            throw new Exception('La sesión expiró. Actualiza la página.');
        }

        $arete = trim($_POST['num_arete'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');

        if ($arete === '' || $descripcion === '') {
            throw new Exception('Completa el número de arete y la descripción.');
        }

        if (strlen($arete) > 10) {
            throw new Exception('El número de arete no puede superar 10 caracteres.');
        }

        $consulta = $conexion->prepare("
            SELECT Num_Arete
            FROM Compra_Bobinos
            WHERE Num_Arete = ?
        ");
        $consulta->execute([$arete]);

        if (!$consulta->fetch()) {
            throw new Exception('No existe un bovino registrado con ese arete.');
        }

        $insertar = $conexion->prepare("
            INSERT INTO Reportes_Veterinarios (
                Num_Arete,
                ID_Usuario,
                Tipo_Reporte,
                Sintomas,
                Gravedad,
                Estado
            ) VALUES (?, ?, 'Otro', ?, 'Leve', 'Pendiente')
        ");

        $insertar->execute([
            $arete,
            $_SESSION['id_usuario'],
            $descripcion
        ]);

        $mensaje = 'Reporte veterinario registrado correctamente.';
        $tipoMensaje = 'exito';

    } catch (Exception $error) {
        $mensaje = $error->getMessage();
        $tipoMensaje = 'error';
    }
}

/* Reportes registrados */
$consultaReportes = $conexion->query("
    SELECT
        r.ID_Reporte,
        r.Num_Arete,
        r.Sintomas,
        r.Fecha_Reporte,
        r.Estado,
        u.nombre_completo AS Usuario
    FROM Reportes_Veterinarios r
    INNER JOIN usuarios u
        ON r.ID_Usuario = u.id_usuario
    ORDER BY r.Fecha_Reporte DESC
");

$reportes = $consultaReportes->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reportes veterinarios</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php include 'includes/header.php'; ?>

<main class="contenedor">

    <h1>Reportes veterinarios</h1>

    <p>
        Registra cualquier problema de salud detectado en los bovinos.
    </p>

    <?php if ($mensaje): ?>
        <div class="mensaje <?= e($tipoMensaje) ?>">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">

        <h2>Levantar reporte</h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf"
                value="<?= e($_SESSION['csrf_reportes']) ?>"
            >

            <div class="veterinaria-formulario">

                <div>
                    <label>Número de arete *</label>
                    <input
                        type="text"
                        name="num_arete"
                        maxlength="10"
                        minlength="1"
                        placeholder="Ej. 1111111111"
                        required
                    >
                </div>

                <div class="veterinaria-campo-completo">
                    <label>Descripción del problema *</label>
                    <textarea
                        name="descripcion"
                        rows="4"
                        placeholder="Ej. Moquillo, pata lastimada..."
                        required
                    ></textarea>
                </div>

            </div>

            <button type="submit" class="boton">
                Registrar reporte
            </button>

        </form>

    </section>

    <section class="veterinaria-historial">

        <h2>Reportes registrados</h2>

        <div class="tabla-contenedor">

            <table class="tabla">

                <thead>
                    <tr>
                        <th>Reporte</th>
                        <th>Número de arete</th>
                        <th>Descripción</th>
                        <th>Fecha</th>
                        <th>Usuario</th>
                        <th>Estado</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($reportes) > 0): ?>

                        <?php foreach ($reportes as $reporte): ?>

                            <tr>
                                <td>#<?= e($reporte['ID_Reporte']) ?></td>

                                <td>
                                    <?= e($reporte['Num_Arete']) ?>
                                </td>

                                <td>
                                    <?= nl2br(e($reporte['Sintomas'])) ?>
                                </td>

                                <td>
                                    <?= e($reporte['Fecha_Reporte']) ?>
                                </td>

                                <td>
                                    <?= e($reporte['Usuario']) ?>
                                </td>

                                <td>
                                    <span class="estado">
                                        <?= e($reporte['Estado']) ?>
                                    </span>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6">
                                No hay reportes registrados.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

</body>
</html>
