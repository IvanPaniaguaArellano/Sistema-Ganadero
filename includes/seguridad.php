<?php

// Iniciar la sesión solamente si todavía no está iniciada.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Comprobar que el usuario haya iniciado sesión.
if (!isset($_SESSION["id_usuario"])) {
    header("Location: login.php");
    exit;
}