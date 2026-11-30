<?php
session_start();

require_once __DIR__ . "/config/conexion.php";
require_once __DIR__ . "/includes/seguridad.php";

// Verificar que exista una sesión iniciada.
if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

// Solo Propietario y Administrador pueden editar usuarios.
$rolActual = $_SESSION["rol"] ?? "";

if (!in_array($rolActual, ["Propietario", "Administrador"], true)) {
    http_response_code(403);
    exit("No tienes permiso para editar usuarios.");
}

// Obtener el ID del usuario que se va a editar.
$idEditar = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$idEditar || $idEditar < 1) {
    header("Location: usuarios.php");
    exit;
}

// Consultar la información del usuario.
$consulta = $conexion->prepare("
    SELECT
        u.id_usuario,
        u.nombre_completo,
        u.usuario,
        u.correo,
        u.activo,
        u.id_rol,
        r.nombre AS rol
    FROM usuarios u
    INNER JOIN roles r ON u.id_rol = r.id_rol
    WHERE u.id_usuario = :id
");

$consulta->execute(["id" => $idEditar]);
$usuarioEditar = $consulta->fetch(PDO::FETCH_ASSOC);

if (!$usuarioEditar) {
    header("Location: usuarios.php");
    exit;
}

// El Administrador no puede modificar cuentas superiores.
if (
    $rolActual === "Administrador" &&
    in_array(
        $usuarioEditar["rol"],
        ["Propietario", "Administrador"],
        true
    )
) {
    http_response_code(403);
    exit("No puedes modificar esta cuenta.");
}

// Consultar roles disponibles.
$consultaRoles = $conexion->query("
    SELECT id_rol, nombre
    FROM roles
    ORDER BY id_rol
");

$rolesDisponibles = $consultaRoles->fetchAll(PDO::FETCH_ASSOC);

// Valores iniciales del formulario.
$errores = [];
$nombre = $usuarioEditar["nombre_completo"];
$usuarioNombre = $usuarioEditar["usuario"];
$correo = $usuarioEditar["correo"] ?? "";

// Crear token CSRF.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Procesar el formulario.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Validar token CSRF.
    $tokenRecibido = $_POST["csrf_token"] ?? "";

    if (
        !is_string($tokenRecibido) ||
        !hash_equals($_SESSION["csrf_token"], $tokenRecibido)
    ) {
        $errores[] = "La solicitud no es válida. Recarga la página.";
    }

    // Recibir los datos.
    $nombre = trim($_POST["nombre_completo"] ?? "");
    $usuarioNombre = trim($_POST["usuario"] ?? "");
    $correo = trim($_POST["correo"] ?? "");
    $nuevaContrasena = $_POST["nueva_contrasena"] ?? "";
    $activo = $_POST["activo"] ?? "";

    $idRolNuevo = filter_input(
        INPUT_POST,
        "id_rol",
        FILTER_VALIDATE_INT
    );

    $rolNuevo = false;

    // Validar el rol seleccionado.
    if (!$idRolNuevo || $idRolNuevo < 1) {
        $errores[] = "Debes seleccionar un rol válido.";
    } else {
        $consultaRol = $conexion->prepare("
            SELECT nombre
            FROM roles
            WHERE id_rol = :id
        ");

        $consultaRol->execute(["id" => $idRolNuevo]);
        $rolNuevo = $consultaRol->fetchColumn();

        if ($rolNuevo === false) {
            $errores[] = "El rol seleccionado no existe.";
        } elseif (
            $rolActual === "Administrador" &&
            in_array(
                $rolNuevo,
                ["Propietario", "Administrador"],
                true
            )
        ) {
            $errores[] = "No puedes asignar ese rol.";
        }
    }

    // Impedir que el usuario cambie su propio rol.
    if (
        $idRolNuevo &&
        $idEditar === (int) $_SESSION["id_usuario"] &&
        $idRolNuevo !== (int) $usuarioEditar["id_rol"]
    ) {
        $errores[] = "No puedes cambiar tu propio rol.";
    }

    // Validar estado de la cuenta.
    if (!in_array($activo, ["0", "1"], true)) {
        $errores[] = "Debes seleccionar un estado válido.";
    }

    // Impedir desactivar la cuenta propia.
    if (
        $idEditar === (int) $_SESSION["id_usuario"] &&
        $activo === "0"
    ) {
        $errores[] = "No puedes desactivar tu propia cuenta.";
    }

    // Validar nombre completo.
    if ($nombre === "" || mb_strlen($nombre) > 120) {
        $errores[] =
            "El nombre es obligatorio y no debe superar 120 caracteres.";
    }

    // Validar nombre de usuario.
    if (
        $usuarioNombre === "" ||
        mb_strlen($usuarioNombre) > 50 ||
        !preg_match('/^[a-zA-Z0-9_.-]+$/', $usuarioNombre)
    ) {
        $errores[] =
            "El usuario es obligatorio y solo puede contener letras, números, puntos, guiones y guiones bajos.";
    }

    // Validar correo electrónico.
    if (
        $correo !== "" &&
        (
            mb_strlen($correo) > 120 ||
            !filter_var($correo, FILTER_VALIDATE_EMAIL)
        )
    ) {
        $errores[] = "El correo electrónico no es válido.";
    }

    // Validar contraseña nueva.
    if (
        !is_string($nuevaContrasena) ||
        (
            $nuevaContrasena !== "" &&
            strlen($nuevaContrasena) < 8
        )
    ) {
        $errores[] =
            "La nueva contraseña debe tener al menos 8 caracteres.";
    }

    // Comprobar que usuario y correo no pertenezcan a otra cuenta.
    if (count($errores) === 0) {
        $consulta = $conexion->prepare("
            SELECT id_usuario
            FROM usuarios
            WHERE (usuario = :usuario OR correo = :correo)
              AND id_usuario <> :id
            LIMIT 1
        ");

        $consulta->execute([
            "usuario" => $usuarioNombre,
            "correo" => $correo !== "" ? $correo : null,
            "id" => $idEditar
        ]);

        if ($consulta->fetch()) {
            $errores[] =
                "El nombre de usuario o el correo ya están registrados.";
        }
    }

    // Guardar los cambios si no hay errores.
    if (count($errores) === 0) {

        // Actualizar contraseña únicamente si se proporcionó una nueva.
        if ($nuevaContrasena !== "") {
            $hash = password_hash(
                $nuevaContrasena,
                PASSWORD_DEFAULT
            );

            $consulta = $conexion->prepare("
                UPDATE usuarios
                SET nombre_completo = :nombre,
                    usuario = :usuario,
                    correo = :correo,
                    contrasena = :contrasena,
                    activo = :activo,
                    id_rol = :id_rol
                WHERE id_usuario = :id
            ");

            $consulta->execute([
                "nombre" => $nombre,
                "usuario" => $usuarioNombre,
                "correo" => $correo !== "" ? $correo : null,
                "contrasena" => $hash,
                "activo" => (int) $activo,
                "id_rol" => $idRolNuevo,
                "id" => $idEditar
            ]);
        } else {
            $consulta = $conexion->prepare("
                UPDATE usuarios
                SET nombre_completo = :nombre,
                    usuario = :usuario,
                    correo = :correo,
                    activo = :activo,
                    id_rol = :id_rol
                WHERE id_usuario = :id
            ");

            $consulta->execute([
                "nombre" => $nombre,
                "usuario" => $usuarioNombre,
                "correo" => $correo !== "" ? $correo : null,
                "activo" => (int) $activo,
                "id_rol" => $idRolNuevo,
                "id" => $idEditar
            ]);
        }

        // Registrar cambios en la bitácora.
        $rolAnterior = (string) $usuarioEditar["rol"];
        $estadoAnterior = (int) $usuarioEditar["activo"];

        $cambios = [];
        $acciones = [];

        // Detectar cambio de rol.
        if ($rolAnterior !== (string) $rolNuevo) {
            $acciones[] = "Cambio de rol";
            $cambios[] =
                "Rol anterior: " . $rolAnterior .
                "; nuevo rol: " . $rolNuevo;
        }

        // Detectar cambio de estado.
        if ($estadoAnterior !== (int) $activo) {
            $acciones[] = ((int) $activo === 1)
                ? "Activación de usuario"
                : "Desactivación de usuario";

            $cambios[] =
                "Estado anterior: " .
                ($estadoAnterior === 1 ? "Activo" : "Inactivo") .
                "; nuevo estado: " .
                ((int) $activo === 1 ? "Activo" : "Inactivo");
        }

        // Detectar cambio de contraseña.
        if ($nuevaContrasena !== "") {
            $acciones[] = "Cambio de contraseña";
            $cambios[] = "Se actualizó la contraseña de la cuenta.";
        }

        // Registrar edición general si no hubo cambios anteriores detectados.
        if (count($cambios) === 0) {
            $acciones[] = "Edición de usuario";
            $cambios[] = "Se actualizaron los datos de la cuenta.";
        }

        $consultaActividad = $conexion->prepare("
            INSERT INTO actividad
                (id_usuario, accion, descripcion)
            VALUES
                (:id_usuario, :accion, :descripcion)
        ");

        $consultaActividad->execute([
            "id_usuario" => $_SESSION["id_usuario"],
            "accion" => implode(" y ", $acciones),
            "descripcion" =>
                "Cuenta ID " . $idEditar . ". " .
                implode(". ", $cambios)
        ]);

        // Actualizar datos de sesión si se editó la cuenta propia.
        if ($idEditar === (int) $_SESSION["id_usuario"]) {
            $_SESSION["nombre"] = $nombre;
            $_SESSION["usuario"] = $usuarioNombre;
        }

        // Renovar token después de guardar correctamente.
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

        header("Location: usuarios.php?editado=1");
        exit;
    }
}

// Escapar datos antes de mostrarlos en HTML.
function escaparEdicion($valor): string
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

    <title>Editar usuario | SistemaGanadero</title>

    <link rel="stylesheet" href="public/estilos.css">
</head>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<body>

<header class="panel-encabezado">
    <div class="contenedor navegacion">

        <a class="marca" href="panel.php">
            <span class="marca-icono">🐄</span>
            <span>SistemaGanadero</span>
        </a>

        <a class="boton boton-secundario" href="usuarios.php">
            ← Volver a usuarios
        </a>

    </div>
</header>

<main class="panel-contenido">
    <div class="contenedor">

        <section class="panel-titulo">
            <span class="etiqueta">Administración</span>
            <h1>Editar usuario</h1>
            <p>Actualiza la información de la cuenta seleccionada.</p>
        </section>

        <?php if (count($errores) > 0): ?>
            <div class="mensaje-error">
                <ul>
                    <?php foreach ($errores as $error): ?>
                        <li><?= escaparEdicion($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <section class="tarjeta formulario-admin">

            <form
                method="POST"
                action="editar_usuario.php?id=<?= (int) $idEditar ?>"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escaparEdicion($_SESSION["csrf_token"]) ?>"
                >

                <div class="formulario-grid">

                    <div class="campo">
                        <label for="nombre_completo">Nombre completo</label>

                        <input
                            type="text"
                            id="nombre_completo"
                            name="nombre_completo"
                            maxlength="120"
                            value="<?= escaparEdicion($nombre) ?>"
                            required
                        >
                    </div>

                    <div class="campo">
                        <label for="usuario">Nombre de usuario</label>

                        <input
                            type="text"
                            id="usuario"
                            name="usuario"
                            maxlength="50"
                            pattern="[a-zA-Z0-9_.-]+"
                            value="<?= escaparEdicion($usuarioNombre) ?>"
                            required
                        >
                    </div>

                    <div class="campo">
                        <label for="correo">Correo electrónico</label>

                        <input
                            type="email"
                            id="correo"
                            name="correo"
                            maxlength="120"
                            value="<?= escaparEdicion($correo) ?>"
                        >
                    </div>

                    <div class="campo">
                        <label for="nueva_contrasena">Nueva contraseña</label>

                        <input
                            type="password"
                            id="nueva_contrasena"
                            name="nueva_contrasena"
                            minlength="8"
                            autocomplete="new-password"
                        >

                        <small>
                            Déjala vacía si no deseas cambiarla.
                        </small>
                    </div>

                </div>

                <div class="campo">
                    <label for="id_rol">Rol del usuario</label>

                    <select id="id_rol" name="id_rol" required>

                        <?php foreach ($rolesDisponibles as $rol): ?>

                            <?php
                            if (
                                $rolActual === "Administrador" &&
                                in_array(
                                    $rol["nombre"],
                                    ["Propietario", "Administrador"],
                                    true
                                )
                            ) {
                                continue;
                            }
                            ?>

                            <option
                                value="<?= (int) $rol["id_rol"] ?>"
                                <?= (int) $usuarioEditar["id_rol"] ===
                                    (int) $rol["id_rol"]
                                    ? "selected"
                                    : "" ?>
                            >
                                <?= escaparEdicion($rol["nombre"]) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="campo">
                    <label for="activo">Estado de la cuenta</label>

                    <select id="activo" name="activo" required>

                        <option
                            value="1"
                            <?= (int) $usuarioEditar["activo"] === 1
                                ? "selected"
                                : "" ?>
                        >
                            Activo
                        </option>

                        <option
                            value="0"
                            <?= (int) $usuarioEditar["activo"] === 0
                                ? "selected"
                                : "" ?>
                        >
                            Inactivo
                        </option>

                    </select>

                    <small>
                        Las cuentas inactivas no podrán iniciar sesión.
                    </small>
                </div>

                <button type="submit" class="boton">Guardar</button>
                <a href="usuarios.php" class="boton-secundario">Cancelar</a>
            </form>

        </section>

    </div>
</main>

<footer class="pie">
    SistemaGanadero · Administración de usuarios
</footer>

</body>
</html>