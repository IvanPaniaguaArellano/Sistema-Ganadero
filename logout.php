
<?php
session_start();

require_once __DIR__ . "/config/conexion.php";

// Registrar la salida antes de destruir la sesión.
if (isset($_SESSION["id_usuario"])) {
    try {
        $registro = $conexion->prepare(
            "INSERT INTO actividad
            (id_usuario, accion, descripcion)
            VALUES (?, ?, ?)"
        );

        $registro->execute([
            $_SESSION["id_usuario"],
            "Cierre de sesión",
            "El usuario cerró su sesión."
        ]);
    } catch (PDOException $error) {
        error_log("No se pudo registrar el cierre de sesión.");
    }
}

// Eliminar los datos de la sesión.
$_SESSION = [];

if (ini_get("session.use_cookies")) {
    $parametros = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        time() - 42000,
        $parametros["path"],
        $parametros["domain"],
        $parametros["secure"],
        $parametros["httponly"]
    );
}

session_destroy();

header("Location: index.php");
exit;