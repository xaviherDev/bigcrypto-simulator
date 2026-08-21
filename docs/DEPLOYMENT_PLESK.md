# Despliegue en Plesk

La aplicación se publica con Apache/Nginx administrados por Plesk y una tarea
programada de corta duración. No necesita un worker activo permanentemente.

## Entorno publicado

- Aplicación: https://bigcrypto.nivei.es/
- Repositorio: https://github.com/xaviherDev/bigcrypto-simulator
- Rama desplegada: `main`
- Ruta del proyecto: `httpdocs`
- Document root: `httpdocs/public`
- PHP: 8.4
- Scheduler: `httpdocs/bin/scheduler.php` cada minuto

Las credenciales y nombres reales de la base de datos no se documentan ni se
versionan. Se mantienen exclusivamente en el `.env` del servidor.

## 1. Preparar el dominio

1. Crear el dominio o subdominio en Plesk.
2. Desplegar el repositorio completo en `httpdocs` mediante la extensión Git.
3. Configurar **Document root** como `httpdocs/public`.
4. Seleccionar PHP 8.4 y activar HTTPS con Let's Encrypt.

Solo `public/` debe quedar expuesto por HTTP. Así `.env`, `src/`, `database/` y
los demás archivos internos no pueden descargarse.

## 2. Crear MySQL

1. Crear una base y un usuario exclusivo desde **Bases de datos**.
2. Importar `database/schema.sql` mediante phpMyAdmin.
3. No reutilizar un usuario administrador de MySQL.

## 3. Instalar dependencias

Desde la terminal de Plesk, en la raíz del proyecto:

```bash
composer install --no-dev --optimize-autoloader
```

También puede usarse la extensión Composer de Plesk. Al terminar debe existir
`vendor/autoload.php`.

## 4. Configurar `.env`

Copiar `.env.example` a `.env` y sustituir los valores:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://bigcrypto.nivei.es
APP_TIMEZONE=Europe/Madrid

DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=NOMBRE_BBDD_PLESK
DB_USERNAME=USUARIO_BBDD_PLESK
DB_PASSWORD=CONTRASENA_SEGURA

SESSION_SECURE=true
MAX_REGISTERED_USERS=5
DEFAULT_INITIAL_BALANCE=10000.00
MIN_INITIAL_BALANCE=1000.00
MAX_INITIAL_BALANCE=1000000.00

DEMO_USER_NAME="Usuario Demo"
DEMO_USER_EMAIL=demo@cryptosimulator.local
DEMO_USER_PASSWORD=CAMBIAR_POR_UNA_CLAVE_DE_DEMO

BINANCE_BASE_URL=https://data-api.binance.vision
AI_PROVIDER=gemini
AI_MODEL=gemini-3.5-flash-lite
GEMINI_API_KEY=CLAVE_PRIVADA_DE_GEMINI
AI_ANALYSIS_INTERVAL_MINUTES=15
AI_DAILY_REQUEST_LIMIT=480

SCHEDULER_LOCK_NAME=crypto_simulator_scheduler
SCHEDULER_LOCK_TIMEOUT_SECONDS=0
```

No usar permisos `777`. `.env` nunca debe copiarse a `public/` ni añadirse a Git.

## 5. Crear el usuario de prueba

Tras definir sus credenciales en `.env`:

```bash
/opt/plesk/php/8.4/bin/php bin/create-demo-user.php
```

La ruta de PHP puede variar y Plesk la muestra en la configuración del dominio.
El comando es idempotente y no duplica al usuario.

## 6. Programar el scheduler

En **Sitios web y dominios > Tareas programadas**, crear una tarea **cada minuto**
de tipo **Ejecutar un script PHP**. Seleccionar PHP 8.4, usar la ruta relativa
`httpdocs/bin/scheduler.php` y configurar la expresión cron `* * * * *`.

No añadir `while`, `sleep`, Supervisor ni servicios permanentes. El proceso
trabaja unos segundos y finaliza. `GET_LOCK` de MySQL evita solapamientos.

Aunque se lance cada minuto, el motor solo consulta Gemini cada 15 minutos; no
son necesarias dos tareas diferentes.

La primera vez conviene ejecutar el comando manualmente. La salida esperada es:

```text
Scheduler run 1 completed: 0 orders checked, 0 total trades, 0 bots checked, 0 alerts, 0 AI requests.
```

Las ejecuciones se registran en `scheduler_runs` y los eventos en `bot_logs`.

## 7. Verificación posterior

- La URL HTTPS abre la aplicación y no muestra errores PHP.
- El usuario de prueba inicia sesión.
- Se muestran los seis precios y las velas.
- Una compra manual actualiza efectivo, cartera, comisión y ROI.
- Una Limit reserva saldo y puede cancelarse.
- El scheduler manual crea una fila `SUCCESS`.
- Activar un bot descuenta su presupuesto del efectivo general.
- La clave Gemini no aparece en HTML, JavaScript, logs ni Git.
- El Hard Reset exige `REINICIAR` y crea una nueva sesión.

## 8. Diagnóstico rápido

- **Error 500:** revisar log PHP, extensiones, `.env` y `vendor/`.
- **Sin precios:** comprobar salida HTTPS a `data-api.binance.vision` y cURL.
- **Bot IA en HOLD:** comprobar clave, cuota y filas recientes de `bot_logs`.
- **Órdenes sin ejecutar:** revisar la tarea y `scheduler_runs`.
- **Problemas de sesión:** verificar HTTPS y `SESSION_SECURE=true`.

## 9. Actualizaciones

Antes de actualizar, guardar copia de MySQL y `.env`. Después de subir código:

```bash
composer install --no-dev --optimize-autoloader
```

No se debe importar de nuevo `schema.sql` sobre una base con datos.

Con el despliegue Git configurado en modo manual, el flujo habitual en Plesk es:

1. **Pull now** para traer los commits de `main`.
2. **Deploy now** para copiar el árbol actualizado a `httpdocs`.
3. Ejecutar Composer únicamente si ha cambiado `composer.lock`.
4. Revisar logs y ejecutar el smoke test de la sección anterior.
