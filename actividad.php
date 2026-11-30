
<?php
session_start();

require_once __DIR__ . "/config/conexion.php";
require_once __DIR__ . "/includes/seguridad.php";

if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

// Solo propietario y administrador
$rolActual = $_SESSION["rol"] ?? "";

if (!in_array($rolActual, ["Propietario", "Administrador"], true)) {
    http_response_code(403);
    exit("No tienes permiso para consultar la bitácora.");
}

$busqueda = trim($_GET["q"] ?? "");

$sql = "
    SELECT a.id_actividad,
           a.accion,
           a.descripcion,
           a.fecha_hora,
           u.nombre_completo,
           u.usuario
    FROM actividad a
    LEFT JOIN usuarios u ON a.id_usuario = u.id_usuario
";

if ($busqueda !== "") {
    $sql .= "
        WHERE a.accion LIKE :accion
           OR a.descripcion LIKE :descripcion
           OR u.nombre_completo LIKE :nombre
           OR u.usuario LIKE :usuario
    ";
}

$sql .= " ORDER BY a.fecha_hora DESC, a.id_actividad DESC LIMIT 200";

$consulta = $conexion->prepare($sql);

if ($busqueda !== "") {
    $termino = "%" . $busqueda . "%";

    $consulta->bindValue(":accion", $termino);
    $consulta->bindValue(":descripcion", $termino);
    $consulta->bindValue(":nombre", $termino);
    $consulta->bindValue(":usuario", $termino);
}

$consulta->execute();
$actividades = $consulta->fetchAll();

function escapar($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bitácora de actividad | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<main class="panel-contenido">
    <div class="contenedor">

        <section class="panel-titulo">
            <span class="etiqueta">Supervisión</span>
            <h1>Bitácora de actividad</h1>
            <p>
                Consulta los accesos y las operaciones registradas
                en el sistema.
            </p>
        </section>

        <section class="tarjeta formulario-admin">
            <h2>Buscar actividad</h2>

            <form method="GET" action="actividad.php">
                <div class="campo">
                    <label for="q">
                        Usuario, acción o descripción
                    </label>

                    <input
                        type="search"
                        id="q"
                        name="q"
                        maxlength="100"
                        value="<?= escapar($busqueda) ?>"
                        placeholder="Ej. Inicio de sesión"
                    >
                </div>

                <button class="boton" type="submit">
                    Buscar
                </button>

                <a class="boton boton-secundario"
                   href="actividad.php">
                    Limpiar
                </a>
            </form>
        </section>

        <section class="panel-titulo">
            <h2>Movimientos registrados</h2>
            <p>
                Resultados encontrados: <?= count($actividades) ?>.
                Se muestran como máximo los 200 movimientos más recientes.
            </p>
        </section>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>Fecha y hora</th>
                        <th>Usuario</th>
                        <th>Acción</th>
                        <th>Descripción</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($actividades as $actividad): ?>
                        <tr>
                            <td>
                                <?= escapar($actividad["fecha_hora"]) ?>
                            </td>

                            <td>
                                <?= escapar(
                                    $actividad["nombre_completo"]
                                    ?? $actividad["usuario"]
                                    ?? "Usuario no disponible"
                                ) ?>
                            </td>

                            <td>
                                <span class="estado">
                                    <?= escapar($actividad["accion"]) ?>
                                </span>
                            </td>

                            <td>
                                <?= escapar($actividad["descripcion"]) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (count($actividades) === 0): ?>
                        <tr>
                            <td colspan="4">
                                No se encontraron registros de actividad.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    </div>
</main>

<footer class="pie">
    SistemaGanadero · Bitácora de actividad
</footer>

</body>
</html>