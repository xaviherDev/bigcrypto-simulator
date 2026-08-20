SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS system_counters (
    counter_key VARCHAR(64) PRIMARY KEY,
    counter_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO system_counters (counter_key, counter_value)
VALUES ('registered_users', 0)
ON DUPLICATE KEY UPDATE counter_key = VALUES(counter_key);

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    initial_balance DECIMAL(20, 8) NOT NULL DEFAULT 10000.00000000,
    cash_balance DECIMAL(20, 8) NOT NULL DEFAULT 10000.00000000,
    buy_fee_percent DECIMAL(8, 5) NOT NULL DEFAULT 0.00000,
    sell_fee_percent DECIMAL(8, 5) NOT NULL DEFAULT 0.00000,
    status ENUM('ACTIVE', 'DISABLED') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_login_at TIMESTAMP NULL,
    CONSTRAINT uq_users_email UNIQUE (email),
    CONSTRAINT chk_users_initial_balance CHECK (initial_balance >= 0),
    CONSTRAINT chk_users_cash_balance CHECK (cash_balance >= 0),
    CONSTRAINT chk_users_buy_fee CHECK (buy_fee_percent BETWEEN 0 AND 5),
    CONSTRAINT chk_users_sell_fee CHECK (sell_fee_percent BETWEEN 0 AND 5)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS simulation_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    sequence_number INT UNSIGNED NOT NULL,
    initial_balance DECIMAL(20, 8) NOT NULL,
    status ENUM('ACTIVE', 'ARCHIVED') NOT NULL DEFAULT 'ACTIVE',
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at TIMESTAMP NULL,
    reset_reason VARCHAR(255) NULL,
    active_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'ACTIVE' THEN user_id ELSE NULL END
    ) STORED,
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT uq_sessions_sequence UNIQUE (user_id, sequence_number),
    CONSTRAINT uq_sessions_one_active UNIQUE (active_user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bot_config (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    type ENUM('AI', 'CONSERVATIVE') NOT NULL,
    symbol ENUM('BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'BNBUSDT', 'XRPUSDT', 'DOGEUSDT') NOT NULL,
    name VARCHAR(100) NOT NULL,
    budget_initial DECIMAL(20, 8) NOT NULL,
    cash_balance DECIMAL(20, 8) NOT NULL,
    position_percent DECIMAL(5, 2) NOT NULL DEFAULT 25.00,
    operation_mode ENUM('AUTO', 'ALERT') NOT NULL DEFAULT 'AUTO',
    rule_type ENUM('PRICE_THRESHOLD', 'SMA_CROSS', 'SUPPORT_RESISTANCE') NULL,
    rule_parameters JSON NULL,
    stop_loss_percent DECIMAL(5, 2) NULL,
    take_profit_percent DECIMAL(5, 2) NULL,
    exit_on_opposite_signal BOOLEAN NOT NULL DEFAULT TRUE,
    confidence_threshold TINYINT UNSIGNED NULL,
    status ENUM('ACTIVE', 'STOPPING', 'STOPPED') NOT NULL DEFAULT 'ACTIVE',
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    stopped_at TIMESTAMP NULL,
    last_evaluated_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bots_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_bots_session FOREIGN KEY (session_id) REFERENCES simulation_sessions(id),
    CONSTRAINT chk_bots_budget CHECK (budget_initial > 0),
    CONSTRAINT chk_bots_cash CHECK (cash_balance >= 0),
    CONSTRAINT chk_bots_position_percent CHECK (position_percent BETWEEN 10 AND 100),
    CONSTRAINT chk_bots_confidence CHECK (confidence_threshold IS NULL OR confidence_threshold BETWEEN 1 AND 10),
    CONSTRAINT chk_bots_stop_loss CHECK (stop_loss_percent IS NULL OR stop_loss_percent BETWEEN 0.1 AND 50),
    CONSTRAINT chk_bots_take_profit CHECK (take_profit_percent IS NULL OR take_profit_percent BETWEEN 0.1 AND 100)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS active_bot_slots (
    user_id BIGINT UNSIGNED NOT NULL,
    symbol VARCHAR(16) NOT NULL,
    bot_config_id BIGINT UNSIGNED NOT NULL,
    acquired_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, symbol),
    CONSTRAINT uq_active_bot UNIQUE (bot_config_id),
    CONSTRAINT fk_active_slots_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_active_slots_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS active_ai_slots (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    bot_config_id BIGINT UNSIGNED NOT NULL,
    acquired_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_active_ai_bot UNIQUE (bot_config_id),
    CONSTRAINT fk_active_ai_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_active_ai_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bot_runtime_state (
    bot_config_id BIGINT UNSIGNED PRIMARY KEY,
    last_closed_candle_time BIGINT UNSIGNED NULL,
    last_signal_candle_time BIGINT UNSIGNED NULL,
    last_signal_type ENUM('BUY', 'SELL', 'HOLD') NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bot_runtime_config FOREIGN KEY (bot_config_id) REFERENCES bot_config(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS portfolio (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    symbol ENUM('BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'BNBUSDT', 'XRPUSDT', 'DOGEUSDT') NOT NULL,
    owner_type ENUM('MANUAL', 'BOT') NOT NULL,
    owner_key VARCHAR(64) NOT NULL,
    bot_config_id BIGINT UNSIGNED NULL,
    quantity_available DECIMAL(28, 12) NOT NULL DEFAULT 0,
    quantity_reserved DECIMAL(28, 12) NOT NULL DEFAULT 0,
    average_price DECIMAL(20, 8) NOT NULL DEFAULT 0,
    realized_pnl DECIMAL(20, 8) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT uq_portfolio_owner UNIQUE (session_id, symbol, owner_key),
    CONSTRAINT fk_portfolio_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_portfolio_session FOREIGN KEY (session_id) REFERENCES simulation_sessions(id),
    CONSTRAINT fk_portfolio_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id),
    CONSTRAINT chk_portfolio_available CHECK (quantity_available >= 0),
    CONSTRAINT chk_portfolio_reserved CHECK (quantity_reserved >= 0),
    CONSTRAINT chk_portfolio_average CHECK (average_price >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    bot_config_id BIGINT UNSIGNED NULL,
    symbol ENUM('BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'BNBUSDT', 'XRPUSDT', 'DOGEUSDT') NOT NULL,
    source ENUM('MANUAL', 'AI_BOT', 'CONSERVATIVE_BOT') NOT NULL,
    side ENUM('BUY', 'SELL') NOT NULL,
    type ENUM('MARKET', 'LIMIT', 'STOP_LOSS') NOT NULL,
    status ENUM('PENDING', 'EXECUTED', 'CANCELLED', 'EXPIRED', 'FAILED') NOT NULL,
    requested_quote_amount DECIMAL(20, 8) NULL,
    requested_quantity DECIMAL(28, 12) NULL,
    target_price DECIMAL(20, 8) NULL,
    reserved_quote DECIMAL(20, 8) NOT NULL DEFAULT 0,
    reserved_quantity DECIMAL(28, 12) NOT NULL DEFAULT 0,
    fee_percent DECIMAL(8, 5) NOT NULL DEFAULT 0,
    executed_price DECIMAL(20, 8) NULL,
    executed_quantity DECIMAL(28, 12) NULL,
    error_message VARCHAR(500) NULL,
    expires_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    executed_at TIMESTAMP NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_orders_session FOREIGN KEY (session_id) REFERENCES simulation_sessions(id),
    CONSTRAINT fk_orders_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id),
    CONSTRAINT chk_orders_quote CHECK (requested_quote_amount IS NULL OR requested_quote_amount > 0),
    CONSTRAINT chk_orders_quantity CHECK (requested_quantity IS NULL OR requested_quantity > 0),
    CONSTRAINT chk_orders_target CHECK (target_price IS NULL OR target_price > 0),
    INDEX idx_orders_pending (status, symbol, type),
    INDEX idx_orders_user_session (user_id, session_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS transactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    bot_config_id BIGINT UNSIGNED NULL,
    symbol ENUM('BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'BNBUSDT', 'XRPUSDT', 'DOGEUSDT') NOT NULL,
    source ENUM('MANUAL', 'AI_BOT', 'CONSERVATIVE_BOT', 'SYSTEM') NOT NULL,
    side ENUM('BUY', 'SELL') NOT NULL,
    price DECIMAL(20, 8) NOT NULL,
    quantity DECIMAL(28, 12) NOT NULL,
    gross_amount DECIMAL(20, 8) NOT NULL,
    fee_amount DECIMAL(20, 8) NOT NULL DEFAULT 0,
    net_amount DECIMAL(20, 8) NOT NULL,
    realized_pnl DECIMAL(20, 8) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_transactions_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_transactions_session FOREIGN KEY (session_id) REFERENCES simulation_sessions(id),
    CONSTRAINT fk_transactions_order FOREIGN KEY (order_id) REFERENCES orders(id),
    CONSTRAINT fk_transactions_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id),
    INDEX idx_transactions_history (user_id, session_id, created_at),
    INDEX idx_transactions_bot (bot_config_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bot_alerts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_config_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    symbol VARCHAR(16) NOT NULL,
    signal_type ENUM('BUY', 'SELL') NOT NULL,
    trigger_price DECIMAL(20, 8) NOT NULL,
    message VARCHAR(500) NOT NULL,
    status ENUM('PENDING', 'ACCEPTED', 'REJECTED', 'EXPIRED') NOT NULL DEFAULT 'PENDING',
    expires_at TIMESTAMP NOT NULL,
    responded_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pending_bot_config_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'PENDING' THEN bot_config_id ELSE NULL END
    ) STORED,
    CONSTRAINT fk_alerts_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id),
    CONSTRAINT fk_alerts_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT uq_alerts_one_pending UNIQUE (pending_bot_config_id),
    INDEX idx_alerts_pending (user_id, status, expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bot_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_config_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    level ENUM('DEBUG', 'INFO', 'WARNING', 'ERROR') NOT NULL DEFAULT 'INFO',
    event_type VARCHAR(64) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    context JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_bot_logs_bot FOREIGN KEY (bot_config_id) REFERENCES bot_config(id),
    CONSTRAINT fk_bot_logs_user FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX idx_bot_logs_bot (bot_config_id, created_at),
    INDEX idx_bot_logs_level (level, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ai_analysis_cache (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    symbol VARCHAR(16) NOT NULL,
    interval_start TIMESTAMP NOT NULL,
    provider VARCHAR(50) NOT NULL,
    model VARCHAR(100) NOT NULL,
    status ENUM('SUCCESS', 'FAILED', 'QUOTA_BLOCKED') NOT NULL,
    decision ENUM('BUY', 'SELL', 'HOLD') NOT NULL DEFAULT 'HOLD',
    confidence TINYINT UNSIGNED NOT NULL DEFAULT 1,
    risk_level TINYINT UNSIGNED NOT NULL DEFAULT 10,
    explanation VARCHAR(1000) NOT NULL,
    request_payload JSON NULL,
    response_payload JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_ai_cache_window UNIQUE (symbol, interval_start, provider, model),
    CONSTRAINT chk_ai_confidence CHECK (confidence BETWEEN 1 AND 10),
    CONSTRAINT chk_ai_risk CHECK (risk_level BETWEEN 1 AND 10)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ai_usage_daily (
    usage_date DATE PRIMARY KEY,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_hash CHAR(64) NOT NULL,
    email_hash CHAR(64) NOT NULL,
    succeeded BOOLEAN NOT NULL DEFAULT FALSE,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_attempts_ip (ip_hash, attempted_at),
    INDEX idx_login_attempts_email (email_hash, attempted_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS scheduler_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    status ENUM('RUNNING', 'SUCCESS', 'FAILED', 'SKIPPED') NOT NULL,
    orders_checked INT UNSIGNED NOT NULL DEFAULT 0,
    orders_executed INT UNSIGNED NOT NULL DEFAULT 0,
    bots_checked INT UNSIGNED NOT NULL DEFAULT 0,
    ai_requests INT UNSIGNED NOT NULL DEFAULT 0,
    error_message VARCHAR(1000) NULL,
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TIMESTAMP NULL,
    INDEX idx_scheduler_runs_started (started_at)
) ENGINE=InnoDB;
