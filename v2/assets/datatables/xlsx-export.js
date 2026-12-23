/*
 * Excel (.xlsx) downloads built in the browser. They replace the CSV downloads.
 *
 *   XlsxExport.download(fileName, sheetName, rows, boldRowIndexes)
 *     rows: array of arrays. Numbers stay numbers; everything else is text,
 *           so a cell such as "=1+1" is never evaluated as a formula.
 *     boldRowIndexes: optional array of row indexes (0-based) to show in bold.
 *
 * Needs jszip.min.js from this same folder. It is loaded on first use when the
 * page has not loaded JSZip already.
 */
(function (window, document) {
	'use strict';
	if (window.XlsxExport) { return; }

	var here = (function () {
		var s = document.currentScript;
		if (!s) {
			var all = document.getElementsByTagName('script');
			for (var i = all.length - 1; i >= 0; i--) {
				if ((all[i].src || '').indexOf('xlsx-export.js') !== -1) { s = all[i]; break; }
			}
		}
		return s && s.src ? s.src.replace(/[^\/]*$/, '') : '';
	})();

	var jszipPromise = null;
	function loadJSZip() {
		if (window.JSZip) { return Promise.resolve(window.JSZip); }
		if (jszipPromise) { return jszipPromise; }
		jszipPromise = new Promise(function (resolve, reject) {
			var s = document.createElement('script');
			s.src = here + 'jszip.min.js';
			s.onload = function () { window.JSZip ? resolve(window.JSZip) : reject(new Error('JSZip did not load')); };
			s.onerror = function () { reject(new Error('JSZip could not be loaded')); };
			document.head.appendChild(s);
		});
		return jszipPromise;
	}

	function esc(s) {
		return String(s)
			.replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '')
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&apos;');
	}
	function colName(i) {
		var s = '';
		for (i = i + 1; i > 0; i = Math.floor((i - 1) / 26)) {
			s = String.fromCharCode(65 + ((i - 1) % 26)) + s;
		}
		return s;
	}
	function cellXml(v, ref, bold) {
		var style = bold ? ' s="1"' : '';
		if (v === null || v === undefined || v === '') { return ''; }
		if (typeof v === 'number' && isFinite(v)) { return '<c r="' + ref + '"' + style + '><v>' + v + '</v></c>'; }
		if (typeof v === 'boolean') { return '<c r="' + ref + '" t="b"' + style + '><v>' + (v ? 1 : 0) + '</v></c>'; }
		return '<c r="' + ref + '" t="inlineStr"' + style + '><is><t xml:space="preserve">' + esc(v) + '</t></is></c>';
	}
	function sheetName(name) {
		var n = String(name || 'Export').replace(/[\[\]\*\?\/\\:]/g, ' ').replace(/^\s+|\s+$/g, '').slice(0, 31);
		return n || 'Export';
	}

	function buildWorkbook(sheet, rows, boldRows) {
		var bold = {};
		(boldRows || []).forEach(function (i) { bold[i] = true; });
		var width = 0, body = '';
		rows.forEach(function (r, ri) {
			var cells = '';
			r = r || [];
			width = Math.max(width, r.length);
			for (var c = 0; c < r.length; c++) {
				cells += cellXml(r[c], colName(c) + (ri + 1), !!bold[ri]);
			}
			body += '<row r="' + (ri + 1) + '">' + cells + '</row>';
		});
		var lastRef = colName(Math.max(width, 1) - 1) + Math.max(rows.length, 1);
		var sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
			'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' +
			'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
			'<dimension ref="A1:' + lastRef + '"/>' +
			'<sheetViews><sheetView workbookViewId="0"/></sheetViews>' +
			'<sheetFormatPr defaultRowHeight="15"/>' +
			'<cols>' + Array.from({ length: Math.max(width, 1) }, function (_, i) {
				return '<col min="' + (i + 1) + '" max="' + (i + 1) + '" width="18" customWidth="1"/>';
			}).join('') + '</cols>' +
			'<sheetData>' + body + '</sheetData></worksheet>';
		return {
			'[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
				'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
				'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
				'<Default Extension="xml" ContentType="application/xml"/>' +
				'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
				'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' +
				'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' +
				'</Types>',
			'_rels/.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
				'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
				'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' +
				'</Relationships>',
			'xl/workbook.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
				'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' +
				'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
				'<sheets><sheet name="' + esc(sheetName(sheet)) + '" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
				'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
				'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' +
				'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' +
				'</Relationships>',
			'xl/styles.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
				'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
				'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>' +
				'<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>' +
				'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>' +
				'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' +
				'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' +
				'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' +
				'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>' +
				'</styleSheet>',
			'xl/worksheets/sheet1.xml': sheetXml
		};
	}

	var MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

	/* Returns a Promise that resolves once the file has been offered for download. */
	function download(fileName, sheet, rows, boldRows) {
		var name = String(fileName || 'export').replace(/\.(csv|xlsx)$/i, '').replace(/[^A-Za-z0-9._-]+/g, '-').replace(/^[-.]+|[-.]+$/g, '') || 'export';
		return loadJSZip().then(function (JSZip) {
			var files = buildWorkbook(sheet, rows || [], boldRows || []);
			var zip = new JSZip();
			Object.keys(files).forEach(function (path) { zip.file(path, files[path]); });
			// JSZip 3 has generateAsync; the JSZip 2 bundled with the app generates synchronously.
			return zip.generateAsync ? zip.generateAsync({ type: 'blob', mimeType: MIME }) : zip.generate({ type: 'blob', mimeType: MIME });
		}).then(function (blob) {
			var a = document.createElement('a');
			a.href = URL.createObjectURL(blob);
			a.download = name + '.xlsx';
			document.body.appendChild(a);
			a.click();
			setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 800);
		});
	}

	function colIndex(ref) {
		var letters = String(ref).replace(/[^A-Za-z]/g, '').toUpperCase(), n = 0;
		for (var i = 0; i < letters.length; i++) { n = n * 26 + (letters.charCodeAt(i) - 64); }
		return n - 1;
	}
	function textOf(node) {
		var out = '', ts = node.getElementsByTagName('t');
		for (var i = 0; i < ts.length; i++) { out += ts[i].textContent; }
		return out;
	}

	function readBuffer(file) {
		if (typeof Blob === 'undefined' || !(file instanceof Blob)) { return Promise.resolve(file); }
		return new Promise(function (resolve, reject) {
			var reader = new FileReader();
			reader.onload = function () { resolve(reader.result); };
			reader.onerror = function () { reject(new Error('the file could not be read')); };
			reader.readAsArrayBuffer(file);
		});
	}
	function textOfPart(f) {
		return f.async ? f.async('string') : Promise.resolve(f.asText());
	}

	/* Reads the first sheet of an .xlsx file. Resolves to an array of rows (arrays of values). */
	function readFile(file) {
		return loadJSZip().then(function (JSZip) {
			if (JSZip.loadAsync) { return JSZip.loadAsync(file); }
			return readBuffer(file).then(function (buf) { return new JSZip(buf); });
		}).then(function (zip) {
			var sheetFile = zip.file('xl/worksheets/sheet1.xml');
			if (!sheetFile) { throw new Error('the workbook has no first sheet'); }
			var ssFile = zip.file('xl/sharedStrings.xml');
			return Promise.all([textOfPart(sheetFile), ssFile ? textOfPart(ssFile) : Promise.resolve(null)]);
		}).then(function (parts) {
			var parser = new DOMParser();
			var shared = [];
			if (parts[1]) {
				var sst = parser.parseFromString(parts[1], 'application/xml');
				var sis = sst.getElementsByTagName('si');
				for (var s = 0; s < sis.length; s++) { shared.push(textOf(sis[s])); }
			}
			var doc = parser.parseFromString(parts[0], 'application/xml');
			var out = [];
			var rowNodes = doc.getElementsByTagName('row');
			for (var r = 0; r < rowNodes.length; r++) {
				var row = [], cells = rowNodes[r].getElementsByTagName('c');
				for (var c = 0; c < cells.length; c++) {
					var cell = cells[c], idx = colIndex(cell.getAttribute('r') || ''), type = cell.getAttribute('t'), value = '';
					var v = cell.getElementsByTagName('v')[0], is = cell.getElementsByTagName('is')[0];
					if (type === 's' && v) { value = shared[parseInt(v.textContent, 10)] || ''; }
					else if (type === 'inlineStr' && is) { value = textOf(is); }
					else if (type === 'b' && v) { value = v.textContent === '1'; }
					else if (v) { value = type === 'str' ? v.textContent : (isNaN(Number(v.textContent)) ? v.textContent : Number(v.textContent)); }
					row[idx < 0 ? row.length : idx] = value;
				}
				for (var k = 0; k < row.length; k++) { if (row[k] === undefined) { row[k] = ''; } }
				out.push(row);
			}
			return out;
		});
	}

	window.XlsxExport = { download: download, readFile: readFile, base: here };
})(window, document);
