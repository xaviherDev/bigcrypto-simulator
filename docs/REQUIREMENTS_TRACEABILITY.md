# Trazabilidad de requisitos

| Requisito | Implementación | Verificación |
|---|---|---|
| Registro, login y máximo 5 usuarios | `src/Auth`, `system_counters` | `AuthFlowTest`, `BotCreationTest` |
| Saldo inicial y Hard Reset archivado | `src/Account`, `simulation_sessions` | `ResetAccountTest` |
| Seis activos y velas 1m/5m/15m/1h | `src/Market`, Lightweight Charts | `KlineMapperTest`, prueba navegador |
| Market, Limit y Stop Loss | `TradeService`, `OrderMatchingEngine` | `TradingFlowTest`, `OrderTriggerTest` |
| Comisiones configurables | `CommissionCalculator`, `UpdateTradingFees` | tests de comisiones |
| Reservas de efectivo/activos | tablas `orders` y `portfolio` | `TradingFlowTest` |
| Bot IA multitemporal | `AiBotEngine`, `GeminiClient` | `AiAnalysisTest`, prueba Gemini real |
| Explicabilidad y consumo del Bot IA | `/bots/ai/history`, `AI_DECISION`, `usageMetadata` | `BotTradingTest`, revisión visual |
| Bot Conservador | `ConservativeBotEngine`, evaluador técnico | `TechnicalSignalEvaluatorTest` |
| Alerta y Automático | `BotAlertService`, dashboard | `BotTradingTest` |
| Stop Loss y Take Profit | motor conservador | `BotTradingTest` |
| Un bot por activo y usuario; un único Bot IA por usuario; convivencia entre tipos en activos distintos | slots únicos MySQL y validación transaccional | `BotCreationTest` |
| Scheduler 1m e IA 15m | `bin/scheduler.php` | ejecución real y `scheduler_runs` |
| Equity, PnL, ROI, fees y Win Rate | dashboard PHP/JavaScript | prueba visual en navegador |
| Valoración individual de posiciones | tabla de posiciones en tiempo real | prueba visual en navegador |
| Seguridad OWASP | PDO, CSRF, escape, BCRYPT, CSP, rate limit | `SECURITY_REVIEW.md`, Composer Audit |
| Documentación y Plesk | README y `docs/DEPLOYMENT_PLESK.md` | revisión documental |
