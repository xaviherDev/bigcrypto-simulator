# Estrategia y resultados de pruebas

Fecha de última ejecución completa: 20 de agosto de 2026.

## Sistema de test

El proyecto usa PHPUnit 12 con pruebas unitarias y de integración. La suite se
configura mediante `phpunit.xml` y carga el mismo autoload PSR-4 que la aplicación.

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php vendor/bin/phpunit --testdox
```

Resultado verificado contra MySQL de MAMP:

```text
OK (35 tests, 163 assertions)
```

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
- Exclusividad por activo y de Bot IA por usuario.
- Compra, venta, cierre, alertas y detención de bots.
- Evaluación única de velas cerradas y salidas de riesgo.
- Caché y ventana de ejecución del Bot IA.
- Comisiones configurables.
- Market, Limit, reservas, cancelación y matching.
- Hard Reset, archivado y nueva sesión limpia.

Las pruebas crean usuarios aleatorios y eliminan sus datos en `tearDown`, sin
modificar la cuenta de demostración.

## Pruebas externas verificadas

- Precios y velas reales de los seis activos desde Binance.
- Gemini 3.5 Flash-Lite con salida estructurada real.
- Scheduler completo con bloqueo MySQL.
- Dashboard en navegador, métricas en tiempo real y consola sin errores.

Diagnóstico de IA manual, sin crear bots ni operaciones:

```bash
/Applications/MAMP/bin/php/php8.4.17/bin/php bin/check-ai.php BTCUSDT
```

## Pruebas antes de entregar

1. Ejecutar PHPUnit y guardar una captura del resultado.
2. Ejecutar `composer audit --no-dev --locked`.
3. Verificar login, compra, Limit, cancelación y Hard Reset en navegador.
4. Ejecutar el scheduler manualmente.
5. Tras desplegar, repetir el smoke test usando HTTPS.
