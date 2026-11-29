<?php
declare(strict_types=1);

namespace App\Test\TestCase\View;

use App\View\CsvView;
use App\View\OdsView;
use App\View\XlsxView;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\Attributes\DataProvider;

class SpreadsheetSecurityTest extends TestCase
{
    public static function workbookViews(): array
    {
        return [[XlsxView::class], [OdsView::class]];
    }

    #[DataProvider('workbookViews')]
    public function testUntrustedWorkbookTextNeverBecomesFormula(string $viewClass): void
    {
        $values = [
            '=1+1',
            '=HYPERLINK("https://example.invalid/", "Review")',
            '+SUM(1,1)', '-1+2', '@SUM(1,2)', '   =1+1',
            '001234', 'Ordinary text',
        ];
        $view = new $viewClass();
        $view->setConfig('serialize', 'rows');
        $view->set('rows', array_merge(array_map(fn($value) => [$value], $values), [[42], [-7.5], [true]]));
        $filename = tempnam(sys_get_temp_dir(), 'caps-security-');
        $this->assertNotFalse($filename);

        try {
            file_put_contents($filename, $view->render());
            $spreadsheet = IOFactory::load($filename);
            $sheet = $spreadsheet->getActiveSheet();
            foreach ($values as $i => $value) {
                $cell = $sheet->getCell('A' . ($i + 1));
                $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                $this->assertSame($value, $cell->getValue());
            }
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A9')->getDataType());
            $this->assertEquals(42, $sheet->getCell('A9')->getValue());
            $this->assertEquals(-7.5, $sheet->getCell('A10')->getValue());
            $this->assertSame(DataType::TYPE_BOOL, $sheet->getCell('A11')->getDataType());
            $this->assertTrue($sheet->getCell('A11')->getValue());
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($filename);
        }
    }

    public function testCsvNeutralizesFormulaPrefixesIncludingLeadingWhitespace(): void
    {
        $values = [
            '=1+1', '+SUM(1,1)', '-1+2', '@SUM(1,2)',
            '   =1+1', "\t=1+1", "\r=1+1", "\n=1+1", "\ttext", "\rtext", "\ntext",
        ];
        $view = new CsvView();
        $view->setConfig('serialize', 'rows');
        $view->set('rows', array_merge(array_map(fn($value) => [$value], $values), [['001234'], ['Ordinary text'], [-42]]));
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $view->render());
        rewind($stream);

        try {
            foreach ($values as $value) {
                $row = fgetcsv($stream, null, ',', '"', '');
                // PhpSpreadsheet normalizes carriage returns to line feeds in text cells.
                $expected = "'" . str_replace(["\r\n", "\r"], "\n", $value);
                $this->assertSame($expected, $row[0], 'CSV value: ' . json_encode($value));
            }
            $this->assertSame(['001234'], fgetcsv($stream, null, ',', '"', ''));
            $this->assertSame(['Ordinary text'], fgetcsv($stream, null, ',', '"', ''));
            $this->assertSame(['-42'], fgetcsv($stream, null, ',', '"', ''));
        } finally {
            fclose($stream);
        }
    }

    public function testXlsxDatesRetainTheirNumericValueAndDateFormatting(): void
    {
        $view = new XlsxView();
        $view->setConfig('serialize', 'rows');
        $view->set('rows', [[new DateTime('2026-11-29 12:34:56', 'UTC')]]);
        $filename = tempnam(sys_get_temp_dir(), 'caps-date-');
        $this->assertNotFalse($filename);

        try {
            file_put_contents($filename, $view->render());
            $spreadsheet = IOFactory::load($filename);
            $cell = $spreadsheet->getActiveSheet()->getCell('A1');
            $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
            $this->assertTrue(Date::isDateTime($cell));
            $this->assertSame('2026-11-29 12:34:56', Date::excelToDateTimeObject($cell->getValue())->format('Y-m-d H:i:s'));
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($filename);
        }
    }
}
