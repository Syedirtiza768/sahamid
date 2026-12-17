(function () {
    'use strict';

    var report = null;
    var currentPage = 1;
    var optionsLoaded = false;
    var trendChart = null;
    var charts = {};
    var chartHandlers = {};
    var chartDrilldownChoices = [];
    var chartDrilldownConfig = null;
    var chartDrilldownTargetTab = 'transactions';
    var activeTab = 'summary';
    var initialStartDate = document.getElementById('expenseStartDate').value;
    var initialEndDate = document.getElementById('expenseEndDate').value;
    var tabSortState = {
        tabs: { field: 'total', direction: 'desc' },
        tabUsers: { field: 'total', direction: 'desc' }
    };
    var expenseTypeSortState = { field: 'total', direction: 'desc' };
    var appliedFilters = [];
    var chartExports = {};
    var chartFirstColumn = {
        expenseTrendChart: 'Month', expenseCategoryChart: 'Category', expenseStatusChart: 'Workflow status', expenseOwnerChart: 'User',
        expenseUserChart: 'User', expenseUserExpenseChart: 'User / expense code', expenseTabChart: 'Expense tab', expenseTypeChart: 'Expense code',
        expenseTypeActivityChart: 'Activity status', expenseCodeChart: 'Expense code', expenseGlChart: 'GL group', expenseAccountingCenterChart: 'Cost centre'
    };
    var expenseTabLabels = { summary: 'Summary', types: 'Expense type analysis', tabs: 'Tab analysis', users: 'User analysis', accounting: 'Accounting', transactions: 'Transactions' };

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[character];
        });
    }

    function formatNumber(value, decimals) {
        return Number(value || 0).toLocaleString('en-US', {
            minimumFractionDigits: decimals || 0,
            maximumFractionDigits: decimals == null ? 0 : decimals
        });
    }

    function formatCompact(value) {
        var number = Number(value || 0);
        var absolute = Math.abs(number);
        if (absolute >= 1000000000) { return (number / 1000000000).toFixed(1) + 'B'; }
        if (absolute >= 1000000) { return (number / 1000000).toFixed(1) + 'M'; }
        if (absolute >= 1000) { return (number / 1000).toFixed(1) + 'K'; }
        return formatNumber(number, 0);
    }

    function formatAmount(value) {
        var currency = report && report.metadata ? report.metadata.default_currency : 'PKR';
        return currency + ' ' + Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
    }

    function formatPercent(value) {
        return Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
    }

    function setAlert(message, type) {
        var alert = document.getElementById('expenseAlert');
        if (!message) {
            alert.style.display = 'none';
            alert.textContent = '';
            return;
        }
        alert.className = 'alert expense-alert alert-' + (type || 'warning');
        alert.textContent = message;
        alert.style.display = 'block';
    }

    function setLoading(loading) {
        document.getElementById('expenseLoading').style.display = loading ? 'flex' : 'none';
        document.getElementById('expenseExport').disabled = loading;
        if (loading && !report) {
            document.getElementById('expenseReportContent').style.display = 'none';
        }
    }

    function selectedValue(id) {
        var element = document.getElementById(id);
        return element ? element.value.trim() : '';
    }

    function requestPayload() {
        var payload = {
            dateRange: { start: selectedValue('expenseStartDate'), end: selectedValue('expenseEndDate') },
            includeLocalPurchases: document.getElementById('expenseIncludeLocalPurchases').checked,
            page: currentPage,
            pageSize: parseInt(selectedValue('expensePageSize') || '50', 10),
            sort: selectedValue('expenseSort') || 'date',
            direction: document.getElementById('expenseSortDirection').getAttribute('data-direction') || 'desc'
        };
        var fields = {
            category: 'expenseCategory',
            costCenter: 'expenseCostCenter',
            tabCode: 'expenseTabCode',
            userCode: 'expenseUser',
            expenseCode: 'expenseExpenseCode',
            glAccount: 'expenseGlAccount',
            accountGroup: 'expenseAccountGroup',
            section: 'expenseSection',
            spendClass: 'expenseSpendClass',
            status: 'expenseStatus',
            receipt: 'expenseReceipt',
            entryKind: 'expenseEntryKind',
            currency: 'expenseCurrency',
            search: 'expenseSearch',
            minAmount: 'expenseMinAmount',
            maxAmount: 'expenseMaxAmount'
        };
        Object.keys(fields).forEach(function (key) {
            var value = selectedValue(fields[key]);
            if (value) { payload[key] = value; }
        });
        return payload;
    }

    function validateDates(payload) {
        if (!payload.dateRange.start || !payload.dateRange.end || payload.dateRange.start > payload.dateRange.end) {
            setAlert('Choose a valid date range before updating the report.', 'warning');
            return false;
        }
        if (payload.minAmount && payload.maxAmount && Number(payload.minAmount) > Number(payload.maxAmount)) {
            setAlert('The minimum amount must not be greater than the maximum amount.', 'warning');
            return false;
        }
        return true;
    }

    function loadReport(scrollToTop) {
        var payload = requestPayload();
        if (!validateDates(payload)) { return; }
        setLoading(true);
        setAlert('', 'warning');
        fetch(window.SAHAMID_BI.expenseReportUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        }).then(function (response) {
            return response.json().then(function (body) {
                if (!response.ok || !body.ok) {
                    var error = body.error || {};
                    throw new Error(error.message || 'The expense report could not be loaded.');
                }
                return body.data;
            });
        }).then(function (data) {
            report = data;
            document.getElementById('expenseReportContent').style.display = 'block';
            renderReport();
            setLoading(false);
            if (scrollToTop) {
                document.getElementById('expenseReport').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }).catch(function (error) {
            setLoading(false);
            setAlert(error.message, 'danger');
        });
    }

    function populateSelect(id, options, placeholder) {
        var select = document.getElementById(id);
        var current = select.value;
        var html = '<option value="">' + escapeHtml(placeholder) + '</option>';
        (options || []).forEach(function (option) {
            html += '<option value="' + escapeHtml(option.value) + '">' + escapeHtml(option.label) + '</option>';
        });
        select.innerHTML = html;
        select.value = current;
    }

    function populateOptions() {
        if (optionsLoaded || !report.options) { return; }
        populateSelect('expenseCategory', report.options.categories, 'All categories');
        populateSelect('expenseCostCenter', report.options.cost_centers, 'All cost centres');
        populateSelect('expenseTabCode', report.options.tabs, 'All tabs');
        populateSelect('expenseUser', report.options.users, 'All users');
        populateSelect('expenseExpenseCode', report.options.expense_codes, 'All expense codes');
        populateSelect('expenseGlAccount', report.options.gl_accounts, 'All GL accounts');
        populateSelect('expenseAccountGroup', report.options.account_groups, 'All GL groups');
        populateSelect('expenseSection', report.options.sections, 'All sections');
        populateSelect('expenseSpendClass', report.options.spend_classes, 'All spend classes');
        populateSelect('expenseStatus', report.options.statuses, 'All statuses');
        populateSelect('expenseReceipt', report.options.receipts, 'All evidence states');
        populateSelect('expenseEntryKind', report.options.entry_kinds, 'Expenses and credits');
        populateSelect('expenseCurrency', report.options.currencies, 'All currencies');
        optionsLoaded = true;
    }

    function renderSummary() {
        var summary = report.summary;
        document.getElementById('expenseNetSpend').textContent = formatAmount(summary.net_total);
        var change = document.getElementById('expenseNetChange');
        if (summary.change_percent == null) {
            change.textContent = 'No comparable prior-period base';
            change.className = '';
        } else {
            change.textContent = (summary.change_amount >= 0 ? '↑ ' : '↓ ') + formatPercent(Math.abs(summary.change_percent)) + ' vs preceding period';
            change.className = summary.change_amount >= 0 ? 'expense-delta-up' : 'expense-delta-down';
        }
        document.getElementById('expensePnlSpend').textContent = formatAmount(summary.pnl_total);
        document.getElementById('expensePnlShare').textContent = summary.net_total ? formatPercent((summary.pnl_total / summary.net_total) * 100) + ' of net spend' : 'Operating and direct costs';
        document.getElementById('expenseBalanceSpend').textContent = formatAmount(summary.balance_sheet_total);
        document.getElementById('expenseClassificationSummary').innerHTML =
            '<span><b>Net bridge</b> ' + escapeHtml(formatAmount(summary.gross_outflow)) + ' gross outflow − ' + escapeHtml(formatAmount(summary.credits)) + ' credits = ' + escapeHtml(formatAmount(summary.net_total)) + ' net spend</span>' +
            '<span><b>Classification</b> ' + escapeHtml(formatAmount(summary.pnl_total)) + ' P&amp;L · ' + escapeHtml(formatAmount(summary.balance_sheet_total)) + ' capital / advances · ' + escapeHtml(formatAmount(summary.unclassified_total)) + ' unclassified</span>';
        document.getElementById('expenseActionSpend').textContent = formatAmount(summary.action_required_total);
        document.getElementById('expenseActionDetail').textContent = formatAmount(summary.pending_authorization_total) + ' awaiting approval · ' + formatAmount(summary.authorized_unposted_total) + ' unposted';
        document.getElementById('expenseTransactions').textContent = formatNumber(summary.transaction_count);
        document.getElementById('expenseAverage').textContent = formatAmount(summary.average_transaction) + ' average';
        document.getElementById('expenseReceiptCoverage').textContent = formatPercent(summary.receipt_coverage_percent);
        document.getElementById('expenseReceiptDetail').textContent = formatNumber(summary.missing_receipt_count) + ' without evidence';
        document.getElementById('expenseResultSummary').textContent = formatNumber(summary.transaction_count) + ' matching transaction' + (summary.transaction_count === 1 ? '' : 's');
        document.getElementById('expenseResultScope').textContent = report.metadata.access_scope;
        document.getElementById('expenseTransactionTabCount').textContent = formatNumber(summary.transaction_count);
        var validation = report.validation || {};
        var validationStatus = document.getElementById('expenseValidationStatus');
        validationStatus.className = validation.status === 'passed' ? 'expense-validation-status is-passed' : 'expense-validation-status is-attention';
        var warningCount = (validation.warnings || []).length;
        validationStatus.textContent = validation.status === 'passed'
            ? 'Validated · ' + Number(validation.passed || 0) + ' checks' + (warningCount ? ' · ' + warningCount + ' data note' + (warningCount === 1 ? '' : 's') : '')
            : 'Review data checks · ' + Number(validation.failed || 0) + ' failed';
        validationStatus.title = (validation.warnings || []).join(' ');
    }

    function signedAmount(value) {
        var number = Number(value || 0);
        return (number >= 0 ? '+' : '-') + formatAmount(Math.abs(number));
    }

    function comparisonCell(row) {
        var status = row.comparison_status || '';
        var badge = status === 'No current activity'
            ? '<span class="expense-change expense-change-neutral">Ended</span>'
            : changeBadge(row.change_percent);
        var detail = badge
            + ' <span class="expense-subtext">Prior: ' + escapeHtml(formatAmount(row.previous_total)) + '</span>'
            + ' <span class="expense-subtext">' + escapeHtml(signedAmount(row.change_amount)) + '</span>';
        if (row.transaction_change !== undefined) {
            detail += ' <span class="expense-subtext">Transactions: ' + escapeHtml(signedNumber(row.transaction_change)) + '</span>';
        }
        if (row.receipt_coverage_change_points !== undefined) {
            detail += ' <span class="expense-subtext">Receipts: ' + escapeHtml(signedNumber(row.receipt_coverage_change_points, 1)) + ' pts</span>';
        }
        return detail;
    }

    function signedNumber(value, decimals) {
        var number = Number(value || 0);
        return (number >= 0 ? '+' : '-') + formatNumber(Math.abs(number), decimals || 0);
    }

    function renderComparisonSummary() {
        var comparison = (report.summary || {}).comparison || {};
        var metrics = comparison.metrics || {};
        var net = metrics.net_total || {};
        var transactions = metrics.transaction_count || {};
        var summary = net.change_percent == null
            ? 'Current spend ' + formatAmount(net.current) + ' - no prior-period baseline'
            : 'Current spend ' + formatAmount(net.current) + ' ' + (Number(net.change) >= 0 ? '+' : '-') + formatAmount(Math.abs(net.change)) + ' (' + formatPercent(Math.abs(net.change_percent)) + ') vs prior';
        var transactionText = transactions.change_percent == null
            ? formatNumber(transactions.current) + ' transactions'
            : formatNumber(transactions.current) + ' transactions ' + signedAmount(transactions.change) + ' vs prior';
        var currentRange = report.metadata && report.metadata.filters ? report.metadata.filters.date_range : null;
        var previousRange = comparison.previous_range || {};
        document.getElementById('expenseComparisonSummary').textContent = summary + ' / ' + transactionText;
        document.getElementById('expenseComparisonPeriods').textContent = (currentRange ? currentRange.start + ' to ' + currentRange.end : 'Selected period') + ' vs ' + (previousRange.start || 'prior') + ' to ' + (previousRange.end || 'period') + ' / all filters retained / PKR';
    }

    function renderInsights() {
        var container = document.getElementById('expenseInsights');
        container.innerHTML = (report.insights || []).map(function (insight) {
            return '<article class="expense-insight expense-insight-' + escapeHtml(insight.tone) + '"><strong>' + escapeHtml(insight.title) + '</strong><span>' + escapeHtml(insight.detail) + '</span></article>';
        }).join('');
    }

    function chartColors(count) {
        var palette = ['#19a974', '#2f7ea5', '#e09f3e', '#7d6b91', '#d46a4c', '#4ca1a3', '#607d8b', '#8ba84a', '#a45d83', '#c28d36', '#708090', '#a85d5d'];
        return palette.slice(0, count);
    }

    function renderTrend() {
        var rows = report.breakdowns.monthly || [];
        var canvas = document.getElementById('expenseTrendChart');
        if (trendChart && typeof trendChart.destroy === 'function') { trendChart.destroy(); }
        if (typeof window.Chart === 'undefined') {
            canvas.parentNode.innerHTML = '<div class="expense-empty">The chart library is unavailable. Monthly values are included in the Excel export.</div>';
            return;
        }
        trendChart = new window.Chart(canvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: rows.map(function (row) { return row.period; }),
                datasets: [{
                    label: 'Net spend',
                    data: rows.map(function (row) { return Number(row.total || 0); }),
                    borderColor: '#19a974',
                    backgroundColor: 'rgba(25,169,116,0.10)',
                    borderWidth: 2,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: '#19a974',
                    pointRadius: rows.length > 18 ? 1 : 3,
                    pointHoverRadius: 5,
                    fill: true,
                    lineTension: 0.24
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                legend: {
                    display: true,
                    position: 'top',
                    align: 'end',
                    labels: { boxWidth: 10, fontColor: '#536b7d', fontSize: 10, padding: 12 }
                },
                tooltips: { callbacks: { label: function (item) { return formatAmount(item.yLabel); } } },
                scales: {
                    xAxes: [{ gridLines: { display: false }, ticks: { fontColor: '#7c8c98', maxTicksLimit: 12 } }],
                    yAxes: [{ gridLines: { color: '#edf1f4' }, ticks: { beginAtZero: true, fontColor: '#7c8c98', callback: function (value) { return formatCompact(value); } } }]
                }
            }
        });
        document.getElementById('expenseTrendCaption').textContent = rows.length + (rows.length === 1 ? ' month' : ' months');
    }

    function renderBars(containerId, rows, labelKey, limit, filterName) {
        var container = document.getElementById(containerId);
        var visible = (rows || []).slice(0, limit || 8);
        var max = visible.reduce(function (value, row) { return Math.max(value, Math.abs(Number(row.total || 0))); }, 0);
        if (!visible.length) {
            container.innerHTML = '<div class="expense-empty">No values match this view.</div>';
            return;
        }
        container.innerHTML = visible.map(function (row) {
            var label = row[labelKey] || 'Unassigned';
            var width = max ? Math.max(1.5, (Math.abs(Number(row.total || 0)) / max) * 100) : 0;
            var filter = filterName ? ' data-filter-name="' + escapeHtml(filterName) + '" data-filter-value="' + escapeHtml(filterName === 'category' ? row.category : '') + '"' : '';
            return '<div class="expense-bar-row"' + filter + '><div class="expense-bar-label"><strong title="' + escapeHtml(label) + '">' + escapeHtml(label) + '</strong><span>' + escapeHtml(formatAmount(row.total)) + '</span></div><div class="expense-bar-track"><div class="expense-bar-fill" style="width:' + width.toFixed(1) + '%"></div></div></div>';
        }).join('');
    }

    function changeBadge(value) {
        if (value == null) { return '<span class="expense-change expense-change-neutral">New</span>'; }
        var direction = value > 0.05 ? 'up' : (value < -0.05 ? 'down' : 'neutral');
        var prefix = value > 0 ? '+' : '';
        return '<span class="expense-change expense-change-' + direction + '">' + prefix + escapeHtml(formatPercent(value)) + '</span>';
    }

    function renderCategoryTable() {
        var rows = report.breakdowns.categories || [];
        document.getElementById('expenseCategoryTable').innerHTML = rows.length ? rows.map(function (row) {
            return '<tr><td><span class="expense-category-name">' + escapeHtml(row.category) + '</span></td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.expense_code_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(6, 'No category totals are available.');
        document.getElementById('expenseCategoryCaption').textContent = rows.length + (rows.length === 1 ? ' complete category' : ' complete categories');
    }

    function statusLabel(status) {
        return { posted: 'Posted to GL', authorized_unposted: 'Authorized, not posted', pending_authorization: 'Pending authorization' }[status] || String(status || '').replace(/_/g, ' ');
    }

    function renderControls() {
        var statuses = report.breakdowns.statuses || [];
        document.getElementById('expenseStatusTable').innerHTML = statuses.length ? statuses.map(function (row) {
            return '<tr><td><span class="expense-status-dot expense-status-' + escapeHtml(row.workflow_status) + '"></span>' + escapeHtml(statusLabel(row.workflow_status)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(5, 'No workflow activity.');
        document.getElementById('expenseStatusCaption').textContent = statuses.length + (statuses.length === 1 ? ' status' : ' statuses');

        var centers = report.breakdowns.cost_centers || [];
        document.getElementById('expenseCenterTable').innerHTML = centers.length ? centers.map(function (row) {
            return '<tr><td>' + escapeHtml(row.cost_center || 'Unassigned') + ' <span class="expense-subtext">' + escapeHtml(row.cost_center_code || 'No code') + '</span></td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(5, 'No cost-centre totals are available.');
        document.getElementById('expenseCenterCaption').textContent = centers.length + (centers.length === 1 ? ' cost centre' : ' cost centres');
    }

    function renderExpenseTypeAnalysis() {
        var rows = (report.breakdowns.expense_types || []).slice();
        var numericFields = ['total', 'transaction_count', 'tab_count', 'user_count', 'gross_outflow', 'credits', 'local_purchase_total', 'posted_total', 'pending_total', 'authorized_unposted_total', 'previous_total', 'change_amount', 'missing_receipt_count', 'receipt_coverage_percent'];
        var sort = document.getElementById('expenseTypeSort');
        var sortField = sort ? sort.value : expenseTypeSortState.field;
        var directionButton = document.getElementById('expenseTypeSortDirection');
        var direction = directionButton ? directionButton.getAttribute('data-direction') : expenseTypeSortState.direction;
        expenseTypeSortState = { field: sortField || 'total', direction: direction || 'desc' };
        rows.sort(function (left, right) {
            var leftValue = numericFields.indexOf(expenseTypeSortState.field) >= 0 ? Number(left[expenseTypeSortState.field] || 0) : String(left[expenseTypeSortState.field] || '').toLowerCase();
            var rightValue = numericFields.indexOf(expenseTypeSortState.field) >= 0 ? Number(right[expenseTypeSortState.field] || 0) : String(right[expenseTypeSortState.field] || '').toLowerCase();
            var result = leftValue < rightValue ? -1 : (leftValue > rightValue ? 1 : String(left.codeexpense || '').localeCompare(String(right.codeexpense || '')));
            return expenseTypeSortState.direction === 'asc' ? result : -result;
        });

        var configured = rows.filter(function (row) { return row.catalog_status === 'Configured'; });
        var active = configured.filter(function (row) { return Number(row.transaction_count || 0) > 0; });
        var inactive = configured.filter(function (row) { return Number(row.transaction_count || 0) === 0; });
        var unmapped = rows.filter(function (row) { return row.catalog_status !== 'Configured' && Number(row.transaction_count || 0) > 0; });
        document.getElementById('expenseTypeCatalogCount').textContent = formatNumber(configured.length);
        document.getElementById('expenseTypeActiveCount').textContent = formatNumber(active.length);
        document.getElementById('expenseTypeInactiveCount').textContent = formatNumber(inactive.length);
        document.getElementById('expenseTypeSpend').textContent = formatAmount(report.summary.net_total);
        document.getElementById('expenseTypeTransactions').textContent = formatNumber(report.summary.transaction_count);
        document.getElementById('expenseTypeUnmappedCount').textContent = formatNumber(unmapped.length);

        document.getElementById('expenseTypeTable').innerHTML = rows.length ? rows.map(function (row) {
            var tag = row.tagdescription || row.tag || 'Unmapped';
            var localText = formatAmount(row.local_purchase_total) + ' <span class="expense-subtext">' + formatNumber(row.local_purchase_count) + ' transactions</span>';
            return '<tr class="expense-type-drilldown" data-expense-type-code="' + escapeHtml(row.codeexpense) + '" title="Open transactions for this expense type"><td>' + escapeHtml(row.catalog_status) + '</td><td>' + escapeHtml(row.activity_status) + '</td><td><strong>' + escapeHtml(row.codeexpense) + '</strong></td><td>' + escapeHtml(row.description) + '</td><td>' + escapeHtml(row.category) + '</td><td>' + escapeHtml(row.spend_class) + '</td><td>' + escapeHtml(row.glaccount || '—') + '</td><td>' + escapeHtml(row.accountname || 'Unmapped') + '</td><td>' + escapeHtml(row.account_group || 'Unmapped') + '</td><td>' + escapeHtml(row.sectionname || 'Unmapped') + '</td><td>' + escapeHtml(tag) + ' <span class="expense-subtext">' + escapeHtml(row.tag || '') + '</span></td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.tab_count) + '</td><td class="text-right">' + formatNumber(row.user_count) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.gross_outflow)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.credits)) + '</td><td class="text-right">' + localText + '</td><td class="text-right">' + escapeHtml(formatAmount(row.posted_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.pending_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.authorized_unposted_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.previous_total)) + '</td><td class="text-right">' + changeBadge(row.change_percent) + ' <span class="expense-subtext">' + escapeHtml(formatAmount(row.change_amount)) + '</span></td><td class="text-right">' + formatNumber(row.missing_receipt_count) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.receipt_coverage_percent)) + '</td></tr>';
        }).join('') : modernEmptyRow(26, 'No configured expense types match this view.');
        document.getElementById('expenseTypeCaption').textContent = rows.length + (rows.length === 1 ? ' expense type' : ' expense types') + ' · ' + formatNumber(active.length) + ' active · ' + formatNumber(inactive.length) + ' with no current activity · ' + report.metadata.default_currency;
    }

    function openExpenseTypeTransactions(code) {
        document.getElementById('expenseExpenseCode').value = code || '';
        currentPage = 1;
        setActiveExpenseTab('transactions');
        loadReport(false);
    }

    function renderExpenseCodes() {
        var rows = report.breakdowns.expense_codes || [];
        document.getElementById('expenseCodeTable').innerHTML = rows.length ? rows.map(function (row) {
            return '<tr><td>' + escapeHtml(row.category) + '</td><td>' + escapeHtml(row.codeexpense) + '</td><td>' + escapeHtml(row.description) + '</td><td>' + escapeHtml(row.glaccount || '—') + ' <span class="expense-subtext">' + escapeHtml(row.accountname || 'Unmapped') + '</span></td><td>' + escapeHtml(row.account_group || 'Unmapped') + '</td><td>' + escapeHtml(row.sectionname || 'Unmapped') + '</td><td>' + escapeHtml(row.spend_class) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(11, 'No expense codes match this view.');
        document.getElementById('expenseCodeCaption').textContent = rows.length + (rows.length === 1 ? ' complete expense code' : ' complete expense codes');

        var groups = modernGroupRows(rows, 'account_group');
        document.getElementById('expenseGlTable').innerHTML = groups.length ? groups.map(function (row) {
            return '<tr><td>' + escapeHtml(row.label) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.expense_code_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(6, 'No GL group totals are available.');
        document.getElementById('expenseGlCaption').textContent = groups.length + (groups.length === 1 ? ' complete GL group' : ' complete GL groups');
    }

    function renderCurrencyTable() {
        var rows = report.breakdowns.currencies || [];
        document.getElementById('expenseCurrencyTable').innerHTML = rows.length ? rows.map(function (row) {
            return '<tr><td>' + escapeHtml(row.currency) + '</td><td class="text-right">' + escapeHtml(Number(row.current_rate || 0).toLocaleString('en-US', { minimumFractionDigits: 4, maximumFractionDigits: 4 })) + '</td><td class="text-right">' + escapeHtml(formatNumber(row.original_total, 2)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(6, 'No currency totals are available.');
        document.getElementById('expenseCurrencyCaption').textContent = rows.length + (rows.length === 1 ? ' currency' : ' currencies') + ' · PKR-only · no exchange-rate conversion';
    }

    function tabSortValue(row, field) {
        var value = row[field];
        if (field === 'tabcode' || field === 'owner' || field === 'usercode' || field === 'cost_center') {
            return String(value == null ? '' : value).toLowerCase();
        }
        return Number(value || 0);
    }

    function sortTabRows(rows, selectId, directionId, stateKey) {
        var select = document.getElementById(selectId);
        var button = document.getElementById(directionId);
        var field = select && select.value ? select.value : tabSortState[stateKey].field;
        var direction = button && button.getAttribute('data-direction') ? button.getAttribute('data-direction') : tabSortState[stateKey].direction;
        tabSortState[stateKey] = { field: field, direction: direction };
        return (rows || []).slice().sort(function (left, right) {
            var leftValue = tabSortValue(left, field);
            var rightValue = tabSortValue(right, field);
            var result = leftValue < rightValue ? -1 : (leftValue > rightValue ? 1 : 0);
            if (!result) {
                var leftTab = String(left.tabcode || '').toLowerCase();
                var rightTab = String(right.tabcode || '').toLowerCase();
                result = leftTab < rightTab ? -1 : (leftTab > rightTab ? 1 : 0);
            }
            return direction === 'asc' ? result : -result;
        });
    }

    function renderTabAnalysis() {
        var summary = report.summary || {};
        var tabs = report.breakdowns.tabs || [];
        var tabUsers = report.breakdowns.tab_users || [];
        document.getElementById('expenseTabAnalysisSpend').textContent = formatAmount(summary.net_total);
        document.getElementById('expenseTabAnalysisTabs').textContent = formatNumber(tabs.length);
        document.getElementById('expenseTabAnalysisUsers').textContent = formatNumber(tabUsers.length);
        document.getElementById('expenseTabAnalysisTransactions').textContent = formatNumber(summary.transaction_count);
        document.getElementById('expenseTabAnalysisReceipts').textContent = formatPercent(summary.receipt_coverage_percent);
        document.getElementById('expenseTabAnalysisReceiptDetail').textContent = formatNumber(summary.missing_receipt_count) + ' missing receipt' + (Number(summary.missing_receipt_count || 0) === 1 ? '' : 's');

        var sortedTabs = sortTabRows(tabs, 'expenseTabSort', 'expenseTabSortDirection', 'tabs');
        document.getElementById('expenseTabTable').innerHTML = sortedTabs.length ? sortedTabs.map(function (row) {
            return '<tr' + tabDrilldownAttributes(row, '') + '><td><strong>' + escapeHtml(row.tabcode || 'Unmapped') + '</strong></td><td>' + escapeHtml(row.cost_center || 'Unassigned') + '</td><td class="text-right">' + formatNumber(row.user_count) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.expense_code_count) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.gross_outflow)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.credits)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.posted_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.pending_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.authorized_unposted_total)) + '</td><td class="text-right">' + formatNumber(row.missing_receipt_count) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.receipt_coverage_percent)) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(15, 'No expense tabs match the current filters.');
        document.getElementById('expenseTabCaption').textContent = tabs.length + (tabs.length === 1 ? ' complete tab' : ' complete tabs') + ' · fully filtered · ' + report.metadata.default_currency;

        var sortedTabUsers = sortTabRows(tabUsers, 'expenseTabUserSort', 'expenseTabUserSortDirection', 'tabUsers');
        document.getElementById('expenseTabUserTable').innerHTML = sortedTabUsers.length ? sortedTabUsers.map(function (row) {
            return '<tr' + tabDrilldownAttributes(row, row.usercode) + '><td><strong>' + escapeHtml(row.tabcode || 'Unmapped') + '</strong></td><td><span class="expense-category-name">' + escapeHtml(row.owner || 'Unassigned') + '</span></td><td>' + escapeHtml(row.usercode || 'No user code') + '</td><td>' + escapeHtml(row.cost_center || 'Unassigned') + '</td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.expense_code_count) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.gross_outflow)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.credits)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.posted_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.pending_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.authorized_unposted_total)) + '</td><td class="text-right">' + formatNumber(row.missing_receipt_count) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.receipt_coverage_percent)) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(16, 'No tab-user combinations match the current filters.');
        document.getElementById('expenseTabUserCaption').textContent = tabUsers.length + (tabUsers.length === 1 ? ' complete tab-user combination' : ' complete tab-user combinations') + ' · all filtered tab-user assignments retained · ' + report.metadata.default_currency;
    }

    function tabDrilldownAttributes(row, userCode) {
        var attributes = ' class="expense-tab-drilldown" data-tab-code="' + escapeHtml(row.tabcode || '') + '" title="View filtered transactions for this tab"';
        if (userCode) { attributes += ' data-user-code="' + escapeHtml(userCode) + '"'; }
        return attributes;
    }

    function openTabTransactions(tabCode, userCode) {
        document.getElementById('expenseTabCode').value = tabCode || '';
        document.getElementById('expenseUser').value = userCode || '';
        currentPage = 1;
        setActiveExpenseTab('transactions');
        loadReport(false);
    }

    function bindTabDrilldown(tableId) {
        var table = document.getElementById(tableId);
        if (!table) { return; }
        table.addEventListener('click', function (event) {
            var row = event.target.closest ? event.target.closest('[data-tab-code]') : null;
            if (!row) { return; }
            openTabTransactions(row.getAttribute('data-tab-code'), row.getAttribute('data-user-code') || '');
        });
    }
    function renderUserTables() {
        var users = report.breakdowns.users || [];
        var userTable = document.getElementById('expenseUserTable');
        userTable.innerHTML = users.length ? users.map(function (row) {
            return '<tr><td><span class="expense-category-name">' + escapeHtml(row.owner) + '</span> <span class="expense-subtext">' + escapeHtml(row.usercode || 'No user code') + '</span></td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.tab_count) + '</td><td class="text-right">' + formatNumber(row.expense_code_count) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.pnl_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.balance_sheet_total)) + '</td><td class="text-right">' + escapeHtml(formatAmount(row.unclassified_total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.receipt_coverage_percent)) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(11, 'No user totals match this view.');
        document.getElementById('expenseUserCaption').textContent = users.length + (users.length === 1 ? ' complete user' : ' complete users') + ' · consolidated across visible expense tabs';

        var details = report.breakdowns.user_expenses || [];
        document.getElementById('expenseUserExpenseTable').innerHTML = details.length ? details.map(function (row) {
            return '<tr><td><span class="expense-category-name">' + escapeHtml(row.owner) + '</span> <span class="expense-subtext">' + escapeHtml(row.usercode || 'No user code') + '</span></td><td><span class="expense-category-name">' + escapeHtml(row.category) + '</span> <span class="expense-subtext">' + escapeHtml(row.spend_class) + '</span></td><td>' + escapeHtml(row.codeexpense) + '</td><td>' + escapeHtml(row.description) + '</td><td>' + escapeHtml(row.glaccount || '—') + ' <span class="expense-subtext">' + escapeHtml(row.account_group || 'Unmapped') + '</span></td><td class="text-right">' + escapeHtml(formatAmount(row.total)) + '</td><td class="text-right">' + escapeHtml(formatPercent(row.share_percent)) + '</td><td class="text-right">' + formatNumber(row.transaction_count) + '</td><td class="text-right">' + formatNumber(row.tab_count) + '</td><td class="text-right">' + comparisonCell(row) + '</td></tr>';
        }).join('') : modernEmptyRow(10, 'No user expense detail matches this view.');
        document.getElementById('expenseUserExpenseCaption').textContent = formatNumber(details.length) + (details.length === 1 ? ' complete user/code combination' : ' complete user/code combinations');
    }

    function renderTransactions() {
        var data = report.transactions;
        var rows = data.rows || [];
        document.getElementById('expenseTransactionTable').innerHTML = rows.length ? rows.map(function (row) {
            var original = row.currency !== report.metadata.default_currency ? ' <span class="expense-subtext">' + escapeHtml(row.currency + ' ' + formatNumber(row.original_amount, 2)) + '</span>' : '';
            return '<tr><td>' + escapeHtml(row.date) + ' <span class="expense-subtext">#' + formatNumber(row.counterindex) + '</span></td><td><span class="expense-category-name">' + escapeHtml(row.category) + '</span> <span class="expense-subtext">' + escapeHtml(row.codeexpense + ' · ' + row.description) + '</span></td><td>' + escapeHtml(row.owner) + ' <span class="expense-subtext">' + escapeHtml(row.usercode || 'No user code') + ' · ' + escapeHtml(row.cost_center) + ' · ' + escapeHtml(row.tabcode) + '</span></td><td>' + escapeHtml(row.glaccount || '—') + ' <span class="expense-subtext">' + escapeHtml(row.account_group || 'Unmapped') + ' · ' + escapeHtml(row.sectionname || 'Unmapped') + '</span></td><td><span class="expense-workflow expense-workflow-' + escapeHtml(row.workflow_status) + '">' + escapeHtml(statusLabel(row.workflow_status)) + '</span></td><td class="expense-note-cell" title="' + escapeHtml(row.notes) + '">' + escapeHtml(row.notes || '—') + '</td><td>' + (row.has_receipt ? '<span class="expense-evidence-ok"><i class="fa fa-check-circle"></i> Available</span>' : '<span class="expense-evidence-missing"><i class="fa fa-exclamation-circle"></i> Missing</span>') + '</td><td class="text-right ' + (row.entry_kind === 'credit' ? 'expense-credit' : '') + '"><strong>' + escapeHtml(formatAmount(row.functional_amount)) + '</strong>' + original + '</td></tr>';
        }).join('') : '<tr><td colspan="8" class="expense-empty">No transactions match this view.</td></tr>';
        var first = data.total_rows ? ((data.page - 1) * data.page_size) + 1 : 0;
        var last = Math.min(data.total_rows, data.page * data.page_size);
        document.getElementById('expenseTransactionCaption').textContent = formatNumber(first) + '–' + formatNumber(last) + ' of ' + formatNumber(data.total_rows);
        document.getElementById('expensePageLabel').textContent = 'Page ' + formatNumber(data.page) + ' of ' + formatNumber(data.total_pages);
        document.getElementById('expensePreviousPage').disabled = data.page <= 1;
        document.getElementById('expenseNextPage').disabled = data.page >= data.total_pages;
        document.getElementById('expenseTransactionTabCount').textContent = formatNumber(data.total_rows);
    }

    function modernSelectedOptionLabel(id) {
        var select = document.getElementById(id);
        // The search box is an input, not a select: it has no options (its value is used as the label).
        if (!select || !select.value || !select.options || !select.options[select.selectedIndex]) { return ''; }
        return select.options[select.selectedIndex].text;
    }

    function hideChartDrilldown() {
        var panel = document.getElementById('expenseChartDrilldown');
        if (panel) { panel.style.display = 'none'; }
        chartDrilldownChoices = [];
        chartDrilldownConfig = null;
    }

    function chartFilterValue(config, row, filter) {
        var value = filter.value !== undefined ? filter.value : row[filter.valueKey];
        if ((!value || String(value).trim() === '') && filter.emptyValue !== undefined) {
            value = filter.emptyValue;
        }
        return value == null ? '' : String(value);
    }

    function applyChartFilters(config, row) {
        hideChartDrilldown();
        (config.filters || []).forEach(function (filter) {
            var element = document.getElementById(filter.id);
            if (element) { element.value = chartFilterValue(config, row, filter); }
        });
        currentPage = 1;
        setActiveExpenseTab(config.targetTab || 'transactions');
        loadReport(false);
    }

    function chartChoiceLabel(config, row) {
        if (config.choiceLabel) { return config.choiceLabel(row); }
        if (row.label) { return row.label; }
        var labels = (config.filters || []).map(function (filter) {
            return chartFilterValue(config, row, filter);
        }).filter(function (value) { return value !== ''; });
        return labels.join(' / ') || 'Open matching detail';
    }

    function showChartDrilldownChoices(config, row) {
        var choices = row.drilldown_rows || [];
        if (!choices.length) {
            openBreakdownTable(config.targetTab || 'transactions');
            return;
        }
        chartDrilldownChoices = choices;
        chartDrilldownConfig = config;
        chartDrilldownTargetTab = config.targetTab || 'transactions';
        document.getElementById('expenseChartDrilldownTitle').textContent = row.chart_label || 'Chart selection';
        document.getElementById('expenseChartDrilldownDetail').textContent = 'This chart segment groups ' + choices.length + ' values. Select one exact value to open its fully filtered transactions.';
        document.getElementById('expenseChartDrilldownList').innerHTML = choices.map(function (choice, index) {
            return '<button type="button" data-drilldown-choice="' + index + '">' + escapeHtml(chartChoiceLabel(config, choice)) + '</button>';
        }).join('');
        document.getElementById('expenseChartDrilldown').style.display = 'block';
        document.getElementById('expenseChartDrilldown').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function openBreakdownTable(tabName) {
        hideChartDrilldown();
        setActiveExpenseTab(tabName);
        var pane = document.getElementById('expenseTab' + tabName.charAt(0).toUpperCase() + tabName.slice(1));
        if (pane) { pane.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    }

    function twoDigit(value) {
        return value < 10 ? '0' + value : String(value);
    }

    function applyTrendDrilldown(row) {
        if (!row || !row.period) { return; }
        var parts = String(row.period).split('-');
        if (parts.length !== 2) { return; }
        var year = Number(parts[0]);
        var month = Number(parts[1]);
        if (!year || !month) { return; }
        var lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
        var monthStart = year + '-' + twoDigit(month) + '-01';
        var monthEnd = year + '-' + twoDigit(month) + '-' + twoDigit(lastDay);
        var currentRange = report.metadata && report.metadata.filters ? report.metadata.filters.date_range : {};
        document.getElementById('expenseStartDate').value = monthStart < currentRange.start ? currentRange.start : monthStart;
        document.getElementById('expenseEndDate').value = monthEnd > currentRange.end ? currentRange.end : monthEnd;
        currentPage = 1;
        hideChartDrilldown();
        setActiveExpenseTab('transactions');
        loadReport(false);
    }

    function openChartDrilldown(config, row) {
        if (!row || !config) { return; }
        if (config.period) {
            applyTrendDrilldown(row);
            return;
        }
        if (row.drilldown_rows && row.drilldown_rows.length) {
            showChartDrilldownChoices(config, row);
            return;
        }
        if (config.filters && config.filters.length) {
            applyChartFilters(config, row);
            return;
        }
        openBreakdownTable(config.targetTab || 'transactions');
    }

    function renderModernFilterState() {
        var fields = {
            category: { id: 'expenseCategory', label: 'Category' },
            costCenter: { id: 'expenseCostCenter', label: 'Cost centre' },
            tabCode: { id: 'expenseTabCode', label: 'Tab' },
            userCode: { id: 'expenseUser', label: 'User' },
            expenseCode: { id: 'expenseExpenseCode', label: 'Expense code' },
            glAccount: { id: 'expenseGlAccount', label: 'GL account' },
            accountGroup: { id: 'expenseAccountGroup', label: 'GL group' },
            section: { id: 'expenseSection', label: 'Section' },
            spendClass: { id: 'expenseSpendClass', label: 'Spend class' },
            status: { id: 'expenseStatus', label: 'Workflow' },
            receipt: { id: 'expenseReceipt', label: 'Evidence' },
            entryKind: { id: 'expenseEntryKind', label: 'Entry type' },
            currency: { id: 'expenseCurrency', label: 'Currency' },
            search: { id: 'expenseSearch', label: 'Search' },
            minAmount: { id: 'expenseMinAmount', label: 'Minimum' },
            maxAmount: { id: 'expenseMaxAmount', label: 'Maximum' }
        };
        var active = [];
        Object.keys(fields).forEach(function (key) {
            var value = selectedValue(fields[key].id);
            if (!value) { return; }
            var label = fields[key].id === 'expenseMinAmount' || fields[key].id === 'expenseMaxAmount' ? value : modernSelectedOptionLabel(fields[key].id) || value;
            active.push({ key: key, label: fields[key].label + ': ' + label, name: fields[key].label, value: label });
        });
        if (!document.getElementById('expenseIncludeLocalPurchases').checked) {
            active.push({ key: 'includeLocalPurchases', label: 'Local purchases: excluded', name: 'Local purchases', value: 'excluded' });
        }
        document.getElementById('expenseFilterCount').textContent = active.length ? active.length + (active.length === 1 ? ' active filter' : ' active filters') : 'All filters available';
        document.getElementById('expenseFilterSummary').textContent = active.length ? active.length + (active.length === 1 ? ' filter is applied' : ' filters are applied') + ' to every view and export' : 'All expense data in the selected period';
        document.getElementById('expenseActiveFilters').innerHTML = active.length ? active.map(function (item) {
            return '<button type="button" class="expense-filter-chip" data-clear-filter="' + escapeHtml(item.key) + '">' + escapeHtml(item.label) + ' <i class="fa fa-times"></i></button>';
        }).join('') : '<span class="expense-no-filter-chip">No additional filters</span>';
        renderAppliedState(active);
    }

    function displayDate(value) {
        var date = /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? new Date(value + 'T00:00:00') : null;
        return date && !isNaN(date.getTime()) ? date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : String(value || '');
    }

    function appliedPeriod() {
        var range = report && report.metadata && report.metadata.filters ? report.metadata.filters.date_range : null;
        return range ? displayDate(range.start) + ' – ' + displayDate(range.end) : displayDate(selectedValue('expenseStartDate')) + ' – ' + displayDate(selectedValue('expenseEndDate'));
    }

    function comparedPeriod() {
        var previous = report && report.summary && report.summary.comparison ? report.summary.comparison.previous_range || {} : {};
        return previous.start && previous.end ? displayDate(previous.start) + ' – ' + displayDate(previous.end) : '';
    }

    /** Exact period under period-total KPI tiles, and the applied-filter chips of the shared dashboard kit. */
    function renderAppliedState(active) {
        appliedFilters = active;
        var periodLabels = document.querySelectorAll('#expenseReport .expense-kpi .uk-kpi-period');
        for (var i = 0; i < periodLabels.length; i++) { periodLabels[i].textContent = appliedPeriod(); }
        if (!window.UIKit) { return; }
        document.getElementById('expenseActiveFilters').style.display = 'none';
        var items = [{ label: 'Period', value: appliedPeriod() }];
        if (comparedPeriod()) { items.push({ label: 'Compared with', value: comparedPeriod() }); }
        active.forEach(function (item) { items.push({ label: item.name, value: item.value, clear: function () { clearExpenseFilter(item.key); } }); });
        window.UIKit.chips(document.getElementById('expenseApplied'), items, {
            reset: function () { clearExpenseFilters(active.map(function (item) { return item.key; })); },
            meta: formatNumber(report.summary.transaction_count) + ' matching transactions · updated ' + report.metadata.generated_at_utc + ' UTC'
        });
    }

    function modernDestroyChart(canvasId) {
        var canvas = document.getElementById(canvasId);
        if (chartHandlers[canvasId] && canvas) {
            canvas.removeEventListener('click', chartHandlers[canvasId]);
        }
        delete chartHandlers[canvasId];
        var tip = canvas && canvas.parentNode ? canvas.parentNode.querySelector('.expense-chart-tip') : null;
        if (tip) { tip.style.display = 'none'; }
        if (charts[canvasId] && typeof charts[canvasId].destroy === 'function') { charts[canvasId].destroy(); }
        delete charts[canvasId];
    }

    function chartElementLabel(element) {
        return element && (element.label || (element._model && element._model.label) || '');
    }

    function chartElementIndex(element) {
        if (!element) { return null; }
        if (element._index !== undefined) { return Number(element._index); }
        if (element._model && element._model.index !== undefined) { return Number(element._model.index); }
        return null;
    }

    function modernBindChartClick(canvasId, chart, prepared, config) {
        if (!chart || !config) { return; }
        var canvas = document.getElementById(canvasId);
        if (!canvas) { return; }
        var handler = function (event) {
            var elements = [];
            if (typeof chart.getBarsAtEvent === 'function') {
                elements = chart.getBarsAtEvent(event) || [];
            } else if (typeof chart.getSegmentsAtEvent === 'function') {
                elements = chart.getSegmentsAtEvent(event) || [];
            } else if (typeof chart.getPointsAtEvent === 'function') {
                elements = chart.getPointsAtEvent(event) || [];
            }
            if (!elements.length) { return; }
            var element = elements[0];
            var index = chartElementIndex(element);
            var label = chartElementLabel(element);
            var row = index !== null && prepared.rows[index] ? prepared.rows[index] : null;
            if (!row && label) {
                row = prepared.rows.filter(function (candidate) {
                    return modernChartLabel(candidate, prepared.labelKey) === label;
                })[0] || null;
            }
            if (row) { openChartDrilldown(config, row); }
        };
        chartHandlers[canvasId] = handler;
        canvas.className += ' expense-chart-clickable';
        canvas.addEventListener('click', handler);
    }

    function modernPrepareCanvas(canvasId) {
        var canvas = document.getElementById(canvasId);
        if (!canvas) { return null; }
        canvas.style.display = 'block';
        var message = canvas.parentNode.querySelector('.expense-chart-message');
        if (message) { message.parentNode.removeChild(message); }
        return canvas;
    }

    /** Expand and download (shared dashboard kit) for one drawn chart; data holds the values it was drawn from. */
    function chartTools(canvasId, data) {
        chartExports[canvasId] = data;
        var canvas = document.getElementById(canvasId);
        if (!canvas || !window.UIKit) { return; }
        if (data) {
            window.UIKit.attachVisual(canvas.parentNode, {
                rows: function () { return chartExports[canvasId] || null; },
                // Chart.js 1 draws at a fixed size: draw again to fit the expanded (or restored) panel.
                reflow: function () { renderChartsForTab(activeTab); }
            });
        }
        var panel = canvas.parentNode.closest ? canvas.parentNode.closest('.expense-panel') : null;
        var bar = panel ? panel.querySelector('[data-uk-tools-for]') : null;
        if (bar) { bar.style.display = data ? '' : 'none'; }
    }

    function chartAmountHead(label) {
        return label + ' (' + report.metadata.default_currency + ')';
    }

    function modernChartUnavailable(canvasId, message) {
        var canvas = document.getElementById(canvasId);
        if (!canvas) { return; }
        chartTools(canvasId, null);
        canvas.style.display = 'none';
        var node = document.createElement('div');
        node.className = 'expense-chart-message';
        node.textContent = message;
        canvas.parentNode.appendChild(node);
    }

    function modernChartColors(count) {
        var palette = ['#168a65', '#2f7ea5', '#d98d2b', '#74608a', '#c65e49', '#3d9b9a', '#607d8b', '#8aa447', '#a0527c', '#bd7e28', '#6c7a89', '#a35757', '#4b7896', '#697d3b'];
        var colors = [];
        for (var i = 0; i < count; i++) { colors.push(palette[i % palette.length]); }
        return colors;
    }

    function modernLegend(legendId, items, note) {
        var legend = document.getElementById(legendId);
        if (!legend) { return; }
        legend.innerHTML = (items || []).map(function (item) {
            return '<span class="expense-legend-item"><i style="background:' + escapeHtml(item.color) + '"></i><span>' + escapeHtml(item.label) + '</span>' + (item.value == null ? '' : '<b>' + escapeHtml(item.value) + '</b>') + '</span>';
        }).join('') + (note ? '<span class="expense-legend-note">' + escapeHtml(note) + '</span>' : '');
    }

    function modernChartRows(rows, labelKey, limit) {
        var sorted = (rows || []).slice().sort(function (left, right) {
            var leftMagnitude = Math.max(Math.abs(Number(left.total || 0)), Math.abs(Number(left.previous_total || 0)));
            var rightMagnitude = Math.max(Math.abs(Number(right.total || 0)), Math.abs(Number(right.previous_total || 0)));
            return rightMagnitude - leftMagnitude;
        });
        var visible = sorted.slice(0, limit);
        var remainder = sorted.slice(limit);
        if (remainder.length) {
            visible.push({
                chart_label: 'Other (' + remainder.length + ')',
                total: remainder.reduce(function (sum, row) { return sum + Number(row.total || 0); }, 0),
                previous_total: remainder.reduce(function (sum, row) { return sum + Number(row.previous_total || 0); }, 0),
                transaction_count: remainder.reduce(function (sum, row) { return sum + Number(row.transaction_count || 0); }, 0),
                drilldown_rows: remainder
            });
        }
        return { rows: visible, totalRows: sorted.length, shownRows: Math.min(sorted.length, limit), labelKey: labelKey };
    }

    function modernChartLabel(row, labelKey) {
        return row.chart_label || row[labelKey] || 'Unmapped';
    }

    function chartLegendValue(row) {
        var text = formatAmount(row.total);
        if (row.previous_total !== undefined) {
            text += ' / prior ' + formatAmount(row.previous_total);
            if (row.change_percent != null) { text += ' / ' + (row.change_percent >= 0 ? '+' : '') + formatPercent(row.change_percent); }
        }
        return text;
    }

    /** Removes a 3D donut drawn earlier in this element and the total line the kit puts above it. */
    function donut3dReset(target) {
        var H = window.Highcharts, index = target.getAttribute('data-highcharts-chart');
        if (H && H.charts && index != null && H.charts[Number(index)]) { try { H.charts[Number(index)].destroy(); } catch (ignore) {} }
        var line = target.previousElementSibling;
        if (line && /(^| )uk-donut-total( |$)/.test(line.className)) { line.parentNode.removeChild(line); }
        target.innerHTML = '';
    }

    function donut3dBasis(chartId, text) {
        var basis = document.getElementById(chartId + 'Basis');
        if (!basis) { return; }
        basis.textContent = text || '';
        basis.style.display = text ? '' : 'none';
    }

    /**
     * A 3D donut (shared kit) over rows the page has already grouped (top values plus "Other (n)").
     * Only values above zero are slices; net-credit values are left out and named in the line saying what 100% is.
     * A slice runs the chart's existing drill-down: the same filter, or the exact-value choices for "Other".
     */
    function modernRender3dDonut(chartId, prepared, colors, o) {
        var target = document.getElementById(chartId);
        if (!window.UIKit || !window.UIKit.donut3d) {
            modernChartUnavailable(chartId, 'Chart unavailable. Use the complete table.');
            donut3dBasis(chartId, '');
            return;
        }
        var slices = [], below = [], total = 0;
        prepared.rows.forEach(function (row, index) {
            var value = Number(o.value(row) || 0);
            if (value > 0) { slices.push({ name: o.label(row), y: value, key: String(index), color: colors[index] }); total += value; }
            else if (value < 0) { below.push(value); }
        });
        if (!slices.length) {
            modernChartUnavailable(chartId, below.length ? 'Every value in this view is a net credit, so there is no share to show. Use the complete table.' : 'No values match the current filters.');
            donut3dBasis(chartId, '');
            return;
        }
        var leftOut = below.length ? ' · ' + below.length + (below.length === 1 ? ' value' : ' values') + ' with net credits (' + o.format(below.reduce(function (sum, value) { return sum + value; }, 0)) + ') left out' : '';
        donut3dBasis(chartId, '100% = ' + (below.length ? o.partWhole : o.whole) + ', ' + o.format(total) + leftOut);
        var panel = target.closest ? target.closest('.expense-panel') : null;
        var bar = panel ? panel.querySelector('[data-uk-tools-for]') : null;
        if (bar) { bar.style.display = ''; }
        window.UIKit.donut3d(target, {
            title: o.title,
            data: slices,
            format: o.format,
            legend: false,
            height: 270,
            maxSlices: slices.length + 1,
            onSlice: function (slice) {
                var row = prepared.rows[Number(slice.key)];
                if (row) { openChartDrilldown(o.config, row); }
            }
        });
    }

    function modernRenderCountDoughnut(canvasId, legendId, rows, labelKey, countKey, drilldownConfig, title) {
        modernDestroyChart(canvasId);
        var canvas = modernPrepareCanvas(canvasId);
        if (!canvas) { return; }
        donut3dReset(canvas);
        var visible = (rows || []).filter(function (row) { return Number(row[countKey] || 0) > 0 || Number(row.previous_count || 0) > 0; });
        if (!visible.length) {
            modernChartUnavailable(canvasId, 'No configured expense types are available.');
            donut3dBasis(canvasId, '');
            modernLegend(legendId, [], 'No catalogue activity in this filtered view.');
            return;
        }
        var colors = modernChartColors(visible.length);
        var typeCount = function (value) { return formatNumber(value) + ' expense type' + (Number(value) === 1 ? '' : 's'); };
        modernRender3dDonut(canvasId, { rows: visible, labelKey: labelKey }, colors, {
            title: title,
            value: function (row) { return row[countKey]; },
            label: function (row) { return row[labelKey] || 'Unmapped'; },
            format: typeCount,
            whole: 'every expense type in this view (a count of types, not spend)',
            partWhole: 'expense types counted in this view',
            config: drilldownConfig
        });
        modernLegend(legendId, visible.map(function (row, index) {
            var prior = row.previous_count === undefined ? '' : ' / prior ' + formatNumber(row.previous_count);
            return { label: row[labelKey] || 'Unmapped', color: colors[index], value: formatNumber(row[countKey]) + ' type' + (Number(row[countKey] || 0) === 1 ? '' : 's') + prior };
        }), 'Current-period type count / prior-period count shown where available. Click a slice to drill down.');
    }

    function modernRenderDoughnut(canvasId, legendId, rows, labelKey, limit, drilldownConfig, names) {
        modernDestroyChart(canvasId);
        var canvas = modernPrepareCanvas(canvasId);
        if (!canvas) { return; }
        donut3dReset(canvas);
        var prepared = modernChartRows(rows, labelKey, limit || 8);
        if (!prepared.rows.length) {
            modernChartUnavailable(canvasId, 'No values match the current filters.');
            donut3dBasis(canvasId, '');
            modernLegend(legendId, [], 'No data in this filtered view.');
            return;
        }
        var colors = modernChartColors(prepared.rows.length);
        modernRender3dDonut(canvasId, prepared, colors, {
            title: names.title,
            value: function (row) { return row.total; },
            label: function (row) { return modernChartLabel(row, labelKey); },
            format: formatAmount,
            whole: 'net spend across all ' + formatNumber(prepared.totalRows) + ' ' + (prepared.totalRows === 1 ? names.one : names.many) + ' in this view',
            partWhole: 'net spend of the ' + names.many + ' above zero',
            config: drilldownConfig
        });
        modernLegend(legendId, prepared.rows.map(function (row, index) {
            return {
                label: modernChartLabel(row, labelKey),
                color: colors[index],
                value: chartLegendValue(row) + ' / ' + formatPercent(report.summary.net_total ? (Number(row.total || 0) / report.summary.net_total) * 100 : 0)
            };
        }), prepared.totalRows > prepared.shownRows ? 'Top values plus Other; the complete table is below.' : 'Net spend share of this filtered view.');
    }

    /** Index of the bar or point under the pointer in a Chart.js 1 chart. */
    function chartActiveIndex(chart) {
        var element = chart && chart.activeElements ? chart.activeElements[0] : null;
        if (!element) { return null; }
        var sets = chart.datasets || [];
        for (var i = 0; i < sets.length; i++) {
            var list = sets[i].bars || sets[i].points || [];
            var at = list.indexOf(element);
            if (at >= 0) { return at; }
        }
        return null;
    }

    /**
     * Chart.js 1 draws its tooltip on the canvas. With the shared kit, show the same figures as the kit's
     * hover table instead (customTooltips hook). Without the kit the options are unchanged.
     */
    function chartTableTips(canvasId, options, build) {
        if (!window.UIKit || !window.UIKit.tipTable) { return options; }
        options.customTooltips = function (tooltip) {
            var canvas = document.getElementById(canvasId);
            if (!canvas || !canvas.parentNode) { return; }
            var host = canvas.parentNode;
            var tip = host.querySelector('.expense-chart-tip');
            var index = tooltip ? chartActiveIndex(charts[canvasId]) : null;
            if (index === null) {
                if (tip) { tip.style.display = 'none'; }
                return;
            }
            if (!tip) {
                tip = document.createElement('div');
                tip.className = 'expense-chart-tip';
                host.appendChild(tip);
            }
            tip.innerHTML = build(index);
            tip.style.display = 'block';
            var x = canvas.offsetLeft + tooltip.x;
            var y = canvas.offsetTop + tooltip.y;
            var left = x + 14;
            if (left + tip.offsetWidth > host.clientWidth) { left = Math.max(0, x - tip.offsetWidth - 14); }
            tip.style.left = left + 'px';
            tip.style.top = Math.max(0, Math.min(host.clientHeight - tip.offsetHeight, y - tip.offsetHeight / 2)) + 'px';
        };
        return options;
    }

    function tipChangeRow(current, previous) {
        var change = Number(current || 0) - Number(previous || 0);
        var percent = Number(previous || 0) ? (change / Math.abs(Number(previous))) * 100 : null;
        return ['Change', escapeHtml(signedAmount(change)), percent == null ? 'no % base' : escapeHtml((percent >= 0 ? '+' : '') + formatPercent(percent)), null];
    }

    function modernRenderBar(canvasId, legendId, rows, labelKey, limit, captionId, drilldownConfig) {
        modernDestroyChart(canvasId);
        var canvas = modernPrepareCanvas(canvasId);
        if (!canvas) { return; }
        var prepared = modernChartRows(rows, labelKey, limit || 12);
        if (captionId) {
            document.getElementById(captionId).textContent = prepared.totalRows > prepared.shownRows ? 'Top ' + prepared.shownRows + ' of ' + prepared.totalRows : prepared.totalRows + ' values';
        }
        if (!prepared.rows.length) {
            modernChartUnavailable(canvasId, 'No values match the current filters.');
            modernLegend(legendId, [], 'No data in this filtered view.');
            return;
        }
        if (typeof window.Chart === 'undefined') {
            modernChartUnavailable(canvasId, 'Chart library unavailable. Use the complete table.');
            return;
        }
        var comparisonAvailable = prepared.rows.some(function (row) { return row.previous_total !== undefined; });
        var datasets = [{ label: 'Current period', fillColor: '#168a65', strokeColor: '#168a65', highlightFill: '#31ad86', highlightStroke: '#31ad86', data: prepared.rows.map(function (row) { return Number(row.total || 0); }) }];
        if (comparisonAvailable) {
            datasets.push({ label: 'Previous period', fillColor: '#9fb5c2', strokeColor: '#9fb5c2', highlightFill: '#b9cbd4', highlightStroke: '#b9cbd4', data: prepared.rows.map(function (row) { return Number(row.previous_total || 0); }) });
        }
        charts[canvasId] = new window.Chart(canvas.getContext('2d')).Bar({
            labels: prepared.rows.map(function (row) { return modernChartLabel(row, labelKey); }),
            datasets: datasets
        }, chartTableTips(canvasId, { responsive: true, scaleLabel: '<%=value%>', scaleFontColor: '#718393', scaleFontSize: 10, barValueSpacing: 8 }, function (index) {
            var row = prepared.rows[index] || {};
            var lines = [['Current period', escapeHtml(formatAmount(row.total)), null, '#168a65']];
            if (comparisonAvailable) {
                lines.push(['Previous period', escapeHtml(formatAmount(row.previous_total)), null, '#9fb5c2']);
                lines.push(tipChangeRow(row.total, row.previous_total));
            }
            if (row.transaction_count !== undefined) { lines.push(['Transactions', escapeHtml(formatNumber(row.transaction_count)), null, null]); }
            return window.UIKit.tipTable(escapeHtml(modernChartLabel(row, labelKey)), lines, {
                note: row.drilldown_rows && row.drilldown_rows.length ? 'Groups ' + formatNumber(row.drilldown_rows.length) + ' values · click to choose one' : (drilldownConfig ? 'Click to open the matching transactions' : '')
            });
        }));
        modernBindChartClick(canvasId, charts[canvasId], prepared, drilldownConfig);
        chartTools(canvasId, {
            head: [chartFirstColumn[canvasId] || 'Label', chartAmountHead('Current period')].concat(comparisonAvailable ? [chartAmountHead('Previous period')] : []),
            rows: prepared.rows.map(function (row) { return [modernChartLabel(row, labelKey), Number(row.total || 0)].concat(comparisonAvailable ? [Number(row.previous_total || 0)] : []); })
        });
        modernLegend(legendId, comparisonAvailable ? [{ label: 'Current period', color: '#168a65' }, { label: 'Previous period', color: '#9fb5c2' }] : [{ label: 'Current period', color: '#168a65' }], prepared.totalRows > prepared.shownRows ? 'Top values plus Other; click Other to choose an exact value.' : 'Click a bar to open its fully filtered transactions.');
    }

    function modernRenderTrend() {
        var rows = report.breakdowns.monthly || [];
        var canvasId = 'expenseTrendChart';
        modernDestroyChart(canvasId);
        var canvas = modernPrepareCanvas(canvasId);
        if (!canvas) { return; }
        document.getElementById('expenseTrendCaption').textContent = rows.length + (rows.length === 1 ? ' month' : ' months');
        if (!rows.length) {
            modernChartUnavailable(canvasId, 'No monthly values match the current filters.');
            modernLegend('expenseTrendLegend', [], 'No data in this filtered period.');
            return;
        }
        if (typeof window.Chart === 'undefined') {
            modernChartUnavailable(canvasId, 'Chart library unavailable. Use the complete tables.');
            return;
        }
        var comparisonAvailable = rows.some(function (row) { return row.previous_total !== undefined; });
        var datasets = [
            { label: 'Current period net spend', fillColor: 'rgba(22,138,101,0.10)', strokeColor: '#168a65', pointColor: '#168a65', pointStrokeColor: '#fff', data: rows.map(function (row) { return Number(row.total || 0); }) }
        ];
        if (comparisonAvailable) {
            datasets.push({ label: 'Previous period net spend', fillColor: 'rgba(159,181,194,0.05)', strokeColor: '#9fb5c2', pointColor: '#9fb5c2', pointStrokeColor: '#fff', data: rows.map(function (row) { return Number(row.previous_total || 0); }) });
        }
        datasets.push(
            { label: 'Gross outflow', fillColor: 'rgba(47,126,165,0.02)', strokeColor: '#2f7ea5', pointColor: '#2f7ea5', pointStrokeColor: '#fff', data: rows.map(function (row) { return Number(row.gross_outflow || 0); }) },
            { label: 'Credits', fillColor: 'rgba(217,141,43,0.02)', strokeColor: '#d98d2b', pointColor: '#d98d2b', pointStrokeColor: '#fff', data: rows.map(function (row) { return Number(row.credits || 0); }) }
        );
        charts[canvasId] = new window.Chart(canvas.getContext('2d')).Line({
            labels: rows.map(function (row) { return row.period; }),
            datasets: datasets
        }, chartTableTips(canvasId, {
            responsive: true,
            scaleLabel: '<%=value%>',
            scaleFontColor: '#718393',
            scaleFontSize: 10,
            tooltips: {
                callbacks: {
                    label: function (item, data) {
                        var row = rows[item.index] || {};
                        var datasetIndex = item.datasetIndex || 0;
                        var isPrevious = comparisonAvailable && datasetIndex === 1;
                        var period = isPrevious ? row.comparison_period : row.period;
                        return data.datasets[datasetIndex].label + ' (' + period + '): ' + formatAmount(item.yLabel);
                    }
                }
            }
        }, function (index) {
            var row = rows[index] || {};
            var lines = [['Current period net spend', escapeHtml(formatAmount(row.total)), null, '#168a65']];
            if (comparisonAvailable) {
                lines.push(['Previous period net spend' + (row.comparison_period ? ' (' + escapeHtml(row.comparison_period) + ')' : ''), escapeHtml(formatAmount(row.previous_total)), null, '#9fb5c2']);
                lines.push(tipChangeRow(row.total, row.previous_total));
            }
            lines.push(['Gross outflow', escapeHtml(formatAmount(row.gross_outflow)), null, '#2f7ea5'], ['Credits', escapeHtml(formatAmount(row.credits)), null, '#d98d2b']);
            return window.UIKit.tipTable(escapeHtml(row.period || ''), lines, { note: 'Click to open this month\'s transactions' });
        }));
        modernBindChartClick(canvasId, charts[canvasId], { rows: rows, labelKey: 'period' }, { period: true, targetTab: 'transactions' });
        chartTools(canvasId, {
            head: ['Month', chartAmountHead('Current period net spend')].concat(comparisonAvailable ? ['Comparison month', chartAmountHead('Previous period net spend')] : []).concat([chartAmountHead('Gross outflow'), chartAmountHead('Credits')]),
            rows: rows.map(function (row) {
                return [row.period, Number(row.total || 0)].concat(comparisonAvailable ? [row.comparison_period || '', Number(row.previous_total || 0)] : []).concat([Number(row.gross_outflow || 0), Number(row.credits || 0)]);
            })
        });
        var legend = [{ label: 'Current period net spend', color: '#168a65' }];
        if (comparisonAvailable) { legend.push({ label: 'Previous period net spend', color: '#9fb5c2' }); }
        legend.push({ label: 'Gross outflow', color: '#2f7ea5' }, { label: 'Credits', color: '#d98d2b' });
        modernLegend('expenseTrendLegend', legend, 'Amounts in ' + report.metadata.default_currency + ' / click a month to open that month transactions.');
    }

    function modernGroupRows(rows, key) {
        var groups = {};
        (rows || []).forEach(function (row) {
            var label = String(row[key] || '').trim() || 'Unmapped';
            if (!groups[label]) { groups[label] = { label: label, account_group: row[key] || '__unmapped__', total: 0, previous_total: 0, transaction_count: 0, previous_transaction_count: 0, expense_code_count: 0 }; }
            groups[label].total += Number(row.total || 0);
            groups[label].previous_total += Number(row.previous_total || 0);
            groups[label].transaction_count += Number(row.transaction_count || 0);
            groups[label].previous_transaction_count += Number(row.previous_transaction_count || 0);
            groups[label].expense_code_count += 1;
        });
        var output = Object.keys(groups).map(function (keyName) { return groups[keyName]; });
        output.sort(function (left, right) { return Math.max(right.total, right.previous_total) - Math.max(left.total, left.previous_total); });
        output.forEach(function (row) {
            row.change_amount = row.total - row.previous_total;
            row.change_percent = row.previous_total ? (row.change_amount / Math.abs(row.previous_total)) * 100 : null;
            row.transaction_change = row.transaction_count - row.previous_transaction_count;
            row.share_percent = report.summary.net_total ? (row.total / report.summary.net_total) * 100 : 0;
        });
        return output;
    }

    function modernEmptyRow(colspan, message) {
        return '<tr><td colspan="' + colspan + '" class="expense-empty">' + escapeHtml(message) + '</td></tr>';
    }

    function renderModernCharts() {
        modernRenderTrend();
        modernRenderDoughnut('expenseCategoryChart', 'expenseCategoryLegend', report.breakdowns.categories, 'category', 8, {
            targetTab: 'transactions',
            filters: [{ id: 'expenseCategory', valueKey: 'category' }]
        }, { title: 'Net spend by category', one: 'category', many: 'categories' });
        modernRenderDoughnut('expenseStatusChart', 'expenseStatusLegend', report.breakdowns.statuses, 'workflow_status', 6, {
            targetTab: 'transactions',
            filters: [{ id: 'expenseStatus', valueKey: 'workflow_status' }]
        }, { title: 'Net spend by workflow status', one: 'workflow status', many: 'workflow statuses' });
        modernRenderDoughnut('expenseOwnerChart', 'expenseOwnerLegend', report.breakdowns.users, 'owner', 8, {
            targetTab: 'transactions',
            filters: [{ id: 'expenseUser', valueKey: 'usercode', emptyValue: '__unassigned__' }]
        }, { title: 'Net spend by user', one: 'user', many: 'users' });

    }

    function renderChartsForTab(tabName) {
        if (!report) { return; }
        if (tabName === 'summary') {
            renderModernCharts();
            return;
        }
        if (tabName === 'users') {
            var users = report.breakdowns.users || [];
            var details = report.breakdowns.user_expenses || [];
            modernRenderBar('expenseUserChart', 'expenseUserLegend', users, 'owner', 12, null, {
                targetTab: 'transactions',
                filters: [{ id: 'expenseUser', valueKey: 'usercode', emptyValue: '__unassigned__' }]
            });
            modernRenderBar('expenseUserExpenseChart', 'expenseUserExpenseLegend', details.map(function (row) {
                return {
                    label: row.owner + ' / ' + row.codeexpense,
                    owner: row.owner,
                    usercode: row.usercode,
                    codeexpense: row.codeexpense,
                    total: row.total,
                    previous_total: row.previous_total,
                    transaction_count: row.transaction_count
                };
            }), 'label', 12, 'expenseUserExpenseChartCaption', {
                targetTab: 'transactions',
                filters: [
                    { id: 'expenseUser', valueKey: 'usercode', emptyValue: '__unassigned__' },
                    { id: 'expenseExpenseCode', valueKey: 'codeexpense' }
                ],
                choiceLabel: function (row) { return (row.owner || 'Unassigned') + ' / ' + (row.codeexpense || 'Unmapped'); }
            });
            return;
        }
        if (tabName === 'tabs') {
            modernRenderBar('expenseTabChart', 'expenseTabLegend', report.breakdowns.tabs, 'tabcode', 12, 'expenseTabChartCaption', {
                targetTab: 'transactions',
                filters: [{ id: 'expenseTabCode', valueKey: 'tabcode' }]
            });
            return;
        }
        if (tabName === 'types') {
            modernRenderBar('expenseTypeChart', 'expenseTypeLegend', report.breakdowns.expense_types, 'codeexpense', 12, 'expenseTypeChartCaption', {
                targetTab: 'transactions',
                filters: [{ id: 'expenseExpenseCode', valueKey: 'codeexpense' }]
            });
            var activity = {};
            (report.breakdowns.expense_types || []).forEach(function (row) {
                var label = row.catalog_status === 'Configured' ? row.activity_status : row.catalog_status;
                var previousLabel = row.catalog_status === 'Configured'
                    ? (Number(row.previous_transaction_count || 0) > 0 ? 'Active' : 'Inactive')
                    : row.catalog_status;
                if (!activity[label]) { activity[label] = { label: label, count: 0, previous_count: 0, drilldown_rows: [] }; }
                activity[label].count += 1;
                activity[label].drilldown_rows.push(row);
                if (previousLabel === label && Number(row.previous_transaction_count || 0) > 0) { activity[label].previous_count += 1; }
                if (previousLabel !== label) {
                    if (!activity[previousLabel]) { activity[previousLabel] = { label: previousLabel, count: 0, previous_count: 0, drilldown_rows: [] }; }
                    activity[previousLabel].previous_count += 1;
                    activity[previousLabel].drilldown_rows.push(row);
                }
            });
            var activityRows = Object.keys(activity).map(function (label) { return activity[label]; });
            activityRows.sort(function (left, right) { return Math.max(right.count, right.previous_count) - Math.max(left.count, left.previous_count); });
            modernRenderCountDoughnut('expenseTypeActivityChart', 'expenseTypeActivityLegend', activityRows, 'label', 'count', {
                targetTab: 'transactions',
                filters: [{ id: 'expenseExpenseCode', valueKey: 'codeexpense' }],
                choiceLabel: function (row) { return row.codeexpense + ' / ' + (row.description || 'Unmapped'); }
            }, 'Expense type activity');
            return;
        }
        if (tabName === 'accounting') {
            var expenseCodes = report.breakdowns.expense_codes || [];
            var groups = modernGroupRows(expenseCodes, 'account_group');
            modernRenderBar('expenseCodeChart', 'expenseCodeLegend', expenseCodes, 'codeexpense', 12, null, {
                targetTab: 'transactions',
                filters: [{ id: 'expenseExpenseCode', valueKey: 'codeexpense' }]
            });
            modernRenderBar('expenseGlChart', 'expenseGlLegend', groups, 'label', 10, null, {
                targetTab: 'transactions',
                filters: [{ id: 'expenseAccountGroup', valueKey: 'account_group', emptyValue: '__unmapped__' }]
            });
            modernRenderDoughnut('expenseAccountingCenterChart', 'expenseAccountingCenterLegend', report.breakdowns.cost_centers, 'cost_center', 8, {
                targetTab: 'transactions',
                filters: [{ id: 'expenseCostCenter', valueKey: 'cost_center_code', emptyValue: '__unassigned__' }]
            }, { title: 'Net spend by cost centre', one: 'cost centre', many: 'cost centres' });
        }
    }

    function renderReport() {
        populateOptions();
        renderModernFilterState();
        renderSummary();
        renderComparisonSummary();
        renderInsights();
        renderCategoryTable();
        renderControls();
        renderUserTables();
        renderExpenseCodes();
        renderExpenseTypeAnalysis();
        renderCurrencyTable();
        renderTabAnalysis();
        renderTransactions();
        document.getElementById('expenseUpdatedAt').textContent = 'Updated ' + report.metadata.generated_at_utc + ' UTC · ' + report.metadata.elapsed_ms + ' ms';
        setActiveExpenseTab(activeTab);
    }

    function setActiveExpenseTab(tabName) {
        activeTab = tabName;
        var tabs = document.querySelectorAll('[data-expense-tab]');
        for (var i = 0; i < tabs.length; i++) {
            var selected = tabs[i].getAttribute('data-expense-tab') === tabName;
            tabs[i].className = selected ? 'expense-tab is-active' : 'expense-tab';
            tabs[i].setAttribute('aria-selected', selected ? 'true' : 'false');
        }
        var panes = document.querySelectorAll('.expense-tab-pane');
        for (var j = 0; j < panes.length; j++) {
            var paneName = panes[j].id.replace('expenseTab', '').toLowerCase();
            var visible = paneName === tabName;
            panes[j].className = visible ? 'expense-tab-pane is-active' : 'expense-tab-pane';
            panes[j].hidden = !visible;
        }
        renderChartsForTab(tabName);
    }

    function exportUrl() {
        var payload = requestPayload();
        var params = [];
        params.push('startDate=' + encodeURIComponent(payload.dateRange.start));
        params.push('endDate=' + encodeURIComponent(payload.dateRange.end));
        ['category', 'costCenter', 'tabCode', 'userCode', 'expenseCode', 'glAccount', 'accountGroup', 'section', 'spendClass', 'status', 'receipt', 'entryKind', 'currency', 'search', 'minAmount', 'maxAmount'].forEach(function (key) {
            if (payload[key]) { params.push(encodeURIComponent(key) + '=' + encodeURIComponent(payload[key])); }
        });
        params.push('includeLocalPurchases=' + (payload.includeLocalPurchases ? '1' : '0'));
        params.push('page=1&pageSize=50&sort=' + encodeURIComponent(payload.sort) + '&direction=' + encodeURIComponent(payload.direction));
        return window.SAHAMID_BI.expenseExportUrl + '?' + params.join('&');
    }

    function resetExpenseFilterControl(key) {
        if (key === 'includeLocalPurchases') {
            document.getElementById('expenseIncludeLocalPurchases').checked = true;
        } else {
            var ids = {
                category: 'expenseCategory', costCenter: 'expenseCostCenter', tabCode: 'expenseTabCode',
                userCode: 'expenseUser', expenseCode: 'expenseExpenseCode', glAccount: 'expenseGlAccount',
                accountGroup: 'expenseAccountGroup', section: 'expenseSection', spendClass: 'expenseSpendClass',
                status: 'expenseStatus', receipt: 'expenseReceipt', entryKind: 'expenseEntryKind',
                currency: 'expenseCurrency', search: 'expenseSearch', minAmount: 'expenseMinAmount', maxAmount: 'expenseMaxAmount'
            };
            if (ids[key]) { document.getElementById(ids[key]).value = ''; }
        }
    }

    function clearExpenseFilter(key) {
        resetExpenseFilterControl(key);
        currentPage = 1;
        loadReport(false);
    }

    function clearExpenseFilters(keys) {
        keys.forEach(resetExpenseFilterControl);
        currentPage = 1;
        loadReport(false);
    }

    document.getElementById('expenseFilters').addEventListener('submit', function (event) {
        event.preventDefault();
        currentPage = 1;
        loadReport(true);
    });

    document.getElementById('expenseReset').addEventListener('click', function () {
        document.getElementById('expenseStartDate').value = initialStartDate;
        document.getElementById('expenseEndDate').value = initialEndDate;
        document.getElementById('expenseIncludeLocalPurchases').checked = true;
        ['expenseCategory', 'expenseCostCenter', 'expenseTabCode', 'expenseUser', 'expenseExpenseCode', 'expenseGlAccount', 'expenseAccountGroup', 'expenseSection', 'expenseSpendClass', 'expenseStatus', 'expenseReceipt', 'expenseEntryKind', 'expenseCurrency', 'expenseSearch', 'expenseMinAmount', 'expenseMaxAmount'].forEach(function (id) { document.getElementById(id).value = ''; });
        currentPage = 1;
        loadReport(true);
    });

    document.getElementById('expenseAdvancedToggle').addEventListener('click', function () {
        var drawer = document.getElementById('expenseAdvancedFilters');
        var open = drawer.getAttribute('aria-hidden') !== 'false';
        drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
        drawer.className = open ? 'expense-filter-advanced is-open' : 'expense-filter-advanced';
        this.innerHTML = open ? '<i class="fa fa-chevron-up"></i> Hide filters' : '<i class="fa fa-sliders"></i> All filters';
    });

    document.getElementById('expenseActiveFilters').addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-clear-filter]') : null;
        if (button) { clearExpenseFilter(button.getAttribute('data-clear-filter')); }
    });

    document.getElementById('expenseChartDrilldownClose').addEventListener('click', hideChartDrilldown);
    document.getElementById('expenseChartDrilldownList').addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-drilldown-choice]') : null;
        if (!button || !chartDrilldownConfig) { return; }
        var row = chartDrilldownChoices[Number(button.getAttribute('data-drilldown-choice'))];
        if (row) { applyChartFilters(chartDrilldownConfig, row); }
    });

    var expenseTabs = document.querySelectorAll('[data-expense-tab]');
    for (var tabIndex = 0; tabIndex < expenseTabs.length; tabIndex++) {
        expenseTabs[tabIndex].addEventListener('click', function () {
            setActiveExpenseTab(this.getAttribute('data-expense-tab'));
        });
    }


    document.getElementById('expenseTabSort').addEventListener('change', function () {
        renderTabAnalysis();
    });

    document.getElementById('expenseTypeSort').addEventListener('change', function () {
        renderExpenseTypeAnalysis();
    });

    document.getElementById('expenseTypeSortDirection').addEventListener('click', function () {
        var direction = this.getAttribute('data-direction') === 'asc' ? 'desc' : 'asc';
        this.setAttribute('data-direction', direction);
        this.innerHTML = direction === 'asc' ? '<i class="fa fa-sort-amount-asc"></i>' : '<i class="fa fa-sort-amount-desc"></i>';
        this.setAttribute('title', direction === 'asc' ? 'Sort ascending' : 'Sort descending');
        renderExpenseTypeAnalysis();
    });

    document.getElementById('expenseTypeTable').addEventListener('click', function (event) {
        var row = event.target.closest ? event.target.closest('[data-expense-type-code]') : null;
        if (!row) { return; }
        openExpenseTypeTransactions(row.getAttribute('data-expense-type-code'));
    });

    document.getElementById('expenseTabUserSort').addEventListener('change', function () {
        renderTabAnalysis();
    });

    document.getElementById('expenseTabSortDirection').addEventListener('click', function () {
        var direction = this.getAttribute('data-direction') === 'asc' ? 'desc' : 'asc';
        this.setAttribute('data-direction', direction);
        this.innerHTML = direction === 'asc' ? '<i class="fa fa-sort-amount-asc"></i>' : '<i class="fa fa-sort-amount-desc"></i>';
        this.setAttribute('title', direction === 'asc' ? 'Sort ascending' : 'Sort descending');
        renderTabAnalysis();
    });

    bindTabDrilldown('expenseTabTable');
    bindTabDrilldown('expenseTabUserTable');

    document.getElementById('expenseTabUserSortDirection').addEventListener('click', function () {
        var direction = this.getAttribute('data-direction') === 'asc' ? 'desc' : 'asc';
        this.setAttribute('data-direction', direction);
        this.innerHTML = direction === 'asc' ? '<i class="fa fa-sort-amount-asc"></i>' : '<i class="fa fa-sort-amount-desc"></i>';
        this.setAttribute('title', direction === 'asc' ? 'Sort ascending' : 'Sort descending');
        renderTabAnalysis();
    });

    document.getElementById('expenseExport').addEventListener('click', function () {
        var payload = requestPayload();
        if (validateDates(payload)) { window.location.href = exportUrl(); }
    });

    document.getElementById('expensePreviousPage').addEventListener('click', function () {
        if (currentPage > 1) { currentPage--; loadReport(false); }
    });

    document.getElementById('expenseNextPage').addEventListener('click', function () {
        if (report && currentPage < report.transactions.total_pages) { currentPage++; loadReport(false); }
    });

    document.getElementById('expenseSort').addEventListener('change', function () {
        currentPage = 1;
        loadReport(false);
    });

    document.getElementById('expensePageSize').addEventListener('change', function () {
        currentPage = 1;
        loadReport(false);
    });

    document.getElementById('expenseSortDirection').addEventListener('click', function () {
        var direction = this.getAttribute('data-direction') === 'asc' ? 'desc' : 'asc';
        this.setAttribute('data-direction', direction);
        this.innerHTML = direction === 'asc' ? '<i class="fa fa-sort-amount-asc"></i>' : '<i class="fa fa-sort-amount-desc"></i>';
        this.setAttribute('title', direction === 'asc' ? 'Sort ascending' : 'Sort descending');
        currentPage = 1;
        loadReport(false);
    });

    if (window.UIKit) {
        window.UIKit.context(function () {
            var filters = [['Period', appliedPeriod()]];
            if (comparedPeriod()) { filters.push(['Compared with', comparedPeriod()]); }
            appliedFilters.forEach(function (item) { filters.push([item.name, item.value]); });
            if (document.getElementById('expenseIncludeLocalPurchases').checked) { filters.push(['Local purchases', 'included']); }
            if (report && report.metadata) { filters.push(['Access', report.metadata.access_scope || ''], ['Amounts', report.metadata.default_currency || '']); }
            return { title: 'Expense report · ' + (expenseTabLabels[activeTab] || activeTab), filters: filters };
        });
        // Summary tables hold every row; the paginated transaction table keeps its own Excel export.
        window.UIKit.tables('#expenseReport .expense-table:not(.expense-transaction-table)');
    }

    loadReport(false);
}());
