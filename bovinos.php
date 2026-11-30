
<?php
session_start();

require_once __DIR__ . "/config/conexion.php";

if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

$mensaje = "";
$tipoMensaje = "error";

$areteAnterior = "";
$sexoAnterior = "Macho";
$edadAnterior = "";
$guiaAnterior = "";
$castradoAnterior = "0";

// Registrar bovino
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $arete = trim($_POST["num_arete"] ?? "");
    $sexo = $_POST["sexo"] ?? "Macho";
    $edad = filter_input(INPUT_POST, "edad", FILTER_VALIDATE_INT);
    $noReemo = trim($_POST["no_reemo"] ?? "");
    $castrado = $_POST["castrado"] ?? "0";

    $areteAnterior = $arete;
    $sexoAnterior = $sexo;
    $edadAnterior = $_POST["edad"] ?? "";
    $guiaAnterior = $noReemo;
    $castradoAnterior = $castrado;

    if (!preg_match('/^[0-9]{10}$/', $arete)) {
        $mensaje = "El número de arete debe contener exactamente 10 dígitos.";
    } elseif (!in_array($sexo, ["Macho", "Hembra"], true)) {
        $mensaje = "Selecciona un sexo válido.";
    } elseif ($edad === false || $edad === null || $edad < 0) {
        $mensaje = "Ingresa una edad válida en meses.";
    } elseif (!in_array($castrado, ["0", "1"], true)) {
        $mensaje = "Selecciona una opción de castración válida.";
    } elseif ($noReemo === "") {
        $mensaje = "Selecciona una guía de tránsito.";
    } else {
        try {
            $conexion->beginTransaction();

            // Bloquear la guía mientras se verifica el límite de animales.
            $consultaGuia = $conexion->prepare(
                "SELECT No_Reemo, Cantidad_Animales, Precio_Kg
                 FROM GuiaTransito
                 WHERE No_Reemo = ?
                 FOR UPDATE"
            );
            $consultaGuia->execute([$noReemo]);
            $guia = $consultaGuia->fetch(PDO::FETCH_ASSOC);

            if (!$guia) {
                throw new RuntimeException(
                    "La guía seleccionada no existe."
                );
            }

            // Contar los animales registrados para esta guía.
            $consultaConteo = $conexion->prepare(
                "SELECT COUNT(*)
                 FROM Compra_Bobinos
                 WHERE No_Reemo = ?"
            );
            $consultaConteo->execute([$noReemo]);
            $registrados = (int) $consultaConteo->fetchColumn();

            $esperados = (int) $guia["Cantidad_Animales"];

            if ($registrados >= $esperados) {
                throw new RuntimeException(
                    "Esta guía ya alcanzó la cantidad esperada de animales."
                );
            }

            // Determinar automáticamente la categoría.
            if ($sexo === "Macho") {
                if ($edad <= 18) {
                    $nombreCategoria = $castrado === "1"
                        ? "Novillo"
                        : "Torete";
                } else {
                    $nombreCategoria = $castrado === "1"
                        ? "Buey"
                        : "Toro";
                }
            } else {
                $nombreCategoria = $edad <= 18
                    ? "Vaquilla"
                    : "Vaca";
            }

            // Buscar el ID de la categoría correspondiente.
            $consultaCategoria = $conexion->prepare(
                "SELECT ID_Categoria
                 FROM Categoria
                 WHERE Categoria = ?
                 LIMIT 1"
            );
            $consultaCategoria->execute([$nombreCategoria]);
            $idCategoria = $consultaCategoria->fetchColumn();

            if (!$idCategoria) {
                throw new RuntimeException(
                    "No existe la categoría '$nombreCategoria' en la tabla Categoria. Verifica el catálogo de categorías."
                );
            }

            // Registrar el animal. El costo se calcula durante la recepción.
            $sql = "INSERT INTO Compra_Bobinos
                (
                    Num_Arete,
                    Sexo,
                    edad,
                    Peso,
                    No_Reemo,
                    ID_Categoria,
                    Castrado,
                    Observaciones,
                    Precio_Compra,
                    Estado_Recepcion
                )
                VALUES
                (
                    :arete,
                    :sexo,
                    :edad,
                    NULL,
                    :guia,
                    :categoria,
                    :castrado,
                    NULL,
                    0.00,
                    'Pendiente de recepción'
                )";

            $consulta = $conexion->prepare($sql);
            $consulta->execute([
                ":arete" => $arete,
                ":sexo" => $sexo,
                ":edad" => $edad,
                ":guia" => $noReemo,
                ":categoria" => $idCategoria,
                ":castrado" => (int) $castrado
            ]);

            $conexion->commit();

            $mensaje = "Bovino registrado correctamente como $nombreCategoria. Está pendiente de recepción.";
            $tipoMensaje = "exito";

            $areteAnterior = "";
            $sexoAnterior = "Macho";
            $edadAnterior = "";
            $guiaAnterior = $noReemo;
            $castradoAnterior = "0";

        } catch (RuntimeException $e) {
            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $mensaje = $e->getMessage();
            $tipoMensaje = "error";

        } catch (PDOException $e) {
            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            if ($e->getCode() === "23000") {
                $mensaje = "Ese número de arete ya está registrado o existe un conflicto con los datos.";
            } else {
                $mensaje = "No se pudo registrar el bovino. Verifica las columnas de Compra_Bobinos y las categorías de la base de datos.";
            }

            $tipoMensaje = "error";
        }
    }
}

// Consultar guías con cantidad esperada, registrados y pendientes.
$sqlGuias = "
    SELECT
        g.No_Reemo,
        g.fecha_compra,
        g.Cantidad_Animales,
        g.Precio_Kg,
        COUNT(b.Num_Arete) AS Registrados,
        GREATEST(
            CAST(g.Cantidad_Animales AS SIGNED)
            - COUNT(b.Num_Arete),
            0
        ) AS Pendientes
    FROM GuiaTransito g
    LEFT JOIN Compra_Bobinos b
        ON b.No_Reemo = g.No_Reemo
    GROUP BY
        g.No_Reemo,
        g.fecha_compra,
        g.Cantidad_Animales,
        g.Precio_Kg
    ORDER BY g.fecha_compra DESC
";

$consulta = $conexion->query($sqlGuias);
$guias = $consulta->fetchAll(PDO::FETCH_ASSOC);

// Consultar bovinos registrados.
$sqlBovinos = "
    SELECT
        b.Num_Arete,
        b.Sexo,
        b.edad,
        b.Peso,
        b.Castrado,
        b.Precio_Compra,
        b.Estado_Recepcion,
        b.Observaciones,
        g.No_Reemo,
        c.Categoria
    FROM Compra_Bobinos b
    INNER JOIN GuiaTransito g
        ON g.No_Reemo = b.No_Reemo
    INNER JOIN Categoria c
        ON c.ID_Categoria = b.ID_Categoria
    ORDER BY b.Num_Arete
";

$consulta = $conexion->query($sqlBovinos);
$bovinos = $consulta->fetchAll(PDO::FETCH_ASSOC);

// Información de la guía seleccionada para mostrar el avance inicial.
$guiaSeleccionada = null;

foreach ($guias as $guia) {
    if ($guia["No_Reemo"] === $guiaAnterior) {
        $guiaSeleccionada = $guia;
        break;
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registro de bovinos | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>

<body>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<main class="contenedor">

    <h1>Registro de bovinos</h1>
    <p>
        Registra los animales asociados a una guía de tránsito.
        La categoría se determina automáticamente según el sexo,
        la edad y la castración.
    </p>

    <?php if ($mensaje !== ""): ?>
        <p
            role="status"
            class="estado <?= $tipoMensaje === 'exito' ? 'estado-recibido' : 'estado-devuelto' ?>"
        >
            <?= htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8") ?>
        </p>
    <?php endif; ?>

    <section>
        <h2>Nuevo bovino</h2>

        <?php if (count($guias) > 0): ?>

            <form method="POST" action="bovinos.php" class="formulario-admin">

                <label for="no_reemo">Guía de tránsito</label>
                <select id="no_reemo" name="no_reemo" required>
                    <option value="">Selecciona una guía</option>

                    <?php foreach ($guias as $guia): ?>
                        <option
                            value="<?= htmlspecialchars($guia["No_Reemo"], ENT_QUOTES, "UTF-8") ?>"
                            data-esperados="<?= (int) $guia["Cantidad_Animales"] ?>"
                            data-registrados="<?= (int) $guia["Registrados"] ?>"
                            data-pendientes="<?= (int) $guia["Pendientes"] ?>"
                            data-precio="<?= htmlspecialchars((string) $guia["Precio_Kg"], ENT_QUOTES, "UTF-8") ?>"
                            <?= $guiaAnterior === $guia["No_Reemo"] ? "selected" : "" ?>
                            <?= (int) $guia["Pendientes"] <= 0 ? "disabled" : "" ?>
                        >
                            <?= htmlspecialchars($guia["No_Reemo"], ENT_QUOTES, "UTF-8") ?>
                            — pendientes: <?= (int) $guia["Pendientes"] ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div
                    id="progreso-guia"
                    class="formulario-admin"
                    style="margin-top: 15px;"
                    aria-live="polite"
                >
                    <h3>Avance de la guía</h3>
                    <p>Animales esperados: <strong id="esperados"><?= $guiaSeleccionada ? (int) $guiaSeleccionada["Cantidad_Animales"] : "—" ?></strong></p>
                    <p>Animales registrados: <strong id="registrados"><?= $guiaSeleccionada ? (int) $guiaSeleccionada["Registrados"] : "—" ?></strong></p>
                    <p>Animales pendientes: <strong id="pendientes"><?= $guiaSeleccionada ? (int) $guiaSeleccionada["Pendientes"] : "—" ?></strong></p>
                    <p>Precio por kilogramo: <strong id="precio-guia"><?= $guiaSeleccionada ? "$" . number_format((float) $guiaSeleccionada["Precio_Kg"], 2) : "—" ?></strong></p>
                    <progress id="barra-progreso" value="<?= $guiaSeleccionada ? (int) $guiaSeleccionada["Registrados"] : 0 ?>" max="<?= $guiaSeleccionada ? max(1, (int) $guiaSeleccionada["Cantidad_Animales"]) : 1 ?>" style="width: 100%;"></progress>
                </div>

                <label for="num_arete">Número de arete (10 dígitos)</label>
                <input
                    type="text"
                    id="num_arete"
                    name="num_arete"
                    inputmode="numeric"
                    pattern="[0-9]{10}"
                    minlength="10"
                    maxlength="10"
                    value="<?= htmlspecialchars($areteAnterior, ENT_QUOTES, "UTF-8") ?>"
                    required
                >

                <label for="sexo">Sexo</label>
                <select id="sexo" name="sexo" required>
                    <option value="Macho" <?= $sexoAnterior === "Macho" ? "selected" : "" ?>>Macho</option>
                    <option value="Hembra" <?= $sexoAnterior === "Hembra" ? "selected" : "" ?>>Hembra</option>
                </select>

                <label for="edad">Edad (meses)</label>
                <input
                    type="number"
                    id="edad"
                    name="edad"
                    min="0"
                    step="1"
                    value="<?= htmlspecialchars((string) $edadAnterior, ENT_QUOTES, "UTF-8") ?>"
                    required
                >

                <label for="castrado">¿Está castrado?</label>
                <select id="castrado" name="castrado" required>
                    <option value="0" <?= $castradoAnterior === "0" ? "selected" : "" ?>>No</option>
                    <option value="1" <?= $castradoAnterior === "1" ? "selected" : "" ?>>Sí</option>
                </select>

                <div class="estado estado-pendiente" style="margin: 15px 0;">
                    Categoría automática:
                    <strong id="categoria-preview">Completa sexo y edad</strong>
                </div>

                <p>
                    El precio por kilogramo se toma de la guía seleccionada.
                    El costo individual se calculará cuando registres el peso
                    real durante la recepción.
                </p>

                <button type="submit" class="boton" id="boton-registrar">
                    Registrar bovino
                </button>

            </form>

        <?php else: ?>

            <p>
                No hay guías de tránsito registradas.
                Registra primero una guía para poder agregar bovinos.
            </p>

        <?php endif; ?>
    </section>

    <section>
        <h2>Bovinos registrados</h2>

        <?php if (count($bovinos) > 0): ?>

            <div class="tabla-contenedor">
                <table class="tabla">
                    <thead>
                        <tr>
                            <th>Arete</th>
                            <th>Sexo</th>
                            <th>Edad (meses)</th>
                            <th>Castrado</th>
                            <th>Peso (kg)</th>
                            <th>Costo del animal</th>
                            <th>Guía</th>
                            <th>Categoría</th>
                            <th>Recepción</th>
                            <th>Observaciones</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($bovinos as $bovino): ?>
                            <?php
                            $estado = $bovino["Estado_Recepcion"];

                            $claseEstado = match ($estado) {
                                "Recibido" => "estado-recibido",
                                "Devuelto" => "estado-devuelto",
                                "Muerto" => "estado-muerto",
                                "Quebrado" => "estado-quebrado",
                                "Pendiente de recepción",
                                "Pendiente de arete" => "estado-pendiente",
                                default => ""
                            };

                            $nombreCategoria = $bovino["Categoria"];

                            if (
                                $bovino["Sexo"] === "Hembra"
                                && (int) $bovino["Castrado"] === 1
                            ) {
                                $nombreCategoria .= " (castrada)";
                            }
                            ?>

                            <tr>
                                <td><?= htmlspecialchars($bovino["Num_Arete"], ENT_QUOTES, "UTF-8") ?></td>
                                <td><?= htmlspecialchars($bovino["Sexo"], ENT_QUOTES, "UTF-8") ?></td>
                                <td><?= (int) $bovino["edad"] ?></td>
                                <td><?= (int) $bovino["Castrado"] === 1 ? "Sí" : "No" ?></td>

                                <td>
                                    <?= $bovino["Peso"] !== null
                                        ? number_format((float) $bovino["Peso"], 2)
                                        : "Pendiente" ?>
                                </td>

                                <td>
                                    <?php if (
                                        $bovino["Peso"] !== null
                                        && $estado === "Recibido"
                                    ): ?>
                                        $<?= number_format((float) $bovino["Precio_Compra"], 2) ?>
                                    <?php else: ?>
                                        Pendiente
                                    <?php endif; ?>
                                </td>

                                <td><?= htmlspecialchars($bovino["No_Reemo"], ENT_QUOTES, "UTF-8") ?></td>
                                <td><?= htmlspecialchars($nombreCategoria, ENT_QUOTES, "UTF-8") ?></td>

                                <td>
                                    <span class="estado <?= $claseEstado ?>">
                                        <?= htmlspecialchars($estado, ENT_QUOTES, "UTF-8") ?>
                                    </span>
                                </td>

                                <td>
                                    <?= htmlspecialchars(
                                        $bovino["Observaciones"] ?? "",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <p>No hay bovinos registrados.</p>

        <?php endif; ?>
    </section>

    <p><a href="panel.php">Volver al panel principal</a></p>

</main>

<script>
const selectorGuia = document.getElementById("no_reemo");
const selectorSexo = document.getElementById("sexo");
const entradaEdad = document.getElementById("edad");
const selectorCastrado = document.getElementById("castrado");
const vistaCategoria = document.getElementById("categoria-preview");
const botonRegistrar = document.getElementById("boton-registrar");

function actualizarGuia() {
    const opcion = selectorGuia.options[selectorGuia.selectedIndex];

    if (!opcion || !opcion.value) {
        document.getElementById("esperados").textContent = "—";
        document.getElementById("registrados").textContent = "—";
        document.getElementById("pendientes").textContent = "—";
        document.getElementById("precio-guia").textContent = "—";

        const barra = document.getElementById("barra-progreso");
        barra.value = 0;
        barra.max = 1;

        botonRegistrar.disabled = true;
        return;
    }

    const esperados = Number(opcion.dataset.esperados);
    const registrados = Number(opcion.dataset.registrados);
    const pendientes = Number(opcion.dataset.pendientes);
    const precio = Number(opcion.dataset.precio);

    document.getElementById("esperados").textContent = esperados;
    document.getElementById("registrados").textContent = registrados;
    document.getElementById("pendientes").textContent = pendientes;
    document.getElementById("precio-guia").textContent =
        precio.toLocaleString("es-MX", {
            style: "currency",
            currency: "MXN"
        });

    const barra = document.getElementById("barra-progreso");
    barra.max = Math.max(1, esperados);
    barra.value = Math.min(registrados, esperados);

    botonRegistrar.disabled = pendientes <= 0;
}

function actualizarCategoria() {
    const sexo = selectorSexo.value;
    const edad = Number(entradaEdad.value);
    const castrado = selectorCastrado.value === "1";

    if (entradaEdad.value === "" || edad < 0 || !Number.isInteger(edad)) {
        vistaCategoria.textContent = "Completa una edad válida";
        return;
    }

    let categoria;

    if (sexo === "Macho") {
        if (edad <= 18) {
            categoria = castrado ? "Novillo" : "Torete";
        } else {
            categoria = castrado ? "Buey" : "Toro";
        }
    } else {
        categoria = edad <= 18 ? "Vaquilla" : "Vaca";

        if (castrado) {
            categoria += " (castrada)";
        }
    }

    vistaCategoria.textContent = categoria;
}

if (selectorGuia) {
    selectorGuia.addEventListener("change", actualizarGuia);
    selectorSexo.addEventListener("change", actualizarCategoria);
    entradaEdad.addEventListener("input", actualizarCategoria);
    selectorCastrado.addEventListener("change", actualizarCategoria);

    actualizarGuia();
    actualizarCategoria();
}
</script>

</body>
</html>
