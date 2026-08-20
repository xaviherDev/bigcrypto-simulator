# Arquitectura

## Estilo

Monolito modular en PHP 8.4. Cada módulo agrupa sus casos de uso, dominio e
infraestructura, pero comparte un único despliegue y una base de datos MySQL.

```text
Navegador
  -> Front controller PHP
    -> Auth | Account | Market | Trading | Bots | Analytics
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
config/       Configuración derivada del entorno
bin/          Comandos CLI y scheduler de Plesk
database/     Esquema y futuras migraciones
tests/        Pruebas automatizadas
docs/         Documentación técnica y funcional
presentation/ Material o enlace de la presentación
storage/      Logs locales no versionados
```

## Decisiones relevantes

- El navegador nunca recibe la clave de Gemini.
- Las APIs externas se consumen desde adaptadores reemplazables.
- Las operaciones financieras se ejecutan dentro de transacciones MySQL.
- El efectivo general, el presupuesto del bot y los activos reservados se
  contabilizan por separado.
- Cada Hard Reset cierra una sesión y abre otra; los datos históricos permanecen.

