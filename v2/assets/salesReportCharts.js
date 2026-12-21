(function () {
    'use strict';

    var enquiryMetrics, metrics, documentLinks;
    var colours = ['#2275ae', '#0d8069', '#a75d08', '#7952b3', '#b64558', '#235569', '#4f7c32', '#555a91'];
    var amountMetrics = new Set(['quote', 'po', 'dc', 'invoice', 'ar']);
    var invoiceDocument = ['Invoice', 'PDFInvoice.php?InvoiceNo='];

    // The Sales Performance Dashboard sends enquiryRule 'stillUnanswered' and poBasis 'ocDate';
    // the Sales Executive Report keeps the at-cutoff and PO-date rules.
    function configure(data) {
        var still = data.enquiryRule === 'stillUnanswered';
        var byOc = data.poBasis === 'ocDate';
        enquiryMetrics = still
            ? { new: 'New enquiries not yet answered', open: 'Unanswered enquiries', closed: 'Unanswered enquiries on closed cases' }
            : { new: 'New enquiries still unanswered', open: 'Unanswered enquiry backlog' };
        metrics = [['enq', 'Enquiries received', 'Count of enquiries received in each period.']];
        if (still) {
            metrics.push(
                ['new', enquiryMetrics.new, 'Received during the period and not answered since, up to today. Closed cases are counted separately. Recorded events only.'],
                ['open', enquiryMetrics.open, 'Received by each cutoff, including earlier enquiries, and not answered since, up to today. Closed cases are counted separately. Recorded events only.'],
                ['closed', enquiryMetrics.closed, 'Received during the period and never answered, on sales cases that are now closed. Not part of the two counts above.']);
        } else {
            metrics.push(
                ['new', enquiryMetrics.new, 'Received during the period and still unanswered at its close. Recorded events only.'],
                ['open', enquiryMetrics.open, 'Open and unanswered at each cutoff, including earlier enquiries. Recorded events only.']);
        }
        metrics.push(
            ['quote', 'Quotation value', 'Latest quotation per case, using the Customerwise Sales Director calculation.'],
            byOc ? ['po', 'PO value received', 'Each order confirmation (OC) by its OC date, at its current value. An OC made automatically by a direct DC counts only when the case has a PO file.']
                : ['po', 'PO value received', 'Order confirmation value for cases with a customer PO received in the period.'],
            ['dc', 'Delivery challan value', 'Delivery challans dated in the period, without GST, after approved exclusions.'],
            ['invoice', 'Invoiced amount', 'Posted invoice amount by invoice date' + (byOc ? ', credited to the sales case’s salesperson.' : '.')],
            ['invoiceCount', 'Invoices posted', 'Count of posted invoices by invoice date.'],
            ['ar', 'Outstanding receivables', 'Open invoice balance at each cutoff, after allocations and applicable withholding.']);
        documentLinks = { quote: ['Quotation', 'PDFQuotation.php?QuotationNo='], dc: ['Delivery challan', 'PDFDCh.php?DCNo='],
            invoice: invoiceDocument, invoiceCount: invoiceDocument, ar: invoiceDocument };
        if (byOc) documentLinks.po = ['OC', 'PDFOC.php?OrderConfirmationNo='];
    }
    var whole = new Intl.NumberFormat('en-PK');
    var money = new Intl.NumberFormat('en-PK', { style: 'currency', currency: 'PKR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var escape = function (value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character];
        });
    };
    var plotInstances = [];
    var placedCards = [];
    var active;
    var detail = { metric: 'open', cutoff: null, team: 'all' };
    var recordRequest;

    function dateLabel(bucket) {
        return bucket.from + ' to ' + bucket.to + (bucket.partial ? ' (partial)' : '');
    }

    function readValue(bucket, metric, team) {
        return (bucket.values[metric] || {})[team] || 0;
    }

    function tableValue(metric, bucket, team, label, value, format) {
        var text = format(value);
        if (!value) return text;
        var description = 'View records for ' + metrics.find(function (entry) { return entry[0] === metric; })[1] + ', ' +
            label + ', ' + dateLabel(bucket) + ', ' + text;
        return '<button type="button" class="sr-drill-count" aria-controls="' + (enquiryMetrics[metric] ? 'sr-enquiries' : 'sr-records') + '" aria-label="' + escape(description) +
            '" data-cutoff="' + escape(bucket.to) + '" data-team="' + escape(team) + '">' + text + '</button>';
    }

    function renderTable(metric, teams, buckets, format) {
        return '<div class="table-responsive"><table class="table table-striped sr-table"><thead><tr><th scope="col">Period</th>' +
            teams.map(function (team) { return '<th scope="col" class="sr-number">' + escape(team[1]) + '</th>'; }).join('') +
            '<th scope="col" class="sr-number">Total</th></tr></thead><tbody>' + buckets.map(function (bucket) {
                var values = teams.map(function (team) { return readValue(bucket, metric, team[0]); });
                return '<tr><th scope="row">' + escape(bucket.label) + '<br><small class="sr-cutoff">' + escape(dateLabel(bucket)) + '</small></th>' +
                    values.map(function (value, index) {
                        return '<td class="sr-number">' + tableValue(metric, bucket, teams[index][0], teams[index][1], value, format) + '</td>';
                    }).join('') + '<td class="sr-number"><strong>' + tableValue(metric, bucket, 'all', 'all visible teams',
                        values.reduce(function (sum, value) { return sum + value; }, 0), format) + '</strong></td></tr>';
            }).join('') + '</tbody></table></div>';
    }

    function openEnquiries(metric, cutoff, team, buckets, teams) {
        detail = { metric: metric, cutoff: cutoff, team: String(team) };
        renderEnquiries(buckets, teams);
        showHost(document.getElementById('sr-enquiries'), 'enquiries', enquiryMetrics[metric]);
        document.getElementById('sr-enquiry-title').focus({ preventScroll: true });
    }

    // A page that folds its sections away (UIKit .uk-fold) opens the ones around a drill-down first.
    function reveal(node) {
        if (window.UIKit && window.UIKit.reveal) window.UIKit.reveal(node);
    }

    // options.show(host, kind, title) lets a page show a drill-down's results its own way (for example in a
    // side panel); it returns true when it did. Otherwise the page scrolls to them.
    function showHost(host, kind, title) {
        if (active.show && active.show(host, kind, title)) return;
        reveal(host);
        host.scrollIntoView({ block: 'start' });
    }

    function hideRecords() {
        if (recordRequest) recordRequest.abort();
        recordRequest = null;
        document.getElementById('sr-records').hidden = true;
    }

    function recordLink(path, code) {
        return code ? '<a href="' + escape(active.root + path + encodeURIComponent(code)) + '">' + escape(code) + '</a>' : '—';
    }

    function renderRecordRows(host, metric, rows, teams) {
        var documentLink = documentLinks[metric];
        var showCount = metric === 'invoiceCount';
        var showAmount = amountMetrics.has(metric) || showCount;
        var teamNames = new Map(teams);
        var headings = [metric === 'ar' ? 'Posted date' : 'Date', 'Sales case', 'Customer', 'Salesperson', 'Team'];
        if (documentLink) headings.unshift(documentLink[0]);
        if (showCount) headings.push('Invoice postings');
        if (showAmount) headings.push(metric === 'ar' ? 'Open balance' : 'Amount');
        var pageSize = 40;
        var first = 0;
        var toolbar = host.querySelector('.sr-record-toolbar');
        var grid = host.querySelector('.sr-record-grid');

        function renderPage() {
            var end = Math.min(first + pageSize, rows.length);
            toolbar.querySelector('span').textContent = whole.format(first + 1) + '–' + whole.format(end) + ' of ' + whole.format(rows.length) + ' records';
            toolbar.querySelector('[data-direction="-1"]').disabled = first === 0;
            toolbar.querySelector('[data-direction="1"]').disabled = end === rows.length;
            grid.innerHTML = '<table class="table table-striped sr-table"><thead><tr>' + headings.map(function (heading) {
                return '<th scope="col">' + escape(heading) + '</th>';
            }).join('') + '</tr></thead><tbody>' + rows.slice(first, end).map(function (row) {
                return '<tr>' + (documentLink ? '<td>' + recordLink(documentLink[1], row.document) + '</td>' : '') +
                    '<td>' + escape(row.date) + '</td><td>' + recordLink('salescase/salescaseview.php?salescaseref=', row.case) + '</td>' +
                    '<td>' + escape(row.customer || '—') + '</td><td>' + escape(row.salesperson || '—') + '</td><td>' + escape(teamNames.get(String(row.team))) + '</td>' +
                    (showCount ? '<td class="sr-number">' + whole.format(row.count) + '</td>' : '') +
                    (showAmount ? '<td class="sr-number">' + (row.value === null ? '—' : money.format(row.value)) + '</td>' : '') + '</tr>';
            }).join('') + '</tbody></table>';
        }

        toolbar.onclick = function (event) {
            var button = event.target.closest('[data-direction]');
            if (!button) return;
            first += Number(button.dataset.direction) * pageSize;
            renderPage();
            if (button.disabled) toolbar.querySelector('button:not(:disabled)').focus();
        };
        renderPage();
    }

    function openRecords(metric, bucket, team, teams) {
        var host = document.getElementById('sr-records');
        var title = metrics.find(function (entry) { return entry[0] === metric; })[1];
        var label = team === 'all' ? 'All visible teams' : new Map(teams).get(team);
        var format = (amountMetrics.has(metric) ? money : whole).format;
        var chartValue = teams.reduce(function (total, item) {
            return total + (team === 'all' || team === item[0] ? readValue(bucket, metric, item[0]) : 0);
        }, 0);
        host.innerHTML = '<h3 id="sr-record-title" tabindex="-1">' + escape(title) + '</h3><p>' + escape(label) + ' · ' +
            escape(metric === 'ar' ? 'As of ' + bucket.to : dateLabel(bucket)) + ' · ' + format(chartValue) + '</p>' +
            '<div class="sr-record-results" aria-busy="true"><p class="sr-message" role="status">Loading records…</p></div>';
        host.hidden = false;
        showHost(host, 'records', title + ' · ' + label);
        host.querySelector('h3').focus({ preventScroll: true });

        var period = active.data.period;
        var query = new URLSearchParams({ range: 'custom', from: period.from, to: period.to, team: period.team, sp: period.sp,
            drill: metric, bucketFrom: bucket.from, bucketTo: bucket.to, segment: team,
            visibleTeams: teams.map(function (item) { return item[0]; }).join(',') });
        var request = new AbortController();
        recordRequest = request;
        var result = host.querySelector('.sr-record-results');
        fetch(window.location.pathname + '?' + query.toString(), { credentials: 'same-origin', cache: 'no-store', signal: request.signal })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) throw new Error(data.error);
                    return data.rows;
                });
            }).then(function (rows) {
                if (recordRequest !== request) return;
                result.setAttribute('aria-busy', 'false');
                if (!rows.length) {
                    result.innerHTML = '<p class="sr-message" role="status">No current ERP records match this segment. Refresh the report for updated figures.</p>';
                    return;
                }
                var currentValue = rows.reduce(function (sum, row) { return sum + (amountMetrics.has(metric) ? row.value || 0 : row.count); }, 0);
                result.innerHTML = (format(currentValue) === format(chartValue) ? '' :
                    '<p class="sr-message" role="status">The current records total ' + format(currentValue) + '.</p>') +
                    '<div class="sr-record-toolbar"><span role="status"></span><button type="button" class="btn btn-default btn-sm" data-direction="-1">Previous</button>' +
                    '<button type="button" class="btn btn-default btn-sm" data-direction="1">Next</button></div><div class="table-responsive sr-record-grid"></div>';
                renderRecordRows(result, metric, rows, teams);
            }).catch(function () {
                if (recordRequest !== request) return;
                result.setAttribute('aria-busy', 'false');
                result.innerHTML = '<p class="sr-message" role="status">Could not load these records. Select the chart segment again to retry.</p>';
            });
    }

    function openDetail(metric, cutoff, team, buckets, teams) {
        hideRecords();
        if (enquiryMetrics[metric]) openEnquiries(metric, cutoff, team, buckets, teams);
        else openRecords(metric, buckets.find(function (bucket) { return bucket.to === cutoff; }), String(team), teams);
    }

    function renderEnquiries(buckets, teams) {
        var host = document.getElementById('sr-enquiries');
        var available = Object.entries(enquiryMetrics).filter(function (entry) { return active.data.unavailable.indexOf(entry[0]) < 0; });
        if (!available.length || !buckets.length) {
            host.innerHTML = '<h3 id="sr-enquiry-title">Unanswered enquiry cases</h3><p class="sr-message">Enquiry detail is unavailable for this report.</p>';
            return;
        }
        if (!available.some(function (entry) { return entry[0] === detail.metric; })) detail.metric = available[0][0];
        var bucket = buckets.find(function (item) { return item.to === detail.cutoff; }) || buckets[buckets.length - 1];
        detail.cutoff = bucket.to;
        var visibleTeams = new Map(teams);
        if (detail.team !== 'all' && !visibleTeams.has(detail.team)) detail.team = 'all';
        var rows = active.data.unanswered.filter(function (row) {
            var team = String(row[5]);
            if (!visibleTeams.has(team) || (detail.team !== 'all' && team !== detail.team)) return false;
            if (row[2] > detail.cutoff || (row[3] !== null && row[3] <= detail.cutoff)) return false;
            // row[8]: the sales case is closed (dashboard rule); those enquiries are only in the closed-case figure.
            if (detail.metric === 'closed') return row[8] === 1 && row[2] >= bucket.from;
            if (row[8] === 1) return false;
            return detail.metric === 'open' || (row[2] >= bucket.from && row[7] === 'received');
        }).sort(function (a, b) { return a[2].localeCompare(b[2]) || a[0].localeCompare(b[0]); });
        var heading = enquiryMetrics[detail.metric] + ' · ' + whole.format(rows.length) + (rows.length === 1 ? ' case' : ' cases');
        var html = '<h3 id="sr-enquiry-title" tabindex="-1">' + escape(heading) + '</h3>' +
            '<p>' + escape(detail.team === 'all' ? 'All visible teams' : visibleTeams.get(detail.team)) + ' · ' + escape(dateLabel(bucket)) + '</p>' +
            '<p>' + (active.data.enquiryRule === 'stillUnanswered' ? 'Enquiries answered at any time up to today are not listed. ' : '') +
            'Historical response capture is incomplete. The ERP records quotation saves as a response.</p>';
        var filters = [
            ['metric', 'Enquiry measure', available],
            ['team', 'Team', [['all', 'All visible teams']].concat(teams)],
            ['cutoff', 'As of', buckets.map(function (item) { return [item.to, item.to]; })]
        ];
        html += '<div class="sr-drill-controls">' + filters.map(function (filter) {
            var field = filter[0];
            return '<div><label for="sr-' + field + '">' + escape(filter[1]) + '</label><select id="sr-' + field + '" class="form-control">' +
                filter[2].map(function (option) {
                    return '<option value="' + escape(option[0]) + '"' + (option[0] === detail[field] ? ' selected' : '') + '>' + escape(option[1]) + '</option>';
                }).join('') + '</select></div>';
        }).join('') + '</div>';
        if (rows.length) {
            html += '<div class="table-responsive"><table class="table table-striped sr-table"><thead><tr>' +
                ['Sales case', 'Customer', 'Opened', 'Age (days)', 'Salesperson', 'Team'].map(function (name) {
                    return '<th scope="col">' + name + '</th>';
                }).join('') + '</tr></thead><tbody>' + rows.map(function (row) {
                    var url = active.root + 'salescase/salescaseview.php?salescaseref=' + encodeURIComponent(row[0]);
                    var age = Math.round((Date.parse(detail.cutoff) - Date.parse(row[2])) / 86400000);
                    return '<tr><th scope="row"><a href="' + escape(url) + '">' + escape(row[0]) + '</a>' +
                        (row[7] === 'reopen' ? ' <small>(reopened)</small>' : '') + '</th><td>' + escape(row[1]) + '</td><td>' + escape(row[2]) +
                        '</td><td>' + whole.format(age) + '</td><td>' + escape(row[4] || '—') + '</td><td>' + escape(visibleTeams.get(String(row[5]))) + '</td></tr>';
                }).join('') + '</tbody></table></div>';
        } else {
            html += '<p class="sr-message">No recorded enquiries match this selection.</p>';
        }
        host.innerHTML = html;
        filters.forEach(function (filter) {
            var field = filter[0];
            document.getElementById('sr-' + field).onchange = function () {
                detail[field] = this.value;
                renderEnquiries(buckets, teams);
                document.getElementById('sr-' + field).focus({ preventScroll: true });
            };
        });
    }

    function render() {
        hideRecords();
        var grain = document.getElementById('sr-grain').value;
        var buckets = active.data.series[grain] || [];
        var teams = Object.entries(active.data.teams).map(function (team) {
            return [team[0], team[1], team[0] === 'unassigned' ? '#708297' : colours[Number(team[0]) % colours.length]];
        }).filter(function (team) { return active.hidden[team[1]] !== true; });
        if (Object.values(active.hidden).some(Boolean) && active.data.quotationFacts.length) {
            // Customerwise applies its positive-total rule to the selected salespeople.
            var teamIds = new Set(teams.map(function (team) { return team[0]; }));
            var quotes = active.data.quotationFacts.filter(function (row) { return teamIds.has(String(row[2])); });
            var totals = {};
            quotes.forEach(function (row) { totals[row[1]] = (totals[row[1]] || 0) + row[3]; });
            var quoteByDay = {};
            quotes.forEach(function (row) {
                if (Math.round(totals[row[1]] * 1e8) <= 0) return;
                var day = quoteByDay[row[0]] || (quoteByDay[row[0]] = {});
                day[row[2]] = (day[row[2]] || 0) + row[3];
            });
            var dates = Object.keys(quoteByDay).sort();
            var cursor = 0;
            buckets = buckets.map(function (bucket) {
                var byTeam = {};
                while (dates[cursor] && dates[cursor] <= bucket.to) {
                    var day = quoteByDay[dates[cursor++]];
                    Object.keys(day).forEach(function (id) { byTeam[id] = (byTeam[id] || 0) + day[id]; });
                }
                Object.keys(byTeam).forEach(function (id) { byTeam[id] = Math.round(byTeam[id] * 100) / 100; });
                return Object.assign({}, bucket, { values: Object.assign({}, bucket.values, { quote: byTeam }) });
            });
        }
        plotInstances.forEach(function (chart) { chart.destroy(); });
        plotInstances = [];
        var grid = document.getElementById('sr-grid');
        grid.replaceChildren();
        placedCards.forEach(function (card) { card.remove(); });
        placedCards = [];
        metrics.forEach(function (entry) {
            var metric = entry[0];
            var financial = amountMetrics.has(metric);
            var toText = (financial ? money : whole).format;
            var card = document.createElement('section');
            card.className = 'sr-card';
            card.setAttribute('data-metric', metric);
            card.innerHTML = '<h3>' + escape(entry[1]) + '</h3><p>' + escape(entry[2]) + '</p>';
            // options.place(metric, card) lets a page put a chart in its own section; it returns true when it did.
            if (active.place && active.place(metric, card)) placedCards.push(card);
            else grid.appendChild(card);
            if (active.data.unavailable.indexOf(metric) >= 0 || !buckets.length) {
                card.insertAdjacentHTML('beforeend', '<p class="sr-message">Data unavailable for this report.</p>');
                return;
            }
            card.addEventListener('click', function (event) {
                var button = event.target.closest('.sr-drill-count');
                if (button) openDetail(metric, button.dataset.cutoff, button.dataset.team, buckets, teams);
            });
            if (metric === 'ar' || metric === 'invoice') {
                var final = buckets[buckets.length - 1];
                var total = teams.reduce(function (sum, team) {
                    return sum + (metric === 'ar' ? readValue(final, metric, team[0]) : buckets.reduce(function (subtotal, bucket) {
                        return subtotal + readValue(bucket, metric, team[0]);
                    }, 0));
                }, 0);
                card.insertAdjacentHTML('beforeend', '<p><strong>' + toText(total) + '</strong> ' +
                    (metric === 'ar' ? 'as of ' + escape(final.to) : 'in the selected period') + '</p>');
            }
            var plot = document.createElement('div');
            plot.className = 'sr-plot';
            if (window.Highcharts && teams.length) {
                var scroll = document.createElement('div');
                scroll.className = 'sr-scroll';
                scroll.style.setProperty('--sr-min-width', Math.max(0, buckets.length * 46) + 'px');
                plot.style.minWidth = 'var(--sr-min-width)';
                scroll.appendChild(plot);
                card.appendChild(scroll);
                plotInstances.push(Highcharts.chart(plot, {
                    chart: { type: 'column' },
                    title: { text: null }, credits: { enabled: false },
                    xAxis: { categories: buckets.map(function (bucket) { return bucket.label + (bucket.partial ? '*' : ''); }) },
                    yAxis: { title: { text: financial ? 'PKR' : 'Count' }, allowDecimals: financial },
                    plotOptions: { column: {
                        stacking: 'normal', cursor: 'pointer', point: { events: { click: function () {
                            if (this.y) openDetail(metric, buckets[this.x].to, this.series.options.id, buckets, teams);
                        } } }
                    } },
                    tooltip: { shared: true, formatter: function () {
                        var points = this.points || [this];
                        var index = points[0].point.x;
                        var bucket = buckets[index];
                        return '<b>' + escape(dateLabel(bucket)) + '</b><br>' + points.map(function (point) {
                            return point.series.name + ' ' + toText(point.y);
                        }).join('<br>') + '<br><b>Total ' + toText(teams.reduce(function (sum, team) {
                            return sum + readValue(bucket, metric, team[0]);
                        }, 0)) + '</b>';
                    } },
                    series: teams.map(function (team) {
                        return { id: team[0], name: escape(team[1]), color: team[2], data: buckets.map(function (bucket) { return readValue(bucket, metric, team[0]); }) };
                    })
                }));
            }
            var table = renderTable(metric, teams, buckets, toText);
            card.insertAdjacentHTML('beforeend', '<details' + (!window.Highcharts || metric === 'ar' ? ' open' : '') +
                '><summary>View ' + (grain === 'month' ? 'monthly' : 'weekly') + ' values and records</summary>' + table + '</details>');
        });
        renderEnquiries(buckets, teams);
    }

    window.renderSalesReportCharts = function (data, root, hidden, options) {
        var hiddenTeams = Object.keys(hidden || {}).filter(function (name) { return hidden[name]; }).sort();
        var selection = JSON.stringify(hiddenTeams);
        if (active && active.data === data && active.selection === selection) return;
        configure(data);
        active = { data: data, root: root, hidden: Object.fromEntries(hiddenTeams.map(function (name) { return [name, true]; })), selection: selection,
            place: options && options.place, show: options && options.show };
        document.getElementById('sr-grain').onchange = render;
        render();
    };
    window.reflowSalesReportCharts = function () {
        plotInstances.forEach(function (chart) { chart.reflow(); });
    };
})();
