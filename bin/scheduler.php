#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Shared\Config\Env;
use App\Shared\Infrastructure\Database;
use App\Bot\Application\BotAlertService;
use App\Bot\Application\BotTradeService;
use App\Bot\Application\AiBotEngine;
use App\Bot\Application\ConservativeBotEngine;
use App\Bot\Infrastructure\GeminiClient;
use App\Market\Infrastructure\BinanceMarketDataClient;
use App\Trading\Application\OrderMatchingEngine;
use App\Trading\Application\TradeService;

require dirname(__DIR__) . '/bootstrap/app.php';

$pdo = Database::connection();
$lockName = Env::string('SCHEDULER_LOCK_NAME', 'crypto_simulator_scheduler');
$lockTimeout = Env::int('SCHEDULER_LOCK_TIMEOUT_SECONDS', 0);
$runId = null;
$locked = false;

try {
    $lockStatement = $pdo->prepare('SELECT GET_LOCK(:lock_name, :lock_timeout)');
    $lockStatement->bindValue(':lock_name', $lockName);
    $lockStatement->bindValue(':lock_timeout', $lockTimeout, \PDO::PARAM_INT);
    $lockStatement->execute();
    $locked = (int) $lockStatement->fetchColumn() === 1;

    if (!$locked) {
        fwrite(STDOUT, "Scheduler already running; skipped.\n");
        exit(0);
    }

    $pdo->exec("INSERT INTO scheduler_runs (status) VALUES ('RUNNING')");
    $runId = (int) $pdo->lastInsertId();

    $market = BinanceMarketDataClient::fromEnvironment();
    $prices = $market->prices();
    $matching = (new OrderMatchingEngine($pdo, new TradeService($pdo)))->run($prices);
    $botTrading = new BotTradeService($pdo);
    $conservative = (new ConservativeBotEngine(
        $pdo,
        $botTrading,
        new BotAlertService($pdo),
    ))->run(
        $prices,
        static fn ($symbol, $interval, $limit): array => $market->klines($symbol, $interval, $limit),
    );
    $gemini = null;
    $ai = (new AiBotEngine(
        $pdo,
        $botTrading,
        new BotAlertService($pdo),
        provider: Env::string('AI_PROVIDER', 'gemini'),
        model: Env::string('AI_MODEL', 'gemini-3.5-flash-lite'),
        dailyLimit: Env::int('AI_DAILY_REQUEST_LIMIT', 600),
    ))->run(
        $prices,
        static fn ($symbol, $interval, $limit): array => $market->klines($symbol, $interval, $limit),
        static function (array $context) use (&$gemini): array {
            $gemini ??= GeminiClient::fromEnvironment();

            return $gemini->analyze($context);
        },
    );
    $errors = [...$matching['errors'], ...$conservative['errors'], ...$ai['errors']];

    $finish = $pdo->prepare(
        "UPDATE scheduler_runs
         SET status = :status, orders_checked = :orders_checked, orders_executed = :orders_executed,
             bots_checked = :bots_checked, ai_requests = :ai_requests,
             error_message = :error_message,
             finished_at = CURRENT_TIMESTAMP
         WHERE id = :id",
    );
    $finish->execute([
        'status' => $errors === [] ? 'SUCCESS' : 'FAILED',
        'orders_checked' => $matching['checked'],
        'orders_executed' => $matching['executed'] + $conservative['trades'] + $ai['trades'],
        'bots_checked' => $conservative['checked'] + $ai['checked'],
        'ai_requests' => $ai['requests'],
        'error_message' => $errors === [] ? null : mb_substr(implode(' | ', $errors), 0, 1000),
        'id' => $runId,
    ]);

    fwrite(STDOUT, sprintf(
        "Scheduler run %d completed: %d orders checked, %d total trades, %d bots checked, %d alerts, %d AI requests.\n",
        $runId,
        $matching['checked'],
        $matching['executed'] + $conservative['trades'] + $ai['trades'],
        $conservative['checked'] + $ai['checked'],
        $conservative['alerts'] + $ai['alerts'],
        $ai['requests'],
    ));
} catch (\Throwable $error) {
    if ($runId !== null) {
        $failed = $pdo->prepare(
            "UPDATE scheduler_runs
             SET status = 'FAILED', error_message = :message, finished_at = CURRENT_TIMESTAMP
             WHERE id = :id",
        );
        $failed->execute([
            'id' => $runId,
            'message' => mb_substr($error->getMessage(), 0, 1000),
        ]);
    }

    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if ($locked) {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $release->execute(['lock_name' => $lockName]);
    }
}
