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

        if (!in_array($accion, ['asignar', 'cambiar'], true)) {
            throw new Exception('La operación solicitada no es válida.');
        }

        $aretes = $_POST['num_aretes'] ?? [];

        if (!is_array($aretes)) {
            $aretes = [$aretes];
        }

        $aretes = array_values(array_unique(array_filter(
            array_map('trim', $aretes),
            fn($arete) => $arete !== ''
        )));

        if (empty($aretes)) {
            throw new Exception('Selecciona al menos un bovino.');
        }

        if ($accion === 'cambiar' && count($aretes) !== 1) {
            throw new Exception('Para cambiar de corral selecciona solamente un bovino.');
        }

        $idCorral = filter_var(
            $_POST['id_corral'] ?? null,
            FILTER_VALIDATE_INT
        );

        $observaciones = trim($_POST['observaciones'] ?? '');

        if (!$idCorral || $idCorral < 1) {
            throw new Exception('Selecciona un corral válido.');
        }

        if (mb_strlen($observaciones) > 255) {
            throw new Exception('Las observaciones no pueden superar 255 caracteres.');
        }

        $conexion->beginTransaction();

        //Consultar los bovinos y el precio.
        $marcadores = implode(',', array_fill(0, count($aretes), '?'));

        $consulta = $conexion->prepare(
            "SELECT
                b.Num_Arete,
                b.Sexo,
                b.Estado_Recepcion,
                g.Precio_Kg
             FROM Compra_Bobinos b
             INNER JOIN GuiaTransito g
                ON g.No_Reemo = b.No_Reemo
             WHERE b.Num_Arete IN ($marcadores)
             FOR UPDATE"
        );

        $consulta->execute($aretes);
        $bovinosSeleccionados = $consulta->fetchAll(PDO::FETCH_ASSOC);

        if (count($bovinosSeleccionados) !== count($aretes)) {
            throw new Exception(
                'Uno o más bovinos no existen o no tienen una guía de tránsito válida.'
            );
        }

        $bovinosPorArete = [];

        foreach ($bovinosSeleccionados as $bovino) {
            $bovinosPorArete[$bovino['Num_Arete']] = $bovino;
        }

        $generoGrupo = null;

        foreach ($aretes as $arete) {
            $bovino = $bovinosPorArete[$arete];

            if ($bovino['Estado_Recepcion'] !== 'Recibido') {
                throw new Exception(
                    'Todos los bovinos deben tener la recepción confirmada.'
                );
            }

            if (!in_array($bovino['Sexo'], ['Macho', 'Hembra'], true)) {
                throw new Exception('Uno de los bovinos tiene un sexo no válido.');
            }

            if (
                $bovino['Precio_Kg'] === null ||
                !is_numeric($bovino['Precio_Kg']) ||
                (float)$bovino['Precio_Kg'] <= 0
            ) {
                throw new Exception(
                    "El bovino $arete no tiene un precio por kilogramo válido en su guía."
                );
            }

            if ($generoGrupo === null) {
                $generoGrupo = $bovino['Sexo'];
            } elseif ($generoGrupo !== $bovino['Sexo']) {
                throw new Exception(
                    'No puedes asignar juntos machos y hembras.'
                );
            }
        }

        // Consultar asignaciones activas.
        $consulta = $conexion->prepare(
            "SELECT Num_Arete, ID_Asignacion, ID_Corral
             FROM Asignacion_Corral
             WHERE Num_Arete IN ($marcadores)
               AND Fecha_Salida IS NULL
             FOR UPDATE"
        );

        $consulta->execute($aretes);
        $asignacionesActuales = $consulta->fetchAll(PDO::FETCH_ASSOC);

        if ($accion === 'asignar' && !empty($asignacionesActuales)) {
            throw new Exception(
                'Uno o más bovinos ya tienen una asignación activa. Utiliza la opción de cambio de corral.'
            );
        }

        if ($accion === 'cambiar' && empty($asignacionesActuales)) {
            throw new Exception(
                'El bovino seleccionado no tiene una asignación activa.'
            );
        }

        $asignacionActual = $accion === 'cambiar'
            ? $asignacionesActuales[0]
            : null;

        if (
            $accion === 'cambiar' &&
            (int)$asignacionActual['ID_Corral'] === (int)$idCorral
        ) {
            throw new Exception('El bovino ya se encuentra en ese corral.');
        }

        //Bloquear el corral destino.
        $consulta = $conexion->prepare(
            "SELECT
                ID_Corral,
                Nombre,
                Capacidad,
                Estado,
                Tipo,
                Genero_Actual,
                Precio_Ocupacion
             FROM Corrales
             WHERE ID_Corral = ?
             FOR UPDATE"
        );

        $consulta->execute([$idCorral]);
        $corral = $consulta->fetch(PDO::FETCH_ASSOC);

        if (!$corral) {
            throw new Exception('El corral seleccionado no existe.');
        }

        if ($corral['Estado'] !== 'Activo') {
            throw new Exception('No puedes utilizar un corral inactivo.');
        }

        // Consultar ocupación corral destino.
        $consulta = $conexion->prepare(
            "SELECT COUNT(*)
             FROM Asignacion_Corral
             WHERE ID_Corral = ?
               AND Fecha_Salida IS NULL"
        );

        $consulta->execute([$idCorral]);
        $ocupacion = (int)$consulta->fetchColumn();

        $cantidadIngreso = count($aretes);

        if ($ocupacion + $cantidadIngreso > (int)$corral['Capacidad']) {
            throw new Exception(
                'No hay suficiente espacio en el corral para todos los bovinos seleccionados.'
            );
        }

        // Genero del corral.
        $generoActual = $corral['Genero_Actual'];

        if ($ocupacion > 0 && !$generoActual) {
            $consulta = $conexion->prepare(
                "SELECT DISTINCT b.Sexo
                 FROM Asignacion_Corral a
                 INNER JOIN Compra_Bobinos b
                    ON b.Num_Arete = a.Num_Arete
                 WHERE a.ID_Corral = ?
                   AND a.Fecha_Salida IS NULL"
            );

            $consulta->execute([$idCorral]);
            $generosExistentes = $consulta->fetchAll(PDO::FETCH_COLUMN);

            if (count($generosExistentes) > 1) {
                throw new Exception(
                    'El corral ya contiene machos y hembras. Debes corregir las asignaciones existentes antes de agregar más animales.'
                );
            }

            $generoActual = $generosExistentes[0] ?? null;
        }

        if (
            $ocupacion > 0 &&
            $generoActual !== null &&
            $generoActual !== $generoGrupo
        ) {
            throw new Exception(
                'No puedes mezclar machos y hembras en el mismo corral.'
            );
        }

        //Determinar el precio base por kilogramo.
        $precioBase = $corral['Precio_Ocupacion'];

        if ($ocupacion === 0) {
            $primerArete = $aretes[0];
            $precioBase = (float)$bovinosPorArete[$primerArete]['Precio_Kg'];
        } elseif ($precioBase === null) {
            // Recuperar el precio/kg de la guía del primer bovino histórico.
            $consulta = $conexion->prepare(
                "SELECT g.Precio_Kg
                 FROM Asignacion_Corral a
                 INNER JOIN Compra_Bobinos b
                    ON b.Num_Arete = a.Num_Arete
                 INNER JOIN GuiaTransito g
                    ON g.No_Reemo = b.No_Reemo
                 WHERE a.ID_Corral = ?
                 ORDER BY a.Fecha_Entrada ASC, a.ID_Asignacion ASC
                 LIMIT 1"
            );

            $consulta->execute([$idCorral]);
            $precioHistorico = $consulta->fetchColumn();

            if (
                $precioHistorico === false ||
                $precioHistorico === null ||
                !is_numeric($precioHistorico) ||
                (float)$precioHistorico <= 0
            ) {
                throw new Exception(
                    'No se pudo recuperar el precio por kilogramo del primer bovino del corral.'
                );
            }

            $precioBase = (float)$precioHistorico;
        } else {
            $precioBase = (float)$precioBase;
        }

        //Validar el precio por kilogramo de TODOS los bovinos seleccionados.
        foreach ($aretes as $arete) {
            $precioBovino = (float)$bovinosPorArete[$arete]['Precio_Kg'];

            if (abs($precioBovino - $precioBase) > 5.00) {
                throw new Exception(
                    "El bovino $arete tiene un precio de $" .
                    number_format($precioBovino, 2) .
                    " por kg. El precio del corral es $" .
                    number_format($precioBase, 2) .
                    " por kg. La diferencia permitida es de máximo $5.00 por kg."
                );
            }
        }

        // Si se cambia de corral, cerrar la asignación anterior.
        if ($accion === 'cambiar') {
            $idCorralOrigen = (int)$asignacionActual['ID_Corral'];

            // Bloquear el corral de origen.
            $consulta = $conexion->prepare(
                "SELECT ID_Corral
                 FROM Corrales
                 WHERE ID_Corral = ?
                 FOR UPDATE"
            );

            $consulta->execute([$idCorralOrigen]);

            if (!$consulta->fetchColumn()) {
                throw new Exception('No se encontró el corral de origen.');
            }

            $consulta = $conexion->prepare(
                "UPDATE Asignacion_Corral
                 SET Fecha_Salida = NOW()
                 WHERE ID_Asignacion = ?
                   AND Fecha_Salida IS NULL"
            );

            $consulta->execute([
                $asignacionActual['ID_Asignacion']
            ]);

            if ($consulta->rowCount() !== 1) {
                throw new Exception('No se pudo cerrar la asignación anterior.');
            }

            // Si el corral anterior queda vacío, limpiar género y precio.
            $consulta = $conexion->prepare(
                "SELECT COUNT(*)
                 FROM Asignacion_Corral
                 WHERE ID_Corral = ?
                   AND Fecha_Salida IS NULL"
            );

            $consulta->execute([$idCorralOrigen]);
            $ocupacionAnterior = (int)$consulta->fetchColumn();

            if ($ocupacionAnterior === 0) {
                $consulta = $conexion->prepare(
                    "UPDATE Corrales
                     SET Genero_Actual = NULL,
                         Precio_Ocupacion = NULL
                     WHERE ID_Corral = ?"
                );

                $consulta->execute([$idCorralOrigen]);
            }
        }

        // Actualizar género y precio/kg del corral destino.
        $consulta = $conexion->prepare(
            "UPDATE Corrales
             SET Genero_Actual = ?,
                 Precio_Ocupacion = ?
             WHERE ID_Corral = ?"
        );

        $consulta->execute([
            $generoGrupo,
            $precioBase,
            $idCorral
        ]);

        // Registrar individualmente cada bovino seleccionado.
        $consulta = $conexion->prepare(
            "INSERT INTO Asignacion_Corral
                (Num_Arete, ID_Corral, Observaciones)
             VALUES (?, ?, ?)"
        );

        foreach ($aretes as $arete) {
            $consulta->execute([
                $arete,
                $idCorral,
                $observaciones !== '' ? $observaciones : null
            ]);
        }

        $conexion->commit();

        $mensaje = $accion === 'asignar'
            ? count($aretes) . ' bovino(s) asignado(s) correctamente al corral.'
            : 'Cambio de corral registrado correctamente.';

        $tipoMensaje = 'exito';
    }

} catch (PDOException $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }

    error_log($e->getMessage());

    $mensaje = $e->getCode() === '23000'
        ? 'No se pudo guardar la operación debido a una restricción de la base de datos.'
        : 'Ocurrió un error al procesar la asignación.';

    $tipoMensaje = 'error';

} catch (Throwable $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }

    $mensaje = $e->getMessage();
    $tipoMensaje = 'error';
}


// Consultar bovinos recibidos y sus asignaciones activas.
$consulta = $conexion->query(
    "SELECT
        b.Num_Arete,
        b.Sexo,
        b.edad,
        b.ID_Categoria,
        cat.Categoria AS NombreCategoria,
        a.ID_Asignacion,
        a.ID_Corral AS CorralActualID,
        cr.Nombre AS CorralActual,
        cr.Tipo AS TipoCorralActual,
        a.Fecha_Entrada,
        a.Observaciones AS ObservacionesAsignacion
     FROM Compra_Bobinos b
     LEFT JOIN Categoria cat
        ON cat.ID_Categoria = b.ID_Categoria
     LEFT JOIN Asignacion_Corral a
        ON a.Num_Arete = b.Num_Arete
       AND a.Fecha_Salida IS NULL
     LEFT JOIN Corrales cr
        ON cr.ID_Corral = a.ID_Corral
     WHERE b.Estado_Recepcion = 'Recibido'
     ORDER BY b.Num_Arete"
);

$bovinos = $consulta->fetchAll(PDO::FETCH_ASSOC);


// Consultar corrales y ocupación.
$consulta = $conexion->query(
    "SELECT
        c.ID_Corral,
        c.Nombre,
        c.Capacidad,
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
        c.Estado,
        c.Tipo,
        c.Genero_Actual,
        c.Precio_Ocupacion
     ORDER BY c.Tipo, c.Nombre"
);

$corrales = $consulta->fetchAll(PDO::FETCH_ASSOC);


// Historial de asignaciones.
$consulta = $conexion->query(
    "SELECT
        a.Num_Arete,
        c.Nombre AS NombreCorral,
        c.Tipo,
        a.Fecha_Entrada,
        a.Fecha_Salida,
        a.Observaciones
     FROM Asignacion_Corral a
     INNER JOIN Corrales c
        ON c.ID_Corral = a.ID_Corral
     ORDER BY a.Fecha_Entrada DESC, a.ID_Asignacion DESC
     LIMIT 100"
);

$historial = $consulta->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Asignación de corrales | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="contenedor">

    <h1>Asignación de bovinos a corrales</h1>
    <p>Administra la ubicación de los bovinos recibidos y consulta su historial.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= escapar($tipoMensaje) ?>">
            <?= escapar($mensaje) ?>
        </div>
    <?php endif; ?>

    <section>
        <h2>Corrales disponibles</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Corral</th>
                        <th>Tipo</th>
                        <th>Género</th>
                        <th>Capacidad</th>
                        <th>Ocupación</th>
                        <th>Disponibles</th>
                        <th>Precio por kg</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($corrales as $corral): ?>
                        <tr>
                            <td><?= escapar($corral['Nombre']) ?></td>
                            <td><?= escapar($corral['Tipo']) ?></td>
                            <td><?= escapar($corral['Genero_Actual'] ?? 'Vacío') ?></td>
                            <td><?= (int)$corral['Capacidad'] ?></td>
                            <td><?= (int)$corral['Ocupacion'] ?></td>
                            <td><?= (int)$corral['Disponibles'] ?></td>
                            <td>
                                <?= $corral['Precio_Ocupacion'] !== null
                                    ? '$' . number_format((float)$corral['Precio_Ocupacion'], 2)
                                    : 'Sin precio' ?>
                            </td>
                            <td><?= escapar($corral['Estado']) ?></td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($corrales)): ?>
                        <tr>
                            <td colspan="8">No hay corrales registrados.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="formulario-admin">
        <h2>Registrar asignación o cambio de corral</h2>

        <form method="POST" id="formAsignacion">

            <label for="accion">Operación</label>
            <select name="accion" id="accion" required>
                <option value="asignar">Asignar bovinos (individual o grupal)</option>
                <option value="cambiar">Cambiar de corral (individual)</option>
            </select>

            <label for="num_aretes">Bovinos recibidos</label>
            <select
                name="num_aretes[]"
                id="num_aretes"
                multiple
                required
                size="7"
            >
                <?php foreach ($bovinos as $bovino): ?>
                    <option
                        value="<?= escapar($bovino['Num_Arete']) ?>"
                        data-asignado="<?= $bovino['ID_Asignacion'] ? '1' : '0' ?>"
                        data-sexo="<?= escapar($bovino['Sexo']) ?>"
                    >
                        Arete <?= escapar($bovino['Num_Arete']) ?>
                        — <?= escapar($bovino['Sexo']) ?>
                        — <?= escapar($bovino['NombreCategoria'] ?? 'Sin categoría') ?>
                        — <?= $bovino['ID_Asignacion']
                            ? 'Asignado a ' . escapar($bovino['CorralActual'])
                            : 'Sin corral' ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <small>
                Para seleccionar varios bovinos, mantén presionada la tecla
                Ctrl mientras haces clic. En Mac, utiliza Command.
            </small>

            <label for="id_corral">Corral de destino</label>
            <select name="id_corral" id="id_corral" required>
                <option value="">Selecciona un corral</option>

                <?php foreach ($corrales as $corral): ?>
                    <?php if (
                        $corral['Estado'] === 'Activo' &&
                        (int)$corral['Disponibles'] > 0
                    ): ?>
                        <option
                            value="<?= (int)$corral['ID_Corral'] ?>"
                            data-ocupacion="<?= (int)$corral['Ocupacion'] ?>"
                            data-precio="<?= escapar($corral['Precio_Ocupacion'] ?? '') ?>"
                            data-genero="<?= escapar($corral['Genero_Actual'] ?? '') ?>"
                        >
                            <?= escapar($corral['Nombre']) ?>
                            — <?= escapar($corral['Tipo']) ?>
                            — <?= (int)$corral['Disponibles'] ?> espacios disponibles
                            — <?= $corral['Genero_Actual']
                                ? escapar($corral['Genero_Actual'])
                                : 'Vacío' ?>
                        </option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>

            <small>
                El primer bovino establece el precio por kilogramo del corral.
                Los siguientes deben tener una diferencia máxima de $5.00/kg.
            </small>

            <label for="observaciones">Observaciones (opcional)</label>
            <textarea
                name="observaciones"
                id="observaciones"
                maxlength="255"
                rows="3"
            ></textarea>

            <button type="submit" class="boton">
                Guardar asignación
            </button>
        </form>
    </section>

    <section>
        <h2>Estado actual de los bovinos</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Arete</th>
                        <th>Sexo</th>
                        <th>Edad (meses)</th>
                        <th>Categoría</th>
                        <th>Corral actual</th>
                        <th>Tipo de corral</th>
                        <th>Entrada</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bovinos as $bovino): ?>
                        <tr>
                            <td><?= escapar($bovino['Num_Arete']) ?></td>
                            <td><?= escapar($bovino['Sexo']) ?></td>
                            <td><?= (int)$bovino['edad'] ?></td>
                            <td><?= escapar($bovino['NombreCategoria'] ?? 'Sin categoría') ?></td>
                            <td><?= escapar($bovino['CorralActual'] ?? 'Sin asignar') ?></td>
                            <td><?= escapar($bovino['TipoCorralActual'] ?? '—') ?></td>
                            <td><?= escapar($bovino['Fecha_Entrada'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($bovinos)): ?>
                        <tr>
                            <td colspan="7">No hay bovinos con recepción confirmada.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section>
        <h2>Historial de movimientos</h2>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Arete</th>
                        <th>Corral</th>
                        <th>Tipo</th>
                        <th>Fecha de entrada</th>
                        <th>Fecha de salida</th>
                        <th>Observaciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($historial as $movimiento): ?>
                        <tr>
                            <td><?= escapar($movimiento['Num_Arete']) ?></td>
                            <td><?= escapar($movimiento['NombreCorral']) ?></td>
                            <td><?= escapar($movimiento['Tipo']) ?></td>
                            <td><?= escapar($movimiento['Fecha_Entrada']) ?></td>
                            <td><?= escapar($movimiento['Fecha_Salida'] ?? 'Activo') ?></td>
                            <td><?= escapar($movimiento['Observaciones'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($historial)): ?>
                        <tr>
                            <td colspan="6">Todavía no hay movimientos registrados.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</div>

<script>
const accionSelect = document.getElementById('accion');
const bovinosSelect = document.getElementById('num_aretes');

function actualizarBovinos() {
    const accion = accionSelect.value;

    bovinosSelect.multiple = accion === 'asignar';
    bovinosSelect.size = accion === 'asignar' ? 7 : 1;

    Array.from(bovinosSelect.options).forEach(opcion => {
        const asignado = opcion.dataset.asignado === '1';

        opcion.disabled = accion === 'asignar'
            ? asignado
            : !asignado;

        if (opcion.disabled) {
            opcion.selected = false;
        }
    });
}

accionSelect.addEventListener('change', actualizarBovinos);

document.getElementById('formAsignacion').addEventListener('submit', function(e) {
    const seleccionados = Array.from(bovinosSelect.selectedOptions);

    if (seleccionados.length === 0) {
        e.preventDefault();
        alert('Selecciona al menos un bovino.');
        return;
    }

    if (accionSelect.value === 'cambiar' && seleccionados.length !== 1) {
        e.preventDefault();
        alert('Para cambiar de corral selecciona solamente un bovino.');
        return;
    }

    const generos = [...new Set(
        seleccionados.map(opcion => opcion.dataset.sexo)
    )];

    if (generos.length > 1) {
        e.preventDefault();
        alert('No puedes seleccionar machos y hembras juntos.');
    }
});

actualizarBovinos();
</script>

</body>
</html>
