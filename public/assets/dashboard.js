(() => {
    'use strict';

    const chartContainer = document.getElementById('market-chart');

    if (!chartContainer || !window.LightweightCharts) {
        return;
    }

    const symbolSelect = document.getElementById('chart-symbol');
    const symbolLabel = document.getElementById('chart-symbol-label');
    const errorBox = document.getElementById('market-error');
    const intervalButtons = [...document.querySelectorAll('[data-chart-interval]')];
    const symbolButtons = [...document.querySelectorAll('[data-market-symbol]')];
    let selectedSymbol = symbolSelect.value;
    let selectedInterval = '1m';
    let requestSequence = 0;
    let renderedChartKey = null;
    let chartRequestsInFlight = 0;

    const chart = LightweightCharts.createChart(chartContainer, {
        autoSize: true,
        layout: {
            background: {type: 'solid', color: '#000000'},
            textColor: '#adb5bd',
            attributionLogo: true,
        },
        grid: {
            vertLines: {color: '#1e2124'},
            horzLines: {color: '#1e2124'},
        },
        rightPriceScale: {borderColor: '#343a40'},
        timeScale: {
            borderColor: '#343a40',
            timeVisible: true,
            secondsVisible: false,
        },
    });
    const candleSeries = chart.addSeries(LightweightCharts.CandlestickSeries, {
        upColor: '#20c997',
        downColor: '#dc3545',
        borderVisible: false,
        wickUpColor: '#20c997',
        wickDownColor: '#dc3545',
    });
    const transactionMarkers = LightweightCharts.createSeriesMarkers(candleSeries, []);

    const updateTransactionMarkers = (candles) => {
        if (!Array.isArray(candles) || candles.length === 0) {
            transactionMarkers.setMarkers([]);
            return;
        }

        const firstTime = Number(candles[0].time);
        const lastTime = Number(candles[candles.length - 1].time);
        const markers = [...document.querySelectorAll('[data-transaction-marker]')]
            .filter((transaction) => transaction.dataset.symbol === selectedSymbol)
            .map((transaction) => ({
                id: transaction.dataset.id,
                time: Number(transaction.dataset.time),
                position: transaction.dataset.side === 'BUY' ? 'belowBar' : 'aboveBar',
                color: transaction.dataset.side === 'BUY' ? '#20c997' : '#dc3545',
                shape: transaction.dataset.side === 'BUY' ? 'arrowUp' : 'arrowDown',
                text: `${transaction.dataset.side === 'BUY' ? 'Compra' : 'Venta'} · ${transaction.dataset.source}`,
            }))
            .filter((marker) => marker.time >= firstTime && marker.time <= lastTime)
            .sort((left, right) => left.time - right.time);

        transactionMarkers.setMarkers(markers);
    };

    const showError = (message = '') => {
        errorBox.textContent = message;
        errorBox.classList.toggle('d-none', message === '');
    };

    const fetchJson = async (url) => {
        const response = await fetch(url, {
            headers: {'Accept': 'application/json'},
            credentials: 'same-origin',
        });
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.error || 'No se pudieron cargar los datos de mercado.');
        }

        return payload;
    };

    const formatPrice = (price) => new Intl.NumberFormat('es-ES', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: Number(price) < 1 ? 4 : 2,
        maximumFractionDigits: Number(price) < 1 ? 6 : 2,
    }).format(Number(price));

    const formatPercent = (value) => `${new Intl.NumberFormat('es-ES', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
        signDisplay: 'always',
    }).format(Number(value))}%`;

    const applyPerformanceColor = (element, value) => {
        if (!element) {
            return;
        }

        element.classList.remove('text-success', 'text-danger');
        element.classList.add(Number(value) >= 0 ? 'text-success' : 'text-danger');
    };

    const updatePortfolioMetrics = (prices) => {
        const metrics = document.getElementById('portfolio-metrics');

        if (!metrics) {
            return;
        }

        const cashBalance = Number(metrics.dataset.cashBalance || 0);
        const botsCash = Number(metrics.dataset.botsCash || 0);
        const pendingBuyReserve = Number(metrics.dataset.pendingBuyReserve || 0);
        const initialBalance = Number(metrics.dataset.initialBalance || 0);
        let marketValue = 0;
        let unrealizedPnl = 0;

        document.querySelectorAll('[data-metric-position]').forEach((position) => {
            const price = Number(prices[position.dataset.symbol]);
            const quantity = Number(position.dataset.quantity || 0);
            const averagePrice = Number(position.dataset.averagePrice || 0);

            if (Number.isFinite(price)) {
                marketValue += quantity * price;
                unrealizedPnl += quantity * (price - averagePrice);
            }
        });

        const equity = cashBalance + botsCash + pendingBuyReserve + marketValue;
        const roi = initialBalance > 0 ? ((equity - initialBalance) / initialBalance) * 100 : 0;
        const equityElement = document.getElementById('metric-equity');
        const pnlElement = document.getElementById('metric-unrealized-pnl');
        const roiElement = document.getElementById('metric-roi');

        if (equityElement) {
            equityElement.textContent = formatPrice(equity);
        }
        if (pnlElement) {
            pnlElement.textContent = formatPrice(unrealizedPnl);
            applyPerformanceColor(pnlElement, unrealizedPnl);
        }
        if (roiElement) {
            roiElement.textContent = formatPercent(roi);
            applyPerformanceColor(roiElement, roi);
        }

        document.querySelectorAll('[data-bot-metric]').forEach((bot) => {
            const price = Number(prices[bot.dataset.symbol]);
            const budget = Number(bot.dataset.budget || 0);
            const botEquity = Number(bot.dataset.cash || 0) + Number(bot.dataset.quantity || 0) * price;
            const botRoi = budget > 0 && Number.isFinite(price) ? ((botEquity - budget) / budget) * 100 : 0;
            const roiOutput = bot.querySelector('[data-bot-roi]');

            if (roiOutput) {
                roiOutput.textContent = formatPercent(botRoi);
                applyPerformanceColor(roiOutput, botRoi);
            }
        });

        document.querySelectorAll('[data-position-valuation]').forEach((position) => {
            const price = Number(prices[position.dataset.symbol]);
            const quantity = Number(position.dataset.quantity || 0);
            const averagePrice = Number(position.dataset.averagePrice || 0);

            if (!Number.isFinite(price)) {
                return;
            }

            const invested = quantity * averagePrice;
            const marketValue = quantity * price;
            const pnl = marketValue - invested;
            const change = invested > 0 ? (pnl / invested) * 100 : 0;
            const currentPrice = position.querySelector('[data-position-current-price]');
            const marketValueOutput = position.querySelector('[data-position-market-value]');
            const pnlOutput = position.querySelector('[data-position-pnl]');
            const changeOutput = position.querySelector('[data-position-change]');

            currentPrice.textContent = formatPrice(price);
            marketValueOutput.textContent = formatPrice(marketValue);
            pnlOutput.textContent = formatPrice(pnl);
            changeOutput.textContent = formatPercent(change);
            applyPerformanceColor(pnlOutput, pnl);
            applyPerformanceColor(changeOutput, change);
        });
    };

    const loadPrices = async () => {
        try {
            const payload = await fetchJson('/api/market/prices');

            Object.entries(payload.prices).forEach(([symbol, price]) => {
                const element = document.querySelector(`[data-price-for="${symbol}"]`);

                if (element) {
                    element.textContent = formatPrice(price);
                    element.dataset.rawPrice = price;
                }
            });

            updatePortfolioMetrics(payload.prices);
            updateTradeSummary();
        } catch (error) {
            showError(error.message);
        }
    };

    const loadChart = async (fitContent = true) => {
        if (!fitContent && chartRequestsInFlight > 0) {
            return;
        }

        const sequence = ++requestSequence;
        const symbol = selectedSymbol;
        const interval = selectedInterval;
        const chartKey = `${symbol}:${interval}`;
        const requiresFullReload = fitContent || renderedChartKey !== chartKey;
        ++chartRequestsInFlight;
        showError();

        try {
            const query = new URLSearchParams({
                symbol,
                interval,
                limit: requiresFullReload ? '200' : '2',
            });
            const payload = await fetchJson(`/api/market/klines?${query}`);

            if (
                sequence !== requestSequence
                || symbol !== selectedSymbol
                || interval !== selectedInterval
                || payload.candles.length === 0
            ) {
                return;
            }

            if (requiresFullReload) {
                candleSeries.setData(payload.candles);
                updateTransactionMarkers(payload.candles);
                chart.timeScale().fitContent();
                renderedChartKey = chartKey;
            } else {
                try {
                    candleSeries.update(payload.candles[payload.candles.length - 1]);
                } catch {
                    renderedChartKey = null;
                    await loadChart(true);
                    return;
                }
            }

            chartContainer.dataset.renderedSymbol = symbol;
            chartContainer.dataset.renderedInterval = interval;
        } catch (error) {
            if (sequence === requestSequence && symbol === selectedSymbol && interval === selectedInterval) {
                showError(error.message);
            }
        } finally {
            --chartRequestsInFlight;
        }
    };

    const selectSymbol = (symbol) => {
        selectedSymbol = symbol;
        symbolSelect.value = symbol;
        symbolLabel.textContent = symbol.replace('USDT', '');
        symbolButtons.forEach((button) => button.classList.toggle('active', button.dataset.marketSymbol === symbol));
        refreshMarket(true);
    };

    const refreshMarket = async (fitContent = false) => {
        await Promise.all([loadPrices(), loadChart(fitContent)]);
    };

    const tradeSymbol = document.getElementById('trade-symbol');
    const tradeSide = document.getElementById('trade-side');
    const tradeType = document.getElementById('trade-type');
    const quoteGroup = document.getElementById('trade-quote-group');
    const quantityGroup = document.getElementById('trade-quantity-group');
    const targetGroup = document.getElementById('trade-target-group');
    const quoteInput = document.getElementById('trade-quote');
    const quantityInput = document.getElementById('trade-quantity');
    const targetInput = document.getElementById('trade-target');
    const availableText = document.getElementById('trade-available');
    const maxButton = document.getElementById('trade-max');
    const submitButton = document.getElementById('trade-submit');
    const currentPriceText = document.getElementById('trade-current-price');
    const feeText = document.getElementById('trade-fee');

    function availableFor(symbol) {
        const row = document.querySelector(`[data-position-symbol="${symbol}"]`);

        return row?.dataset.positionAvailable || '0';
    }

    function updateTradeSummary() {
        if (!tradeSymbol) {
            return;
        }

        const priceElement = document.querySelector(`[data-price-for="${tradeSymbol.value}"]`);
        currentPriceText.textContent = priceElement?.dataset.rawPrice
            ? formatPrice(priceElement.dataset.rawPrice)
            : '—';
    }

    const updateTradeForm = () => {
        if (!tradeType) {
            return;
        }

        if (tradeType.value === 'STOP_LOSS') {
            tradeSide.value = 'SELL';
        }

        if (tradeSide.value === 'BUY' && tradeType.value === 'STOP_LOSS') {
            tradeType.value = 'MARKET';
        }

        const isBuy = tradeSide.value === 'BUY';
        const isPending = tradeType.value !== 'MARKET';
        quoteGroup.classList.toggle('d-none', !isBuy);
        quantityGroup.classList.toggle('d-none', isBuy);
        targetGroup.classList.toggle('d-none', !isPending);
        quoteInput.required = isBuy;
        quantityInput.required = !isBuy;
        targetInput.required = isPending;
        availableText.textContent = `Disponible: ${availableFor(tradeSymbol.value)}`;
        feeText.textContent = `${isBuy ? feeText.dataset.buyFee : feeText.dataset.sellFee}%`;

        const sideLabel = isBuy ? 'Comprar' : 'Vender';
        const typeLabel = {
            MARKET: 'a mercado',
            LIMIT: 'con límite',
            STOP_LOSS: 'con Stop Loss',
        }[tradeType.value];
        submitButton.textContent = `${sideLabel} ${typeLabel}`;
        updateTradeSummary();
    };

    symbolSelect.addEventListener('change', () => selectSymbol(symbolSelect.value));
    symbolButtons.forEach((button) => button.addEventListener('click', () => selectSymbol(button.dataset.marketSymbol)));
    intervalButtons.forEach((button) => button.addEventListener('click', () => {
        selectedInterval = button.dataset.chartInterval;
        intervalButtons.forEach((candidate) => {
            const active = candidate === button;
            candidate.classList.toggle('btn-warning', active);
            candidate.classList.toggle('btn-outline-warning', !active);
        });
        refreshMarket(true);
    }));
    tradeSymbol?.addEventListener('change', updateTradeForm);
    tradeSide?.addEventListener('change', updateTradeForm);
    tradeType?.addEventListener('change', updateTradeForm);
    maxButton?.addEventListener('click', () => {
        quantityInput.value = availableFor(tradeSymbol.value);
    });

    symbolButtons[0]?.classList.add('active');
    updateTradeForm();
    refreshMarket(true);

    window.setInterval(() => {
        refreshMarket(false);
    }, 5000);
})();

(() => {
    'use strict';

    const soundButton = document.getElementById('alert-sound-toggle');

    if (!soundButton) {
        return;
    }

    const preferenceKey = 'crypto-simulator-alert-sound';
    const storage = window.localStorage;
    let soundEnabled = storage?.getItem(preferenceKey) !== 'off';

    const updateButton = () => {
        soundButton.textContent = soundEnabled ? 'Sonido: activado' : 'Sonido: silenciado';
        soundButton.setAttribute('aria-pressed', String(soundEnabled));
        soundButton.classList.toggle('btn-outline-warning', soundEnabled);
        soundButton.classList.toggle('btn-outline-secondary', !soundEnabled);
    };

    const playTone = () => {
        if (!soundEnabled) {
            return;
        }

        const AudioContext = window.AudioContext || window.webkitAudioContext;

        if (!AudioContext) {
            return;
        }

        const context = new AudioContext();
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(740, context.currentTime);
        gain.gain.setValueAtTime(0.0001, context.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.12, context.currentTime + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.28);
        oscillator.connect(gain);
        gain.connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.3);
        oscillator.addEventListener('ended', () => context.close());
    };

    soundButton.addEventListener('click', () => {
        soundEnabled = !soundEnabled;
        storage?.setItem(preferenceKey, soundEnabled ? 'on' : 'off');
        updateButton();

        if (soundEnabled) {
            playTone();
        }
    });

    window.cryptoSimulatorAlertSound = playTone;
    updateButton();
})();

(() => {
    'use strict';

    const state = document.getElementById('bot-alert-state');
    const refreshNotice = document.getElementById('bot-alert-refresh');

    if (!state || !refreshNotice) {
        return;
    }

    const knownIds = new Set(
        (state.dataset.alertIds || '').split(',').filter(Boolean).map(Number),
    );

    const pollAlerts = async () => {
        try {
            const response = await fetch('/api/bot/alerts', {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
            });

            if (!response.ok) {
                return;
            }

            const payload = await response.json();
            const currentIds = Array.isArray(payload.ids) ? payload.ids.map(Number) : [];
            const hasNewAlert = currentIds.some((id) => !knownIds.has(id));
            currentIds.forEach((id) => knownIds.add(id));

            if (hasNewAlert) {
                refreshNotice.classList.remove('d-none');
                window.cryptoSimulatorAlertSound?.();
            }
        } catch {
            // La siguiente comprobación reintentará sin interrumpir el dashboard.
        }
    };

    window.setInterval(pollAlerts, 30000);
})();

(() => {
    'use strict';

    const ruleSelect = document.getElementById('conservative-rule');
    const ruleGroups = [...document.querySelectorAll('[data-rule-fields]')];
    const confidence = document.getElementById('ai-confidence');
    const confidenceOutput = document.getElementById('ai-confidence-output');

    const updateRuleFields = () => {
        if (!ruleSelect) {
            return;
        }

        ruleGroups.forEach((group) => {
            const active = group.dataset.ruleFields === ruleSelect.value;
            group.classList.toggle('d-none', !active);
            group.querySelectorAll('input, select').forEach((field) => {
                field.disabled = !active;
            });
        });
    };

    const updateConfidence = () => {
        if (confidence && confidenceOutput) {
            confidenceOutput.textContent = confidence.value;
        }
    };

    ruleSelect?.addEventListener('change', updateRuleFields);
    confidence?.addEventListener('input', updateConfidence);
    updateRuleFields();
    updateConfidence();
})();

(() => {
    'use strict';

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm || '¿Deseas continuar?')) {
                event.preventDefault();
            }
        });
    });
})();
