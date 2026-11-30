
<?php
$titulo = "Ganaderia Rosario";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($titulo) ?></title>
    <link rel="stylesheet" href="public/estilos.css">
</head>
<body>

<header class="encabezado">
    <div class="contenedor navegacion">
        <a class="marca" href="index.php">
            <span class="marca-icono">🐄</span>
            <span>Ganaderia Rosario</span>
        </a>

        <a class="boton" href="login.php">Iniciar sesión →</a>
    </div>
</header>

<main>
    <section class="hero">
        <div class="contenedor hero-contenido">
            <span class="etiqueta">Gestión ganadera integral</span>

            <h1>Una mejor forma de administrar tu ganadería.</h1>


            <div class="hero-acciones">
                <a class="boton" href="login.php">Acceder al sistema →</a>
                <a class="boton boton-secundario" href="#funciones">
                    Conocer las funciones
                </a>
            </div>
        </div>
    </section>

    <section class="seccion" id="funciones">
        <div class="contenedor">
            <div class="seccion-titulo">
                <h2>Todo bajo control</h2>
                <p>Las herramientas principales para organizar las operaciones de tu rancho.</p>
            </div>

            <div class="tarjetas">
                <article class="tarjeta">
                    <div class="tarjeta-icono">🐂</div>
                    <h3>Control de animales</h3>
                    <p>Registro, recepción, identificación por arete, clasificación y seguimiento de cada animal.</p>
                </article>

                <article class="tarjeta">
                    <div class="tarjeta-icono">🩺</div>
                    <h3>Atención veterinaria</h3>
                    <p>Historial médico, tratamientos, medicamentos y seguimiento de animales hospitalizados.</p>
                </article>

                <article class="tarjeta">
                    <div class="tarjeta-icono">🌾</div>
                    <h3>Alimentación e inventario</h3>
                    <p>Control de alimentos, dietas, existencias y consumo de recursos.</p>
                </article>

                <article class="tarjeta">
                    <div class="tarjeta-icono">🏷️</div>
                    <h3>Ventas y reservas</h3>
                    <p>Administración de ventas, reservas, autorizaciones y condiciones de comercialización.</p>
                </article>

                <article class="tarjeta">
                    <div class="tarjeta-icono">📊</div>
                    <h3>Reportes y resultados</h3>
                    <p>Consulta de operaciones, costos, ingresos y resultados de la actividad ganadera.</p>
                </article>

                <article class="tarjeta">
                    <div class="tarjeta-icono">🔐</div>
                    <h3>Usuarios y permisos</h3>
                    <p>Acceso según el rol de cada persona y seguimiento de las actividades del sistema.</p>
                </article>
            </div>
        </div>
    </section>
</main>

<footer class="pie">
    <div class="contenedor">
        SistemaGanadero · Plataforma de gestión ganadera
    </div>
</footer>

</body>
</html>