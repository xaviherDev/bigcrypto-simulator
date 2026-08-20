# Revisión de seguridad

Fecha de revisión: 20 de agosto de 2026.

## Alcance

Revisión estática del código PHP/JavaScript, configuración web, esquema MySQL,
dependencias Composer y flujos sensibles: registro, autenticación, sesión,
operaciones financieras, bots, alertas y Hard Reset.

No sustituye una auditoría externa ni un pentest sobre el servidor público. La
configuración de TLS, permisos, copias y firewall deberá verificarse tras el
despliegue en Plesk.

## Controles verificados

| Riesgo | Control implementado | Evidencia |
|---|---|---|
| Inyección SQL | PDO, prepared statements reales y emulación desactivada | `Database.php` y consultas parametrizadas |
| XSS | Escape de salida UTF-8 con `htmlspecialchars` y CSP | `Escape.php`, `public/index.php` |
| CSRF | Token aleatorio de 256 bits, `hash_equals` y rotación al autenticar | `Csrf.php` |
| Contraseñas | BCRYPT, mínimo de 10 caracteres y rehash | `RegisterUser.php`, `AuthenticateUser.php` |
| Fijación de sesión | `session_regenerate_id(true)` y modo estricto | `AuthSession.php`, `Session.php` |
| Cookies | `HttpOnly`, `SameSite=Strict` y `Secure` en producción | `Session.php` |
| Fuerza bruta | Máximo de 5 fallos durante 15 minutos por IP o correo | `LoginRateLimiter.php` |
| Control de acceso | Usuario y sesión activa incluidos en consultas y operaciones | Servicios de Account, Trading y Bot |
| Manipulación de saldos | Transacciones, `FOR UPDATE`, reservas y restricciones MySQL | `TradeService.php`, `BotTradeService.php` |
| Doble ejecución | Bloqueo MySQL del scheduler y estados transaccionales | `bin/scheduler.php` |
| Clickjacking | `X-Frame-Options: DENY` y `frame-ancestors 'none'` | cabeceras HTTP |
| MIME sniffing | `X-Content-Type-Options: nosniff` | cabeceras HTTP |
| Divulgación tecnológica | Se elimina la cabecera `X-Powered-By` | front controller |
| Caché de datos privados | `Cache-Control: no-store, private` | front controller |
| Transporte | HSTS cuando `SESSION_SECURE=true` | front controller |
| Secretos | `.env` ignorado; clave Gemini solo en backend | `.gitignore`, `GeminiClient.php` |
| Cuota IA | Un bot IA por usuario, caché y límite interno diario | `AiBotEngine.php` |

La Content Security Policy limita por defecto a recursos propios, bloquea
objetos, iframes y envío de formularios a otros orígenes. Solo la hoja CSS de
Bootstrap se permite desde jsDelivr.

## Dependencias

Comando ejecutado:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php /Applications/MAMP/bin/php/composer audit --no-dev --locked
```

Resultado: **no se encontraron avisos de vulnerabilidad conocidos**.

## Riesgos residuales y operación

- Activar HTTPS y `SESSION_SECURE=true` antes de producción.
- Mantener PHP, MySQL y dependencias actualizados y repetir `composer audit`.
- Proteger Plesk con MFA y limitar el acceso administrativo.
- La aplicación no implementa MFA o CAPTCHA para usuarios; el límite global de
  10 cuentas y el rate limiting reducen el riesgo en este proyecto académico.
- La disponibilidad depende de Binance y Gemini; los fallos no comprometen
  saldos reales y el Bot IA degrada a HOLD.
- No registrar `.env`, cabeceras de autenticación ni respuestas completas que
  puedan contener información sensible.

## Estado

No se han identificado vulnerabilidades críticas o altas en el alcance revisado.
Los controles necesarios para un TFM y un despliegue de demostración están
implementados; queda la verificación de infraestructura después de publicar.
