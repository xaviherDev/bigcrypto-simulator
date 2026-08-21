# BIGcrypto Simulator

Aplicación web multiusuario de *paper trading* para comparar operativa manual,
un bot conservador basado en reglas técnicas y un bot asistido por Inteligencia
Artificial. Utiliza capital exclusivamente virtual y datos públicos de Binance;
no conecta con cuentas de exchange ni permite operar con dinero real.

Está desarrollado con PHP 8.4, MySQL y JavaScript bajo una arquitectura de
monolito modular, con automatización periódica y trazabilidad de las decisiones
generadas por IA.

> **Aviso educativo:** la equivalencia usada por el simulador es
> `1 USDT = 1 USD virtual`. La aplicación no ofrece asesoramiento financiero.

## Aplicación y recursos

- **Aplicación desplegada:** [https://bigcrypto.nivei.es/](https://bigcrypto.nivei.es/)
- **Código fuente:** [github.com/xaviherDev/bigcrypto-simulator](https://github.com/xaviherDev/bigcrypto-simulator)
- **Presentación:** [Canva](https://canva.link/c6lptw2x24dvuce) · [PDF incluido en el repositorio](presentation/SLIDES%20Javier%20Hernando%20Garcia.pdf)
- **Vídeo demostrativo:** [YouTube](https://youtu.be/DZTzOZKHN78)
- **Usuario de prueba:** `demo@cryptosimulator.local`
- **Contraseña de prueba:** `DemoTFM2026!`

Las credenciales anteriores son únicamente para una instalación de demostración.
En una instalación propia deben sustituirse en `.env` antes de crear el usuario.

## Funcionalidades principales

### Cuenta y seguridad

- Registro limitado globalmente a 5 usuarios para proteger la cuota compartida de Gemini.
- Con un único Bot IA por usuario y evaluaciones cada 15 minutos, el máximo teórico del planificador es de 480 solicitudes diarias, por debajo del límite del proyecto de 500 RPD.
- Saldo inicial personalizable entre 1.000 y 1.000.000 USD virtuales; 10.000 por defecto.
- Autenticación con contraseñas BCRYPT y limitación de intentos por IP/correo.
- Consultas PDO parametrizadas, validación de entrada y escape de salida contra SQLi y XSS.
- Tokens CSRF en todas las acciones que modifican datos.
- Cookies de sesión `HttpOnly`, `SameSite=Strict` y `Secure` en producción.
- Reinicio atómico escribiendo `REINICIAR`: cancela órdenes, detiene bots y archiva la sesión anterior sin borrar su historial.

### Mercado y operativa manual

- BTC, ETH, SOL, BNB, XRP y DOGE frente a USDT.
- Precios públicos en tiempo real y velas de 1m, 5m, 15m y 1h.
- Gráficos interactivos con TradingView Lightweight Charts.
- Órdenes Market, Limit y Stop Loss con reserva de efectivo o activos.
- Comisiones separadas de compra y venta, configurables entre 0 % y 5 %.
- Registro de precio, cantidad, comisión, ejecutor y PnL realizado de cada operación.

### Bots

- Presupuesto fijo independiente, descontado del efectivo general al activar el bot.
- Solo un bot activo por usuario y criptoactivo, y solo un Bot IA activo por usuario.
- El Bot IA y los bots conservadores pueden convivir si operan criptoactivos distintos.
- Ningún criptoactivo puede estar controlado simultáneamente por dos bots del mismo usuario.
- Modos `ALERT` (confirmación humana) y `AUTO` (ejecución automática).
- Alertas visuales y sonoras con caducidad de 15 minutos.
- Bot IA con Gemini 3.5 Flash-Lite: analiza 1m, 5m, 15m y 1h cada 15 minutos y devuelve BUY, SELL o HOLD, confianza, riesgo y justificación.
- Vista de auditoría por Bot IA con las últimas 100 evaluaciones, su respuesta normalizada, confianza, riesgo y resultado: HOLD, alerta, rechazo/aceptación o compraventa virtual ejecutada.
- Panel de consumo IA con peticiones enviadas y tokens reales procesados comunicados por Gemini, sin estimar una cuota restante que el proveedor no expone en la respuesta de la API.
- Bot conservador con umbral de precio, cruce de SMA o ruptura de soporte/resistencia.
- Stop Loss y Take Profit obligatorios y salida por señal opuesta elegible.
- Al detener un bot se liquida su posición y se devuelve su saldo a la cuenta.
- Límite interno de 480 solicitudes IA/día, caché y decisión segura `HOLD` ante errores o cuota agotada.

### Analítica

- Patrimonio total, PnL no realizado, ROI global y comisiones acumuladas.
- El patrimonio conserva el efectivo reservado por órdenes de compra pendientes; una reserva no genera pérdidas hasta que la orden se ejecuta.
- ROI y Win Rate por bot.
- Posiciones, órdenes pendientes e historial de transacciones.
- Separación contable entre efectivo general, efectivo de bots y activos en cartera.

## Stack tecnológico

- PHP 8.4 y Composer 2.
- MySQL 8.
- HTML5, CSS3, JavaScript y Bootstrap 5.
- TradingView Lightweight Charts 5.2, incluido localmente.
- APIs REST públicas de Binance y Google Gemini.
- PHPUnit 12.

## Arquitectura y estructura

Se usa un monolito modular: una sola aplicación y una sola base de datos, con
límites internos por módulo y un único despliegue. Esta opción simplifica la
operación en Plesk sin renunciar a separar responsabilidades.

```text
bootstrap/      Arranque y carga segura del entorno
bin/            Scheduler y creación del usuario de demostración
database/       Esquema completo de MySQL
docs/           Especificación, arquitectura y despliegue
presentation/   Presentación final o enlace público
public/         Front controller y recursos servidos por Apache
src/
  Account/      Configuración financiera y Hard Reset
  Auth/         Registro, login, sesión y rate limiting
  Bot/          Bots IA/conservador, alertas y ejecución
  Market/       Adaptador de datos de Binance
  Shared/       Configuración, PDO, CSRF y utilidades
  Trading/      Órdenes, comisiones y matching
storage/        Logs locales no versionados
tests/          Pruebas unitarias y de integración
```

Documentación complementaria:

- [Arquitectura técnica](docs/ARCHITECTURE.md)
- [Modelo de datos](docs/DATA_MODEL.md)
- [Especificación funcional](docs/PROJECT_SPEC.md)
- [Despliegue en Plesk](docs/DEPLOYMENT_PLESK.md)
- [Revisión de seguridad](docs/SECURITY_REVIEW.md)
- [Sistema y resultados de pruebas](docs/TESTING.md)
- [Trazabilidad de requisitos](docs/REQUIREMENTS_TRACEABILITY.md)
- [Decisión arquitectónica](docs/adr/0001-modular-monolith.md)

## Requisitos

- PHP 8.4 con `bcmath`, `curl`, `json`, `mbstring`, `openssl`, `pdo` y `pdo_mysql`.
- MySQL 8 con restricciones `CHECK` y columnas generadas.
- Composer 2.
- Acceso HTTPS a `data-api.binance.vision` y `generativelanguage.googleapis.com`.
- Apache con `mod_rewrite` en producción, o el servidor integrado de PHP en desarrollo.

## Instalación local con MAMP

1. Iniciar Web Server y MySQL desde MAMP.
2. Preparar el entorno desde la raíz del repositorio:

   ```bash
   cp .env.example .env
   composer install
   ```

3. Revisar `.env`. La configuración habitual de MySQL en MAMP es:

   ```dotenv
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://127.0.0.1:8080
   DB_HOST=127.0.0.1
   DB_PORT=8889
   DB_DATABASE=crypto_simulator
   DB_USERNAME=root
   DB_PASSWORD=root
   SESSION_SECURE=false
   ```

4. Importar [`database/schema.sql`](database/schema.sql) desde phpMyAdmin o MySQL.
5. Crear el usuario de demostración (el comando no lo duplica):

   ```bash
   /Applications/MAMP/bin/php/php8.4.17/bin/php bin/create-demo-user.php
   ```

6. Iniciar el servidor local:

   ```bash
   /Applications/MAMP/bin/php/php8.4.17/bin/php -S 127.0.0.1:8080 -t public public/index.php
   ```

7. Abrir [http://127.0.0.1:8080/](http://127.0.0.1:8080/). No debe usarse
   el puerto `8888` salvo que el proyecto se configure como host de MAMP.

## Configuración de Gemini

La clave nunca se escribe en JavaScript ni se sube al repositorio. Se añade
directamente al archivo local `.env`:

```dotenv
AI_PROVIDER=gemini
AI_MODEL=gemini-3.5-flash-lite
GEMINI_API_KEY=TU_CLAVE_PRIVADA
AI_ANALYSIS_INTERVAL_MINUTES=15
AI_DAILY_REQUEST_LIMIT=480
```

Sin clave, el trading manual, gráficos, órdenes y Bot Conservador funcionan. El
Bot IA adopta la decisión segura `HOLD` y registra el error.

La conexión puede comprobarse sin crear un bot ni ejecutar operaciones. Este
diagnóstico consume una única solicitud:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/check-ai.php BTCUSDT
```

## Automatización sin worker permanente

No se mantiene ningún proceso PHP continuamente activo. Un cron de corta duración
ejecuta [`bin/scheduler.php`](bin/scheduler.php) una vez por minuto y termina.
Ese comando comprueba órdenes pendientes, bots conservadores y protecciones, y
solo consulta la IA cuando han transcurrido 15 minutos. Un bloqueo MySQL evita
ejecuciones solapadas.

Ejecución manual:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/scheduler.php
```

La configuración exacta está en [docs/DEPLOYMENT_PLESK.md](docs/DEPLOYMENT_PLESK.md).

Para comprobar localmente el aviso visual y sonoro de un bot en modo Alerta sin
esperar a que aparezca una señal real:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/create-test-alert.php BOT_ID
```

## Pruebas

Las pruebas de integración requieren una base separada. Crea
`crypto_simulator_test`, importa `database/schema.sql` y define en `.env`:

```dotenv
TEST_DB_DATABASE=crypto_simulator_test
```

```bash
composer test
# o con PHP 8.4 de MAMP:
/Applications/MAMP/bin/php/php8.4.17/bin/php vendor/bin/phpunit --testdox
```

Las pruebas unitarias validan comisiones, disparadores, velas, señales técnicas y
respuestas IA. Las de integración cubren registro, trading, bots, comisiones y
reinicio usando una base de datos de test independiente cuando está configurada.

## Despliegue resumido

1. Apuntar el document root del dominio a `public/`.
2. Crear MySQL e importar `database/schema.sql`.
3. Crear `.env` con `APP_DEBUG=false`, HTTPS y credenciales reales.
4. Ejecutar `composer install --no-dev --optimize-autoloader`.
5. Crear el usuario de demostración.
6. Añadir en Plesk una tarea cada minuto para `bin/scheduler.php`.
7. Verificar HTTPS, login, precios, orden manual, scheduler y Hard Reset.

Nunca se publican `.env`, logs, credenciales MySQL ni la clave de Gemini.

## Limitaciones conocidas

- No modela *slippage*, profundidad de mercado ni desvinculación USDT/USD.
- Las órdenes se comprueban cada minuto, no de forma continua.
- El rendimiento IA depende de la disponibilidad y cuota gratuita del proveedor.
- No existen posiciones cortas; SELL sin posición se convierte en HOLD.

## Licencia

Distribuido bajo [licencia MIT](LICENSE).
