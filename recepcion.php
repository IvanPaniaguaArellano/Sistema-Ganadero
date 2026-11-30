<?php
session_start();

require_once __DIR__ . "/config/conexion.php";

if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

function calcularDosisIvomecMl(float $pesoKg): float {
    if ($pesoKg <= 0) {
        return 0.0;
    }
    return round($pesoKg / 50.0, 2);
}

function generarReportesIngresoRecibido(
    PDO $conexion,
    string $numArete,
    int $idUsuario,
    string $fechaReporte,
    float $pesoKg = 0.0
): array {
    $dosisIvomec = calcularDosisIvomecMl($pesoKg);
    $textoDosis = $dosisIvomec > 0
        ? " — Dosis Ivomec 1% (1 mL/50 kg, vía SC): " . number_format($dosisIvomec, 2) . " mL (Peso: " . number_format($pesoKg, 2) . " kg)"
        : " — Dosis Ivomec 1%: 1 mL por cada 50 kg vía SC";

    $protocolos = [
        [
            'clave_protocolo' => 'Desparasitación',
            'Tipo_Reporte'    => 'Otro',
            'Sintomas'        => 'Ingreso de bovino recibido — Protocolo: Desparasitación (Ivomec)',
            'Diagnostico'     => 'Desparasitación inicial automática al recibir' . $textoDosis,
            'Gravedad'        => 'Leve',
            'Estado'          => 'Pendiente',
        ],
        [
            'clave_protocolo' => 'Implante',
            'Tipo_Reporte'    => 'Otro',
            'Sintomas'        => 'Ingreso de bovino recibido — Protocolo: Implante',
            'Diagnostico'     => 'Aplicación de implante inicial automática al recibir',
            'Gravedad'        => 'Leve',
            'Estado'          => 'Pendiente',
        ],
    ];

    $creados = [];
    $stmtExiste = $conexion->prepare(
        "SELECT 1
         FROM Reportes_Veterinarios
         WHERE Num_Arete = ?
           AND (
               Tipo_Reporte = ?
               OR Diagnostico LIKE ?
               OR Sintomas LIKE ?
           )
         LIMIT 1"
    );
    $stmtInsert = $conexion->prepare(
        "INSERT INTO Reportes_Veterinarios (
            Num_Arete, ID_Usuario, Fecha_Reporte, Tipo_Reporte,
            Sintomas, Diagnostico, Gravedad, Estado
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );

    foreach ($protocolos as $rep) {
        $likeProtocolo = '%' . $rep['clave_protocolo'] . '%';
        $stmtExiste->execute([
            $numArete,
            $rep['clave_protocolo'],
            $likeProtocolo,
            $likeProtocolo,
        ]);

        if ($stmtExiste->fetchColumn() !== false) {
            continue;
        }

        try {
            $stmtInsert->execute([
                $numArete,
                $idUsuario,
                $fechaReporte,
                $rep['Tipo_Reporte'],
                $rep['Sintomas'],
                $rep['Diagnostico'],
                $rep['Gravedad'],
                $rep['Estado'],
            ]);
            $creados[] = $rep['clave_protocolo'];
        } catch (PDOException $eRep) {
            if ($eRep->getCode() !== '23000') {
                throw $eRep;
            }
        }
    }

    return $creados;
}

$mensaje = "";
$error = "";

// Procesar formularios
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $accion = $_POST["accion"] ?? "";
    $arete = trim($_POST["num_arete"] ?? "");
    $observaciones = trim($_POST["observaciones"] ?? "");

    if (!preg_match('/^[0-9]{10}$/', $arete)) {
        $error = "El número de arete no es válido.";
    } elseif (strlen($observaciones) > 255) {
        $error = "Las observaciones no pueden superar 255 caracteres.";
    } else {
        try {
            $conexion->beginTransaction();

            $consulta = $conexion->prepare(
                "SELECT b.Num_Arete,
                        b.Peso,
                        b.Estado_Recepcion,
                        b.Precio_Compra,
                        b.Fecha_Recepcion,
                        g.Precio_Kg,
                        g.fecha_compra
                 FROM Compra_Bobinos b
                 INNER JOIN GuiaTransito g
                    ON g.No_Reemo = b.No_Reemo
                 WHERE b.Num_Arete = ?
                 FOR UPDATE"
            );

            $consulta->execute([$arete]);
            $bovino = $consulta->fetch(PDO::FETCH_ASSOC);

            if (!$bovino) {
                throw new RuntimeException(
                    "No se encontró el bovino seleccionado."
                );
            }

            $fechaGuia = !empty($bovino["fecha_compra"])
                ? $bovino["fecha_compra"]
                : date("Y-m-d");

            if ($accion === "editar_arete") {
                if ($bovino["Estado_Recepcion"] !== "Pendiente de arete") {
                    throw new RuntimeException(
                        "Solo se pueden editar bovinos con estado Pendiente de arete."
                    );
                }

                $nuevoEstado = $_POST["nuevo_estado"] ?? "";
                $estadosPermitidos = ["Recibido", "Devuelto"];

                if (!in_array($nuevoEstado, $estadosPermitidos, true)) {
                    throw new RuntimeException(
                        "Selecciona Recibido o Devuelto."
                    );
                }

                $pesoTexto = trim($_POST["peso"] ?? "");
                $peso = null;

                if ($nuevoEstado === "Recibido") {
                    if (
                        $pesoTexto === "" ||
                        !is_numeric($pesoTexto) ||
                        !is_finite((float) $pesoTexto) ||
                        (float) $pesoTexto <= 0 ||
                        (float) $pesoTexto > 999999
                    ) {
                        throw new RuntimeException(
                            "Para aceptar al bovino, ingresa un peso válido mayor que cero."
                        );
                    }

                    $peso = (float) $pesoTexto;
                } elseif ($pesoTexto !== "") {
                    if (
                        !is_numeric($pesoTexto) ||
                        !is_finite((float) $pesoTexto) ||
                        (float) $pesoTexto <= 0 ||
                        (float) $pesoTexto > 999999
                    ) {
                        throw new RuntimeException(
                            "El peso debe ser mayor que cero o dejarse vacío."
                        );
                    }

                    $peso = (float) $pesoTexto;
                }

                $reportesCreados = [];

                if ($nuevoEstado === "Recibido") {
                    $costo = round(
                        $peso * (float) $bovino["Precio_Kg"],
                        2
                    );

                    $actualizar = $conexion->prepare(
                        "UPDATE Compra_Bobinos
                         SET Peso = :peso,
                             Precio_Compra = :costo,
                             Observaciones = :observaciones,
                             Estado_Recepcion = 'Recibido',
                             Fecha_Recepcion = :fecha_recepcion
                         WHERE Num_Arete = :arete
                           AND Estado_Recepcion = 'Pendiente de arete'"
                    );

                    $actualizar->execute([
                        ":peso" => $peso,
                        ":costo" => $costo,
                        ":observaciones" => $observaciones !== "" ? $observaciones : null,
                        ":fecha_recepcion" => $fechaGuia,
                        ":arete" => $arete
                    ]);

                    if ($actualizar->rowCount() !== 1) {
                        throw new RuntimeException(
                            "No se pudo actualizar el bovino. Recarga la página e inténtalo de nuevo."
                        );
                    }

                    $reportesCreados = generarReportesIngresoRecibido(
                        $conexion,
                        $arete,
                        (int) $_SESSION["id_usuario"],
                        $fechaGuia,
                        $peso
                    );
                } else {
                    $pesoFinal = $peso !== null ? $peso : $bovino["Peso"];

                    $actualizar = $conexion->prepare(
                        "UPDATE Compra_Bobinos
                         SET Peso = :peso,
                             Observaciones = :observaciones,
                             Estado_Recepcion = 'Devuelto'
                         WHERE Num_Arete = :arete
                           AND Estado_Recepcion = 'Pendiente de arete'"
                    );

                    $actualizar->execute([
                        ":peso" => $pesoFinal,
                        ":observaciones" => $observaciones !== "" ? $observaciones : null,
                        ":arete" => $arete
                    ]);

                    if ($actualizar->rowCount() !== 1) {
                        throw new RuntimeException(
                            "No se pudo actualizar el bovino. Recarga la página e inténtalo de nuevo."
                        );
                    }
                }

                $conexion->commit();

                if ($nuevoEstado === "Recibido") {
                    $dosisIvomec = calcularDosisIvomecMl($peso);
                    $mensaje = "Bovino aceptado correctamente. Costo registrado: $" .
                        number_format($costo, 2) . " MXN (Fecha de recepción: " . $fechaGuia . ").";
                    if (!empty($reportesCreados)) {
                        $mensaje .= " Reportes veterinarios generados: " . implode(" y ", $reportesCreados) .
                            " (Dosis sugerida Ivomec: " . number_format($dosisIvomec, 2) . " mL).";
                    }
                } else {
                    $mensaje = "El bovino se marcó como devuelto correctamente.";
                }
            } elseif ($accion === "recepcion_normal") {
                if ($bovino["Estado_Recepcion"] !== "Pendiente de recepción") {
                    throw new RuntimeException(
                        "Este bovino ya fue procesado y no se puede registrar nuevamente desde la recepción normal."
                    );
                }

                $pesoTexto = trim($_POST["peso"] ?? "");
                $estado = $_POST["estado_recepcion"] ?? "";

                $estadosPermitidos = [
                    "Recibido",
                    "Devuelto",
                    "Pendiente de arete",
                    "Muerto",
                    "Quebrado"
                ];

                if (
                    $pesoTexto === "" ||
                    !is_numeric($pesoTexto) ||
                    !is_finite((float) $pesoTexto) ||
                    (float) $pesoTexto <= 0 ||
                    (float) $pesoTexto > 999999
                ) {
                    throw new RuntimeException(
                        "Ingresa un peso válido mayor que cero."
                    );
                }

                if (!in_array($estado, $estadosPermitidos, true)) {
                    throw new RuntimeException(
                        "Selecciona un estado de recepción válido."
                    );
                }

                $peso = (float) $pesoTexto;
                $costo = 0.00;
                $fechaRecepcionGuardar = $estado === "Recibido"
                    ? $fechaGuia
                    : ($bovino["Fecha_Recepcion"] ?? null);

                if ($estado === "Recibido") {
                    $costo = round(
                        $peso * (float) $bovino["Precio_Kg"],
                        2
                    );
                }

                $actualizar = $conexion->prepare(
                    "UPDATE Compra_Bobinos
                     SET Peso = :peso,
                         Precio_Compra = :costo,
                         Observaciones = :observaciones,
                         Estado_Recepcion = :estado,
                         Fecha_Recepcion = :fecha_recepcion
                     WHERE Num_Arete = :arete
                       AND Estado_Recepcion = 'Pendiente de recepción'"
                );

                $actualizar->execute([
                    ":peso" => $peso,
                    ":costo" => $costo,
                    ":observaciones" => $observaciones !== "" ? $observaciones : null,
                    ":estado" => $estado,
                    ":fecha_recepcion" => $fechaRecepcionGuardar,
                    ":arete" => $arete
                ]);

                if ($actualizar->rowCount() !== 1) {
                    throw new RuntimeException(
                        "No se pudo actualizar la recepción del bovino."
                    );
                }

                $reportesCreados = [];
                if ($estado === "Recibido") {
                    $reportesCreados = generarReportesIngresoRecibido(
                        $conexion,
                        $arete,
                        (int) $_SESSION["id_usuario"],
                        (string) $fechaRecepcionGuardar,
                        $peso
                    );
                }

                $conexion->commit();

                $mensaje = "La recepción del bovino " . $arete .
                    " se registró correctamente.";

                if ($estado === "Recibido") {
                    $dosisIvomec = calcularDosisIvomecMl($peso);
                    $mensaje .= " Costo del animal: $" .
                        number_format($costo, 2) . " MXN (Fecha de recepción: " . $fechaGuia . ").";
                    if (!empty($reportesCreados)) {
                        $mensaje .= " Reportes veterinarios generados: " . implode(" y ", $reportesCreados) .
                            " (Dosis sugerida Ivomec: " . number_format($dosisIvomec, 2) . " mL).";
                    }
                }

                if ($observaciones !== "") {
                    $mensaje .= " Recuerda notificar al veterinario sobre las observaciones.";
                }
            } else {
                throw new RuntimeException(
                    "La acción solicitada no es válida."
                );
            }
        } catch (RuntimeException $e) {
            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $error = $e->getMessage();
        } catch (PDOException $e) {
            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $error = "Ocurrió un error al guardar los cambios. Verifica la base de datos e inténtalo nuevamente.";
        }
    }
}

// Buscador
$busqueda = trim($_GET["buscar"] ?? "");
$termino = "%" . $busqueda . "%";

$sql = "
    SELECT
        b.Num_Arete,
        b.Sexo,
        b.edad,
        b.Peso,
        b.Precio_Compra,
        b.No_Reemo,
        c.Categoria,
        g.fecha_compra
    FROM Compra_Bobinos b
    INNER JOIN Categoria c
        ON c.ID_Categoria = b.ID_Categoria
    INNER JOIN GuiaTransito g
        ON g.No_Reemo = b.No_Reemo
    WHERE b.Estado_Recepcion = 'Pendiente de recepción'
";

$parametros = [];

if ($busqueda !== "") {
    $sql .= " AND (
        b.Num_Arete LIKE :arete
        OR b.Sexo LIKE :sexo
        OR c.Categoria LIKE :categoria
        OR b.No_Reemo LIKE :guia
    )";

    $parametros = [
        ":arete" => $termino,
        ":sexo" => $termino,
        ":categoria" => $termino,
        ":guia" => $termino
    ];
}

$sql .= " ORDER BY b.Num_Arete";

$consulta = $conexion->prepare($sql);
$consulta->execute($parametros);
$bovinos = $consulta->fetchAll(PDO::FETCH_ASSOC);

$sqlAretes = "
    SELECT
        b.Num_Arete,
        b.Sexo,
        b.edad,
        b.Peso,
        b.Precio_Compra,
        b.Observaciones,
        b.No_Reemo,
        c.Categoria,
        g.Precio_Kg,
        g.fecha_compra
    FROM Compra_Bobinos b
    INNER JOIN Categoria c
        ON c.ID_Categoria = b.ID_Categoria
    INNER JOIN GuiaTransito g
        ON g.No_Reemo = b.No_Reemo
    WHERE b.Estado_Recepcion = 'Pendiente de arete'
";

$parametrosAretes = [];

if ($busqueda !== "") {
    $sqlAretes .= " AND (
        b.Num_Arete LIKE :arete
        OR b.Sexo LIKE :sexo
        OR c.Categoria LIKE :categoria
        OR b.No_Reemo LIKE :guia
    )";

    $parametrosAretes = [
        ":arete" => $termino,
        ":sexo" => $termino,
        ":categoria" => $termino,
        ":guia" => $termino
    ];
}

$sqlAretes .= " ORDER BY b.Num_Arete";

$consulta = $conexion->prepare($sqlAretes);
$consulta->execute($parametrosAretes);
$bovinosArete = $consulta->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recepción de bovinos | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<main class="contenedor">

    <h1>Recepción de bovinos</h1>

    <p>
        Registra la recepción de los animales y resuelve los casos
        que quedaron pendientes de arete. Al aceptar un bovino, su fecha de
        recepción toma la fecha de la guía de tránsito asociada y se generan
        automáticamente los reportes iniciales de Desparasitación (Ivomec 1 mL/50 kg) e Implante.
    </p>

    <?php if ($mensaje !== ""): ?>
        <p role="status" class="estado estado-recibido">
            <?= htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8") ?>
        </p>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <p role="alert" class="estado estado-devuelto">
            <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
        </p>
    <?php endif; ?>

    <section>
        <h2>Buscar bovinos</h2>

        <form method="GET" action="recepcion.php" class="formulario-admin">
            <label for="buscar">Buscar por arete, sexo, categoría o guía</label>

            <input
                type="search"
                id="buscar"
                name="buscar"
                placeholder="Escribe para buscar..."
                value="<?= htmlspecialchars($busqueda, ENT_QUOTES, "UTF-8") ?>"
            >

            <button type="submit" class="boton">Buscar</button>

            <a href="recepcion.php" class="boton-secundario">
                Limpiar búsqueda
            </a>
        </form>
    </section>

    <section>
        <h2>Recepción normal</h2>

        <?php if (count($bovinos) > 0): ?>
            <div class="tabla-contenedor">
                <table class="tabla">
                    <thead>
                        <tr>
                            <th>Arete</th>
                            <th>Sexo</th>
                            <th>Edad</th>
                            <th>Categoría</th>
                            <th>Guía</th>
                            <th>Fecha guía</th>
                            <th>Precio/kg</th>
                            <th>Registrar recepción</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bovinos as $bovino): ?>
                        <?php $idCampo = htmlspecialchars(
                            $bovino["Num_Arete"],
                            ENT_QUOTES,
                            "UTF-8"
                        ); ?>

                        <tr>
                            <td><?= $idCampo ?></td>
                            <td><?= htmlspecialchars($bovino["Sexo"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= (int) $bovino["edad"] ?> meses</td>
                            <td><?= htmlspecialchars($bovino["Categoria"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= htmlspecialchars($bovino["No_Reemo"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= htmlspecialchars($bovino["fecha_compra"] ?? "-", ENT_QUOTES, "UTF-8") ?></td>
                            <td>Se calcula al aceptar</td>
                            <td>
                                <form method="POST" action="recepcion.php" class="formulario-admin">
                                    <input type="hidden" name="accion" value="recepcion_normal">
                                    <input type="hidden" name="num_arete" value="<?= $idCampo ?>">

                                    <label for="peso_<?= $idCampo ?>">Peso (kg)</label>
                                    <input
                                        type="number"
                                        id="peso_<?= $idCampo ?>"
                                        name="peso"
                                        min="0.01"
                                        max="999999"
                                        step="0.01"
                                        required
                                    >

                                    <label for="obs_<?= $idCampo ?>">Observaciones</label>
                                    <textarea
                                        id="obs_<?= $idCampo ?>"
                                        name="observaciones"
                                        maxlength="255"
                                        rows="2"
                                        placeholder="Opcional"
                                    ></textarea>

                                    <label for="estado_<?= $idCampo ?>">Estado</label>
                                    <select
                                        id="estado_<?= $idCampo ?>"
                                        name="estado_recepcion"
                                        required
                                    >
                                        <option value="Recibido">Recibido</option>
                                        <option value="Devuelto">Devuelto</option>
                                        <option value="Pendiente de arete">Pendiente de arete</option>
                                        <option value="Muerto">Muerto</option>
                                        <option value="Quebrado">Quebrado</option>
                                    </select>

                                    <button type="submit" class="boton">
                                        Guardar recepción
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No hay bovinos pendientes de recepción que coincidan con la búsqueda.</p>
        <?php endif; ?>
    </section>

    <section>
        <h2>Bovinos pendientes de arete</h2>
        <p>
            En esta sección puedes resolver el caso de cada animal.
            Solo estos registros permiten elegir entre aceptarlo o devolverlo.
        </p>

        <?php if (count($bovinosArete) > 0): ?>
            <div class="tabla-contenedor">
                <table class="tabla">
                    <thead>
                        <tr>
                            <th>Arete</th>
                            <th>Sexo</th>
                            <th>Edad</th>
                            <th>Categoría</th>
                            <th>Guía</th>
                            <th>Fecha guía</th>
                            <th>Peso actual</th>
                            <th>Resolver</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bovinosArete as $bovino): ?>
                        <?php $idCampo = htmlspecialchars(
                            $bovino["Num_Arete"],
                            ENT_QUOTES,
                            "UTF-8"
                        ); ?>

                        <tr>
                            <td><?= $idCampo ?></td>
                            <td><?= htmlspecialchars($bovino["Sexo"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= (int) $bovino["edad"] ?> meses</td>
                            <td><?= htmlspecialchars($bovino["Categoria"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= htmlspecialchars($bovino["No_Reemo"], ENT_QUOTES, "UTF-8") ?></td>
                            <td><?= htmlspecialchars($bovino["fecha_compra"] ?? "-", ENT_QUOTES, "UTF-8") ?></td>
                            <td>
                                <?= $bovino["Peso"] !== null
                                    ? number_format((float) $bovino["Peso"], 2) . " kg"
                                    : "Sin peso" ?>
                            </td>
                            <td>
                                <form method="POST" action="recepcion.php" class="formulario-admin">
                                    <input type="hidden" name="accion" value="editar_arete">
                                    <input type="hidden" name="num_arete" value="<?= $idCampo ?>">

                                    <label for="peso_arete_<?= $idCampo ?>">
                                        Peso final (kg)
                                    </label>
                                    <input
                                        type="number"
                                        id="peso_arete_<?= $idCampo ?>"
                                        name="peso"
                                        min="0.01"
                                        max="999999"
                                        step="0.01"
                                        value="<?= $bovino["Peso"] !== null
                                            ? htmlspecialchars((string) $bovino["Peso"], ENT_QUOTES, "UTF-8")
                                            : "" ?>"
                                    >

                                    <label for="obs_arete_<?= $idCampo ?>">
                                        Observaciones
                                    </label>
                                    <textarea
                                        id="obs_arete_<?= $idCampo ?>"
                                        name="observaciones"
                                        maxlength="255"
                                        rows="2"
                                        placeholder="Motivo de devolución o detalles"
                                    ><?= htmlspecialchars($bovino["Observaciones"] ?? "", ENT_QUOTES, "UTF-8") ?></textarea>

                                    <label for="nuevo_estado_<?= $idCampo ?>">
                                        Decisión
                                    </label>
                                    <select
                                        id="nuevo_estado_<?= $idCampo ?>"
                                        name="nuevo_estado"
                                        required
                                    >
                                        <option value="Recibido">Aceptar bovino</option>
                                        <option value="Devuelto">Devolver bovino</option>
                                    </select>

                                    <button type="submit" class="boton">
                                        Guardar decisión
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No hay bovinos pendientes de arete.</p>
        <?php endif; ?>
    </section>

    <p><a href="panel.php">Volver al panel principal</a></p>

</main>

</body>
</html>