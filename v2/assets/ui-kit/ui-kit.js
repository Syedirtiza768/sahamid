/*
 * Shared dashboard and report kit (see docs/ui-kit/dashboard-ux-spec.md).
 *
 * Loaded once per page. On its own it:
 *  - gives every Highcharts chart an expand button and a download menu
 *    (PNG image, Excel data, print / save as PDF), and
 *  - gives every table matching UIKit.tables(selector) an Excel download.
 * Every export starts with the page title, the card title and the filters the
 * page reports through UIKit.context(), so a file always says what it shows.
 *
 * Pages keep their own code: the kit only adds controls around existing
 * charts and tables. No third-party library is needed beyond Highcharts.
 */
(function (window, document) {
	'use strict';
	if (window.UIKit) { return; }

	var kitBase = (function () { var s = document.currentScript; return s && s.src ? s.src.replace(/[^\/]*$/, '') : ''; })();

	/* Excel downloads: the xlsx helper sits beside the JSZip library and is loaded on first use. */
	function sheetDownload(fileName, sheet, rows, boldRows) {
		var go = function () { return window.XlsxExport.download(fileName, sheet, rows, boldRows); };
		if (window.XlsxExport) { go(); return; }
		var s = document.createElement('script');
		s.src = kitBase + '../datatables/xlsx-export.js';
		s.onload = go;
		s.onerror = function () { toast('The Excel file could not be prepared.'); };
		document.head.appendChild(s);
	}

	var CARD_SELECTOR = '.uk-card, .uk-skin-card, .sd-card, .sr-card, .sp-card, .box, .panel, .card, .uk-fold-body';
	var contextFn = null;
	var tableSelector = '';
	var openMenu = null;
	var expanded = null;
	var drawerState = null;
	// Web root of the app, worked out from this script's own address (…/v2/assets/ui-kit/ui-kit.js).
	var KIT_SRC = (document.currentScript && document.currentScript.src) || '';
	var APP_ROOT = (KIT_SRC.match(/^(.*\/)v2\/assets\/ui-kit\/ui-kit\.js/) || [0, '/'])[1];

	/* ------------------------------------------------------------ helpers */
	function esc(s) {
		return (s == null ? '' : String(s)).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function decode(s) {
		var t = document.createElement('textarea');
		t.innerHTML = s == null ? '' : String(s);
		return t.value;
	}
	function text(node) { return node ? (node.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
	function slug(s) { return (s || 'export').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60) || 'export'; }
	function pad(n) { return ('0' + n).slice(-2); }
	function stamp(d) {
		d = d || new Date();
		return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
	}
	function saveBlob(blob, name) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = name;
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 800);
	}
	function toast(message) {
		var t = document.createElement('div');
		t.className = 'uk-toast';
		t.setAttribute('role', 'status');
		t.textContent = message;
		document.body.appendChild(t);
		setTimeout(function () { t.remove(); }, 2600);
	}

	/** What the page says is applied: { title, filters: [[label, value], ...] }. */
	function context() {
		var c = {};
		try { c = (contextFn && contextFn()) || {}; } catch (e) { c = {}; }
		return { title: c.title || document.title || '', filters: c.filters || [] };
	}

	function cardOf(node) { return node.closest(CARD_SELECTOR) || node.parentElement; }

	/** The title of a chart or table: its card's heading, else the nearest section heading above it. */
	function titleOf(node) {
		var card = cardOf(node), h;
		// A chart straight inside a folding section takes the section's title.
		if (card && card.classList.contains('uk-fold-body')) {
			h = card.parentNode.querySelector(':scope > .uk-fold-head .uk-fold-title');
			if (h && text(h)) { return text(h); }
		}
		h = card && card.querySelector('h3, h2, .uk-card-title, .box-title, .panel-title');
		if (h && text(h)) { return text(h); }
		var n = card;
		while (n && n !== document.body) {
			var p = n.previousElementSibling;
			while (p) {
				if (p.matches && p.matches('.uk-section-title, .sd-section-title, h2, h3')) { return text(p); }
				p = p.previousElementSibling;
			}
			n = n.parentElement;
		}
		return 'Export';
	}
	function subtitleOf(node) {
		var card = cardOf(node), s = card && card.querySelector('.uk-card-sub, .sd-card-sub, h3 + p');
		return s ? text(s) : '';
	}

	/** Lines that open every export: page, item, filters, time. */
	function headerLines(title, sub) {
		var c = context(), lines = [];
		if (c.title) { lines.push(c.title); }
		lines.push(title + (sub ? ' · ' + sub : ''));
		c.filters.forEach(function (f) { lines.push(f[0] + ': ' + f[1]); });
		lines.push('Downloaded ' + stamp());
		return lines;
	}

	/* ------------------------------------------------------------ chart data */
	function chartRows(chart) {
		// Visible series only: a series switched off in the legend is left out of the file too.
		var series = chart.series.filter(function (s) { return s.visible !== false && !/^highcharts-navigator/.test(s.options.id || ''); });
		var keys = [], index = {}, cells = {};
		series.forEach(function (s, si) {
			(s.points || []).forEach(function (p) {
				var k = p.category != null ? p.category : (p.name != null ? p.name : p.x);
				k = decode(k);
				if (!(k in index)) { index[k] = keys.length; keys.push(k); cells[k] = []; }
				cells[k][si] = p.y;
			});
		});
		var head = ['Category'].concat(series.map(function (s, i) { return decode(s.name) || 'Series ' + (i + 1); }));
		var rows = keys.map(function (k) { return [k].concat(series.map(function (s, si) { return cells[k][si] == null ? '' : cells[k][si]; })); });
		return { head: head, rows: rows };
	}

	/*
	 * Adapters: every chart kind (Highcharts, an SVG drawn by the page, a canvas)
	 * answers the same three questions: its picture, its data, and how to redraw.
	 */
	var SVG_STYLE = ['fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-opacity', 'opacity',
		'font-family', 'font-size', 'font-weight', 'text-anchor', 'dominant-baseline', 'visibility', 'display'];
	/** Copies computed styles onto a cloned SVG, so stylesheet-styled charts keep their look as an image. */
	function inlineStyles(source, clone) {
		var a = source.querySelectorAll('*'), b = clone.querySelectorAll('*');
		for (var i = 0; i < a.length && i < b.length; i++) {
			var cs = window.getComputedStyle(a[i]), css = '';
			for (var j = 0; j < SVG_STYLE.length; j++) {
				var v = cs.getPropertyValue(SVG_STYLE[j]);
				if (v) { css += SVG_STYLE[j] + ':' + v + ';'; }
			}
			b[i].setAttribute('style', css + (b[i].getAttribute('style') || ''));
		}
	}
	function svgImage(svgNode, w, h, done) {
		var clone = svgNode.cloneNode(true);
		inlineStyles(svgNode, clone);
		clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
		clone.setAttribute('width', w);
		clone.setAttribute('height', h);
		var img = new Image();
		img.onload = function () { done(img); };
		img.onerror = function () { done(null); };
		img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(clone));
	}
	/** A picture source inside a node: the first SVG or canvas, with its drawn size. */
	function pictureOf(node, done) {
		var cv = node.tagName === 'CANVAS' ? node : node.querySelector('canvas');
		var sv = node.tagName === 'svg' ? node : node.querySelector('svg');
		if (sv && (!cv || sv.compareDocumentPosition(cv) & 4)) {
			var r = sv.getBoundingClientRect();
			svgImage(sv, Math.round(r.width) || 600, Math.round(r.height) || 300, function (img) { done(img, Math.round(r.width) || 600, Math.round(r.height) || 300); });
			return;
		}
		if (cv) { var rc = cv.getBoundingClientRect(); done(cv, Math.round(rc.width) || cv.width, Math.round(rc.height) || cv.height); return; }
		done(null);
	}

	function highchartsAdapter(target) {
		return {
			chart: function () { return chartOf(target); },
			picture: function (done) {
				var c = chartOf(target), sv = c && c.container && c.container.querySelector('svg');
				if (!sv) { done(null); return; }
				svgImage(sv, c.chartWidth, c.chartHeight, function (img) { done(img, c.chartWidth, c.chartHeight); });
			},
			rows: function () { var c = chartOf(target); return c ? chartRows(c) : null; },
			reflow: function () { var c = chartOf(target); if (c) { c.reflow(); } }
		};
	}

	/** Draws the picture on a white canvas under a header with the title and filters. */
	function composed(adapter, title, sub, done) {
		adapter.picture(function (img, w, h) {
			if (!img) { done(null); return; }
			var lines = headerLines(title, sub), scale = 2, headH = 18 + lines.length * 17;
			var canvas = document.createElement('canvas');
			canvas.width = (w + 32) * scale;
			canvas.height = (h + headH + 16) * scale;
			var g = canvas.getContext('2d');
			g.scale(scale, scale);
			g.fillStyle = '#fff';
			g.fillRect(0, 0, w + 32, h + headH + 16);
			g.fillStyle = '#1a68b2';
			g.fillRect(0, 0, w + 32, 3);
			lines.forEach(function (l, i) {
				g.font = (i === 1 ? '600 14px ' : '12px ') + 'Inter, "Segoe UI", Arial, sans-serif';
				g.fillStyle = i === 1 ? '#1a68b2' : '#4f5f70';
				g.fillText(l, 16, 22 + i * 17, w);
			});
			try { g.drawImage(img, 16, headH, w, h); } catch (e) { done(null); return; }
			done(canvas);
		});
	}

	function exportPng(adapter, title, sub) {
		composed(adapter, title, sub, function (canvas) {
			if (!canvas) { toast('This chart could not be turned into an image.'); return; }
			canvas.toBlob(function (blob) { saveBlob(blob, slug(title) + '.png'); });
		});
	}
	function exportExcel(adapter, title, sub) {
		var d = adapter.rows();
		if (!d) { toast('This chart has no data to download.'); return; }
		var top = headerLines(title, sub).map(function (l) { return [l]; });
		var rows = top.concat([[]], [d.head], d.rows);
		sheetDownload(slug(title), title, rows, [top.length + 1]);
	}
	function exportPrint(adapter, title, sub) {
		composed(adapter, title, sub, function (canvas) {
			var d = adapter.rows && adapter.rows(), lines = headerLines(title, sub);
			printDoc(title, paramsHtml(lines) + (canvas ? '<img alt="" src="' + canvas.toDataURL('image/png') + '">' : '') + (d ? rowsHtml(d.head, d.rows) : ''));
		});
	}

	function printDoc(title, bodyHtml) {
		var win = window.open('', '_blank');
		if (!win) { toast('Allow pop-ups for this site to print or save as PDF.'); return; }
		win.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>' +
			'body{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#1b2a3a;margin:24px}h1{font-size:18px;color:#1a68b2;margin:0 0 4px}' +
			'.p{border-top:3px solid #1a68b2;padding-top:10px}.f{font-size:12px;color:#4f5f70;margin:0 0 12px}.f div{margin:1px 0}' +
			'table{border-collapse:collapse;font-size:11.5px;margin-top:14px;width:100%}th{background:#e9f1fa;color:#183a5c;text-align:left}' +
			'th,td{border:1px solid #d6e0ea;padding:4px 7px}td.n{text-align:right;font-variant-numeric:tabular-nums}img{max-width:100%}' +
			'@media print{th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}</style></head><body>' + bodyHtml + '</body></html>');
		win.document.close();
		setTimeout(function () { win.focus(); win.print(); }, 350);
	}
	function paramsHtml(lines) {
		return '<div class="p"><h1>' + esc(lines[1]) + '</h1><div class="f">' + (lines[0] ? '<div>' + esc(lines[0]) + '</div>' : '') +
			lines.slice(2).map(function (l) { return '<div>' + esc(l) + '</div>'; }).join('') + '</div></div>';
	}
	function rowsHtml(head, rows) {
		return '<table><thead><tr>' + head.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>' +
			rows.map(function (r) {
				return '<tr>' + r.map(function (c, i) { return '<td' + (i && typeof c === 'number' ? ' class="n"' : '') + '>' + esc(typeof c === 'number' ? c.toLocaleString('en-US', { maximumFractionDigits: 3 }) : c) + '</td>'; }).join('') + '</tr>';
			}).join('') + '</tbody></table>';
	}

	/* ------------------------------------------------------------ toolbars */
	function closeMenu() {
		if (!openMenu) { return; }
		openMenu.menu.hidden = true;
		openMenu.button.setAttribute('aria-expanded', 'false');
		openMenu = null;
	}
	function menu(host, button, items) {
		var m = document.createElement('div');
		m.className = 'uk-menu';
		m.hidden = true;
		m.setAttribute('role', 'menu');
		m.innerHTML = items.map(function (it, i) {
			return '<button type="button" role="menuitem" data-i="' + i + '"><i class="fa ' + it[1] + '" aria-hidden="true"></i>' + esc(it[0]) + '</button>';
		}).join('');
		host.appendChild(m);
		button.setAttribute('aria-haspopup', 'true');
		button.setAttribute('aria-expanded', 'false');
		button.addEventListener('click', function (e) {
			e.stopPropagation();
			var wasOpen = openMenu && openMenu.menu === m;
			closeMenu();
			if (wasOpen) { return; }
			m.hidden = false;
			button.setAttribute('aria-expanded', 'true');
			openMenu = { menu: m, button: button };
			var first = m.querySelector('button');
			if (first) { first.focus(); }
		});
		m.addEventListener('click', function (e) {
			var b = e.target.closest('button[data-i]');
			if (!b) { return; }
			e.stopPropagation();
			closeMenu();
			button.focus();
			items[+b.getAttribute('data-i')][2]();
		});
	}

	function chartOf(target) {
		var i = target.getAttribute('data-highcharts-chart');
		return window.Highcharts && i != null ? window.Highcharts.charts[+i] : null;
	}

	function setExpanded(card, target, button, on, adapter) {
		if (on) {
			var back = document.createElement('div');
			back.className = 'uk-backdrop';
			back.addEventListener('click', function () { setExpanded(card, target, button, false, adapter); });
			document.body.appendChild(back);
			expanded = { card: card, target: target, button: button, back: back, adapter: adapter, height: target.style.height };
			// Everything in the card except the chart keeps its height; the chart takes the rest of the screen.
			var other = card.offsetHeight - target.offsetHeight;
			card.classList.add('uk-expanded');
			document.body.classList.add('uk-has-expanded');
			var gap = window.innerWidth <= 640 ? 0 : 32;
			if (adapter.fixedHeight !== true) { target.style.height = Math.max(320, window.innerHeight - gap - other - 8) + 'px'; }
			button.innerHTML = '<i class="fa fa-compress" aria-hidden="true"></i>';
			button.setAttribute('aria-label', 'Close full screen');
			button.title = 'Close full screen (Esc)';
		} else {
			if (!expanded) { return; }
			card.classList.remove('uk-expanded');
			document.body.classList.remove('uk-has-expanded');
			target.style.height = expanded.height;
			expanded.back.remove();
			expanded = null;
			button.innerHTML = '<i class="fa fa-expand" aria-hidden="true"></i>';
			button.setAttribute('aria-label', 'Expand chart');
			button.title = 'Expand to full screen';
			button.focus();
		}
		if (adapter.reflow) { setTimeout(function () { adapter.reflow(); }, 30); }
	}

	/**
	 * Adds expand + download to the card around one chart. Safe to call again after
	 * the chart is redrawn in the same element: the tools stay and act on the new chart.
	 */
	function attachTools(target, adapter) {
		if (!target || target.getAttribute('data-uk-tools') || target.closest('[data-uk-no-tools]')) { return; }
		var card = cardOf(target);
		if (!card) { return; }
		target.setAttribute('data-uk-tools', '1');
		// One chart per card: tools sit in the card's top-right corner. Several: above each chart.
		var several = card.querySelectorAll('[data-highcharts-chart], [data-uk-visual]').length > 1 || card.querySelector('[data-uk-tools-for]');
		var host = card;
		if (several) {
			host = document.createElement('div');
			host.className = 'uk-has-tools';
			target.parentNode.insertBefore(host, target);
		} else {
			card.classList.add('uk-has-tools');
		}
		var bar = document.createElement('div');
		bar.className = 'uk-tools' + (several ? ' uk-tools-inline' : '');
		bar.setAttribute('data-uk-tools-for', '1');
		bar.innerHTML = '<button type="button" class="uk-tool" data-act="expand" aria-label="Expand chart" title="Expand to full screen"><i class="fa fa-expand" aria-hidden="true"></i></button>' +
			'<button type="button" class="uk-tool" data-act="download" aria-label="Download chart" title="Download"><i class="fa fa-download" aria-hidden="true"></i></button>';
		host.appendChild(bar);
		var names = function () {
			var t = typeof adapter.title === 'function' ? adapter.title() : adapter.title;
			return [t || titleOf(target), adapter.subtitle != null ? adapter.subtitle : subtitleOf(target)];
		};
		var expandBtn = bar.querySelector('[data-act="expand"]');
		expandBtn.addEventListener('click', function () { setExpanded(card, target, expandBtn, !card.classList.contains('uk-expanded'), adapter); });
		var items = [['Image (PNG)', 'fa-file-image-o fa-file-image uk-ic-png', function () { var n = names(); exportPng(adapter, n[0], n[1]); }]];
		if (adapter.rows) { items.push(['Data (Excel)', 'fa-file-excel-o fa-file-excel uk-ic-csv', function () { var n = names(); exportExcel(adapter, n[0], n[1]); }]); }
		items.push(['Print or save as PDF', 'fa-file-pdf-o fa-file-pdf uk-ic-pdf', function () { var n = names(); exportPrint(adapter, n[0], n[1]); }]);
		menu(bar, bar.querySelector('[data-act="download"]'), items);
	}

	function attachChart(chart) {
		var target = chart && chart.renderTo;
		if (target) { attachTools(target, highchartsAdapter(target)); }
	}

	/**
	 * Any other chart: an element holding an SVG or a canvas the page draws itself.
	 * opts: { title, subtitle, rows: fn -> { head: [], rows: [[]] }, reflow: fn, fixedHeight: bool }
	 */
	function attachVisual(target, opts) {
		if (!target) { return; }
		opts = opts || {};
		target.setAttribute('data-uk-visual', '1');
		attachTools(target, {
			title: opts.title, subtitle: opts.subtitle,
			picture: function (done) { pictureOf(target, done); },
			rows: opts.rows || null,
			reflow: opts.reflow || null,
			fixedHeight: opts.fixedHeight
		});
	}

	/* ------------------------------------------------------------ tables */
	function tableMatrix(table) {
		var out = [];
		Array.prototype.forEach.call(table.rows, function (tr) {
			if (tr.style.display === 'none') { return; }
			var row = [];
			Array.prototype.forEach.call(tr.cells, function (td) {
				row.push(text(td));
				for (var i = 1; i < (td.colSpan || 1); i++) { row.push(''); }
			});
			if (row.join('') !== '') { out.push(row); }
		});
		return out;
	}
	function tableExcel(table) {
		var title = titleOf(table), m = tableMatrix(table);
		var top = headerLines(title, '').map(function (l) { return [l]; });
		sheetDownload(slug(title), title, top.concat([[]], m), m.length ? [top.length + 1] : []);
	}
	function tablePrint(table) {
		var title = titleOf(table), m = tableMatrix(table);
		printDoc(title, paramsHtml(headerLines(title, '')) + rowsHtml(m[0] || [], m.slice(1)));
	}
	function attachTable(table) {
		if (table.getAttribute('data-uk-tools') || table.closest('[data-uk-no-tools]')) { return; }
		table.setAttribute('data-uk-tools', '1');
		var anchor = table.parentElement && table.parentElement.classList.contains('table-responsive') ? table.parentElement : table;
		var host = document.createElement('div');
		host.className = 'uk-has-tools uk-tools uk-tools-inline';
		host.innerHTML = '<button type="button" class="uk-tool uk-tool-text" aria-label="Download table" title="Download this table"><i class="fa fa-download" aria-hidden="true"></i>Download</button>';
		anchor.parentNode.insertBefore(host, anchor);
		menu(host, host.querySelector('button'), [
			['Table (Excel)', 'fa-file-excel-o fa-file-excel uk-ic-csv', function () { tableExcel(table); }],
			['Print or save as PDF', 'fa-file-pdf-o fa-file-pdf uk-ic-pdf', function () { tablePrint(table); }]
		]);
	}
	function scanTables(root) {
		if (!tableSelector) { return; }
		Array.prototype.forEach.call((root || document).querySelectorAll(tableSelector), function (t) {
			// Only tables that have rows; an empty placeholder gets its tools once filled.
			if (t.rows && t.rows.length > 1) { attachTable(t); }
		});
	}

	/* ------------------------------------------------------------ applied filters */
	/**
	 * Shows what is applied as chips under the filter bar.
	 * items: [{ label, value, clear: function | null }]; opts: { reset: fn, meta: 'text' }.
	 */
	function chips(host, items, opts) {
		opts = opts || {};
		if (!host) { return; }
		var removable = items.filter(function (it) { return it.clear; }).length;
		host.innerHTML = '<span class="uk-applied-label">Showing</span>' + items.map(function (it, i) {
			return '<span class="uk-chip' + (it.clear ? '' : ' uk-chip-fixed') + '"><b>' + esc(it.label) + ':</b> ' + esc(it.value) +
				(it.clear ? '<button type="button" data-i="' + i + '" aria-label="Remove ' + esc(it.label + ' ' + it.value) + '" title="Remove">×</button>' : '') + '</span>';
		}).join('') +
			(removable > 1 && opts.reset ? '<button type="button" class="uk-applied-reset" data-reset="1">Clear all</button>' : '') +
			(opts.meta ? '<span class="uk-applied-meta">' + esc(opts.meta) + '</span>' : '');
		host.setAttribute('aria-live', 'polite');
		host.onclick = function (e) {
			var b = e.target.closest('button');
			if (!b) { return; }
			if (b.getAttribute('data-reset')) { opts.reset(); return; }
			var it = items[+b.getAttribute('data-i')];
			if (it && it.clear) { it.clear(); }
		};
	}

	/* ------------------------------------------------------------ tooltips as tables */
	/**
	 * The shared hover layout: a header, then one row per value.
	 * rows: [[label, value, share?, color?], ...]; opts: { total: [label, value], note }
	 * Labels and values may contain the page's own simple markup (already escaped by the page).
	 */
	function tipTable(header, rows, opts) {
		opts = opts || {};
		var shares = rows.some(function (r) { return r[2] != null && r[2] !== ''; });
		return '<div class="uk-tip">' + (header ? '<div class="uk-tip-head">' + header + '</div>' : '') +
			'<table>' + rows.map(function (r) {
				return '<tr><td class="uk-tip-label">' + (r[3] ? '<i style="background:' + esc(r[3]) + '"></i>' : '') + (r[0] == null ? '' : r[0]) + '</td>' +
					'<td class="uk-tip-value">' + (r[1] == null ? '' : r[1]) + '</td>' + (shares ? '<td class="uk-tip-share">' + (r[2] == null ? '' : r[2]) + '</td>' : '') + '</tr>';
			}).join('') +
			(opts.total ? '<tr class="uk-tip-total"><td class="uk-tip-label">' + opts.total[0] + '</td><td class="uk-tip-value">' + opts.total[1] + '</td>' + (shares ? '<td class="uk-tip-share">' + (opts.total[2] || '') + '</td>' : '') + '</tr>' : '') +
			'</table>' + (opts.note ? '<div class="uk-tip-note">' + opts.note + '</div>' : '') + '</div>';
	}
	/** Splits "label: value" at the first colon outside HTML tags; null when there is none. */
	function splitLabel(seg) {
		var depth = 0;
		for (var i = 0; i < seg.length; i++) {
			var ch = seg.charAt(i);
			if (ch === '<') { depth++; } else if (ch === '>') { depth = Math.max(0, depth - 1); }
			else if (ch === ':' && depth === 0 && seg.charAt(i + 1) !== '/') { return [seg.slice(0, i), seg.slice(i + 1)]; }
		}
		return null;
	}
	function pct(v) { return v == null || !isFinite(v) ? '' : (v * 100).toFixed(1) + '%'; }
	/** Turns a page's own tooltip HTML (lines split by <br>) into the table layout. */
	function tableize(html, ctx) {
		if (typeof html !== 'string' || html.indexOf('uk-tip') >= 0) { return html; }
		var segs = html.split(/<br\s*\/?>/i).map(function (x) { return x.trim(); }).filter(function (x) { return x !== ''; });
		if (segs.length < 2) { return '<div class="uk-tip"><div class="uk-tip-head">' + html + '</div></div>'; }
		var colorOf = {};
		(ctx && ctx.points || (ctx && ctx.point ? [ctx.point] : [])).forEach(function (p) { if (p && p.series) { colorOf[decode(p.series.name)] = p.color || p.series.color; } });
		var rows = [], total = null, note = [];
		segs.slice(1).forEach(function (seg) {
			var parts = splitLabel(seg), label, value;
			if (parts) { label = parts[0].trim(); value = parts[1].trim(); }
			else {
				// "Team South 1,234" style: a trailing figure after the name.
				var plain = seg.replace(/<[^>]+>/g, '').trim(), m = plain.match(/^(.*?\S)\s+([-−]?(?:PKR|Rs\.?)?\s?[-−]?[\d.,]+(?:\s?[%A-Za-z]{0,4})?)$/);
				if (m) { label = esc(m[1]); value = esc(m[2]); } else { note.push(seg); return; }
			}
			var lt = label.replace(/<[^>]+>/g, '').trim();
			if (/^total\b/i.test(lt) && !total) { total = [label, value]; return; }
			rows.push([label, value, null, colorOf[decode(lt)] || null]);
		});
		if (!rows.length && !total) { return '<div class="uk-tip"><div class="uk-tip-head">' + segs[0] + '</div>' + note.map(function (n) { return '<div class="uk-tip-note">' + n + '</div>'; }).join('') + '</div>'; }
		return tipTable(segs[0], rows, { total: total, note: note.join('<br>') });
	}
	/** The table for a chart with no tooltip of its own: header, one row per point, share and total. */
	function defaultTip(ctx, chart) {
		var H = window.Highcharts, pts = ctx.points || [ctx.point];
		var first = pts[0], axis = first.series && first.series.xAxis;
		var key = first.key != null ? first.key : (first.point && first.point.name) || ctx.x;
		var header = axis && axis.isDatetimeAxis && typeof key === 'number' ? H.dateFormat('%e %b %Y', key) : esc(decode(key));
		var fmtY = function (p) {
			var o = p.series.tooltipOptions || {}, d = o.valueDecimals;
			var dec = d != null ? d : (Math.abs(p.y) < 100 && p.y % 1 ? 2 : 0);
			return esc((o.valuePrefix || '') + Number(p.y || 0).toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec }) + (o.valueSuffix || ''));
		};
		var sum = 0;
		pts.forEach(function (p) { sum += p.y || 0; });
		var isPie = first.series && first.series.type === 'pie';
		var rows = pts.map(function (p) {
			var share = isPie ? p.percentage / 100 : (pts.length > 1 && sum ? (p.y || 0) / sum : null);
			return [isPie ? 'Value' : esc(decode(p.series.name)), fmtY(p), share == null ? null : pct(share), isPie ? null : (p.color || p.series.color)];
		});
		if (isPie) { rows[0][0] = 'Value'; header = esc(decode(first.key)); }
		var total = pts.length > 1 ? ['Total', esc(sum.toLocaleString('en-US', { maximumFractionDigits: 2 })), '100%'] : null;
		return tipTable(header, rows, { total: total });
	}
	/** Puts every chart's tooltip into the table layout, keeping the page's own text and figures. */
	function upgradeTooltip(chart) {
		var t = chart && chart.tooltip, o = chart && chart.options && chart.options.tooltip;
		if (!t || !o || o.enabled === false || o.ukTable === false || t.__ukTable) { return; }
		t.__ukTable = true;
		var custom = o.formatter;
		t.options.useHTML = true;
		t.options.padding = 0;
		t.options.formatter = function (tooltip) {
			if (custom) {
				var out = custom.call(this, tooltip);
				return out === false ? false : tableize(out, this);
			}
			return defaultTip(this, chart);
		};
	}

	/* ------------------------------------------------------------ records drawer */
	/**
	 * A right-hand panel listing the records behind a figure (the reference's slide-in panel).
	 * opts: { title, subtitle, total: 'text', columns: ['Col', ...], rows: [[...], ...],
	 *         numeric: [colIndex, ...], note: 'text', link: { href, text } }
	 * Rows may hold HTML only through { html: '...' } cells; plain values are escaped.
	 */
	function closeDrawer() {
		if (!drawerState) { return; }
		var state = drawerState;
		// An element shown in the drawer (opts.content) goes back to where it came from.
		if (state.content && state.mark && state.mark.parentNode) { state.mark.parentNode.insertBefore(state.content, state.mark); state.mark.remove(); }
		if (state.onClose) { try { state.onClose(); } catch (e) {} }
		drawerState.panel.remove();
		drawerState.back.remove();
		document.body.classList.remove('uk-has-drawer');
		var back = drawerState.returnFocus;
		drawerState = null;
		if (back && back.focus) { try { back.focus(); } catch (e) {} }
	}
	function cellText(c) { return c && typeof c === 'object' && 'html' in c ? text((function () { var d = document.createElement('div'); d.innerHTML = c.html; return d; })()) : (c == null ? '' : String(c)); }
	function drawer(opts) {
		closeDrawer();
		opts = opts || {};
		var cols = opts.columns || [], rows = opts.rows || [], num = {};
		// opts.content: an element of the page to show in the drawer instead of a table; it is put back on close.
		var content = opts.content && opts.content.nodeType === 1 ? opts.content : null;
		(opts.numeric || []).forEach(function (i) { num[i] = true; });
		var back = document.createElement('div');
		back.className = 'uk-backdrop uk-drawer-backdrop';
		var panel = document.createElement('aside');
		panel.className = 'uk-drawer uk-page';
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-modal', 'true');
		panel.setAttribute('aria-label', opts.title || 'Records');
		panel.innerHTML = '<header class="uk-drawer-head"><div class="uk-drawer-titles"><h2>' + esc(opts.title || 'Records') + '</h2>' +
			(opts.subtitle ? '<p>' + esc(opts.subtitle) + '</p>' : '') + '</div>' +
			(opts.total ? '<div class="uk-drawer-total">' + esc(opts.total) + '</div>' : '') +
			'<button type="button" class="uk-drawer-close" aria-label="Close" title="Close (Esc)">×</button></header>' +
			'<div class="uk-drawer-body">' + (opts.note ? '<p class="uk-drawer-note">' + esc(opts.note) + '</p>' : '') +
			(content ? '' : rows.length ? '<div class="uk-drawer-count">' + rows.length.toLocaleString('en-US') + ' record' + (rows.length === 1 ? '' : 's') + '</div>' +
				'<div class="table-responsive"><table class="uk-table uk-drawer-table"><thead><tr>' + cols.map(function (c, i) { return '<th' + (num[i] ? ' class="uk-num"' : '') + '>' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>' +
				rows.map(function (r) { return '<tr>' + r.map(function (c, i) { return '<td' + (num[i] ? ' class="uk-num"' : '') + '>' + (c && typeof c === 'object' && 'html' in c ? c.html : esc(c == null ? '' : (typeof c === 'number' ? c.toLocaleString('en-US', { maximumFractionDigits: 2 }) : decode(c)))) + '</td>'; }).join('') + '</tr>'; }).join('') +
				'</tbody></table></div>'
				: '<div class="uk-empty">' + esc(opts.empty || 'No records behind this figure.') + '</div>') +
			(opts.link ? '<p class="uk-drawer-link"><a href="' + esc(opts.link.href) + '"' + (opts.link.newTab ? ' target="_blank" rel="noopener"' : '') + '>' + esc(opts.link.text) + ' →</a></p>' : '') +
			'</div>';
		document.body.appendChild(back);
		document.body.appendChild(panel);
		document.body.classList.add('uk-has-drawer');
		drawerState = { panel: panel, back: back, returnFocus: document.activeElement, onClose: opts.onClose || null };
		if (content) {
			var mark = document.createComment('uk-drawer-content');
			if (content.parentNode) { content.parentNode.insertBefore(mark, content); drawerState.mark = mark; }
			drawerState.content = content;
			panel.querySelector('.uk-drawer-body').appendChild(content);
		}
		back.addEventListener('click', closeDrawer);
		panel.querySelector('.uk-drawer-close').addEventListener('click', closeDrawer);
		var table = content ? null : panel.querySelector('table');
		if (table) {
			// Download the drawer's records with the same header lines as every export.
			var bar = document.createElement('div');
			bar.className = 'uk-tools uk-tools-inline';
			bar.innerHTML = '<button type="button" class="uk-tool uk-tool-text" aria-label="Download these records"><i class="fa fa-download" aria-hidden="true"></i>Download</button>';
			table.parentNode.parentNode.insertBefore(bar, table.parentNode);
			table.setAttribute('data-uk-tools', '1');
			var title = (opts.title || 'Records') + (opts.subtitle ? ' · ' + opts.subtitle : '');
			menu(bar, bar.querySelector('button'), [
				['Records (Excel)', 'fa-file-excel-o fa-file-excel uk-ic-csv', function () {
					var top = headerLines(title, opts.total || '').map(function (l) { return [l]; });
					var body = rows.map(function (r) { return r.map(cellText); });
					sheetDownload(slug(title), title, top.concat([[]], [cols], body), [top.length + 1]);
				}],
				['Print or save as PDF', 'fa-file-pdf-o fa-file-pdf uk-ic-pdf', function () { printDoc(title, paramsHtml(headerLines(title, opts.total || '')) + rowsHtml(cols, rows.map(function (r) { return r.map(cellText); }))); }]
			]);
		}
		panel.querySelector('.uk-drawer-close').focus();
		return panel;
	}

	/* ------------------------------------------------------------ 3D donuts */
	var loading3d = null;
	function loadScript(src, done) {
		var s = document.createElement('script');
		s.src = src;
		s.onload = function () { done(true); };
		s.onerror = function () { done(false); };
		document.head.appendChild(s);
	}
	/** Makes sure Highcharts and its 3D module are loaded, then calls cb(ok). */
	function ensure3d(cb) {
		var H = window.Highcharts;
		if (H && H.__uk3d) { cb(true); return; }
		if (loading3d) { loading3d.push(cb); return; }
		loading3d = [cb];
		var finish = function (ok) { var q = loading3d; loading3d = null; if (ok && window.Highcharts) { window.Highcharts.__uk3d = true; hookHighcharts(); } q.forEach(function (f) { f(ok && !!window.Highcharts); }); };
		var with3d = function () {
			// The 3D module marks itself by adding the 'pie3d' series renderer; load it once.
			if (window.Highcharts.seriesTypes && window.Highcharts.seriesTypes.pie && window.Highcharts.seriesTypes.pie.prototype.__uk3dLoaded) { finish(true); return; }
			loadScript(APP_ROOT + 'v2/assets/plugins/highcharts-3d.js', function (ok) {
				if (ok && window.Highcharts.seriesTypes.pie) { window.Highcharts.seriesTypes.pie.prototype.__uk3dLoaded = true; }
				finish(ok);
			});
		};
		if (H) { with3d(); } else { loadScript(APP_ROOT + 'v2/assets/plugins/highcharts.js', function (ok) { if (ok) { with3d(); } else { finish(false); } }); }
	}

	var DONUT_COLORS = ['#1a68b2', '#13a073', '#e9a82a', '#7b5cc9', '#22a6c8', '#d0587e', '#eb6834', '#5c6bc0', '#8bb33b', '#b8382b', '#4e7fa8', '#9aa5b1'];
	/**
	 * A 3D donut for share-of-total data, with click-through.
	 * target: element (or id). opts: {
	 *   data: [{ name, y, color?, key? }]   values, any unit; shares are worked out here
	 *   format: fn(y) -> text              how a value is written (default: grouped number)
	 *   maxSlices: 10                      the rest becomes one "Other (n)" slice
	 *   onSlice: fn(slice)                 click handler; slice = { name, y, key, share, members }
	 *                                      ("members" lists the folded slices for "Other")
	 *   height, legend: true, center: 'text shown in the hole', title (for exports)
	 * }
	 * Returns the Highcharts chart (async: also passed to opts.onReady).
	 */
	function donut3d(target, opts) {
		if (typeof target === 'string') { target = document.getElementById(target); }
		if (!target) { return; }
		opts = opts || {};
		var fmt = opts.format || function (v) { return Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 2 }); };
		var src = (opts.data || []).filter(function (d) { return d && d.y > 0; }).slice().sort(function (a, b) { return b.y - a.y; });
		var max = opts.maxSlices || 10, data = src;
		if (src.length > max) {
			var keep = src.slice(0, max - 1), rest = src.slice(max - 1);
			data = keep.concat([{ name: 'Other (' + rest.length + ')', y: rest.reduce(function (s, d) { return s + d.y; }, 0), color: '#b7c2cd', members: rest, isOther: true }]);
		}
		var total = data.reduce(function (s, d) { return s + d.y; }, 0);
		if (!data.length || !total) {
			target.innerHTML = '<div class="uk-empty">' + esc(opts.empty || 'Nothing to show for these filters.') + '</div>';
			return;
		}
		target.classList.add('uk-donut');
		ensure3d(function (ok) {
			if (!ok) { target.innerHTML = '<div class="uk-empty">The chart could not load.</div>'; return; }
			var H = window.Highcharts;
			var old = target.getAttribute('data-highcharts-chart');
			if (old != null && H.charts[+old]) { try { H.charts[+old].destroy(); } catch (e) {} }
			var points = data.map(function (d, i) {
				return { name: decode(d.name), y: d.y, color: d.color || DONUT_COLORS[i % DONUT_COLORS.length], key: d.key != null ? d.key : d.name, members: d.members || null, isOther: !!d.isOther };
			});
			var chart = H.chart(target, {
				chart: { type: 'pie', backgroundColor: 'transparent', height: opts.height || null, options3d: { enabled: true, alpha: 50, beta: 0 }, spacing: [6, 6, 6, 6] },
				title: { text: opts.center ? null : null },
				credits: { enabled: false },
				legend: { enabled: opts.legend !== false, maxHeight: 64, itemStyle: { fontWeight: '500', fontSize: '11.5px', textOverflow: 'ellipsis', width: 150 }, labelFormatter: function () { return esc(this.name) + ' <span style="color:#74828f">' + (this.y / total * 100).toFixed(1) + '%</span>'; }, useHTML: false },
				tooltip: {
					useHTML: true,
					formatter: function () {
						var p = this.point, m = p.options.members;
						var rows = [['Value', esc(fmt(p.y)), (this.percentage).toFixed(1) + '%', p.color]];
						if (m) { m.slice(0, 6).forEach(function (x) { rows.push([esc(x.name), esc(fmt(x.y)), pct(x.y / total), null]); }); if (m.length > 6) { rows.push(['…' + (m.length - 6) + ' more', '', '', null]); } }
						return tipTable(esc(p.name), rows, { total: ['Total', esc(fmt(total)), '100%'], note: opts.onSlice ? 'Click to see the records' : '' });
					}
				},
				plotOptions: { pie: {
					innerSize: opts.innerSize || '52%', depth: opts.depth || 38, cursor: opts.onSlice ? 'pointer' : 'default',
					showInLegend: opts.legend !== false, borderWidth: 1, borderColor: '#fff',
					dataLabels: { enabled: opts.labels !== false, distance: 14, format: '{point.percentage:.1f}%', style: { fontSize: '11px', fontWeight: '600', color: '#1b2a3a', textOutline: 'none' } },
					point: { events: { click: function () {
						if (!opts.onSlice) { return; }
						var p = this;
						opts.onSlice({ name: p.name, y: p.y, key: p.options.key, share: p.y / total, members: p.options.members, isOther: p.options.isOther, format: fmt });
					}, legendItemClick: function () { return true; } } }
				} },
				series: [{ name: opts.title || 'Share', data: points }]
			});
			// The total as a line above the donut: a tilted 3D hole is too narrow to hold text.
			var line = target.previousElementSibling && target.previousElementSibling.classList.contains('uk-donut-total') ? target.previousElementSibling : null;
			if (opts.center !== false) {
				if (!line) { line = document.createElement('div'); line.className = 'uk-donut-total'; target.parentNode.insertBefore(line, target); }
				line.innerHTML = '<span>' + esc(opts.centerLabel || 'Total') + '</span> <b>' + esc(opts.center || fmt(total)) + '</b>' +
					(opts.onSlice ? ' <em>· click a slice to see its records</em>' : '');
			} else if (line) { line.remove(); }
			// Keep the chart the size of its box: cards can change width after drawing (grids filling in, tabs shown).
			if (window.ResizeObserver && !target.__ukResize) {
				target.__ukResize = new ResizeObserver(function () {
					var i = target.getAttribute('data-highcharts-chart'), c = i != null && window.Highcharts.charts[+i];
					// Resize without animation: a 3D pie resized mid-animation loses its slices.
					if (c && target.clientWidth && Math.abs(c.chartWidth - target.clientWidth) > 2) { c.setSize(target.clientWidth, null, false); }
				});
				target.__ukResize.observe(target);
			}
			if (opts.onReady) { opts.onReady(chart); }
		});
	}

	/**
	 * Default click-through for a donut whose records are already in the page:
	 * UIKit.sliceDrawer(slice, { title, rowsFor: fn(keys[]) -> rows, columns, numeric, link })
	 */
	function sliceDrawer(slice, o) {
		var keys = slice.members ? slice.members.map(function (m) { return m.key != null ? m.key : m.name; }) : [slice.key];
		var rows = o.rowsFor(keys);
		drawer({
			title: o.title ? o.title + ': ' + slice.name : slice.name,
			subtitle: (slice.share * 100).toFixed(1) + '% of the total' + (o.subtitle ? ' · ' + o.subtitle : ''),
			total: slice.format ? slice.format(slice.y) : String(slice.y),
			columns: o.columns, rows: rows, numeric: o.numeric, note: o.note, link: o.link, empty: o.empty
		});
	}

	/* ------------------------------------------------------------ collapsible filter panels */
	/**
	 * Any element marked data-uk-filters="Title" gets a header bar that folds the panel away.
	 * - The applied-filter chips (.uk-applied) stay visible, inside or right after the panel,
	 *   and the header counts the filters that are set (chips with a remove button).
	 * - The open/folded state is remembered per page (localStorage); phones start folded.
	 * - data-uk-filters-open="1" keeps a page open by default even on phones.
	 */
	function filterKey(panel) { return 'uk-filters:' + (panel.getAttribute('data-uk-filters-key') || location.pathname); }
	function chipsFor(panel) {
		var sel = panel.getAttribute('data-uk-chips');
		if (sel) { return document.querySelector(sel); }
		var inside = panel.querySelector('.uk-applied');
		if (inside) { return inside; }
		var n = panel.nextElementSibling;
		return n && n.classList.contains('uk-applied') ? n : null;
	}
	function updateFilterHead(panel) {
		var head = panel.querySelector(':scope > .uk-filters-head');
		if (!head) { return; }
		var chips = chipsFor(panel), set = chips ? chips.querySelectorAll('.uk-chip button').length : 0;
		var count = head.querySelector('.uk-filters-count');
		count.textContent = set ? set + ' set' : '';
		count.hidden = !set;
		var open = !panel.classList.contains('uk-collapsed');
		var btn = head.querySelector('.uk-filters-toggle');
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		btn.querySelector('.uk-filters-action').textContent = open ? 'Hide filters' : 'Show filters';
	}
	function setFiltersOpen(panel, open, remember) {
		panel.classList.toggle('uk-collapsed', !open);
		updateFilterHead(panel);
		if (remember) { try { localStorage.setItem(filterKey(panel), open ? 'open' : 'closed'); } catch (e) {} }
		// Charts next to the panel move; let them refit.
		if (window.Highcharts) { setTimeout(function () { (window.Highcharts.charts || []).forEach(function (c) { if (c && c.renderTo && c.renderTo.offsetParent) { try { c.reflow(); } catch (e) {} } }); }, 60); }
	}
	function enhanceFilters(root) {
		Array.prototype.forEach.call((root || document).querySelectorAll('[data-uk-filters]'), function (panel) {
			if (panel.__ukFilters) { return; }
			panel.__ukFilters = true;
			if (!panel.id) { panel.id = 'uk-filters-' + Math.random().toString(36).slice(2, 8); }
			panel.classList.add('uk-filters');
			var head = document.createElement('div');
			head.className = 'uk-filters-head';
			head.innerHTML = '<button type="button" class="uk-filters-toggle" aria-controls="' + panel.id + '">' +
				'<span class="uk-filters-title"><i class="fa fa-filter" aria-hidden="true"></i> ' + esc(panel.getAttribute('data-uk-filters') || 'Filters') + '</span>' +
				'<span class="uk-filters-count" hidden></span>' +
				'<span class="uk-filters-action">Hide filters</span><i class="fa fa-chevron-up uk-filters-chev" aria-hidden="true"></i></button>';
			panel.insertBefore(head, panel.firstChild);
			head.querySelector('button').addEventListener('click', function () { setFiltersOpen(panel, panel.classList.contains('uk-collapsed'), true); });
			var saved = null;
			try { saved = localStorage.getItem(filterKey(panel)); } catch (e) {}
			var open = saved ? saved === 'open' : !(window.innerWidth < 768 && panel.getAttribute('data-uk-filters-open') !== '1');
			setFiltersOpen(panel, open, false);
			// Keep the count in step with the chips the page redraws.
			var chips = chipsFor(panel);
			if (chips && window.MutationObserver) { new MutationObserver(function () { updateFilterHead(panel); }).observe(chips, { childList: true, subtree: true }); }
		});
	}

	/* ------------------------------------------------------------ folding sections */
	/**
	 * A section that shows its title and a one-line summary, and opens to its detail on demand:
	 *   <section class="uk-fold" data-uk-fold="key" data-uk-fold-open="1">
	 *     <button type="button" class="uk-fold-head"><span class="uk-fold-title">Title</span><span class="uk-fold-sum"></span></button>
	 *     <div class="uk-fold-body">…</div>
	 *   </section>
	 * - data-uk-fold-open="1" opens it the first time; after that the browser remembers it per page (localStorage).
	 * - Charts inside refit when it opens. The section fires a bubbling 'uk-fold' event ({ detail: { open } }).
	 * - Printing shows every section.
	 */
	function foldKey(sec) { return 'uk-fold:' + location.pathname + ':' + sec.getAttribute('data-uk-fold'); }
	function foldHead(sec) { return sec.querySelector(':scope > .uk-fold-head'); }
	function foldBody(sec) { return sec.querySelector(':scope > .uk-fold-body'); }
	function reflowIn(node) {
		if (!window.Highcharts) { return; }
		setTimeout(function () {
			(window.Highcharts.charts || []).forEach(function (c) {
				if (c && c.renderTo && node.contains(c.renderTo) && c.renderTo.offsetParent) { try { c.reflow(); } catch (e) {} }
			});
		}, 30);
	}
	function setFold(sec, open, remember) {
		sec.classList.toggle('uk-open', open);
		var head = foldHead(sec), body = foldBody(sec);
		if (head) { head.setAttribute('aria-expanded', open ? 'true' : 'false'); }
		if (body) { body.hidden = !open; }
		if (remember && sec.getAttribute('data-uk-fold')) { try { localStorage.setItem(foldKey(sec), open ? 'open' : 'closed'); } catch (e) {} }
		if (open && body) { reflowIn(body); }
		var ev;
		try { ev = new CustomEvent('uk-fold', { bubbles: true, detail: { open: open } }); } catch (e) { ev = document.createEvent('CustomEvent'); ev.initCustomEvent('uk-fold', true, false, { open: open }); }
		sec.dispatchEvent(ev);
	}
	function enhanceFolds(root) {
		Array.prototype.forEach.call((root || document).querySelectorAll('.uk-fold'), function (sec) {
			if (sec.__ukFold) { return; }
			var head = foldHead(sec), body = foldBody(sec);
			if (!head || !body) { return; }
			sec.__ukFold = true;
			if (!body.id) { body.id = 'uk-fold-' + Math.random().toString(36).slice(2, 8); }
			head.setAttribute('aria-controls', body.id);
			if (!head.querySelector('.uk-fold-chev')) { head.insertAdjacentHTML('beforeend', '<i class="fa fa-chevron-down uk-fold-chev" aria-hidden="true"></i>'); }
			var saved = null;
			if (sec.getAttribute('data-uk-fold')) { try { saved = localStorage.getItem(foldKey(sec)); } catch (e) {} }
			setFold(sec, saved ? saved === 'open' : sec.getAttribute('data-uk-fold-open') === '1', false);
		});
	}
	/** Opens every folded section around node, so a drill-down that lands inside one can be seen. */
	function reveal(node) {
		enhanceFolds();
		for (var n = node && node.parentNode; n && n.nodeType === 1; n = n.parentNode) {
			if (n.classList.contains('uk-fold') && !n.classList.contains('uk-open')) { setFold(n, true, true); }
		}
	}
	document.addEventListener('click', function (e) {
		var head = e.target.closest ? e.target.closest('.uk-fold-head') : null;
		if (!head || !head.parentNode || !head.parentNode.classList.contains('uk-fold')) { return; }
		enhanceFolds();
		setFold(head.parentNode, !head.parentNode.classList.contains('uk-open'), true);
	});

	/* ------------------------------------------------------------ wiring */
	function hookHighcharts() {
		var H = window.Highcharts;
		if (!H || H.__ukHooked) { return; }
		H.__ukHooked = true;
		H.setOptions({
			chart: { style: { fontFamily: 'Inter, "Segoe UI", Roboto, Arial, sans-serif' } },
			tooltip: { backgroundColor: 'rgba(255,255,255,.97)', borderColor: '#c9d6e3', borderRadius: 6, shadow: true }
		});
		if (H.Chart && H.Chart.prototype.callbacks) {
			H.Chart.prototype.callbacks.push(function (chart) { upgradeTooltip(chart); setTimeout(function () { attachChart(chart); }, 0); });
		} else if (H.wrap && H.Chart) {
			H.wrap(H.Chart.prototype, 'init', function (proceed) {
				proceed.apply(this, Array.prototype.slice.call(arguments, 1));
				var chart = this;
				upgradeTooltip(chart);
				setTimeout(function () { attachChart(chart); }, 0);
			});
		}
		(H.charts || []).forEach(function (c) { if (c) { upgradeTooltip(c); attachChart(c); } });
	}

	document.addEventListener('click', function (e) { if (openMenu && !openMenu.menu.contains(e.target)) { closeMenu(); } });
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape') { return; }
		if (openMenu) { var b = openMenu.button; closeMenu(); b.focus(); return; }
		if (drawerState) { closeDrawer(); return; }
		if (expanded) { setExpanded(expanded.card, expanded.target, expanded.button, false, expanded.adapter); }
	});

	var scanTimer = null;
	function watch() {
		if (!window.MutationObserver) { return; }
		new MutationObserver(function () {
			clearTimeout(scanTimer);
			scanTimer = setTimeout(function () { scanTables(); hookHighcharts(); enhanceFilters(); enhanceFolds(); }, 120);
		}).observe(document.body, { childList: true, subtree: true });
	}

	window.UIKit = {
		/** fn() returns { title, filters: [[label, value]] } for exports. */
		context: function (fn) { contextFn = fn; },
		/** CSS selector of tables that get a download button. */
		tables: function (selector) { tableSelector = selector; scanTables(); },
		chips: chips,
		attachChart: attachChart,
		attachVisual: attachVisual,
		/** 3D donut with click-through: UIKit.donut3d(element, { data, format, onSlice }). */
		donut3d: donut3d,
		/** Records panel: UIKit.drawer({ title, subtitle, total, columns, rows, numeric }), or { title, content: element, onClose } to show part of the page. */
		drawer: drawer,
		closeDrawer: closeDrawer,
		sliceDrawer: sliceDrawer,
		/** Hover layout for charts a page draws itself: UIKit.tipTable(header, [[label, value, share, color]], { total, note }). */
		tipTable: tipTable,
		/** Folds a filter panel marked data-uk-filters: UIKit.filtersOpen(panel, true|false). */
		filtersOpen: function (panel, open) { enhanceFilters(); setFiltersOpen(panel, open, true); },
		/** Opens or folds a .uk-fold section from code: UIKit.fold(section, true|false). */
		fold: function (sec, open) { enhanceFolds(); setFold(sec, !!open, true); },
		/** Opens every folded section around an element (for drill-downs that land inside one). */
		reveal: reveal,
		ensure3d: ensure3d,
		refresh: function () { hookHighcharts(); scanTables(); enhanceFolds(); },
		stamp: stamp
	};

	hookHighcharts();
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { hookHighcharts(); scanTables(); enhanceFilters(); enhanceFolds(); watch(); });
	} else {
		enhanceFilters();
		enhanceFolds();
		watch();
	}
})(window, document);
