# Arquitectura

## Estilo

Monolito modular en PHP 8.4. Cada módulo agrupa sus casos de uso, dominio e
infraestructura, pero comparte un único despliegue y una base de datos MySQL.

```text
Navegador
  -> Front controller PHP
    -> Auth | Account | Market | Trading | Bots | Dashboard
      -> PDO / MySQL
      -> Binance REST
      -> Gemini REST

Plesk Scheduler
  -> bin/scheduler.php
    -> Matching de órdenes
    -> Evaluación de bots conservadores
    -> Evaluación periódica del bot IA
```

## Directorios

```text
public/       Punto de entrada web y recursos públicos
src/          Código de aplicación organizado por módulos
bootstrap/    Arranque y configuración del contenedor simple
bin/          Comandos CLI y scheduler de Plesk
database/     Esquema inicial de MySQL
tests/        Pruebas automatizadas
docs/         Documentación técnica y funcional
presentation/ Material o enlace de la presentación
storage/      Logs locales no versionados
```

## Responsabilidades por módulo

| Módulo | Responsabilidad |
|---|---|
| `Auth` | Registro, autenticación, sesiones y limitación de intentos. |
| `Account` | Configuración financiera, sesiones de simulación y Hard Reset. |
| `Market` | Símbolos soportados y adaptación de precios y velas de Binance. |
| `Trading` | Órdenes, reservas, comisiones, cartera y matching. |
| `Bot` | Configuración, señales, alertas, ejecución, Gemini y auditoría. |
| `Shared` | Entorno, conexión PDO, CSRF, escape y utilidades comunes. |

`public/index.php` actúa como front controller y composición de la interfaz. La
lógica financiera y de bots permanece en servicios de aplicación bajo `src/`.

## Flujo de una petición web

1. El front controller carga el entorno y configura la sesión segura.
2. El router interno identifica la acción y valida autenticación y CSRF cuando
   corresponde.
3. Un servicio de aplicación valida los datos y ejecuta el caso de uso.
4. Las operaciones que afectan a saldos se resuelven dentro de una transacción.
5. La respuesta HTML o JSON escapa los datos antes de enviarlos al navegador.

## Flujo del scheduler

1. `bin/scheduler.php` adquiere un bloqueo MySQL global.
2. Obtiene los precios necesarios desde Binance.
3. Ejecuta el matching de órdenes pendientes.
4. Evalúa bots conservadores y protecciones de riesgo.
5. Evalúa el Bot IA solo cuando comienza una nueva ventana de 15 minutos.
6. Registra métricas y errores en `scheduler_runs` y libera el bloqueo.

Cada ejecución termina al completar el ciclo; no existe un proceso residente.

## Decisiones relevantes

- El navegador nunca recibe la clave de Gemini.
- Las APIs externas se consumen desde adaptadores reemplazables.
- Las operaciones financieras se ejecutan dentro de transacciones MySQL.
- El efectivo general, el presupuesto del bot y los activos reservados se
  contabilizan por separado.
- Cada Hard Reset cierra una sesión y abre otra; los datos históricos permanecen.
- La exclusividad de bots se controla por usuario y símbolo; un Bot IA puede
  convivir con bots conservadores que trabajen sobre otros activos.
- Solo se permite un Bot IA activo por usuario para limitar consumo y coste del
  proveedor, sin restringir el número de bots conservadores en activos libres.

El detalle de tablas, relaciones y restricciones se encuentra en
[DATA_MODEL.md](DATA_MODEL.md).
