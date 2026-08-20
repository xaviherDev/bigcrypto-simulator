# Especificación funcional aprobada

Fecha de cierre inicial: 17 de agosto de 2026.

## Objetivo

Construir una plataforma multiusuario de simulación financiera con USD virtual
para comparar trading manual, reglas técnicas y señales generadas por IA sobre
BTC, ETH, SOL, BNB, XRP y DOGE, siempre cotizados contra USDT.

Para todos los cálculos del simulador se establece la equivalencia educativa
`1 USDT virtual = 1 USD virtual`. No se modela riesgo de desvinculación ni
conversión entre ambas monedas.

## Alcance funcional

- Registro y autenticación seguros, con un máximo global de 5 usuarios.
- Este máximo, combinado con un Bot IA por usuario y una evaluación cada 15 minutos, limita el consumo teórico del planificador a 480 solicitudes diarias frente a las 500 RPD disponibles en Gemini.
- Saldo inicial configurable entre 1.000 y 1.000.000 USD; 10.000 USD por defecto.
- Sesiones históricas de simulación y Hard Reset con archivado, no borrado. El
  usuario confirma escribiendo `REINICIAR`; no se solicita la contraseña.
- Gráficos de velas 1m, 5m, 15m y 1h con precios públicos de Binance.
- Órdenes manuales Market, Limit y Stop Loss.
- Comisiones separadas de compra y venta, configurables por usuario.
- Las comisiones admiten valores entre 0 % y 5 % con tres decimales. Los cambios
  solo afectan a órdenes nuevas; cada orden pendiente conserva su tarifa inicial.
- Reservas de efectivo o activos para todas las órdenes pendientes.
- Las órdenes Limit y Stop Loss son GTC: no caducan automáticamente y solo
  terminan al ejecutarse, cancelarse o realizar un Hard Reset.
- Bot IA multitemporal y Bot Conservador basado en una regla seleccionable.
- Dashboard con equity, PnL, ROI, comisiones, operaciones y rendimiento por bot. El equity incluye el efectivo reservado por compras pendientes.

## Reglas de bots

- Solo puede existir un bot activo por usuario y símbolo.
- Cada usuario solo puede tener un Bot IA activo en total.
- Los bots IA y conservadores son mutuamente excluyentes por usuario. Pueden existir varios conservadores en activos distintos, pero ningún Bot IA mientras estén activos, y viceversa.
- Puede tener bots conservadores activos en otros símbolos.
- Cada bot recibe un presupuesto fijo en USD virtuales, indicado por el usuario
  al crearlo y descontado inmediatamente del efectivo general.
- El presupuesto mínimo de un bot es 100 USD virtuales y no puede superar el
  efectivo disponible de la cuenta en el momento de activarlo.
- Cada bot mantiene como máximo una posición abierta.
- El porcentaje utilizado por operación es configurable entre 10 % y 100 %;
  el valor predeterminado es 25 %.
- Ese porcentaje representa el desembolso total máximo, incluida la comisión de
  compra, por lo que un bot al 100 % nunca supera su efectivo disponible.
- Una venta, Stop Loss o Take Profit cierra la posición completa del bot.
- Después de cerrar una posición, el bot permanece activo y puede abrir nuevas
  posiciones hasta que el usuario lo detenga manualmente.
- Las reentradas requieren una señal nueva. Una condición que permanece activa
  no dispara compras repetidas: debe producirse otro cruce, ruptura o rearme del
  umbral de precio.
- No se permiten posiciones cortas. Una señal `SELL` sin posición abierta se
  registra como `HOLD` y no genera ninguna operación.
- `bot_logs` conserva señales, alertas, operaciones, errores y cambios de estado.
  Las comprobaciones sin evento solo actualizan `last_evaluated_at` para evitar
  crecimiento innecesario de MySQL.
- La configuración de un bot activo es inmutable. Para modificarla se debe
  detener el bot y crear otro, preservando los parámetros del historial.
- Detener un bot cancela sus órdenes, liquida a mercado, calcula el resultado y
  devuelve el efectivo al saldo general.
- La detención se confirma mediante un diálogo simple; no requiere contraseña ni
  una palabra especial.

## Bot IA

- Proveedor inicial: Gemini; modelo por defecto: `gemini-3.5-flash-lite`.
- Marcos analizados simultáneamente: 1m, 5m, 15m y 1h.
- Salida estructurada: BUY, SELL o HOLD; confianza, riesgo y justificación.
- El umbral de confianza es configurable entre 1 y 10 y utiliza 7 por defecto.
- Admite modo `ALERT` y modo `AUTO`. En alerta no opera hasta recibir la
  confirmación del usuario; en automático ejecuta al superar el umbral.
- Sus alertas caducan tras 15 minutos y, al aceptarlas, se revalidan antes de
  ejecutar la operación al precio vigente.
- Análisis cada 15 minutos.
- Caché compartida por símbolo y ventana temporal.
- Límite diario configurable de 600 solicitudes.
- Ante cuota agotada, error o respuesta inválida: HOLD y registro del motivo.
- Cada evaluación queda auditada como `AI_DECISION`, enlazada con la alerta u orden que haya generado. La vista de detalle permite revisar confianza, riesgo, explicación, respuesta del usuario a la alerta y operación virtual resultante.
- El consumo muestra las solicitudes enviadas y suma los tokens de entrada/salida informados por `usageMetadata`; no estima una cuota restante del proveedor.
- La clave se almacena únicamente en `.env`.

## Bot Conservador

Cada bot selecciona una sola regla de entrada:

1. Umbral de precio.
2. Cruce de SMA rápida y lenta.
3. Ruptura de soporte o resistencia.

Stop Loss y Take Profit son obligatorios. Admite modo automático o modo alerta.
Las alertas caducan tras 15 minutos; al aceptarlas se revalida la situación y se
ejecuta al precio vigente.

En modo Alerta, las entradas y las salidas por señal técnica opuesta requieren
confirmación del usuario. Stop Loss y Take Profit se ejecutan automáticamente en
ambos modos para aplicar siempre la protección de riesgo configurada.

Las alertas muestran una notificación visual y emiten un aviso sonoro activado
por defecto. El usuario puede silenciarlo y la preferencia se conserva en su
navegador.

Cada bot puede tener como máximo una alerta pendiente. Hasta que sea aceptada,
rechazada o expire, no se genera otra alerta para ese bot.

La temporalidad de cálculo es seleccionable entre 1m, 5m, 15m y 1h, con 15m
por defecto. El motor se comprueba cada minuto y calcula señales únicamente con
velas cerradas.

- Cruce de medias: SMA rápida 9 y lenta 21 por defecto, ambas configurables.
- Soporte/resistencia: ventana de 20 velas por defecto, configurable.
- Umbral de precio: permite disparar al cruzar hacia arriba o hacia abajo.
- Stop Loss obligatorio entre 0,1 % y 50 %, con 5 % por defecto.
- Take Profit obligatorio entre 0,1 % y 100 %, con 10 % por defecto.
- El usuario puede activar o desactivar la salida por señal técnica opuesta. Si
  está desactivada, el bot solo cierra por Stop Loss, Take Profit o detención.

## Automatización

- Órdenes pendientes y bots conservadores: cada minuto.
- Bot IA: cada 15 minutos.
- Una tarea programada de Plesk ejecutará un comando PHP de corta duración.
- Un bloqueo MySQL impedirá ejecuciones solapadas.
- No se utilizará un worker permanente.

## Seguridad

- PDO y consultas parametrizadas.
- Escape contextual de salida y validación de entrada.
- Tokens CSRF en operaciones con cambio de estado.
- Contraseñas con `password_hash` y BCRYPT.
- Cookies HttpOnly, Secure en producción y SameSite=Strict.
- Limitación de intentos de acceso por IP y correo.
- Transacciones y bloqueos para saldos, reservas, registro y ejecución.
- Secretos fuera del repositorio.

## Entregables oficiales

- README detallado y documentación dentro del repositorio.
- Código en un repositorio público de GitHub.
- Aplicación desplegada con URL pública.
- Credenciales de una cuenta de prueba.
- Presentación incluida o enlazada desde el README.
- Vídeo público con explicación y captura de pantalla.
