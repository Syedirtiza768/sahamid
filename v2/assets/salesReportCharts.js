(function () {
    'use strict';

    var metrics = [
        ['enq', 'Enquiries received', 'Count of enquiries received in each period.'],
        ['new', 'New enquiries still unanswered', 'Received during the period and still unanswered at its close. Recorded events only.'],
        ['open', 'Unanswered enquiry backlog', 'Open and unanswered at each cutoff, including earlier enquiries. Recorded events only.'],
        ['quote', 'Quotation value', 'Latest quotation per case, using the Customerwise Sales Director calculation.'],
        ['po', 'PO value received', 'Order confirmation value for cases with a customer PO received in the period.'],
        ['dc', 'Delivery challan value', 'Delivery challans dated in the period, after approved exclusions.'],
        ['invoice', 'Invoiced amount', 'Posted invoice amount by invoice date.'],
        ['invoiceCount', 'Invoices posted', 'Count of posted invoices by invoice date.'],
        ['ar', 'Outstanding receivables', 'Open invoice balance at each cutoff, after allocations and applicable withholding.']
    ];
    var colours = ['#2275ae', '#0d8069', '#a75d08', '#7952b3', '#b64558', '#235569', '#4f7c32', '#555a91'];
    var whole = new Intl.NumberFormat('en-PK');
    var money = new Intl.NumberFormat('en-PK', { style: 'currency', currency: 'PKR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var escape = function (value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character];
        });
    };
    var plotInstances = [];
    var active;
    var detailCutoff;

    function dateLabel(bucket) {
        return bucket.from + ' to ' + bucket.to + (bucket.partial ? ' (partial)' : '');
    }

    function readValue(bucket, metric, team) {
        return (bucket.values[metric] || {})[team] || 0;
    }

    function renderTable(metric, teams, buckets, format) {
        return '<div class="table-responsive"><table class="table table-striped sr-table"><thead><tr><th scope="col">Period</th>' +
            teams.map(function (team) { return '<th scope="col" class="sr-number">' + escape(team[1]) + '</th>'; }).join('') +
            '<th scope="col" class="sr-number">Total</th></tr></thead><tbody>' + buckets.map(function (bucket) {
                var values = teams.map(function (team) { return readValue(bucket, metric, team[0]); });
                return '<tr><th scope="row">' + escape(bucket.label) + '<br><small class="sr-cutoff">' + escape(dateLabel(bucket)) + '</small></th>' +
                    values.map(function (value) { return '<td class="sr-number">' + format(value) + '</td>'; }).join('') +
                    '<td class="sr-number"><strong>' + format(values.reduce(function (sum, value) { return sum + value; }, 0)) + '</strong></td></tr>';
            }).join('') + '</tbody></table></div>';
    }

    function renderEnquiries(buckets, teams) {
        var host = document.getElementById('sr-enquiries');
        var html = '<h3>Cases unanswered at cutoff</h3><p>Historical response capture is incomplete. Uses recorded enquiry and response events. The ERP records quotation saves as a response.</p>';
        if (active.data.unavailable.indexOf('open') >= 0 || !buckets.length) {
            host.innerHTML = html + '<p class="sr-message">Enquiry detail is unavailable for this report.</p>';
            return;
        }
        if (!buckets.some(function (bucket) { return bucket.to === detailCutoff; })) detailCutoff = buckets[buckets.length - 1].to;
        var selected = Object.fromEntries(teams);
        var rows = active.data.unanswered.filter(function (row) {
            return selected[row[5]] && row[2] <= detailCutoff && (row[3] === null || row[3] > detailCutoff);
        }).sort(function (a, b) { return a[2].localeCompare(b[2]) || a[0].localeCompare(b[0]); });
        html += '<label for="sr-cutoff">As of</label><select id="sr-cutoff" class="form-control">' + buckets.map(function (bucket) {
            return '<option value="' + escape(bucket.to) + '"' + (bucket.to === detailCutoff ? ' selected' : '') + '>' + escape(bucket.to) + '</option>';
        }).join('') + '</select>';
        if (rows.length) {
            html += '<div class="table-responsive"><table class="table table-striped sr-table"><thead><tr>' +
                ['Sales case', 'Customer', 'Opened', 'Age (days)', 'Salesperson', 'Team'].map(function (name) {
                    return '<th scope="col">' + name + '</th>';
                }).join('') + '</tr></thead><tbody>' + rows.map(function (row) {
                    var url = active.root + 'salescase/salescaseview.php?salescaseref=' + encodeURIComponent(row[0]);
                    var age = Math.round((Date.parse(detailCutoff) - Date.parse(row[2])) / 86400000);
                    return '<tr><th scope="row"><a href="' + escape(url) + '">' + escape(row[0]) + '</a>' +
                        (row[7] === 'reopen' ? ' <small>(reopened)</small>' : '') + '</th><td>' + escape(row[1]) + '</td><td>' + escape(row[2]) +
                        '</td><td>' + whole.format(age) + '</td><td>' + escape(row[4] || '—') + '</td><td>' + escape(selected[row[5]]) + '</td></tr>';
                }).join('') + '</tbody></table></div>';
        } else {
            html += '<p class="sr-message">No recorded enquiries were unanswered at this cutoff.</p>';
        }
        host.innerHTML = html;
        document.getElementById('sr-cutoff').onchange = function () {
            detailCutoff = this.value;
            renderEnquiries(buckets, teams);
            document.getElementById('sr-cutoff').focus();
        };
    }

    function render() {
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
        metrics.forEach(function (entry) {
            var metric = entry[0];
            var financial = ['quote', 'po', 'dc', 'invoice', 'ar'].indexOf(metric) >= 0;
            var toText = (financial ? money : whole).format;
            var card = document.createElement('section');
            card.className = 'sr-card';
            card.innerHTML = '<h3>' + escape(entry[1]) + '</h3><p>' + escape(entry[2]) + '</p>';
            grid.appendChild(card);
            if (active.data.unavailable.indexOf(metric) >= 0 || !buckets.length) {
                card.insertAdjacentHTML('beforeend', '<p class="sr-message">Data unavailable for this report.</p>');
                return;
            }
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
                    plotOptions: { column: { stacking: 'normal' } },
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
                        return { name: escape(team[1]), color: team[2], data: buckets.map(function (bucket) { return readValue(bucket, metric, team[0]); }) };
                    })
                }));
            }
            var table = renderTable(metric, teams, buckets, toText);
            card.insertAdjacentHTML('beforeend', '<details' + (!window.Highcharts || metric === 'ar' ? ' open' : '') +
                '><summary>View ' + (grain === 'month' ? 'monthly' : 'weekly') + ' values</summary>' + table + '</details>');
        });
        renderEnquiries(buckets, teams);
    }

    window.renderSalesReportCharts = function (data, root, hidden) {
        var hiddenTeams = Object.keys(hidden || {}).filter(function (name) { return hidden[name]; }).sort();
        var selection = JSON.stringify(hiddenTeams);
        if (active && active.data === data && active.selection === selection) return;
        active = { data: data, root: root, hidden: Object.fromEntries(hiddenTeams.map(function (name) { return [name, true]; })), selection: selection };
        document.getElementById('sr-grain').onchange = render;
        render();
    };
    window.reflowSalesReportCharts = function () {
        plotInstances.forEach(function (chart) { chart.reflow(); });
    };
})();
