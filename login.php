
<?php
session_start();

require_once __DIR__ . "/config/conexion.php";

// Si ya inició sesión, dirigirlo al panel.
if (isset($_SESSION["id_usuario"])) {
    header("Location: panel.php");
    exit;
}

$mensaje = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $usuario = trim($_POST["usuario"] ?? "");
    $contrasena = $_POST["contrasena"] ?? "";

    if ($usuario === "" || $contrasena === "") {
        $mensaje = "Escribe tu usuario y contraseña.";
    } else {
        try {
            $consulta = $conexion->prepare(
                "SELECT u.id_usuario, u.nombre_completo,
                        u.usuario, u.contrasena, u.id_rol,
                        r.nombre AS nombre_rol
                 FROM usuarios u
                 INNER JOIN roles r ON u.id_rol = r.id_rol
                 WHERE u.usuario = ? AND u.activo = 1
                 LIMIT 1"
            );

            $consulta->execute([$usuario]);
            $cuenta = $consulta->fetch();

            if (
                $cuenta &&
                password_verify($contrasena, $cuenta["contrasena"])
            ) {
                session_regenerate_id(true);

                $_SESSION["id_usuario"] = $cuenta["id_usuario"];
                $_SESSION["nombre"] = $cuenta["nombre_completo"];
                $_SESSION["usuario"] = $cuenta["usuario"];
                $_SESSION["id_rol"] = $cuenta["id_rol"];
                $_SESSION["rol"] = $cuenta["nombre_rol"];

                // Registrar el acceso exitoso.
                $registro = $conexion->prepare(
                    "INSERT INTO actividad
                    (id_usuario, accion, descripcion)
                    VALUES (?, ?, ?)"
                );

                $registro->execute([
                    $cuenta["id_usuario"],
                    "Inicio de sesión",
                    "Acceso correcto al sistema."
                ]);

                header("Location: panel.php");
                exit;
            }

            $mensaje = "Usuario o contraseña incorrectos.";
        } catch (PDOException $error) {
            error_log("Error durante el inicio de sesión: " . $error->getMessage());
            $mensaje = "No fue posible procesar el acceso. Intenta nuevamente.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Iniciar sesión | Ganaderia Rosario</title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<header class="encabezado">
    <div class="contenedor navegacion">
        <a class="marca" href="index.php">
            <span class="marca-icono">🐄</span>
            <span>Ganaderia Rosario</span>
        </a>

        <a class="enlace-nav" href="index.php">← Volver al inicio</a>
    </div>
</header>

<main class="pagina-login">
    <section class="login-tarjeta">
        <div class="login-icono">🔐</div>

        <h1>Bienvenido de nuevo</h1>
        <p class="login-descripcion">
            Ingresa tus credenciales para acceder al sistema.
        </p>

        <?php if ($mensaje !== ""): ?>
            <div class="mensaje" role="alert">
                <?= htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php">
            <div class="campo">
                <label for="usuario">Nombre de usuario</label>
                <input
                    type="text"
                    id="usuario"
                    name="usuario"
                    maxlength="50"
                    autocomplete="username"
                    required
                >
            </div>

            <div class="campo">
                <label for="contrasena">Contraseña</label>
                <input
                    type="password"
                    id="contrasena"
                    name="contrasena"
                    autocomplete="current-password"
                    required
                >
            </div>

            <button class="boton boton-completo" type="submit">
                Iniciar sesión →
            </button>
        </form>

        <a class="volver" href="index.php">Volver a la página principal</a>
    </section>
</main>

<footer class="pie">
    SistemaGanadero · Acceso para personal autorizado
</footer>

</body>
</html>