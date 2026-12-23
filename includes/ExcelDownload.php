<?php
/*
 * Excel (.xlsx) output for report downloads that used to be CSV files.
 *
 * The helpers only format rows the caller has already authorised and loaded.
 * Text is written as text cells, so a value such as "=SUM(A1)" stays text and
 * is never evaluated as a formula.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function ExcelDownload_Filename($filename)
{
	$filename = preg_replace('/\.csv$/i', '', trim((string) $filename));
	$filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename);
	$filename = trim($filename, '-.');
	if ($filename === '') {
		$filename = 'export';
	}
	return $filename . '.xlsx';
}

function ExcelDownload_SheetTitle($title)
{
	$title = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $title);
	$title = trim(substr(trim($title), 0, 31));
	return $title === '' ? 'Export' : $title;
}

function ExcelDownload_Workbook(array $headers, array $rows, $sheetTitle = 'Export')
{
	$spreadsheet = new Spreadsheet();
	$sheet = $spreadsheet->getActiveSheet();
	$sheet->setTitle(ExcelDownload_SheetTitle($sheetTitle));

	$rowNumber = 1;
	if (count($headers) > 0) {
		$col = 1;
		foreach ($headers as $header) {
			$cell = Coordinate::stringFromColumnIndex($col) . $rowNumber;
			$sheet->setCellValueExplicit($cell, (string) $header, DataType::TYPE_STRING);
			$col++;
		}
		$last = Coordinate::stringFromColumnIndex(max(1, count($headers)));
		$sheet->getStyle('A1:' . $last . '1')->getFont()->setBold(true);
		$sheet->getStyle('A1:' . $last . '1')->getFill()
			->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DCE6F1');
		$sheet->freezePane('A2');
		$rowNumber++;
	}

	foreach ($rows as $row) {
		$col = 1;
		foreach ($row as $value) {
			$cell = Coordinate::stringFromColumnIndex($col) . $rowNumber;
			if (is_bool($value)) {
				$value = $value ? 1 : 0;
			}
			if (is_int($value) || is_float($value)) {
				$sheet->setCellValue($cell, $value);
			} elseif ($value !== null && $value !== '') {
				$sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
			}
			$col++;
		}
		$rowNumber++;
	}

	$columnCount = max(count($headers), $rows ? max(array_map('count', $rows)) : 0);
	if ($rowNumber <= 5001) {
		for ($i = 1; $i <= $columnCount; $i++) {
			$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
		}
	}

	return $spreadsheet;
}

/* Streams the workbook to the browser as an attachment and stops the script. */
function ExcelDownload_Send($filename, array $headers, array $rows, $sheetTitle = 'Export')
{
	$spreadsheet = ExcelDownload_Workbook($headers, $rows, $sheetTitle);
	$name = ExcelDownload_Filename($filename);
	while (ob_get_level() > 0) {
		ob_end_clean();
	}
	header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
	header('Content-Disposition: attachment; filename="' . $name . '"');
	header('Cache-Control: max-age=0');
	$writer = new Xlsx($spreadsheet);
	$writer->save('php://output');
	$spreadsheet->disconnectWorksheets();
	exit;
}

/*
 * Reads a CSV file the report already wrote and saves the same rows as an
 * Excel workbook. The CSV is removed afterwards unless $keepCsv is set (for
 * the mail and FTP jobs that still read the CSV). Returns the .xlsx path.
 */
function ExcelDownload_ConvertCsvFile($csvPath, $xlsxPath = null, $keepCsv = false)
{
	if ($xlsxPath === null) {
		$xlsxPath = preg_replace('/\.csv$/i', '', $csvPath) . '.xlsx';
	}
	$reader = new \PhpOffice\PhpSpreadsheet\Reader\Csv();
	$reader->setInputEncoding('UTF-8');
	$reader->setDelimiter(',');
	$reader->setEnclosure('"');
	$spreadsheet = $reader->load($csvPath);
	$writer = new Xlsx($spreadsheet);
	$writer->save($xlsxPath);
	$spreadsheet->disconnectWorksheets();
	if (!$keepCsv && is_file($csvPath)) {
		unlink($csvPath);
	}
	return $xlsxPath;
}
