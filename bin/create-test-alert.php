#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Bot\Application\BotAlertService;
use App\Bot\Domain\BotException;
use App\Market\Domain\SupportedSymbol;
use App\Market\Infrastructure\BinanceMarketDataClient;
use App\Shared\Config\Env;
use App\Shared\Infrastructure\Database;

require dirname(__DIR__) . '/bootstrap/app.php';

if (Env::string('APP_ENV', 'production') !== 'local') {
    fwrite(STDERR, "Este comando solo está permitido con APP_ENV=local.\n");
    exit(1);
}

$botId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);

if ($botId === false || $botId === null || $botId < 1) {
    fwrite(STDERR, "Uso: php bin/create-test-alert.php BOT_ID\n");
    exit(1);
}

try {
    $pdo = Database::connection();
    $statement = $pdo->prepare(
        "SELECT b.id, b.user_id, b.name, b.symbol,
                COALESCE(p.quantity_available + p.quantity_reserved, 0) AS position_quantity
         FROM bot_config b
         INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
         LEFT JOIN portfolio p ON p.bot_config_id = b.id
         WHERE b.id = :bot_id AND b.status = 'ACTIVE' AND b.operation_mode = 'ALERT'
         LIMIT 1",
    );
    $statement->execute(['bot_id' => $botId]);
    $bot = $statement->fetch();

    if (!is_array($bot)) {
        throw new BotException('No existe un bot activo en modo Alerta con ese ID.');
    }

    $symbol = SupportedSymbol::fromInput((string) $bot['symbol']);
    $price = BinanceMarketDataClient::fromEnvironment()->price($symbol);
    $side = bccomp((string) $bot['position_quantity'], '0', 12) > 0 ? 'SELL' : 'BUY';
    $message = sprintf(
        '[PRUEBA LOCAL] Alerta %s generada manualmente para comprobar la interfaz. Puedes rechazarla sin ejecutar ninguna operación.',
        $side,
    );
    $alertId = (new BotAlertService($pdo))->create(
        (int) $bot['id'],
        (int) $bot['user_id'],
        $symbol->value,
        $side,
        $price,
        $message,
    );

    if ($alertId === null) {
        throw new BotException('El bot ya tiene una alerta pendiente. Recházala o espera a que caduque.');
    }

    fwrite(STDOUT, sprintf(
        "Alerta local #%d creada para %s (%s) al precio %s.\nEl dashboard la detectará en un máximo de 30 segundos.\n",
        $alertId,
        (string) $bot['name'],
        $side,
        $price,
    ));
} catch (Throwable $error) {
    fwrite(STDERR, 'ERROR: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
