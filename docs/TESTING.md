# Estrategia y resultados de pruebas

Fecha de última ejecución completa: 20 de agosto de 2026.

## Sistema de test

El proyecto usa PHPUnit 12 con pruebas unitarias y de integración. La suite se
configura mediante `phpunit.xml` y carga el mismo autoload PSR-4 que la aplicación.

Las pruebas de integración usan obligatoriamente una base independiente indicada
por `TEST_DB_DATABASE`; el bootstrap rechaza ejecutarlas si coincide con la base
de desarrollo. Para MAMP:

```sql
CREATE DATABASE crypto_simulator_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Después se importa `database/schema.sql` en `crypto_simulator_test`.

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php vendor/bin/phpunit --testdox
```

Resultado de la última ejecución completa verificada contra MySQL de MAMP:

```text
OK (37 tests)
```

Después de modificar reglas de dominio o persistencia debe repetirse la suite
completa con `TEST_DB_DATABASE` disponible. Si la base no está accesible,
PHPUnit marca las pruebas de integración como omitidas y ese resultado no debe
interpretarse como una validación completa.

## Cobertura funcional

### Pruebas unitarias

- Cálculo independiente de comisiones de compra y venta.
- Condiciones de disparo de Limit y Stop Loss.
- Conversión de velas Binance al formato del gráfico.
- Umbrales, cruces SMA y rupturas de soporte/resistencia.
- Construcción multitemporal y validación del JSON de Gemini.

### Pruebas de integración

- Registro, BCRYPT, sesión inicial y autenticación.
- Límite y reserva de presupuestos de bots.
- Exclusividad por activo, un único Bot IA por usuario y convivencia entre
  tipos de bot cuando utilizan activos distintos.
- Compra, venta, cierre, alertas y detención de bots.
- Evaluación única de velas cerradas y salidas de riesgo.
- Caché y ventana de ejecución del Bot IA.
- Trazabilidad estructurada de cada decisión IA y enlace con la orden virtual ejecutada.
- Comisiones configurables.
- Market, Limit, reservas, cancelación y matching.
- Hard Reset, archivado y nueva sesión limpia.

Las pruebas crean usuarios aleatorios dentro de `crypto_simulator_test` y eliminan
sus datos en `tearDown`. Nunca leen ni modifican la cuenta de demostración.

## Pruebas externas verificadas

- Precios y velas reales de los seis activos desde Binance.
- Gemini 3.5 Flash-Lite con salida estructurada real.
- Scheduler completo con bloqueo MySQL.
- Dashboard en navegador, métricas en tiempo real y consola sin errores.

Diagnóstico de IA manual, sin crear bots ni operaciones:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/check-ai.php BTCUSDT
```

Prueba determinista de notificación para un bot activo en modo Alerta:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/create-test-alert.php BOT_ID
```

El comando solo funciona con `APP_ENV=local`. Crea una alerta BUY si el bot no
tiene posición o SELL si ya la tiene. El dashboard la detecta en un máximo de
30 segundos; puede rechazarse para probar la interfaz sin ejecutar operaciones.

## Lista de comprobación para una publicación

1. Ejecutar PHPUnit y guardar una captura del resultado.
2. Ejecutar `composer audit --no-dev --locked`.
3. Verificar login, compra, Limit, cancelación y Hard Reset en navegador.
4. Ejecutar el scheduler manualmente.
5. Tras desplegar, repetir el smoke test usando HTTPS.
