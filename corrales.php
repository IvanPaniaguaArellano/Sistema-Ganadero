
<?php
session_start();

require_once __DIR__ . '/config/conexion.php';

if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

$mensaje = '';
$tipoMensaje = '';

function escapar($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'registrar') {
            $nombre = trim($_POST['nombre'] ?? '');
            $capacidad = filter_var(
                $_POST['capacidad'] ?? null,
                FILTER_VALIDATE_INT
            );
            $descripcion = trim($_POST['descripcion'] ?? '');

            if ($nombre === '' || mb_strlen($nombre) > 50) {
                throw new Exception('Ingresa un nombre válido de hasta 50 caracteres.');
            }

            if ($capacidad === false || $capacidad === null || $capacidad < 1) {
                throw new Exception('La capacidad debe ser un entero mayor que cero.');
            }

            if (mb_strlen($descripcion) > 255) {
                throw new Exception('La descripción no puede superar 255 caracteres.');
            }

            $consulta = $conexion->prepare(
                "INSERT INTO Corrales (Nombre, Capacidad, Descripcion)
                 VALUES (?, ?, ?)"
            );

            $consulta->execute([
                $nombre,
                $capacidad,
                $descripcion !== '' ? $descripcion : null
            ]);

            $mensaje = 'Corral registrado correctamente.';
            $tipoMensaje = 'exito';
        }

        elseif ($accion === 'actualizar') {
            $idCorral = filter_var(
                $_POST['id_corral'] ?? null,
                FILTER_VALIDATE_INT
            );

            $nombre = trim($_POST['nombre'] ?? '');

            $capacidad = filter_var(
                $_POST['capacidad'] ?? null,
                FILTER_VALIDATE_INT
            );

            $descripcion = trim($_POST['descripcion'] ?? '');
            $estado = $_POST['estado'] ?? '';

            if (!$idCorral || $idCorral < 1) {
                throw new Exception('El corral seleccionado no es válido.');
            }

            if ($nombre === '' || mb_strlen($nombre) > 50) {
                throw new Exception('Ingresa un nombre válido de hasta 50 caracteres.');
            }

            if ($capacidad === false || $capacidad === null || $capacidad < 1) {
                throw new Exception('La capacidad debe ser un entero mayor que cero.');
            }

            if (mb_strlen($descripcion) > 255) {
                throw new Exception('La descripción no puede superar 255 caracteres.');
            }

            if (!in_array($estado, ['Activo', 'Inactivo'], true)) {
                throw new Exception('El estado seleccionado no es válido.');
            }

            $conexion->beginTransaction();

            $consulta = $conexion->prepare(
                "SELECT ID_Corral
                 FROM Corrales
                 WHERE ID_Corral = ?
                 FOR UPDATE"
            );

            $consulta->execute([$idCorral]);

            if (!$consulta->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception('El corral no existe.');
            }

            $consulta = $conexion->prepare(
                "SELECT COUNT(*)
                 FROM Asignacion_Corral
                 WHERE ID_Corral = ?
                   AND Fecha_Salida IS NULL"
            );

            $consulta->execute([$idCorral]);
            $ocupacion = (int)$consulta->fetchColumn();

            if ($capacidad < $ocupacion) {
                throw new Exception(
                    "No puedes establecer una capacidad menor que la ocupación actual ($ocupacion animales)."
                );
            }

            if ($estado === 'Inactivo' && $ocupacion > 0) {
                throw new Exception(
                    'No puedes desactivar un corral que todavía tiene animales asignados.'
                );
            }

            $consulta = $conexion->prepare(
                "UPDATE Corrales
                 SET Nombre = ?,
                     Capacidad = ?,
                     Descripcion = ?,
                     Estado = ?
                 WHERE ID_Corral = ?"
            );

            $consulta->execute([
                $nombre,
                $capacidad,
                $descripcion !== '' ? $descripcion : null,
                $estado,
                $idCorral
            ]);

            $conexion->commit();

            $mensaje = 'Corral actualizado correctamente.';
            $tipoMensaje = 'exito';
        }

        else {
            throw new Exception('La acción solicitada no es válida.');
        }
    }

} catch (PDOException $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }

    if ($e->getCode() === '23000') {
        $mensaje = 'Ya existe un corral con ese nombre o hay un conflicto con sus relaciones.';
    } else {
        error_log($e->getMessage());
        $mensaje = 'Ocurrió un error al guardar el corral.';
    }

    $tipoMensaje = 'error';

} catch (Throwable $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }

    $mensaje = $e->getMessage();
    $tipoMensaje = 'error';
}


// Consultar corrales, ocupación, género y precio por kilogramo.
$consulta = $conexion->query(
    "SELECT
        c.ID_Corral,
        c.Nombre,
        c.Capacidad,
        c.Descripcion,
        c.Estado,
        c.Tipo,
        c.Genero_Actual,
        c.Precio_Ocupacion,
        COUNT(a.ID_Asignacion) AS Ocupacion,
        GREATEST(
            CAST(c.Capacidad AS SIGNED) - COUNT(a.ID_Asignacion),
            0
        ) AS Disponibles
     FROM Corrales c
     LEFT JOIN Asignacion_Corral a
        ON a.ID_Corral = c.ID_Corral
       AND a.Fecha_Salida IS NULL
     GROUP BY
        c.ID_Corral,
        c.Nombre,
        c.Capacidad,
        c.Descripcion,
        c.Estado,
        c.Tipo,
        c.Genero_Actual,
        c.Precio_Ocupacion
     ORDER BY c.Nombre"
);

$corrales = $consulta->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administración de corrales | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="contenedor">

    <h1>Administración de corrales</h1>
    <p>Registra corrales y consulta su capacidad, ocupación, género y precio por kilogramo.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= escapar($tipoMensaje) ?>">
            <?= escapar($mensaje) ?>
        </div>
    <?php endif; ?>

    <section class="formulario-admin">

        <h2>Registrar nuevo corral</h2>

        <form method="POST">

            <input type="hidden" name="accion" value="registrar">

            <label for="nombre">Nombre del corral</label>
            <input
                type="text"
                id="nombre"
                name="nombre"
                maxlength="50"
                required
            >

            <label for="capacidad">Capacidad máxima de animales</label>
            <input
                type="number"
                id="capacidad"
                name="capacidad"
                min="1"
                required
            >

            <label for="descripcion">Descripción (opcional)</label>
            <textarea
                id="descripcion"
                name="descripcion"
                maxlength="255"
                rows="3"
            ></textarea>

            <button type="submit" class="boton">
                Registrar corral
            </button>

        </form>

    </section>

    <section>

        <h2>Corrales registrados</h2>

        <?php if (empty($corrales)): ?>

            <p>No hay corrales registrados.</p>

        <?php else: ?>

            <div class="tabla-contenedor">

                <table class="tabla">

                    <thead>
                        <tr>
                            <th>Nombre</th>
                            <th>Tipo</th>
                            <th>Género</th>
                            <th>Precio por kg</th>
                            <th>Capacidad</th>
                            <th>Ocupación</th>
                            <th>Disponibles</th>
                            <th>Estado</th>
                            <th>Editar</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($corrales as $corral): ?>

                            <tr>

                                <td><?= escapar($corral['Nombre']) ?></td>

                                <td><?= escapar($corral['Tipo']) ?></td>

                                <td>
                                    <?= escapar($corral['Genero_Actual'] ?? 'Vacío') ?>
                                </td>

                                <td>
                                    <?= $corral['Precio_Ocupacion'] !== null
                                        ? '$' . number_format((float)$corral['Precio_Ocupacion'], 2) . ' / kg'
                                        : 'Sin precio' ?>
                                </td>

                                <td><?= (int)$corral['Capacidad'] ?></td>

                                <td><?= (int)$corral['Ocupacion'] ?></td>

                                <td><?= (int)$corral['Disponibles'] ?></td>

                                <td><?= escapar($corral['Estado']) ?></td>

                                <td>

                                    <details>

                                        <summary>Editar</summary>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="accion"
                                                value="actualizar"
                                            >

                                            <input
                                                type="hidden"
                                                name="id_corral"
                                                value="<?= (int)$corral['ID_Corral'] ?>"
                                            >

                                            <label>Nombre</label>

                                            <input
                                                type="text"
                                                name="nombre"
                                                maxlength="50"
                                                value="<?= escapar($corral['Nombre']) ?>"
                                                required
                                            >

                                            <label>Capacidad</label>

                                            <input
                                                type="number"
                                                name="capacidad"
                                                min="1"
                                                value="<?= (int)$corral['Capacidad'] ?>"
                                                required
                                            >

                                            <label>Descripción</label>

                                            <textarea
                                                name="descripcion"
                                                maxlength="255"
                                                rows="2"
                                            ><?= escapar($corral['Descripcion']) ?></textarea>

                                            <label>Estado</label>

                                            <select name="estado" required>

                                                <option
                                                    value="Activo"
                                                    <?= $corral['Estado'] === 'Activo' ? 'selected' : '' ?>
                                                >
                                                    Activo
                                                </option>

                                                <option
                                                    value="Inactivo"
                                                    <?= $corral['Estado'] === 'Inactivo' ? 'selected' : '' ?>
                                                >
                                                    Inactivo
                                                </option>

                                            </select>

                                            <button type="submit" class="boton">
                                                Guardar cambios
                                            </button>

                                        </form>

                                    </details>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </section>

</div>

</body>
</html>
