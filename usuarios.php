
<?php
session_start();

require_once __DIR__ . "/config/conexion.php";
require_once __DIR__ . "/includes/seguridad.php";

// Solo propietario y administrador pueden gestionar usuarios.
$rolActual = $_SESSION["rol"] ?? "";

if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}

if (!in_array($rolActual, ["Propietario", "Administrador"], true)) {
    http_response_code(403);
    exit("No tienes permiso para acceder a este módulo.");
}

// Crear token de seguridad para los formularios.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$mensaje = "";
$tipoMensaje = "exito";

// Procesar el registro de un usuario.
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $token)) {
        http_response_code(403);
        exit("Solicitud no válida. Recarga la página e inténtalo nuevamente.");
    }

    $nombre = trim($_POST["nombre"] ?? "");
    $usuario = trim($_POST["usuario"] ?? "");
    $correo = trim($_POST["correo"] ?? "");
    $contrasena = $_POST["contrasena"] ?? "";
    $idRol = filter_var(
        $_POST["id_rol"] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        $nombre === "" ||
        $usuario === "" ||
        !filter_var($correo, FILTER_VALIDATE_EMAIL) ||
        strlen($contrasena) < 10 ||
        !$idRol
    ) {
        $mensaje = "Verifica los campos. La contraseña debe tener al menos 10 caracteres.";
        $tipoMensaje = "error";
    } else {
        try {
            // Obtener el nombre del rol seleccionado.
            $consultaRol = $conexion->prepare(
                "SELECT id_rol, nombre FROM roles WHERE id_rol = ?"
            );
            $consultaRol->execute([$idRol]);
            $rolSeleccionado = $consultaRol->fetch();

            if (!$rolSeleccionado) {
                throw new RuntimeException("El rol seleccionado no existe.");
            }

            // Un administrador no puede crear otra cuenta administrativa
            // ni una cuenta de propietario.
            if (
                $rolActual === "Administrador" &&
                in_array(
                    $rolSeleccionado["nombre"],
                    ["Propietario", "Administrador"],
                    true
                )
            ) {
                $mensaje = "Como administrador, no puedes asignar ese rol.";
                $tipoMensaje = "error";
            } else {
                $hash = password_hash($contrasena, PASSWORD_DEFAULT);

                $insertar = $conexion->prepare(
                    "INSERT INTO usuarios
                    (nombre_completo, usuario, correo, contrasena, id_rol)
                    VALUES (?, ?, ?, ?, ?)"
                );

                $insertar->execute([
                    $nombre,
                    $usuario,
                    $correo,
                    $hash,
                    $idRol
                ]);

                $nuevoId = (int) $conexion->lastInsertId();

                $registro = $conexion->prepare(
                    "INSERT INTO actividad
                    (id_usuario, accion, descripcion)
                    VALUES (?, ?, ?)"
                );

                $registro->execute([
                    $_SESSION["id_usuario"],
                    "Registro de usuario",
                    "Se registró la cuenta con ID " . $nuevoId
                ]);

                $mensaje = "Usuario registrado correctamente.";
            }
        } catch (PDOException $error) {
            error_log("Error al registrar usuario: " . $error->getMessage());

            if ($error->getCode() === "23000") {
                $mensaje = "El nombre de usuario o correo ya está registrado.";
            } else {
                $mensaje = "No se pudo registrar el usuario.";
            }

            $tipoMensaje = "error";
        } catch (RuntimeException $error) {
            $mensaje = $error->getMessage();
            $tipoMensaje = "error";
        }
    }
}

// Obtener roles disponibles.
$consultaRoles = $conexion->query(
    "SELECT id_rol, nombre FROM roles ORDER BY nombre"
);
$roles = $consultaRoles->fetchAll();

// Los administradores no pueden asignar roles privilegiados.
if ($rolActual === "Administrador") {
    $roles = array_values(array_filter(
        $roles,
        fn($rol) => !in_array(
            $rol["nombre"],
            ["Propietario", "Administrador"],
            true
        )
    ));
}

// Consultar usuarios registrados.
$consultaUsuarios = $conexion->query(
    "SELECT u.id_usuario, u.nombre_completo, u.usuario,
            u.correo, u.activo, u.fecha_creacion, r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r ON u.id_rol = r.id_rol
     ORDER BY u.id_usuario DESC"
);

$usuarios = $consultaUsuarios->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de usuarios | SistemaGanadero</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<?php require_once __DIR__ . "/includes/header.php"; ?>

<main class="panel-contenido">
    <div class="contenedor">

        <section class="panel-titulo">
            <span class="etiqueta">Administración</span>
            <h1>Gestión de usuarios</h1>
            <p>Registra cuentas y asigna roles de acceso al sistema.</p>
        </section>

        <section class="tarjeta formulario-admin">
            <h2>Registrar usuario</h2>
            <p>Completa los datos de la nueva cuenta.</p>

            <?php if ($mensaje !== ""): ?>
                <div class="<?= $tipoMensaje === "error" ? "mensaje" : "estado" ?>"
                     role="status">
                    <?= htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8") ?>
                </div>
                <br>
            <?php endif; ?>

            <?php if (count($roles) > 0): ?>
                <form method="POST" action="usuarios.php">
                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($_SESSION["csrf_token"]) ?>">

                    <div class="formulario-grid">
                        <div class="campo">
                            <label for="nombre">Nombre completo</label>
                            <input type="text" id="nombre" name="nombre"
                                   maxlength="120" required>
                        </div>

                        <div class="campo">
                            <label for="usuario">Nombre de usuario</label>
                            <input type="text" id="usuario" name="usuario"
                                   maxlength="50" autocomplete="off" required>
                        </div>

                        <div class="campo">
                            <label for="correo">Correo electrónico</label>
                            <input type="email" id="correo" name="correo"
                                   maxlength="120" required>
                        </div>

                        <div class="campo">
                            <label for="contrasena">Contraseña inicial</label>
                            <input type="password" id="contrasena"
                                   name="contrasena" minlength="10"
                                   autocomplete="new-password" required>
                        </div>

                        <div class="campo">
                            <label for="id_rol">Rol del usuario</label>
                            <select id="id_rol" name="id_rol" required>
                                <option value="">Selecciona un rol</option>
                                <?php foreach ($roles as $rol): ?>
                                    <option value="<?= (int) $rol["id_rol"] ?>">
                                        <?= htmlspecialchars($rol["nombre"]) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <button type="submit" class="boton">Registrar</button>
                </form>
            <?php else: ?>
                <p>No hay roles disponibles para asignar.</p>
            <?php endif; ?>
        </section>

        <section class="panel-titulo">
            <h2>Usuarios registrados</h2>
            <p>Total de cuentas: <?= count($usuarios) ?></p>
        </section>

        <div class="tabla-contenedor">
            <table class="tabla">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Nombre</th>
                        <th>Usuario</th>
                        <th>Correo</th>
                        <th>Rol</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($usuarios as $u): ?>
    <tr>
        <td><?= (int) $u["id_usuario"] ?></td>

        <td>
            <?= htmlspecialchars($u["nombre_completo"] ?? "", ENT_QUOTES, "UTF-8") ?>
        </td>

        <td>
            <?= htmlspecialchars($u["usuario"] ?? "", ENT_QUOTES, "UTF-8") ?>
        </td>

        <td>
            <?= htmlspecialchars($u["correo"] ?? "", ENT_QUOTES, "UTF-8") ?>
        </td>

        <td>
            <?= htmlspecialchars($u["rol"] ?? "", ENT_QUOTES, "UTF-8") ?>
        </td>

        <td>
            <span class="estado">
                <?= $u["activo"] ? "Activo" : "Inactivo" ?>
            </span>
        </td>

        <td>
            <a class="boton boton-secundario"
               href="editar_usuario.php?id=<?= (int) $u["id_usuario"] ?>">
                Editar
            </a>
        </td>
    </tr>
<?php endforeach; ?>

<?php if (count($usuarios) === 0): ?>
    <tr>
        <td colspan="7">No hay usuarios registrados.</td>
    </tr>
<?php endif; ?>

                </tbody>
            </table>
        </div>

    </div>
</main>

<footer class="pie">
    SistemaGanadero · Administración de usuarios
</footer>

</body>
</html>