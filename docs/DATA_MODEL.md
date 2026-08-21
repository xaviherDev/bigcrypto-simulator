# Modelo de datos

La aplicación utiliza una única base MySQL con tablas InnoDB, claves foráneas,
restricciones `CHECK`, índices y columnas generadas. Los importes monetarios se
almacenan como `DECIMAL`; no se utiliza coma flotante para persistir saldos.

El esquema inicial completo está en [`database/schema.sql`](../database/schema.sql).
Debe importarse únicamente sobre una base nueva.

## Identidad y sesiones de simulación

| Tabla | Función |
|---|---|
| `users` | Identidad, contraseña, saldo general, saldo inicial y comisiones configuradas. |
| `simulation_sessions` | Delimita una ejecución de la simulación y conserva sesiones archivadas después de un Hard Reset. |
| `system_counters` | Mantiene de forma transaccional el número global de usuarios registrados. |
| `login_attempts` | Registra hashes de IP y correo para aplicar rate limiting sin guardar esos valores en claro. |

La columna generada `simulation_sessions.active_user_id` y su índice único
garantizan que cada usuario tenga como máximo una sesión activa.

## Operativa financiera

| Tabla | Función |
|---|---|
| `portfolio` | Posiciones manuales o pertenecientes a un bot, cantidades disponibles/reservadas, precio medio y PnL realizado. |
| `orders` | Órdenes Market, Limit y Stop Loss, incluida su reserva, comisión fijada y estado. |
| `transactions` | Libro inmutable de compraventas ejecutadas, comisiones y PnL realizado. |

Una posición se identifica por sesión, símbolo y propietario. El propietario
`manual` está separado de cada bot, lo que evita mezclar capital o precio medio.

Las compras Limit reservan efectivo en `orders.reserved_quote`; ese importe
sigue formando parte del patrimonio hasta que la orden se ejecuta o cancela.
Las ventas pendientes usan `portfolio.quantity_reserved` para impedir que el
mismo activo se venda dos veces.

## Bots y automatización

| Tabla | Función |
|---|---|
| `bot_config` | Configuración, presupuesto, efectivo propio, modo y estado del bot. |
| `active_bot_slots` | Slot único por usuario y símbolo. Impide dos bots simultáneos sobre el mismo activo. |
| `active_ai_slots` | Slot único por usuario. Impide más de un Bot IA activo. |
| `bot_runtime_state` | Última vela y última señal procesadas para evitar entradas repetidas. |
| `bot_alerts` | Señales pendientes de confirmación, respuesta y caducidad. |
| `bot_logs` | Eventos técnicos y funcionales asociados a bots. |
| `ai_analysis_cache` | Respuesta normalizada y cargas JSON por símbolo, ventana, proveedor y modelo. |
| `ai_usage_daily` | Número de solicitudes IA consumidas por día. |
| `scheduler_runs` | Resultado y métricas de cada ejecución programada. |

Los dos slots activos implementan reglas distintas y complementarias:

- `active_bot_slots`: un bot por criptoactivo y usuario.
- `active_ai_slots`: un único Bot IA por usuario.

Por tanto, un Bot IA en BTC puede convivir con bots conservadores en ETH o BNB,
pero ningún otro bot del usuario puede ocupar BTC hasta que se detenga el primero.

La columna generada `bot_alerts.pending_bot_config_id` garantiza una sola alerta
pendiente por bot sin impedir conservar el historial de alertas resueltas.

## Invariantes transaccionales

- Los saldos y reservas nunca pueden ser negativos.
- Crear un bot descuenta su presupuesto del efectivo general en la misma
  transacción que crea sus slots y estado de ejecución.
- Detener un bot cancela sus elementos pendientes, liquida su posición y
  devuelve el efectivo restante de forma atómica.
- El matching bloquea las filas implicadas antes de comprobar y actualizar
  saldos.
- El Hard Reset archiva la sesión anterior y crea una nueva sin borrar el
  historial.
- La caché IA impide duplicar un análisis para la misma combinación de símbolo,
  ventana temporal, proveedor y modelo.

## Evolución del esquema

El repositorio contiene un esquema inicial idempotente, no un sistema de
migraciones incrementales. En una instalación con datos, los cambios futuros
deben aplicarse mediante migraciones explícitas y una copia de seguridad previa;
no se debe reimportar `schema.sql` sobre producción.
