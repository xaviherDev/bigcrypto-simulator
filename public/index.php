<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $publicRoot = realpath(__DIR__);
    $requestedFile = realpath(__DIR__ . $requestedPath);

    if (
        $requestedPath !== '/'
        && is_string($publicRoot)
        && is_string($requestedFile)
        && str_starts_with($requestedFile, $publicRoot . DIRECTORY_SEPARATOR)
        && is_file($requestedFile)
    ) {
        return false;
    }
}

use App\Account\Application\ResetAccount;
use App\Account\Application\UpdateTradingFees;
use App\Account\Domain\AccountException;
use App\Auth\Application\AuthenticateUser;
use App\Auth\Application\RegisterUser;
use App\Auth\Domain\AuthException;
use App\Auth\Infrastructure\AuthSession;
use App\Auth\Infrastructure\LoginRateLimiter;
use App\Bot\Application\CreateBot;
use App\Bot\Application\BotAlertService;
use App\Bot\Application\BotTradeService;
use App\Bot\Application\StopBot;
use App\Bot\Domain\BotException;
use App\Market\Domain\CandleInterval;
use App\Market\Domain\MarketDataException;
use App\Market\Domain\SupportedSymbol;
use App\Market\Infrastructure\BinanceMarketDataClient;
use App\Shared\Config\Env;
use App\Shared\Http\Session;
use App\Shared\Infrastructure\Database;
use App\Shared\Security\Csrf;
use App\Shared\Support\Escape;
use App\Trading\Application\TradeService;
use App\Trading\Domain\TradingException;

require dirname(__DIR__) . '/bootstrap/app.php';

Session::start();

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store, private');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'self' https://cdn.jsdelivr.net; script-src 'self'; img-src 'self' data:; connect-src 'self'");

if (Env::bool('SESSION_SECURE', true)) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

$pdo = Database::connection();
$authSession = new AuthSession();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$error = null;

if (str_starts_with($path, '/api/market/')) {
    if (!$authSession->check()) {
        jsonResponse(['error' => 'Autenticación requerida.'], 401);
    }

    if ($method !== 'GET') {
        jsonResponse(['error' => 'Método no permitido.'], 405);
    }

    try {
        $market = BinanceMarketDataClient::fromEnvironment();

        if ($path === '/api/market/prices') {
            header('Cache-Control: private, max-age=2');
            jsonResponse([
                'prices' => $market->prices(),
                'quoteCurrency' => 'USD virtual',
                'equivalence' => '1 USDT = 1 USD virtual',
                'generatedAt' => gmdate(DATE_ATOM),
            ]);
        }

        if ($path === '/api/market/klines') {
            $symbol = SupportedSymbol::fromInput((string) ($_GET['symbol'] ?? ''));
            $interval = CandleInterval::fromInput((string) ($_GET['interval'] ?? ''));
            $limit = filter_var($_GET['limit'] ?? 200, FILTER_VALIDATE_INT);

            if ($limit === false) {
                throw new MarketDataException('El límite de velas no es válido.');
            }

            header('Cache-Control: private, max-age=2');
            jsonResponse([
                'symbol' => $symbol->value,
                'interval' => $interval->value,
                'candles' => $market->klines($symbol, $interval, $limit),
                'generatedAt' => gmdate(DATE_ATOM),
            ]);
        }

        jsonResponse(['error' => 'Endpoint no encontrado.'], 404);
    } catch (MarketDataException $exception) {
        jsonResponse(['error' => $exception->getMessage()], 422);
    } catch (Throwable) {
        jsonResponse(['error' => 'El servicio de mercado no está disponible.'], 503);
    }
}

if ($path === '/api/bot/alerts') {
    $userId = requireUser($authSession);

    if ($method !== 'GET') {
        jsonResponse(['error' => 'Método no permitido.'], 405);
    }

    (new BotAlertService($pdo))->expireAll();
    $statement = $pdo->prepare(
        "SELECT id FROM bot_alerts
         WHERE user_id = :user_id AND status = 'PENDING' AND expires_at > UTC_TIMESTAMP()
         ORDER BY id",
    );
    $statement->execute(['user_id' => $userId]);
    jsonResponse(['ids' => array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN))]);
}

if ($method === 'POST' && !Csrf::verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    renderPage('Sesión caducada', static function (): void {
        ?>
        <div class="alert alert-danger">La sesión del formulario ha caducado. Recarga la página e inténtalo de nuevo.</div>
        <a class="btn btn-primary" href="/">Volver al inicio</a>
        <?php
    });
    exit;
}

if ($path === '/logout' && $method === 'POST') {
    $authSession->logout();
    header('Location: /login');
    exit;
}

if ($path === '/trade' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        $symbol = SupportedSymbol::fromInput((string) ($_POST['symbol'] ?? ''));
        $side = strtoupper((string) ($_POST['side'] ?? ''));
        $type = strtoupper((string) ($_POST['type'] ?? ''));
        $trades = new TradeService($pdo);

        if (!in_array($side, ['BUY', 'SELL'], true)) {
            throw new TradingException('El lado de la orden no es válido.');
        }

        if ($type === 'MARKET') {
            $price = BinanceMarketDataClient::fromEnvironment()->price($symbol);
            $orderId = $side === 'BUY'
                ? $trades->marketBuy($userId, $symbol, (string) ($_POST['quote_amount'] ?? ''), $price)
                : $trades->marketSell($userId, $symbol, (string) ($_POST['quantity'] ?? ''), $price);
            Session::flash('success', sprintf('Orden a mercado #%d ejecutada correctamente.', $orderId));
        } elseif ($type === 'LIMIT' && $side === 'BUY') {
            $orderId = $trades->placeLimitBuy(
                $userId,
                $symbol,
                (string) ($_POST['quote_amount'] ?? ''),
                (string) ($_POST['target_price'] ?? ''),
            );
            Session::flash('success', sprintf('Orden límite #%d creada y efectivo reservado.', $orderId));
        } elseif ($type === 'LIMIT' && $side === 'SELL') {
            $orderId = $trades->placePendingSell(
                $userId,
                $symbol,
                (string) ($_POST['quantity'] ?? ''),
                (string) ($_POST['target_price'] ?? ''),
                'LIMIT',
            );
            Session::flash('success', sprintf('Orden límite #%d creada y activos reservados.', $orderId));
        } elseif ($type === 'STOP_LOSS' && $side === 'SELL') {
            $orderId = $trades->placePendingSell(
                $userId,
                $symbol,
                (string) ($_POST['quantity'] ?? ''),
                (string) ($_POST['target_price'] ?? ''),
                'STOP_LOSS',
            );
            Session::flash('success', sprintf('Stop Loss #%d creado y activos reservados.', $orderId));
        } else {
            throw new TradingException('La combinación de orden seleccionada no está permitida.');
        }
    } catch (TradingException|MarketDataException $exception) {
        Session::flash('error', $exception->getMessage());
    } catch (Throwable) {
        Session::flash('error', 'No se pudo procesar la orden. Inténtalo de nuevo.');
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/orders/cancel' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);

        if ($orderId === false || $orderId < 1) {
            throw new TradingException('La orden indicada no es válida.');
        }

        (new TradeService($pdo))->cancelPending($userId, $orderId);
        Session::flash('success', sprintf('Orden #%d cancelada y reserva liberada.', $orderId));
    } catch (TradingException $exception) {
        Session::flash('error', $exception->getMessage());
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/settings/fees' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        (new UpdateTradingFees($pdo))->execute(
            $userId,
            (string) ($_POST['buy_fee'] ?? ''),
            (string) ($_POST['sell_fee'] ?? ''),
        );
        Session::flash('success', 'Comisiones actualizadas. Las órdenes pendientes mantienen su tarifa anterior.');
    } catch (TradingException $exception) {
        Session::flash('error', $exception->getMessage());
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/account/reset' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        (new ResetAccount($pdo))->execute(
            $userId,
            (string) ($_POST['confirmation'] ?? ''),
        );
        Session::flash('success', 'Cuenta reiniciada. La simulación anterior se conserva archivada.');
    } catch (AccountException $exception) {
        Session::flash('error', $exception->getMessage());
    } catch (Throwable) {
        Session::flash('error', 'No se pudo reiniciar la cuenta. No se ha aplicado ningún cambio.');
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/bots/create' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        $creator = new CreateBot($pdo);
        $symbol = SupportedSymbol::fromInput((string) ($_POST['symbol'] ?? ''));
        $type = strtoupper((string) ($_POST['bot_type'] ?? ''));

        if ($type === 'AI') {
            $botId = $creator->ai(
                $userId,
                $symbol,
                (string) ($_POST['budget'] ?? ''),
                (string) ($_POST['position_percent'] ?? ''),
                (string) ($_POST['operation_mode'] ?? ''),
                (string) ($_POST['confidence_threshold'] ?? ''),
            );
        } elseif ($type === 'CONSERVATIVE') {
            $botId = $creator->conservative(
                $userId,
                $symbol,
                (string) ($_POST['budget'] ?? ''),
                (string) ($_POST['position_percent'] ?? ''),
                (string) ($_POST['operation_mode'] ?? ''),
                (string) ($_POST['rule_type'] ?? ''),
                [
                    'interval' => (string) ($_POST['interval'] ?? ''),
                    'price' => (string) ($_POST['threshold_price'] ?? ''),
                    'direction' => (string) ($_POST['rule_direction'] ?? ''),
                    'fast_period' => (string) ($_POST['fast_period'] ?? ''),
                    'slow_period' => (string) ($_POST['slow_period'] ?? ''),
                    'lookback' => (string) ($_POST['lookback'] ?? ''),
                ],
                (string) ($_POST['stop_loss'] ?? ''),
                (string) ($_POST['take_profit'] ?? ''),
                isset($_POST['exit_on_opposite_signal']),
            );
        } else {
            throw new BotException('El tipo de bot seleccionado no es válido.');
        }

        Session::flash('success', sprintf('Bot #%d activado y presupuesto reservado.', $botId));
    } catch (BotException|MarketDataException $exception) {
        Session::flash('error', $exception->getMessage());
    } catch (Throwable) {
        Session::flash('error', 'No se pudo activar el bot. No se ha descontado ningún presupuesto.');
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/bots/stop' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        $botId = filter_var($_POST['bot_id'] ?? null, FILTER_VALIDATE_INT);

        if ($botId === false || $botId < 1) {
            throw new BotException('El bot indicado no es válido.');
        }

        $stop = new StopBot($pdo);
        $symbol = $stop->symbol($userId, $botId);
        $price = BinanceMarketDataClient::fromEnvironment()->price($symbol);
        $returned = $stop->execute($userId, $botId, $price);
        Session::flash('success', sprintf(
            'Bot #%d detenido. Se han devuelto $%s al efectivo de la cuenta.',
            $botId,
            number_format((float) $returned, 2, ',', '.'),
        ));
    } catch (BotException|MarketDataException $exception) {
        Session::flash('error', $exception->getMessage());
    } catch (Throwable) {
        Session::flash('error', 'No se pudo detener el bot. No se ha aplicado ningún cambio.');
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/alerts/respond' && $method === 'POST') {
    $userId = requireUser($authSession);

    try {
        $alertId = filter_var($_POST['alert_id'] ?? null, FILTER_VALIDATE_INT);
        $action = strtoupper((string) ($_POST['action'] ?? ''));

        if ($alertId === false || $alertId < 1) {
            throw new BotException('La alerta indicada no es válida.');
        }

        $alerts = new BotAlertService($pdo);

        if ($action === 'REJECT') {
            $alerts->reject($userId, $alertId);
            Session::flash('success', sprintf('Alerta #%d rechazada.', $alertId));
        } elseif ($action === 'ACCEPT') {
            $details = $alerts->details($userId, $alertId);
            $symbol = SupportedSymbol::fromInput((string) $details['symbol']);
            $price = BinanceMarketDataClient::fromEnvironment()->price($symbol);
            $orderId = $alerts->accept($userId, $alertId, $price, new BotTradeService($pdo));
            Session::flash('success', sprintf('Alerta #%d aceptada. Orden #%d ejecutada.', $alertId, $orderId));
        } else {
            throw new BotException('La respuesta a la alerta no es válida.');
        }
    } catch (BotException|MarketDataException $exception) {
        Session::flash('error', $exception->getMessage());
    } catch (Throwable) {
        Session::flash('error', 'No se pudo procesar la alerta.');
    }

    header('Location: /dashboard');
    exit;
}

if ($path === '/register') {
    if ($authSession->check()) {
        header('Location: /dashboard');
        exit;
    }

    if ($method === 'POST') {
        try {
            $userId = (new RegisterUser($pdo))->execute(
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (string) ($_POST['initial_balance'] ?? ''),
            );
            $authSession->login($userId);
            Csrf::rotate();
            Session::flash('success', 'Cuenta creada correctamente. Tu simulación ya está preparada.');
            header('Location: /dashboard');
            exit;
        } catch (AuthException $exception) {
            $error = $exception->getMessage();
        }
    }

    renderRegister($error);
    exit;
}

if ($path === '/login') {
    if ($authSession->check()) {
        header('Location: /dashboard');
        exit;
    }

    if ($method === 'POST') {
        try {
            $user = (new AuthenticateUser($pdo, new LoginRateLimiter($pdo)))->execute(
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            );
            $authSession->login($user['id']);
            Csrf::rotate();
            header('Location: /dashboard');
            exit;
        } catch (AuthException $exception) {
            $error = $exception->getMessage();
        }
    }

    renderLogin($error);
    exit;
}

if ($path === '/bots/ai/history' && $method === 'GET') {
    $userId = requireUser($authSession);
    $botId = filter_var($_GET['bot_id'] ?? null, FILTER_VALIDATE_INT);

    if ($botId === false || $botId < 1) {
        http_response_code(404);
        renderPage('Bot IA no encontrado', static function (): void {
            ?><div class="alert alert-danger">El Bot IA indicado no es válido.</div><a class="btn btn-primary" href="/dashboard">Volver al panel</a><?php
        });
        exit;
    }

    $botStatement = $pdo->prepare(
        "SELECT b.id, b.name, b.symbol, b.status, b.operation_mode, b.confidence_threshold,
                b.started_at, b.stopped_at, b.last_evaluated_at, s.sequence_number
         FROM bot_config b
         INNER JOIN simulation_sessions s ON s.id = b.session_id
         WHERE b.id = :bot_id AND b.user_id = :user_id AND b.type = 'AI'
         LIMIT 1",
    );
    $botStatement->execute(['bot_id' => $botId, 'user_id' => $userId]);
    $aiBot = $botStatement->fetch();

    if (!is_array($aiBot)) {
        http_response_code(404);
        renderPage('Bot IA no encontrado', static function (): void {
            ?><div class="alert alert-danger">No existe ese Bot IA en tu cuenta.</div><a class="btn btn-primary" href="/dashboard">Volver al panel</a><?php
        });
        exit;
    }

    (new BotAlertService($pdo))->expireAll();
    $logsStatement = $pdo->prepare(
        "SELECT id, level, event_type, message, context, created_at
         FROM bot_logs
         WHERE bot_config_id = :bot_id AND user_id = :user_id
           AND event_type IN ('AI_DECISION', 'AI_HOLD', 'AI_HOLD_NO_POSITION', 'AI_EVALUATION_ERROR')
         ORDER BY created_at DESC, id DESC
         LIMIT 100",
    );
    $logsStatement->execute(['bot_id' => $botId, 'user_id' => $userId]);
    $aiDecisions = array_map(static function (array $row): array {
        try {
            $row['details'] = is_string($row['context'])
                ? json_decode($row['context'], true, 512, JSON_THROW_ON_ERROR)
                : [];
        } catch (JsonException) {
            $row['details'] = [];
        }

        return $row;
    }, $logsStatement->fetchAll());

    $alertsHistoryStatement = $pdo->prepare(
        "SELECT id, signal_type, trigger_price, message, status, expires_at, responded_at, created_at
         FROM bot_alerts
         WHERE bot_config_id = :bot_id AND user_id = :user_id
         ORDER BY created_at DESC, id DESC
         LIMIT 100",
    );
    $alertsHistoryStatement->execute(['bot_id' => $botId, 'user_id' => $userId]);
    $aiAlerts = $alertsHistoryStatement->fetchAll();

    $botTransactionsStatement = $pdo->prepare(
        "SELECT id, order_id, side, price, quantity, gross_amount, fee_amount, net_amount,
                realized_pnl, created_at
         FROM transactions
         WHERE bot_config_id = :bot_id AND user_id = :user_id
         ORDER BY created_at DESC, id DESC
         LIMIT 100",
    );
    $botTransactionsStatement->execute(['bot_id' => $botId, 'user_id' => $userId]);
    $aiTransactions = $botTransactionsStatement->fetchAll();

    $usageDate = gmdate('Y-m-d');
    $usageStatement = $pdo->prepare('SELECT request_count FROM ai_usage_daily WHERE usage_date = :usage_date');
    $usageStatement->execute(['usage_date' => $usageDate]);
    $requestCount = (int) ($usageStatement->fetchColumn() ?: 0);
    $provider = Env::string('AI_PROVIDER', 'gemini');
    $model = Env::string('AI_MODEL', 'gemini-3.5-flash-lite');
    $tokenStatement = $pdo->prepare(
        'SELECT response_payload FROM ai_analysis_cache
         WHERE provider = :provider AND model = :model AND DATE(created_at) = :usage_date
           AND response_payload IS NOT NULL',
    );
    $tokenStatement->execute(['provider' => $provider, 'model' => $model, 'usage_date' => $usageDate]);
    $tokenUsage = ['prompt' => 0, 'output' => 0, 'total' => 0];

    foreach ($tokenStatement->fetchAll(PDO::FETCH_COLUMN) as $payload) {
        try {
            $metadata = json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR)['usageMetadata'] ?? [];
            $tokenUsage['prompt'] += (int) ($metadata['promptTokenCount'] ?? 0);
            $tokenUsage['output'] += (int) ($metadata['candidatesTokenCount'] ?? 0);
            $tokenUsage['total'] += (int) ($metadata['totalTokenCount'] ?? 0);
        } catch (JsonException) {
            continue;
        }
    }

    renderAiBotHistory(
        $aiBot,
        $aiDecisions,
        $aiAlerts,
        $aiTransactions,
        [
            'date' => $usageDate,
            'requests' => $requestCount,
            'provider' => $provider,
            'model' => $model,
            ...$tokenUsage,
        ],
    );
    exit;
}

if ($path === '/dashboard') {
    $userId = requireUser($authSession);
    $statement = $pdo->prepare(
        "SELECT u.name, u.email, u.cash_balance, u.initial_balance,
                u.buy_fee_percent, u.sell_fee_percent,
                s.id AS session_id, s.sequence_number, s.started_at,
                (SELECT COALESCE(SUM(b.cash_balance), 0) FROM bot_config b
                 WHERE b.session_id = s.id AND b.status = 'ACTIVE') AS bots_cash_balance,
                (SELECT COALESCE(SUM(t.fee_amount), 0) FROM transactions t
                 WHERE t.session_id = s.id) AS total_fees
         FROM users u
         INNER JOIN simulation_sessions s ON s.user_id = u.id AND s.status = 'ACTIVE'
         WHERE u.id = :user_id AND u.status = 'ACTIVE'
         LIMIT 1",
    );
    $statement->execute(['user_id' => $userId]);
    $account = $statement->fetch();

    if (!is_array($account)) {
        $authSession->logout();
        header('Location: /login');
        exit;
    }

    $positionsStatement = $pdo->prepare(
        "SELECT symbol, quantity_available, quantity_reserved, average_price, realized_pnl
         FROM portfolio
         WHERE user_id = :user_id AND session_id = :session_id AND owner_key = 'manual'
           AND (quantity_available > 0 OR quantity_reserved > 0)
         ORDER BY symbol",
    );
    $positionsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $positions = $positionsStatement->fetchAll();

    $analyticsPositionsStatement = $pdo->prepare(
        "SELECT p.symbol, p.owner_key, p.bot_config_id, p.quantity_available,
                p.quantity_reserved, p.average_price, b.name AS bot_name
         FROM portfolio p
         LEFT JOIN bot_config b ON b.id = p.bot_config_id
         WHERE p.user_id = :user_id AND p.session_id = :session_id
           AND (p.quantity_available > 0 OR p.quantity_reserved > 0)
         ORDER BY p.symbol, p.owner_key",
    );
    $analyticsPositionsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $analyticsPositions = $analyticsPositionsStatement->fetchAll();

    $ordersStatement = $pdo->prepare(
        "SELECT id, symbol, side, type, requested_quote_amount, requested_quantity,
                target_price, reserved_quote, reserved_quantity, created_at
         FROM orders
         WHERE user_id = :user_id AND session_id = :session_id AND status = 'PENDING'
         ORDER BY created_at DESC",
    );
    $ordersStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $pendingOrders = $ordersStatement->fetchAll();

    $transactionsStatement = $pdo->prepare(
        "SELECT id, symbol, side, price, quantity, gross_amount, fee_amount, net_amount,
                realized_pnl, bot_config_id, created_at
         FROM transactions
         WHERE user_id = :user_id AND session_id = :session_id
         ORDER BY created_at DESC, id DESC
         LIMIT 20",
    );
    $transactionsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $transactions = $transactionsStatement->fetchAll();

    $botsStatement = $pdo->prepare(
        "SELECT id, type, symbol, name, budget_initial, cash_balance, position_percent,
                operation_mode, rule_type, rule_parameters, stop_loss_percent,
                take_profit_percent, confidence_threshold, last_evaluated_at, started_at,
                exit_on_opposite_signal,
                (SELECT COUNT(*) FROM transactions t
                 WHERE t.bot_config_id = bot_config.id AND t.side = 'SELL') AS closed_trades,
                (SELECT COUNT(*) FROM transactions t
                 WHERE t.bot_config_id = bot_config.id AND t.side = 'SELL' AND t.realized_pnl > 0) AS winning_trades
                ,(SELECT COALESCE(p.quantity_available + p.quantity_reserved, 0)
                  FROM portfolio p WHERE p.bot_config_id = bot_config.id LIMIT 1) AS position_quantity
         FROM bot_config
         WHERE user_id = :user_id AND session_id = :session_id AND status = 'ACTIVE'
         ORDER BY started_at DESC, id DESC",
    );
    $botsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $activeBots = $botsStatement->fetchAll();

    (new BotAlertService($pdo))->expireAll();
    $alertsStatement = $pdo->prepare(
        "SELECT a.id, a.signal_type, a.trigger_price, a.message, a.expires_at,
                b.id AS bot_id, b.name AS bot_name, b.symbol
         FROM bot_alerts a
         INNER JOIN bot_config b ON b.id = a.bot_config_id
         WHERE a.user_id = :user_id AND b.session_id = :session_id
           AND a.status = 'PENDING' AND a.expires_at > UTC_TIMESTAMP()
         ORDER BY a.created_at DESC",
    );
    $alertsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $pendingAlerts = $alertsStatement->fetchAll();

    $botLogsStatement = $pdo->prepare(
        "SELECT l.id, l.level, l.event_type, l.message, l.context, l.created_at,
                b.name AS bot_name, b.type AS bot_type, b.symbol
         FROM bot_logs l
         INNER JOIN bot_config b ON b.id = l.bot_config_id
         WHERE l.user_id = :user_id AND b.session_id = :session_id
         ORDER BY l.created_at DESC, l.id DESC
         LIMIT 20",
    );
    $botLogsStatement->execute(['user_id' => $userId, 'session_id' => $account['session_id']]);
    $botLogs = $botLogsStatement->fetchAll();

    renderDashboard(
        $account,
        $positions,
        $analyticsPositions,
        $pendingOrders,
        $transactions,
        $activeBots,
        $pendingAlerts,
        $botLogs,
        Session::flash('success'),
        Session::flash('error'),
    );
    exit;
}

if ($path !== '/') {
    http_response_code(404);
    renderPage('Página no encontrada', static function (): void {
        ?><p class="text-secondary">La ruta solicitada no existe.</p><a class="btn btn-primary" href="/">Volver</a><?php
    });
    exit;
}

if ($authSession->check()) {
    header('Location: /dashboard');
    exit;
}

renderLanding();

function requireUser(AuthSession $authSession): int
{
    $userId = $authSession->userId();

    if ($userId === null) {
        header('Location: /login');
        exit;
    }

    return $userId;
}

/** @param array<string, mixed> $payload */
function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

function renderLanding(): void
{
    renderPage('Inicio', static function (): void {
        ?>
        <div class="row align-items-center g-5 py-lg-5">
            <div class="col-lg-7">
                <p class="text-info text-uppercase small fw-bold mb-2">BIGcrypto Simulator</p>
                <span class="badge rounded-pill text-bg-warning mb-3">Paper trading educativo</span>
                <h1 class="display-3 fw-bold lh-1 mb-4">Simula. Compara. Aprende.</h1>
                <p class="lead text-secondary mb-4">Evalúa trading manual, reglas técnicas y señales de IA sin arriesgar capital real.</p>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-warning btn-lg" href="/register">Crear cuenta</a>
                    <a class="btn btn-outline-light btn-lg" href="/login">Iniciar sesión</a>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card bg-black text-light border-secondary shadow-lg">
                    <div class="card-body p-4">
                        <h2 class="h5">Incluido en la simulación</h2>
                        <ul class="text-secondary mb-0">
                            <li>BTC, ETH, SOL, BNB, XRP y DOGE</li>
                            <li>Órdenes Market, Limit y Stop Loss</li>
                            <li>Bot IA y bot conservador</li>
                            <li>ROI, PnL, win rate y comisiones</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
        <?php
    });
}

function renderRegister(?string $error): void
{
    $name = Escape::html((string) ($_POST['name'] ?? ''));
    $email = Escape::html((string) ($_POST['email'] ?? ''));
    $balance = Escape::html((string) ($_POST['initial_balance'] ?? Env::string('DEFAULT_INITIAL_BALANCE', '10000')));

    renderPage('Crear cuenta', static function () use ($error, $name, $email, $balance): void {
        ?>
        <div class="row justify-content-center py-4">
            <div class="col-md-8 col-lg-6">
                <div class="card bg-black text-light border-secondary shadow">
                    <div class="card-body p-4 p-lg-5">
                        <p class="text-info text-uppercase small fw-bold mb-2">BIGcrypto Simulator</p>
                        <h1 class="h2 mb-1">Crear cuenta</h1>
                        <p class="text-secondary mb-4">Empieza con saldo completamente virtual.</p>
                        <?php if ($error !== null): ?>
                            <div class="alert alert-danger" role="alert"><?= Escape::html($error) ?></div>
                        <?php endif; ?>
                        <form method="post" action="/register" novalidate>
                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                            <div class="mb-3">
                                <label class="form-label" for="name">Nombre</label>
                                <input class="form-control" id="name" name="name" maxlength="100" required value="<?= $name ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="email">Correo electrónico</label>
                                <input class="form-control" type="email" id="email" name="email" maxlength="190" autocomplete="email" required value="<?= $email ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="password">Contraseña</label>
                                <input class="form-control" type="password" id="password" name="password" minlength="10" autocomplete="new-password" required>
                                <div class="form-text">Mínimo 10 caracteres.</div>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="initial_balance">Saldo inicial virtual (USD)</label>
                                <input class="form-control" type="number" id="initial_balance" name="initial_balance" min="1000" max="1000000" step="0.01" required value="<?= $balance ?>">
                            </div>
                            <button class="btn btn-warning w-100" type="submit">Crear simulación</button>
                        </form>
                        <p class="text-center text-secondary mt-4 mb-0">¿Ya tienes cuenta? <a href="/login">Inicia sesión</a></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    });
}

function renderLogin(?string $error): void
{
    $email = Escape::html((string) ($_POST['email'] ?? ''));

    renderPage('Iniciar sesión', static function () use ($error, $email): void {
        ?>
        <div class="row justify-content-center py-5">
            <div class="col-md-7 col-lg-5">
                <div class="card bg-black text-light border-secondary shadow">
                    <div class="card-body p-4 p-lg-5">
                        <p class="text-info text-uppercase small fw-bold mb-2">BIGcrypto Simulator</p>
                        <h1 class="h2 mb-1">Bienvenido</h1>
                        <p class="text-secondary mb-4">Accede a tu cartera virtual.</p>
                        <?php if ($error !== null): ?>
                            <div class="alert alert-danger" role="alert"><?= Escape::html($error) ?></div>
                        <?php endif; ?>
                        <form method="post" action="/login" novalidate>
                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                            <div class="mb-3">
                                <label class="form-label" for="email">Correo electrónico</label>
                                <input class="form-control" type="email" id="email" name="email" autocomplete="email" required value="<?= $email ?>">
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="password">Contraseña</label>
                                <input class="form-control" type="password" id="password" name="password" autocomplete="current-password" required>
                            </div>
                            <button class="btn btn-warning w-100" type="submit">Iniciar sesión</button>
                        </form>
                        <p class="text-center text-secondary mt-4 mb-0">¿No tienes cuenta? <a href="/register">Regístrate</a></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    });
}

/**
 * @param array<string, mixed> $account
 * @param list<array<string, mixed>> $positions
 * @param list<array<string, mixed>> $analyticsPositions
 * @param list<array<string, mixed>> $pendingOrders
 * @param list<array<string, mixed>> $transactions
 * @param list<array<string, mixed>> $activeBots
 * @param list<array<string, mixed>> $pendingAlerts
 * @param list<array<string, mixed>> $botLogs
 */
function renderDashboard(
    array $account,
    array $positions,
    array $analyticsPositions,
    array $pendingOrders,
    array $transactions,
    array $activeBots,
    array $pendingAlerts,
    array $botLogs,
    ?string $success,
    ?string $error,
): void
{
    renderPage('Dashboard', static function () use (
        $account,
        $positions,
        $analyticsPositions,
        $pendingOrders,
        $transactions,
        $activeBots,
        $pendingAlerts,
        $botLogs,
        $success,
        $error,
    ): void {
        $hasActiveAi = array_any($activeBots, static fn (array $bot): bool => $bot['type'] === 'AI');
        $hasActiveConservative = array_any($activeBots, static fn (array $bot): bool => $bot['type'] === 'CONSERVATIVE');
        $activeBotSymbols = array_fill_keys(
            array_map(static fn (array $bot): string => (string) $bot['symbol'], $activeBots),
            true,
        );
        $pendingBuyReserve = array_reduce(
            $pendingOrders,
            static fn (float $total, array $order): float => $total + (
                $order['side'] === 'BUY' ? (float) $order['reserved_quote'] : 0.0
            ),
            0.0,
        );
        ?>
        <nav class="navbar navbar-expand border-bottom border-secondary mb-4">
            <a class="navbar-brand text-light fw-bold" href="/dashboard">BIGcrypto Simulator</a>
            <div class="ms-auto d-flex align-items-center gap-3">
                <span class="text-secondary d-none d-md-inline"><?= Escape::html((string) $account['name']) ?></span>
                <form method="post" action="/logout">
                    <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                    <button class="btn btn-outline-light btn-sm" type="submit">Cerrar sesión</button>
                </form>
            </div>
        </nav>
        <?php if ($success !== null): ?>
            <div class="alert alert-success" role="alert"><?= Escape::html($success) ?></div>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= Escape::html($error) ?></div>
        <?php endif; ?>
        <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">
            <div>
                <p class="text-warning text-uppercase small fw-bold mb-1">Sesión #<?= (int) $account['sequence_number'] ?></p>
                <h1 class="h2 mb-0">Panel de simulación</h1>
            </div>
            <span class="badge text-bg-success">Mercado conectado</span>
        </div>
        <div class="row g-3">
            <div class="col-md-4">
                <div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Efectivo disponible</p>
                    <p class="display-6 fw-semibold mb-0">$<?= number_format((float) $account['cash_balance'], 2, ',', '.') ?></p>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Saldo inicial</p>
                    <p class="display-6 fw-semibold mb-0">$<?= number_format((float) $account['initial_balance'], 2, ',', '.') ?></p>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Comisiones compra / venta</p>
                    <p class="h3 fw-semibold mb-3"><?= number_format((float) $account['buy_fee_percent'], 3, ',', '.') ?>% / <?= number_format((float) $account['sell_fee_percent'], 3, ',', '.') ?>%</p>
                    <form class="row g-2" method="post" action="/settings/fees">
                        <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                        <div class="col-5">
                            <label class="visually-hidden" for="buy-fee">Comisión de compra</label>
                            <div class="input-group input-group-sm">
                                <input class="form-control" type="number" id="buy-fee" name="buy_fee" min="0" max="5" step="0.001" required value="<?= Escape::html((string) $account['buy_fee_percent']) ?>">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-5">
                            <label class="visually-hidden" for="sell-fee">Comisión de venta</label>
                            <div class="input-group input-group-sm">
                                <input class="form-control" type="number" id="sell-fee" name="sell_fee" min="0" max="5" step="0.001" required value="<?= Escape::html((string) $account['sell_fee_percent']) ?>">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-2 d-grid">
                            <button class="btn btn-outline-warning btn-sm" type="submit" aria-label="Guardar comisiones">✓</button>
                        </div>
                    </form>
                </div></div>
            </div>
        </div>
        <div class="row g-3 mt-1" id="portfolio-metrics"
             data-cash-balance="<?= Escape::html((string) $account['cash_balance']) ?>"
             data-bots-cash="<?= Escape::html((string) $account['bots_cash_balance']) ?>"
             data-pending-buy-reserve="<?= Escape::html(number_format($pendingBuyReserve, 8, '.', '')) ?>"
             data-initial-balance="<?= Escape::html((string) $account['initial_balance']) ?>">
            <div class="col-6 col-lg-3"><div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                <p class="text-secondary mb-1">Patrimonio total</p><p class="h3 mb-0" id="metric-equity">Calculando…</p>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                <p class="text-secondary mb-1">PnL no realizado</p><p class="h3 mb-0" id="metric-unrealized-pnl">Calculando…</p>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                <p class="text-secondary mb-1">ROI global</p><p class="h3 mb-0" id="metric-roi">Calculando…</p>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card bg-black text-light border-secondary h-100"><div class="card-body">
                <p class="text-secondary mb-1">Comisiones acumuladas</p><p class="h3 mb-0">$<?= number_format((float) $account['total_fees'], 4, ',', '.') ?></p>
            </div></div></div>
        </div>
        <div class="d-none" id="portfolio-positions-data">
            <?php foreach ($analyticsPositions as $metricPosition): ?>
                <span data-metric-position
                      data-symbol="<?= Escape::html((string) $metricPosition['symbol']) ?>"
                      data-owner-key="<?= Escape::html((string) $metricPosition['owner_key']) ?>"
                      data-quantity="<?= Escape::html(bcadd((string) $metricPosition['quantity_available'], (string) $metricPosition['quantity_reserved'], 12)) ?>"
                      data-average-price="<?= Escape::html((string) $metricPosition['average_price']) ?>"></span>
            <?php endforeach; ?>
        </div>
        <div class="d-none" id="transaction-markers-data">
            <?php foreach ($transactions as $markerTransaction): ?>
                <span data-transaction-marker
                      data-id="<?= (int) $markerTransaction['id'] ?>"
                      data-symbol="<?= Escape::html((string) $markerTransaction['symbol']) ?>"
                      data-side="<?= Escape::html((string) $markerTransaction['side']) ?>"
                      data-source="<?= $markerTransaction['bot_config_id'] === null ? 'Manual' : 'Bot' ?>"
                      data-time="<?= strtotime((string) $markerTransaction['created_at'] . ' UTC') ?>"></span>
            <?php endforeach; ?>
        </div>
        <section class="mt-4" aria-labelledby="market-heading">
            <div class="card bg-black text-light border-secondary shadow-sm">
                <div class="card-body p-3 p-lg-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                        <div>
                            <p class="text-warning text-uppercase small fw-bold mb-1">Mercado en tiempo real</p>
                            <h2 class="h4 mb-0" id="market-heading"><span id="chart-symbol-label">BTC</span> / USD virtual</h2>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <label class="visually-hidden" for="chart-symbol">Criptoactivo</label>
                            <select class="form-select form-select-sm market-symbol-select" id="chart-symbol">
                                <option value="BTCUSDT">BTC / USDT</option>
                                <option value="ETHUSDT">ETH / USDT</option>
                                <option value="SOLUSDT">SOL / USDT</option>
                                <option value="BNBUSDT">BNB / USDT</option>
                                <option value="XRPUSDT">XRP / USDT</option>
                                <option value="DOGEUSDT">DOGE / USDT</option>
                            </select>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Temporalidad del gráfico">
                                <button class="btn btn-warning" type="button" data-chart-interval="1m">1m</button>
                                <button class="btn btn-outline-warning" type="button" data-chart-interval="5m">5m</button>
                                <button class="btn btn-outline-warning" type="button" data-chart-interval="15m">15m</button>
                                <button class="btn btn-outline-warning" type="button" data-chart-interval="1h">1h</button>
                            </div>
                        </div>
                    </div>
                    <div class="row g-2 mb-3" id="market-price-strip" aria-live="polite">
                        <?php foreach (['BTC', 'ETH', 'SOL', 'BNB', 'XRP', 'DOGE'] as $asset): ?>
                            <div class="col-6 col-md-4 col-xl-2">
                                <button class="market-price-card w-100 text-start" type="button" data-market-symbol="<?= $asset ?>USDT">
                                    <span class="small text-secondary d-block"><?= $asset ?></span>
                                    <strong data-price-for="<?= $asset ?>USDT">—</strong>
                                </button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div id="market-error" class="alert alert-danger d-none" role="alert"></div>
                    <div id="market-chart" class="market-chart" aria-label="Gráfico de velas japonesas"></div>
                    <div class="d-flex flex-wrap justify-content-between gap-2 mt-2 small text-secondary">
                        <span>1 USDT = 1 USD virtual · Actualización cada 5 segundos</span>
                        <a class="text-secondary" href="https://www.tradingview.com/" target="_blank" rel="noopener noreferrer">Gráficos por TradingView</a>
                    </div>
                </div>
            </div>
        </section>
        <section class="card bg-black text-light border-secondary mt-4" aria-labelledby="position-valuation-heading">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                    <div>
                        <p class="text-info text-uppercase small fw-bold mb-1">Cartera valorada en tiempo real</p>
                        <h2 class="h4 mb-0" id="position-valuation-heading">Detalle de posiciones</h2>
                    </div>
                    <span class="small text-secondary">El coste invertido incluye las comisiones de compra</span>
                </div>
                <?php if ($analyticsPositions === []): ?>
                    <p class="text-secondary mb-0">Todavía no hay posiciones abiertas para valorar.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0 position-valuation-table">
                            <thead><tr><th>Activo</th><th>Origen</th><th>Cantidad</th><th>Precio medio</th><th>Invertido</th><th>Precio actual</th><th>Valor actual</th><th>PnL latente</th><th>Variación</th></tr></thead>
                            <tbody>
                            <?php foreach ($analyticsPositions as $valuationPosition): ?>
                                <?php
                                $totalQuantity = bcadd((string) $valuationPosition['quantity_available'], (string) $valuationPosition['quantity_reserved'], 12);
                                $investedAmount = bcmul($totalQuantity, (string) $valuationPosition['average_price'], 8);
                                ?>
                                <tr data-position-valuation
                                    data-symbol="<?= Escape::html((string) $valuationPosition['symbol']) ?>"
                                    data-quantity="<?= Escape::html($totalQuantity) ?>"
                                    data-average-price="<?= Escape::html((string) $valuationPosition['average_price']) ?>">
                                    <th><?= Escape::html(str_replace('USDT', '', (string) $valuationPosition['symbol'])) ?></th>
                                    <td><?= $valuationPosition['bot_config_id'] === null
                                        ? '<span class="badge text-bg-secondary">Manual</span>'
                                        : '<span class="badge text-bg-info">' . Escape::html((string) ($valuationPosition['bot_name'] ?? 'Bot')) . '</span>' ?></td>
                                    <td><?= Escape::html(rtrim(rtrim(number_format((float) $totalQuantity, 8, '.', ''), '0'), '.')) ?></td>
                                    <td>$<?= number_format((float) $valuationPosition['average_price'], 2, ',', '.') ?></td>
                                    <td>$<?= number_format((float) $investedAmount, 2, ',', '.') ?></td>
                                    <td data-position-current-price>Calculando…</td>
                                    <td data-position-market-value>Calculando…</td>
                                    <td data-position-pnl>Calculando…</td>
                                    <td data-position-change>Calculando…</td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="mt-4" aria-labelledby="bots-heading">
            <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
                <div>
                    <p class="text-warning text-uppercase small fw-bold mb-1">Automatización</p>
                    <h2 class="h3 mb-0" id="bots-heading">Bots algorítmicos</h2>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-outline-warning btn-sm" type="button" id="alert-sound-toggle" aria-pressed="true">Sonido: activado</button>
                    <span class="badge text-bg-secondary"><?= count($activeBots) ?> activos</span>
                </div>
            </div>

            <details class="card bg-black text-light border-secondary mb-3" id="bot-help">
                <summary class="card-header p-3 fw-semibold">Cómo funcionan los bots y sus modos</summary>
                <div class="card-body p-4">
                    <div class="row g-4">
                        <div class="col-lg-6">
                            <h3 class="h5 text-info">Bot IA</h3>
                            <p class="text-secondary">Cada 15 minutos analiza velas cerradas de 1m, 5m, 15m y 1h mediante Gemini. Devuelve una decisión BUY, SELL o HOLD, confianza, riesgo y una justificación técnica.</p>
                            <ul class="mb-0">
                                <li>Solo puede existir un Bot IA activo por usuario.</li>
                                <li>No puede convivir con un Bot Conservador activo.</li>
                                <li>Opera únicamente si alcanza la confianza mínima configurada.</li>
                                <li>Utiliza el porcentaje elegido del efectivo propio del bot.</li>
                            </ul>
                        </div>
                        <div class="col-lg-6">
                            <h3 class="h5 text-success">Bot Conservador</h3>
                            <p class="text-secondary">Cada minuto evalúa velas cerradas mediante una regla: umbral de precio, cruce de medias o soporte/resistencia.</p>
                            <ul class="mb-0">
                                <li>Stop Loss y Take Profit son obligatorios.</li>
                                <li>No puede convivir con un Bot IA activo.</li>
                                <li>Puede cerrar ante una señal técnica opuesta si se activa esa opción.</li>
                                <li>Una condición mantenida no repite entradas: necesita una señal nueva.</li>
                            </ul>
                        </div>
                        <div class="col-12"><hr class="border-secondary my-0"></div>
                        <div class="col-md-6">
                            <h3 class="h6 text-warning">Modo Alerta</h3>
                            <p class="mb-0 text-secondary">Las entradas y salidas por señal técnica esperan tu confirmación y caducan a los 15 minutos. Antes de ejecutar se revalidan al precio vigente.</p>
                        </div>
                        <div class="col-md-6">
                            <h3 class="h6 text-warning">Modo Automático</h3>
                            <p class="mb-0 text-secondary">El bot ejecuta directamente las señales válidas sin intervención del usuario.</p>
                        </div>
                        <div class="col-12">
                            <div class="alert alert-warning mb-0"><strong>Protección automática:</strong> Stop Loss y Take Profit se ejecutan siempre de forma automática, también en modo Alerta.</div>
                        </div>
                    </div>
                </div>
            </details>

            <div id="bot-alert-state" data-alert-ids="<?= Escape::html(implode(',', array_map(static fn (array $alert): int => (int) $alert['id'], $pendingAlerts))) ?>"></div>
            <div class="alert alert-info d-none" id="bot-alert-refresh" role="alert">
                Ha llegado una nueva alerta de bot. <a class="alert-link" href="/dashboard">Actualizar el panel</a>
            </div>

            <?php if ($pendingAlerts !== []): ?>
                <div class="mb-3" aria-labelledby="pending-alerts-heading">
                    <h3 class="h5" id="pending-alerts-heading">Alertas pendientes</h3>
                    <div class="row g-3">
                        <?php foreach ($pendingAlerts as $alert): ?>
                            <div class="col-lg-6">
                                <article class="alert <?= $alert['signal_type'] === 'BUY' ? 'alert-success' : 'alert-danger' ?> mb-0">
                                    <div class="d-flex justify-content-between gap-3">
                                        <strong><?= Escape::html((string) $alert['bot_name']) ?> · <?= Escape::html((string) $alert['signal_type']) ?></strong>
                                        <span>#<?= (int) $alert['id'] ?></span>
                                    </div>
                                    <p class="my-2"><?= Escape::html((string) $alert['message']) ?></p>
                                    <p class="small mb-3">Precio de señal: $<?= number_format((float) $alert['trigger_price'], 4, ',', '.') ?> · Caduca: <?= Escape::html((string) $alert['expires_at']) ?> UTC</p>
                                    <div class="d-flex gap-2">
                                        <form method="post" action="/alerts/respond">
                                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                            <input type="hidden" name="alert_id" value="<?= (int) $alert['id'] ?>">
                                            <input type="hidden" name="action" value="ACCEPT">
                                            <button class="btn btn-dark btn-sm" type="submit">Aceptar y ejecutar</button>
                                        </form>
                                        <form method="post" action="/alerts/respond">
                                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                            <input type="hidden" name="alert_id" value="<?= (int) $alert['id'] ?>">
                                            <input type="hidden" name="action" value="REJECT">
                                            <button class="btn btn-outline-dark btn-sm" type="submit">Rechazar</button>
                                        </form>
                                    </div>
                                </article>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($activeBots !== []): ?>
                <div class="row g-3 mb-3">
                    <?php foreach ($activeBots as $bot): ?>
                        <div class="col-md-6 col-xl-4">
                            <article class="card bg-black text-light border-warning h-100"
                                     data-bot-metric
                                     data-bot-id="<?= (int) $bot['id'] ?>"
                                     data-symbol="<?= Escape::html((string) $bot['symbol']) ?>"
                                     data-budget="<?= Escape::html((string) $bot['budget_initial']) ?>"
                                     data-cash="<?= Escape::html((string) $bot['cash_balance']) ?>"
                                     data-quantity="<?= Escape::html((string) ($bot['position_quantity'] ?? '0')) ?>">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between gap-2">
                                        <h3 class="h5 mb-1"><?= Escape::html((string) $bot['name']) ?></h3>
                                        <span class="badge <?= $bot['type'] === 'AI' ? 'text-bg-info' : 'text-bg-success' ?>"><?= $bot['type'] === 'AI' ? 'IA' : 'Conservador' ?></span>
                                    </div>
                                    <p class="text-secondary small mb-3">#<?= (int) $bot['id'] ?> · <?= Escape::html((string) $bot['operation_mode']) ?> · <?= number_format((float) $bot['position_percent'], 0) ?>% por operación</p>
                                    <div class="d-flex justify-content-between"><span class="text-secondary">Presupuesto inicial</span><strong>$<?= number_format((float) $bot['budget_initial'], 2, ',', '.') ?></strong></div>
                                    <div class="d-flex justify-content-between"><span class="text-secondary">Efectivo del bot</span><strong>$<?= number_format((float) $bot['cash_balance'], 2, ',', '.') ?></strong></div>
                                    <div class="d-flex justify-content-between"><span class="text-secondary">ROI del bot</span><strong data-bot-roi>Calculando…</strong></div>
                                    <?php $winRate = (int) $bot['closed_trades'] > 0 ? ((int) $bot['winning_trades'] / (int) $bot['closed_trades']) * 100 : 0.0; ?>
                                    <div class="d-flex justify-content-between"><span class="text-secondary">Win Rate</span><strong><?= number_format($winRate, 1, ',', '.') ?>% (<?= (int) $bot['winning_trades'] ?>/<?= (int) $bot['closed_trades'] ?>)</strong></div>
                                    <?php if ($bot['type'] === 'AI'): ?>
                                        <div class="d-flex justify-content-between"><span class="text-secondary">Confianza mínima</span><strong><?= (int) $bot['confidence_threshold'] ?>/10</strong></div>
                                        <a class="btn btn-info btn-sm w-100 mt-3" href="/bots/ai/history?bot_id=<?= (int) $bot['id'] ?>">Ver decisiones y consumo IA</a>
                                    <?php else: ?>
                                        <div class="d-flex justify-content-between"><span class="text-secondary">Regla</span><strong><?= Escape::html((string) $bot['rule_type']) ?></strong></div>
                                        <div class="d-flex justify-content-between"><span class="text-secondary">SL / TP</span><strong><?= number_format((float) $bot['stop_loss_percent'], 1, ',', '.') ?>% / <?= number_format((float) $bot['take_profit_percent'], 1, ',', '.') ?>%</strong></div>
                                        <div class="d-flex justify-content-between"><span class="text-secondary">Salida opuesta</span><strong><?= (int) $bot['exit_on_opposite_signal'] === 1 ? 'Sí' : 'No' ?></strong></div>
                                    <?php endif; ?>
                                    <form class="mt-3" method="post" action="/bots/stop" data-confirm="Al detener el bot se cancelarán sus alertas y órdenes, y se liquidará su posición al precio actual. ¿Deseas continuar?">
                                        <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                        <input type="hidden" name="bot_id" value="<?= (int) $bot['id'] ?>">
                                        <button class="btn btn-outline-danger btn-sm w-100" type="submit">Detener bot</button>
                                    </form>
                                </div>
                            </article>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="row g-3 align-items-start">
                <div class="col-xl-5">
                    <?php if ($hasActiveAi || $hasActiveConservative): ?>
                        <article class="card bg-black text-light border-secondary bot-creator-disabled" aria-labelledby="ai-creator-disabled-heading">
                            <div class="card-header p-3 d-flex justify-content-between align-items-center gap-2">
                                <strong id="ai-creator-disabled-heading">Crear Bot IA</strong>
                                <span class="badge text-bg-secondary">No disponible</span>
                            </div>
                            <div class="card-body">
                                <p class="mb-0 text-secondary">
                                    <?= $hasActiveConservative
                                        ? 'El Bot IA y el Bot Conservador no pueden convivir. Detén los bots conservadores activos antes de configurar un Bot IA.'
                                        : 'Ya existe un Bot IA activo. Detén el bot actual antes de configurar otro.' ?>
                                </p>
                            </div>
                        </article>
                    <?php else: ?>
                    <details class="card bg-black text-light border-info">
                        <summary class="card-header p-3 fw-semibold">Crear Bot IA</summary>
                        <div class="card-body">
                            <p class="text-secondary small">Análisis multitemporal cada 15 minutos mediante Gemini.</p>
                            <form method="post" action="/bots/create">
                                <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                <input type="hidden" name="bot_type" value="AI">
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label class="form-label" for="ai-symbol">Activo</label>
                                        <select class="form-select" id="ai-symbol" name="symbol" required>
                                            <?php foreach (['BTC', 'ETH', 'SOL', 'BNB', 'XRP', 'DOGE'] as $asset): ?>
                                                <option value="<?= $asset ?>USDT"><?= $asset ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="ai-mode">Modo</label>
                                        <select class="form-select" id="ai-mode" name="operation_mode" required>
                                            <option value="ALERT">Alerta</option>
                                            <option value="AUTO">Automático</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="ai-budget">Presupuesto fijo</label>
                                        <div class="input-group"><span class="input-group-text">$</span><input class="form-control" type="number" id="ai-budget" name="budget" min="100" max="<?= Escape::html((string) $account['cash_balance']) ?>" step="0.01" value="1000" required></div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="ai-position">Por operación</label>
                                        <div class="input-group"><input class="form-control" type="number" id="ai-position" name="position_percent" min="10" max="100" step="1" value="25" required><span class="input-group-text">%</span></div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="ai-confidence">Confianza mínima: <strong id="ai-confidence-output">7</strong>/10</label>
                                        <input class="form-range" type="range" id="ai-confidence" name="confidence_threshold" min="1" max="10" value="7">
                                    </div>
                                </div>
                                <button class="btn btn-info w-100 mt-3" type="submit">Activar Bot IA</button>
                            </form>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>
                <div class="col-xl-7">
                    <?php if ($hasActiveAi): ?>
                        <article class="card bg-black text-light border-secondary bot-creator-disabled" aria-labelledby="conservative-creator-disabled-heading">
                            <div class="card-header p-3 d-flex justify-content-between align-items-center gap-2">
                                <strong id="conservative-creator-disabled-heading">Crear Bot Conservador</strong>
                                <span class="badge text-bg-secondary">No disponible</span>
                            </div>
                            <div class="card-body">
                                <p class="mb-0 text-secondary">El Bot IA y el Bot Conservador no pueden convivir. Detén el Bot IA activo antes de configurar un Bot Conservador.</p>
                            </div>
                        </article>
                    <?php else: ?>
                    <details class="card bg-black text-light border-success">
                        <summary class="card-header p-3 fw-semibold">Crear Bot Conservador</summary>
                        <div class="card-body">
                            <form method="post" action="/bots/create" id="conservative-bot-form">
                                <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                <input type="hidden" name="bot_type" value="CONSERVATIVE">
                                <div class="row g-3">
                                    <div class="col-sm-4">
                                        <label class="form-label" for="conservative-symbol">Activo</label>
                                        <select class="form-select" id="conservative-symbol" name="symbol" required>
                                            <?php foreach (['BTC', 'ETH', 'SOL', 'BNB', 'XRP', 'DOGE'] as $asset): ?>
                                                <?php $symbolValue = $asset . 'USDT'; ?>
                                                <option value="<?= $symbolValue ?>" <?= isset($activeBotSymbols[$symbolValue]) ? 'disabled' : '' ?>><?= $asset ?><?= isset($activeBotSymbols[$symbolValue]) ? ' · bot activo' : '' ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label" for="conservative-mode">Modo</label>
                                        <select class="form-select" id="conservative-mode" name="operation_mode" required><option value="ALERT">Alerta</option><option value="AUTO">Automático</option></select>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label" for="conservative-interval">Temporalidad</label>
                                        <select class="form-select" id="conservative-interval" name="interval" required><option>1m</option><option>5m</option><option selected>15m</option><option>1h</option></select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="conservative-budget">Presupuesto fijo</label>
                                        <div class="input-group"><span class="input-group-text">$</span><input class="form-control" type="number" id="conservative-budget" name="budget" min="100" max="<?= Escape::html((string) $account['cash_balance']) ?>" step="0.01" value="1000" required></div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="conservative-position">Por operación</label>
                                        <div class="input-group"><input class="form-control" type="number" id="conservative-position" name="position_percent" min="10" max="100" step="1" value="25" required><span class="input-group-text">%</span></div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="conservative-rule">Regla de entrada</label>
                                        <select class="form-select" id="conservative-rule" name="rule_type" required>
                                            <option value="PRICE_THRESHOLD">Umbral de precio</option>
                                            <option value="SMA_CROSS">Cruce de medias SMA</option>
                                            <option value="SUPPORT_RESISTANCE">Soporte / resistencia</option>
                                        </select>
                                    </div>
                                    <div class="col-12" data-rule-fields="PRICE_THRESHOLD">
                                        <div class="row g-2">
                                            <div class="col-sm-7"><label class="form-label" for="threshold-price">Precio umbral</label><input class="form-control" type="number" id="threshold-price" name="threshold_price" min="0.00000001" step="0.00000001" required></div>
                                            <div class="col-sm-5"><label class="form-label" for="threshold-direction">Cruce</label><select class="form-select" id="threshold-direction" name="rule_direction" required><option value="BELOW">Hacia abajo</option><option value="ABOVE">Hacia arriba</option></select></div>
                                        </div>
                                    </div>
                                    <div class="col-12 d-none" data-rule-fields="SMA_CROSS">
                                        <div class="row g-2"><div class="col-6"><label class="form-label" for="fast-period">SMA rápida</label><input class="form-control" type="number" id="fast-period" name="fast_period" min="2" max="199" value="9" disabled required></div><div class="col-6"><label class="form-label" for="slow-period">SMA lenta</label><input class="form-control" type="number" id="slow-period" name="slow_period" min="3" max="200" value="21" disabled required></div></div>
                                    </div>
                                    <div class="col-12 d-none" data-rule-fields="SUPPORT_RESISTANCE">
                                        <div class="row g-2"><div class="col-sm-6"><label class="form-label" for="lookback">Número de velas</label><input class="form-control" type="number" id="lookback" name="lookback" min="5" max="200" value="20" disabled required></div><div class="col-sm-6"><label class="form-label" for="break-direction">Ruptura</label><select class="form-select" id="break-direction" name="rule_direction" disabled required><option value="BREAKOUT">Resistencia al alza</option><option value="BREAKDOWN">Soporte a la baja</option></select></div></div>
                                    </div>
                                    <div class="col-sm-6"><label class="form-label" for="stop-loss">Stop Loss</label><div class="input-group"><input class="form-control" type="number" id="stop-loss" name="stop_loss" min="0.1" max="50" step="0.1" value="5" required><span class="input-group-text">%</span></div></div>
                                    <div class="col-sm-6"><label class="form-label" for="take-profit">Take Profit</label><div class="input-group"><input class="form-control" type="number" id="take-profit" name="take_profit" min="0.1" max="100" step="0.1" value="10" required><span class="input-group-text">%</span></div></div>
                                    <div class="col-12">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" role="switch" id="exit-opposite" name="exit_on_opposite_signal" value="1" checked>
                                            <label class="form-check-label" for="exit-opposite">Cerrar la posición cuando aparezca la señal técnica opuesta</label>
                                        </div>
                                    </div>
                                </div>
                                <button class="btn btn-success w-100 mt-3" type="submit">Activar Bot Conservador</button>
                            </form>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <section class="row g-4 mt-1" aria-label="Operativa manual">
            <div class="col-lg-5">
                <div class="card bg-black text-light border-secondary h-100">
                    <div class="card-body p-4">
                        <p class="text-warning text-uppercase small fw-bold mb-1">Paper trading</p>
                        <h2 class="h4 mb-4">Nueva orden manual</h2>
                        <form method="post" action="/trade" id="trade-form">
                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label" for="trade-symbol">Activo</label>
                                    <select class="form-select" id="trade-symbol" name="symbol" required>
                                        <?php foreach (['BTC', 'ETH', 'SOL', 'BNB', 'XRP', 'DOGE'] as $asset): ?>
                                            <option value="<?= $asset ?>USDT"><?= $asset ?> / USD virtual</option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="trade-side">Operación</label>
                                    <select class="form-select" id="trade-side" name="side" required>
                                        <option value="BUY">Comprar</option>
                                        <option value="SELL">Vender</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="trade-type">Tipo</label>
                                    <select class="form-select" id="trade-type" name="type" required>
                                        <option value="MARKET">Mercado</option>
                                        <option value="LIMIT">Límite</option>
                                        <option value="STOP_LOSS">Stop Loss</option>
                                    </select>
                                </div>
                                <div class="col-12" id="trade-quote-group">
                                    <label class="form-label" for="trade-quote">Importe de compra (USD virtual)</label>
                                    <input class="form-control" type="number" id="trade-quote" name="quote_amount" min="0.01" step="0.01" placeholder="1000.00">
                                    <div class="form-text">La comisión se añadirá al importe indicado.</div>
                                </div>
                                <div class="col-12 d-none" id="trade-quantity-group">
                                    <label class="form-label" for="trade-quantity">Cantidad de criptomoneda</label>
                                    <div class="input-group">
                                        <input class="form-control" type="number" id="trade-quantity" name="quantity" min="0.00000001" step="0.00000001" placeholder="0.001">
                                        <button class="btn btn-outline-warning" type="button" id="trade-max">Máximo</button>
                                    </div>
                                    <div class="form-text" id="trade-available">Disponible: 0</div>
                                </div>
                                <div class="col-12 d-none" id="trade-target-group">
                                    <label class="form-label" for="trade-target">Precio objetivo (USD virtual)</label>
                                    <input class="form-control" type="number" id="trade-target" name="target_price" min="0.00000001" step="0.00000001" placeholder="Precio objetivo">
                                </div>
                            </div>
                            <div class="border border-secondary rounded p-3 my-4 small">
                                <div class="d-flex justify-content-between"><span class="text-secondary">Precio actual</span><strong id="trade-current-price">—</strong></div>
                                <div class="d-flex justify-content-between"><span class="text-secondary">Comisión aplicable</span><strong id="trade-fee" data-buy-fee="<?= Escape::html((string) $account['buy_fee_percent']) ?>" data-sell-fee="<?= Escape::html((string) $account['sell_fee_percent']) ?>"><?= Escape::html((string) $account['buy_fee_percent']) ?>%</strong></div>
                            </div>
                            <button class="btn btn-warning w-100" type="submit" id="trade-submit">Comprar a mercado</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card bg-black text-light border-secondary mb-4">
                    <div class="card-body p-4">
                        <h2 class="h4">Posiciones manuales</h2>
                        <?php if ($positions === []): ?>
                            <p class="text-secondary mb-0">Todavía no hay activos en cartera.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead><tr><th>Activo</th><th>Disponible</th><th>Reservado</th><th>Precio medio</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($positions as $position): ?>
                                        <tr data-position-symbol="<?= Escape::html((string) $position['symbol']) ?>" data-position-available="<?= Escape::html((string) $position['quantity_available']) ?>">
                                            <th><?= Escape::html(str_replace('USDT', '', (string) $position['symbol'])) ?></th>
                                            <td><?= Escape::html(rtrim(rtrim(number_format((float) $position['quantity_available'], 8, '.', ''), '0'), '.')) ?></td>
                                            <td><?= Escape::html(rtrim(rtrim(number_format((float) $position['quantity_reserved'], 8, '.', ''), '0'), '.')) ?></td>
                                            <td>$<?= number_format((float) $position['average_price'], 2, ',', '.') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card bg-black text-light border-secondary">
                    <div class="card-body p-4">
                        <h2 class="h4">Órdenes pendientes <span class="badge text-bg-secondary"><?= count($pendingOrders) ?></span></h2>
                        <?php if ($pendingOrders === []): ?>
                            <p class="text-secondary mb-0">No hay órdenes pendientes.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead><tr><th>#</th><th>Orden</th><th>Objetivo</th><th>Reserva</th><th></th></tr></thead>
                                    <tbody>
                                    <?php foreach ($pendingOrders as $order): ?>
                                        <tr>
                                            <td><?= (int) $order['id'] ?></td>
                                            <td><?= Escape::html((string) $order['side']) ?> <?= Escape::html(str_replace('USDT', '', (string) $order['symbol'])) ?><br><span class="small text-secondary"><?= Escape::html((string) $order['type']) ?> · GTC</span></td>
                                            <td>$<?= number_format((float) $order['target_price'], 4, ',', '.') ?></td>
                                            <td><?= $order['side'] === 'BUY'
                                                ? '$' . number_format((float) $order['reserved_quote'], 2, ',', '.')
                                                : Escape::html(rtrim(rtrim(number_format((float) $order['reserved_quantity'], 8, '.', ''), '0'), '.')) ?></td>
                                            <td>
                                                <form method="post" action="/orders/cancel">
                                                    <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                                                    <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                                    <button class="btn btn-outline-danger btn-sm" type="submit">Cancelar</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
        <section class="card bg-black text-light border-secondary mt-4">
            <div class="card-body p-4">
                <h2 class="h4">Últimas transacciones</h2>
                <?php if ($transactions === []): ?>
                    <p class="text-secondary mb-0">El historial se mostrará después de la primera operación.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead><tr><th>Fecha</th><th>Operación</th><th>Precio</th><th>Cantidad</th><th>Comisión</th><th>PnL realizado</th></tr></thead>
                            <tbody>
                            <?php foreach ($transactions as $transaction): ?>
                                <tr>
                                    <td><?= Escape::html((string) $transaction['created_at']) ?></td>
                                    <td><span class="badge <?= $transaction['side'] === 'BUY' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= Escape::html((string) $transaction['side']) ?></span> <?= Escape::html(str_replace('USDT', '', (string) $transaction['symbol'])) ?></td>
                                    <td>$<?= number_format((float) $transaction['price'], 4, ',', '.') ?></td>
                                    <td><?= Escape::html(rtrim(rtrim(number_format((float) $transaction['quantity'], 8, '.', ''), '0'), '.')) ?></td>
                                    <td>$<?= number_format((float) $transaction['fee_amount'], 4, ',', '.') ?></td>
                                    <td><?= $transaction['realized_pnl'] === null ? '—' : '$' . number_format((float) $transaction['realized_pnl'], 2, ',', '.') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="card bg-black text-light border-secondary mt-4" aria-labelledby="bot-log-heading">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <p class="text-warning text-uppercase small fw-bold mb-1">Explicabilidad y auditoría</p>
                        <h2 class="h4 mb-0" id="bot-log-heading">Actividad reciente de bots</h2>
                    </div>
                    <span class="badge text-bg-secondary">Últimos <?= count($botLogs) ?> eventos</span>
                </div>
                <?php if ($botLogs === []): ?>
                    <p class="text-secondary mb-0">Las señales, decisiones, operaciones y errores aparecerán aquí cuando se ejecute un bot.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead><tr><th>Fecha</th><th>Bot</th><th>Evento</th><th>Confianza / Riesgo</th><th>Justificación</th></tr></thead>
                            <tbody>
                            <?php foreach ($botLogs as $botLog): ?>
                                <?php
                                $logContext = is_string($botLog['context']) ? json_decode($botLog['context'], true) : null;
                                $confidence = is_array($logContext) && isset($logContext['confidence']) ? (int) $logContext['confidence'] : null;
                                $risk = is_array($logContext) && isset($logContext['risk']) ? (int) $logContext['risk'] : null;
                                ?>
                                <tr>
                                    <td class="text-nowrap"><?= Escape::html((string) $botLog['created_at']) ?></td>
                                    <td><strong><?= Escape::html((string) $botLog['bot_name']) ?></strong><br><span class="small text-secondary"><?= Escape::html(str_replace('USDT', '', (string) $botLog['symbol'])) ?> · <?= $botLog['bot_type'] === 'AI' ? 'IA' : 'Conservador' ?></span></td>
                                    <td><span class="badge <?= match ($botLog['level']) { 'ERROR' => 'text-bg-danger', 'WARNING' => 'text-bg-warning', default => 'text-bg-info' } ?>"><?= Escape::html((string) $botLog['event_type']) ?></span></td>
                                    <td><?= $confidence === null ? '—' : $confidence . '/10' ?> / <?= $risk === null ? '—' : $risk . '/10' ?></td>
                                    <td class="bot-log-message"><?= Escape::html((string) $botLog['message']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="card bg-black text-light border-danger mt-4" aria-labelledby="reset-heading">
            <div class="card-body p-4">
                <div class="row align-items-end g-3">
                    <div class="col-lg-7">
                        <p class="text-danger text-uppercase small fw-bold mb-1">Zona de reinicio</p>
                        <h2 class="h4" id="reset-heading">Reiniciar cuenta de simulación</h2>
                        <p class="text-secondary mb-0">Restablece el efectivo al saldo inicial, cancela órdenes, detiene bots y archiva el historial actual.</p>
                    </div>
                    <div class="col-lg-5">
                        <form method="post" action="/account/reset">
                            <input type="hidden" name="_csrf" value="<?= Escape::html(Csrf::token()) ?>">
                            <label class="form-label" for="reset-confirmation">Escribe <strong>REINICIAR</strong> para confirmar</label>
                            <div class="input-group">
                                <input class="form-control" type="text" id="reset-confirmation" name="confirmation" required autocomplete="off" pattern="REINICIAR">
                                <button class="btn btn-danger" type="submit">Reiniciar cuenta</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
        <div class="alert alert-warning mt-4 mb-0">Aplicación educativa: no utiliza dinero real ni ofrece asesoramiento financiero.</div>
        <script src="/assets/vendor/lightweight-charts-5.2.0.js" defer></script>
        <script src="/assets/dashboard.js?v=<?= (int) filemtime(__DIR__ . '/assets/dashboard.js') ?>" defer></script>
        <?php
    });
}

/**
 * @param list<array<string, mixed>> $decisions
 * @param list<array<string, mixed>> $alerts
 * @param list<array<string, mixed>> $transactions
 * @param array<string, int|float|string> $usage
 */
function renderAiBotHistory(array $bot, array $decisions, array $alerts, array $transactions, array $usage): void
{
    $alertsById = [];

    foreach ($alerts as $alert) {
        $alertsById[(int) $alert['id']] = $alert;
    }

    renderPage('Decisiones del Bot IA', static function () use ($bot, $decisions, $alerts, $alertsById, $transactions, $usage): void {
        ?>
        <nav class="navbar navbar-expand border-bottom border-secondary mb-4">
            <a class="navbar-brand text-light fw-bold" href="/dashboard">BIGcrypto Simulator</a>
            <a class="btn btn-outline-light btn-sm ms-auto" href="/dashboard">Volver al panel</a>
        </nav>

        <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">
            <div>
                <p class="text-info text-uppercase small fw-bold mb-1">Explicabilidad y auditoría</p>
                <h1 class="h2 mb-1"><?= Escape::html((string) $bot['name']) ?></h1>
                <p class="text-secondary mb-0">
                    #<?= (int) $bot['id'] ?> · <?= Escape::html((string) $bot['symbol']) ?> ·
                    <?= Escape::html((string) $bot['operation_mode']) ?> · confianza mínima <?= (int) $bot['confidence_threshold'] ?>/10
                </p>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <span class="badge <?= $bot['status'] === 'ACTIVE' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= Escape::html((string) $bot['status']) ?></span>
                <a class="btn btn-info btn-sm" href="/bots/ai/history?bot_id=<?= (int) $bot['id'] ?>">Actualizar datos</a>
            </div>
        </div>

        <section class="row g-3 mb-4" aria-labelledby="ai-consumption-heading">
            <div class="col-12"><h2 class="h4 mb-0" id="ai-consumption-heading">Consumo de IA hoy <span class="small text-secondary">(UTC)</span></h2></div>
            <div class="col-md-4">
                <article class="card bg-black text-light border-info h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Peticiones enviadas</p>
                    <p class="display-6 fw-semibold mb-2"><?= (int) $usage['requests'] ?></p>
                    <p class="small text-secondary mb-0">Solicitudes registradas hoy por la integración.</p>
                </div></article>
            </div>
            <div class="col-md-4">
                <article class="card bg-black text-light border-secondary h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Tokens procesados</p>
                    <p class="display-6 fw-semibold mb-2"><?= number_format((int) $usage['total'], 0, ',', '.') ?></p>
                    <p class="small text-secondary mb-0">Entrada: <?= number_format((int) $usage['prompt'], 0, ',', '.') ?> · Salida: <?= number_format((int) $usage['output'], 0, ',', '.') ?></p>
                </div></article>
            </div>
            <div class="col-md-4">
                <article class="card bg-black text-light border-secondary h-100"><div class="card-body">
                    <p class="text-secondary mb-1">Integración activa</p>
                    <p class="h5 mb-2"><?= Escape::html((string) $usage['provider']) ?></p>
                    <p class="small text-secondary mb-0"><?= Escape::html((string) $usage['model']) ?></p>
                </div></article>
            </div>
        </section>

        <section class="card bg-black text-light border-info mb-4" aria-labelledby="ai-decisions-heading">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div><p class="text-info text-uppercase small fw-bold mb-1">Razonamiento del modelo</p><h2 class="h4 mb-0" id="ai-decisions-heading">Historial de decisiones</h2></div>
                    <span class="badge text-bg-secondary"><?= count($decisions) ?> evaluaciones</span>
                </div>
                <?php if ($decisions === []): ?>
                    <p class="text-secondary mb-0">Todavía no hay evaluaciones registradas para este bot. Se generará una al ejecutar el planificador en su siguiente ventana de 15 minutos.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead><tr><th>Fecha</th><th>Decisión</th><th>Confianza</th><th>Riesgo</th><th>Respuesta de la IA</th><th>Resultado en la plataforma</th></tr></thead>
                            <tbody>
                            <?php foreach ($decisions as $decisionRow): ?>
                                <?php
                                $details = is_array($decisionRow['details']) ? $decisionRow['details'] : [];
                                $decision = strtoupper((string) ($details['decision'] ?? ($decisionRow['event_type'] === 'AI_EVALUATION_ERROR' ? 'ERROR' : 'HOLD')));
                                $outcome = (string) ($details['outcome'] ?? match ((string) $decisionRow['event_type']) {
                                    'AI_EVALUATION_ERROR' => 'FAILED',
                                    'AI_HOLD_NO_POSITION' => 'NO_POSITION',
                                    default => 'HOLD',
                                });
                                $outcomeLabel = match ($outcome) {
                                    'TRADE_EXECUTED' => 'Compraventa virtual ejecutada',
                                    'ALERT_CREATED' => 'Alerta creada',
                                    'ALERT_ALREADY_PENDING' => 'Ya existía una alerta pendiente',
                                    'LOW_CONFIDENCE' => 'Confianza inferior al umbral',
                                    'NO_POSITION' => 'Sin posición disponible para vender',
                                    'POSITION_ALREADY_OPEN' => 'Posición ya abierta',
                                    'QUOTA_BLOCKED' => 'Bloqueada por límite diario',
                                    'FAILED' => 'Error en el análisis',
                                    default => 'Sin operación (HOLD)',
                                };
                                $alertId = isset($details['alert_id']) ? (int) $details['alert_id'] : 0;
                                $linkedAlert = $alertId > 0 ? ($alertsById[$alertId] ?? null) : null;
                                ?>
                                <tr>
                                    <td class="text-nowrap"><?= Escape::html((string) $decisionRow['created_at']) ?> UTC</td>
                                    <td><span class="badge <?= match ($decision) { 'BUY' => 'text-bg-success', 'SELL', 'ERROR' => 'text-bg-danger', default => 'text-bg-secondary' } ?>"><?= Escape::html($decision) ?></span></td>
                                    <td><?= isset($details['confidence']) ? (int) $details['confidence'] . '/10' : '—' ?></td>
                                    <td><?= isset($details['risk']) ? (int) $details['risk'] . '/10' : '—' ?></td>
                                    <td class="bot-log-message"><?= Escape::html((string) ($details['explanation'] ?? $decisionRow['message'])) ?></td>
                                    <td>
                                        <strong><?= Escape::html($outcomeLabel) ?></strong>
                                        <?php if (isset($details['order_id']) && $details['order_id'] !== null): ?><br><span class="small text-secondary">Orden #<?= (int) $details['order_id'] ?></span><?php endif; ?>
                                        <?php if ($linkedAlert !== null): ?>
                                            <br><span class="badge mt-1 <?= match ($linkedAlert['status']) { 'ACCEPTED' => 'text-bg-success', 'REJECTED' => 'text-bg-danger', 'PENDING' => 'text-bg-warning', default => 'text-bg-secondary' } ?>">
                                                Alerta #<?= $alertId ?> · <?= match ($linkedAlert['status']) { 'ACCEPTED' => 'aceptada y ejecutada', 'REJECTED' => 'rechazada', 'PENDING' => 'pendiente', default => 'caducada' } ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <div class="row g-4">
            <div class="col-xl-6">
                <section class="card bg-black text-light border-warning h-100" aria-labelledby="ai-alerts-history-heading"><div class="card-body p-4">
                    <h2 class="h4" id="ai-alerts-history-heading">Alertas emitidas</h2>
                    <?php if ($alerts === []): ?><p class="text-secondary mb-0">Este bot aún no ha emitido alertas.</p><?php else: ?>
                        <div class="table-responsive"><table class="table table-dark table-hover align-middle mb-0">
                            <thead><tr><th>Fecha</th><th>Señal</th><th>Precio</th><th>Estado</th></tr></thead><tbody>
                            <?php foreach ($alerts as $alert): ?><tr>
                                <td class="text-nowrap"><?= Escape::html((string) $alert['created_at']) ?></td>
                                <td><span class="badge <?= $alert['signal_type'] === 'BUY' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= Escape::html((string) $alert['signal_type']) ?></span></td>
                                <td>$<?= number_format((float) $alert['trigger_price'], 4, ',', '.') ?></td>
                                <td><span class="badge <?= match ($alert['status']) { 'ACCEPTED' => 'text-bg-success', 'REJECTED' => 'text-bg-danger', 'PENDING' => 'text-bg-warning', default => 'text-bg-secondary' } ?>"><?= match ($alert['status']) { 'ACCEPTED' => 'Aceptada y ejecutada', 'REJECTED' => 'Rechazada', 'PENDING' => 'Pendiente', default => 'Caducada' } ?></span></td>
                            </tr><?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                </div></section>
            </div>
            <div class="col-xl-6">
                <section class="card bg-black text-light border-success h-100" aria-labelledby="ai-trades-history-heading"><div class="card-body p-4">
                    <h2 class="h4" id="ai-trades-history-heading">Operaciones virtuales ejecutadas</h2>
                    <?php if ($transactions === []): ?><p class="text-secondary mb-0">Este bot aún no ha ejecutado compraventas.</p><?php else: ?>
                        <div class="table-responsive"><table class="table table-dark table-hover align-middle mb-0">
                            <thead><tr><th>Fecha</th><th>Orden</th><th>Operación</th><th>Precio</th><th>Comisión</th><th>PnL</th></tr></thead><tbody>
                            <?php foreach ($transactions as $transaction): ?><tr>
                                <td class="text-nowrap"><?= Escape::html((string) $transaction['created_at']) ?></td>
                                <td>#<?= (int) $transaction['order_id'] ?></td>
                                <td><span class="badge <?= $transaction['side'] === 'BUY' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= Escape::html((string) $transaction['side']) ?></span></td>
                                <td>$<?= number_format((float) $transaction['price'], 4, ',', '.') ?></td>
                                <td>$<?= number_format((float) $transaction['fee_amount'], 4, ',', '.') ?></td>
                                <td><?= $transaction['realized_pnl'] === null ? '—' : '$' . number_format((float) $transaction['realized_pnl'], 2, ',', '.') ?></td>
                            </tr><?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                </div></section>
            </div>
        </div>
        <div class="alert alert-warning mt-4 mb-0">Todas las operaciones mostradas son simuladas. No se emplea dinero real ni se ofrece asesoramiento financiero.</div>
        <?php
    });
}

/** @param callable(): void $content */
function renderPage(string $title, callable $content): void
{
    ?>
    <!doctype html>
    <html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Simulador educativo de trading algorítmico con IA">
        <title><?= Escape::html($title) ?> | BIGcrypto Simulator</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="/assets/app.css?v=<?= (int) filemtime(__DIR__ . '/assets/app.css') ?>" rel="stylesheet">
    </head>
    <body class="bg-dark text-light min-vh-100">
        <main class="container py-4 py-lg-5">
            <?php $content(); ?>
        </main>
    </body>
    </html>
    <?php
}
