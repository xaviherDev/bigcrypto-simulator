# BIGcrypto Simulator

## Documento fuente para generar la presentación del TFM con NotebookLM

**Proyecto:** BIGcrypto Simulator - Crypto Simulator & AI Trading Assistant  
**Tipo:** Trabajo Final de Máster  
**Arquitectura:** monolito modular  
**Repositorio:** https://github.com/xaviherDev/bigcrypto-simulator  
**Aplicación:** https://bigcrypto.nivei.es (pendiente de propagación DNS y activación HTTPS)

## 1. Idea central de la presentación

BIGcrypto Simulator demuestra cómo integrar una Inteligencia Artificial generativa en una aplicación financiera de forma controlada, auditable y segura. La plataforma no busca predecir el mercado con rentabilidad garantizada, sino comparar decisiones de un modelo de IA, reglas técnicas tradicionales y operativa manual utilizando capital exclusivamente virtual.

El valor académico del proyecto está en la integración completa: datos reales de mercado, motor contable de paper trading, dos tipos de bots, seguridad web, automatización sin procesos permanentes, pruebas automatizadas, trazabilidad de las decisiones de IA y despliegue reproducible.

## 2. Problema y objetivo

Probar estrategias de trading directamente con dinero real implica riesgo económico y dificulta aislar el efecto de las comisiones, las reglas de entrada y la calidad de una señal. Además, una decisión producida por IA no debería ejecutarse como una caja negra sin conocer su confianza, riesgo, justificación y resultado.

El objetivo es construir una plataforma web multiusuario que permita:

- Simular compras y ventas con USD virtuales y precios públicos de Binance.
- Comparar operativa manual, un bot conservador basado en reglas y un bot asistido por Gemini.
- Medir patrimonio, ROI, PnL, comisiones y rendimiento por bot.
- Auditar cada decisión de IA y distinguir HOLD, alerta, aceptación, rechazo u operación virtual ejecutada.
- Aplicar controles de seguridad y consistencia financiera propios de una aplicación real.

## 3. Alcance funcional

- Seis activos: BTC, ETH, SOL, BNB, XRP y DOGE frente a USDT.
- Equivalencia educativa: 1 USDT virtual = 1 USD virtual.
- Saldo inicial configurable entre 1.000 y 1.000.000 USD; 10.000 USD por defecto.
- Máximo global de cinco usuarios registrados.
- Velas de 1m, 5m, 15m y 1h con TradingView Lightweight Charts.
- Órdenes Market, Limit y Stop Loss.
- Comisiones de compra y venta configurables entre 0 % y 5 %.
- Reservas de efectivo y activos para impedir dobles usos de capital.
- Dashboard con efectivo disponible, patrimonio, PnL no realizado, ROI, comisiones, posiciones, órdenes e historial.
- Hard Reset confirmado escribiendo `REINICIAR`: archiva la sesión anterior y crea una nueva sin perder trazabilidad histórica.

La aplicación nunca conecta con una cuenta de exchange ni opera con dinero real. No ofrece asesoramiento financiero.

## 4. Arquitectura técnica

La solución utiliza un monolito modular en PHP 8.4. Existe un único despliegue y una única base MySQL, pero el código está separado por dominios funcionales:

- `Auth`: registro, login, BCRYPT, sesiones y rate limiting.
- `Account`: saldo, comisiones, analítica y Hard Reset.
- `Market`: adaptación de precios y velas de Binance.
- `Trading`: órdenes, reservas, matching, comisiones y transacciones.
- `Bot`: bot IA, bot conservador, alertas, auditoría y ejecución.
- `Shared`: PDO, configuración, CSRF, escape y utilidades comunes.

El navegador se comunica con un front controller PHP. PHP accede a MySQL mediante PDO y consume desde backend las APIs REST de Binance y Gemini. La clave de Gemini nunca se entrega al navegador.

Esta arquitectura fue elegida porque reduce la complejidad operativa de un TFM y de un alojamiento Plesk, manteniendo separación de responsabilidades, código testeable y adaptadores reemplazables.

## 5. Motor de paper trading

### Compra

`Coste total = (cantidad x precio) x (1 + comisión_compra / 100)`

### Venta

`Ingreso neto = (cantidad x precio) x (1 - comisión_venta / 100)`

Las operaciones financieras se ejecutan dentro de transacciones MySQL. Las órdenes pendientes reservan efectivo o activos, pero la reserva sigue formando parte del patrimonio: no produce una pérdida mientras la orden no se ejecute. Cada transacción conserva símbolo, cantidad, precio, comisión, origen manual o bot y PnL realizado.

El patrimonio total suma efectivo disponible, presupuestos de bots, reservas y valor actual de los activos. El PnL no realizado compara el precio de mercado con el precio medio de compra. El ROI global se calcula respecto al saldo inicial de la sesión activa.

## 6. Bot conservador

El bot conservador aplica reglas técnicas deterministas configuradas por el usuario:

1. Cruce de un umbral de precio hacia arriba o hacia abajo.
2. Cruce de una SMA rápida y una SMA lenta.
3. Ruptura de soporte o resistencia sobre una ventana de velas.

Stop Loss y Take Profit son obligatorios. El usuario decide si una señal técnica opuesta también puede cerrar la posición. Solo se usan velas cerradas para evitar señales inestables.

Dispone de dos modos:

- **Alerta:** muestra una notificación visual y sonora; el usuario acepta o rechaza.
- **Automático:** ejecuta la operación virtual cuando se cumple la regla.

Stop Loss y Take Profit se aplican automáticamente en ambos modos para conservar la protección configurada.

## 7. Bot IA

El bot IA utiliza Gemini 3.5 Flash-Lite. Cada 15 minutos construye un contexto con velas cerradas de 1m, 5m, 15m y 1h, volatilidad e indicadores derivados. Gemini debe devolver un JSON estructurado con:

- Decisión: BUY, SELL o HOLD.
- Confianza: escala de 1 a 10.
- Riesgo: escala de 1 a 10.
- Explicación técnica breve.

La confianza mínima predeterminada es 7. En modo Alerta el usuario conserva la decisión final; en modo Automático la aplicación puede ejecutar una orden virtual si se supera el umbral. Una señal SELL sin posición se convierte en HOLD porque no se permiten posiciones cortas.

Cada evaluación queda auditada. La vista de detalle muestra decisión, confianza, riesgo, explicación, tokens informados por Gemini y desenlace: HOLD, alerta creada, alerta aceptada/rechazada o compra/venta virtual ejecutada.

Ante una respuesta inválida, error de red o cuota agotada, el sistema adopta la salida segura HOLD y registra el motivo.

## 8. Control de cuota de Gemini

La capa gratuita observada para Gemini 3.5 Flash-Lite permite 500 solicitudes por día. El sistema limita el registro a cinco usuarios, permite un solo bot IA activo por usuario y evalúa como máximo una vez cada 15 minutos.

`5 usuarios x 96 intervalos diarios = 480 solicitudes máximas teóricas al día`

El límite preventivo de producción se configura en 480. Una caché compartida por activo y ventana temporal puede reducir todavía más las llamadas cuando varios usuarios analizan el mismo símbolo. La plataforma muestra consumo medido, no inventa un porcentaje de tokens restantes que la API no proporciona de forma contractual.

## 9. Automatización sin worker permanente

Plesk ejecuta `bin/scheduler.php` una vez por minuto mediante una tarea programada corta. Cada ejecución:

1. Obtiene precios actuales.
2. Comprueba órdenes Limit y Stop Loss pendientes.
3. Evalúa bots conservadores y protecciones de riesgo.
4. Evalúa el bot IA únicamente cuando corresponde una nueva ventana de 15 minutos.
5. Registra resultado, operaciones, alertas y errores.
6. Finaliza.

No existe un proceso PHP ejecutándose continuamente. Un bloqueo `GET_LOCK` de MySQL impide que dos ejecuciones se solapen.

## 10. Seguridad

Controles implementados y revisados:

- PDO con prepared statements y emulación desactivada contra SQL Injection.
- Escape UTF-8 y Content Security Policy contra XSS.
- Tokens CSRF aleatorios de 256 bits en acciones con cambio de estado.
- Contraseñas almacenadas con BCRYPT.
- Cookies `HttpOnly`, `SameSite=Strict` y `Secure` en producción.
- Regeneración de sesión después de autenticar.
- Máximo de cinco intentos fallidos durante 15 minutos por IP o correo.
- Transacciones, bloqueos `FOR UPDATE`, reservas y restricciones MySQL para proteger saldos.
- Cabeceras contra clickjacking, MIME sniffing y caché de datos privados.
- `.env`, credenciales MySQL y clave Gemini fuera del repositorio y del directorio público.

La revisión estática no detectó vulnerabilidades críticas o altas dentro de su alcance. La auditoría de Composer no encontró avisos conocidos. El pentest externo y la validación final de TLS corresponden a la fase posterior al despliegue público.

## 11. Pruebas y calidad

El proyecto utiliza PHPUnit 12 con pruebas unitarias y de integración. La suite completa contiene 37 pruebas y fue verificada con una base MySQL de test independiente. Cubre:

- Cálculo de comisiones.
- Disparadores Limit y Stop Loss.
- Conversión de velas Binance.
- Cruces SMA, umbrales y rupturas.
- Construcción y validación de respuestas IA.
- Registro, autenticación y sesiones.
- Reservas, matching y cancelación de órdenes.
- Presupuestos y exclusividad de bots.
- Alertas, operaciones, caché IA y auditoría.
- Hard Reset y archivado histórico.

También se verificaron precios y velas reales de Binance, una respuesta estructurada real de Gemini, el scheduler y el dashboard en navegador. Antes de entregar se repetirá la suite completa y se conservará una captura del resultado.

## 12. Despliegue

- Código publicado en GitHub: https://github.com/xaviherDev/bigcrypto-simulator
- Servidor propio administrado con Plesk.
- PHP 8.4.24 en producción.
- MySQL con usuario exclusivo y esquema importado.
- Composer instalado en modo producción.
- `.env` con permisos 600.
- Scheduler de Plesk activo cada minuto.
- Dominio previsto: https://bigcrypto.nivei.es
- Pendiente: crear el registro DNS en IONOS, emitir el certificado Let's Encrypt y ejecutar el smoke test público.

Solo `httpdocs/public` se expone por HTTP. El código completo se despliega en `httpdocs`.

## 13. Limitaciones y trabajo futuro

- No se modelan slippage, profundidad de mercado ni desvinculación USDT/USD.
- No existen ventas en corto.
- Las órdenes se comprueban cada minuto, no continuamente.
- La IA no garantiza rentabilidad; el proyecto evalúa trazabilidad e integración, no demuestra capacidad predictiva universal.
- La disponibilidad depende de Binance y Gemini.

Posibles ampliaciones: backtesting histórico reproducible, métricas comparativas con mayor horizonte temporal, WebSockets, más indicadores, exportación de informes y evaluación sistemática de prompts/modelos.

## 14. Guion recomendado de 12 diapositivas

1. **BIGcrypto Simulator:** simulación financiera para comparar decisiones humanas, reglas e IA.
2. **El problema:** experimentar con estrategias reales implica riesgo y poca trazabilidad.
3. **La solución:** paper trading multiusuario con datos reales y capital virtual.
4. **Una arquitectura simple de operar y fácil de auditar:** monolito modular PHP/MySQL.
5. **El motor protege la coherencia financiera:** órdenes, reservas y comisiones.
6. **Dos bots responden a preguntas distintas:** reglas deterministas frente a análisis multitemporal IA.
7. **La IA no es una caja negra:** confianza, riesgo, explicación y resultado auditado.
8. **La cuota gratuita se controla desde el diseño:** cinco usuarios y máximo teórico de 480 RPD.
9. **La seguridad forma parte del producto:** OWASP, sesiones, transacciones y secretos.
10. **La calidad se demuestra con pruebas:** PHPUnit, integraciones reales y smoke tests.
11. **Despliegue ligero en Plesk:** GitHub, Composer, MySQL y cron sin worker permanente.
12. **Conclusión:** integración completa y responsable de IA; límites conocidos y siguientes pasos.

## 15. Prompt recomendado para NotebookLM

Genera una presentación académica en español de 12 diapositivas para defender un Trabajo Final de Máster durante 10-12 minutos. La audiencia es un tribunal que debe comprender el valor técnico, la aplicación de IA, la seguridad y la calidad del proyecto BIGcrypto Simulator. Usa exclusivamente la información de las fuentes proporcionadas. Aplica un estilo moderno y profesional con fondo azul marino, acentos turquesa y cian, tipografía clara y poco texto por diapositiva. Prioriza diagramas, flujos y cifras verificables. Incluye la arquitectura, motor de paper trading, comparación Bot IA/Bot Conservador, control de cuota 480/500 RPD, seguridad OWASP, pruebas y despliegue Plesk. No inventes ROI, win rate, precisión predictiva ni resultados financieros. Deja claro que solo usa capital virtual y que no ofrece asesoramiento financiero. Incluye notas breves del presentador y termina con limitaciones, aprendizaje y evolución futura, no con una diapositiva genérica de agradecimiento.

## 16. Material gráfico recomendado

- Diagrama de arquitectura: navegador, monolito modular, MySQL, Binance, Gemini y scheduler.
- Flujo del scheduler: ejecución cada minuto y rama IA cada 15 minutos.
- Comparación visual Bot Conservador frente a Bot IA.
- Capas de seguridad desde navegador hasta persistencia.
- Captura del dashboard con patrimonio, PnL, ROI, posiciones y gráfico.
- Captura de la auditoría de decisiones IA.
- Captura de PHPUnit y del despliegue Git/Plesk como evidencia de calidad.

Las capturas definitivas deben realizarse después de activar el dominio y HTTPS para evitar mostrar errores o datos provisionales.

## 17. Evidencia visual disponible

El dossier PDF incorpora capturas limpias del entorno local de demostración con datos simulados:

- Dashboard, precios, velas, patrimonio, PnL, ROI y posición BTC valorada.
- Bot IA activo, exclusividad frente al Bot Conservador y presupuesto independiente.
- Operativa manual y reserva de una orden Limit pendiente.
- Historial de actividad con decisión, confianza, riesgo y explicación.
- Vista de auditoría del Bot IA con solicitudes, tokens procesados y resultado HOLD.

Los archivos originales están disponibles en `presentation/assets/` para reutilizarlos en las diapositivas. No muestran contraseñas, credenciales MySQL ni la clave de Gemini.
