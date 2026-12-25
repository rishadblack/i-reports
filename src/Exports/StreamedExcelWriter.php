<?php

namespace Rishadblack\IReports\Exports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\HeaderFooter;
use OpenSpout\Writer\XLSX\Options\PageMargin;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Rishadblack\IReports\BaseReportController;

/**
 * Writes a large Excel export row by row to a file, so memory stays flat whatever the row count.
 *
 * Same rows, cell types and number formats as QueryReportExport, which keeps the whole sheet in
 * memory. The look is simpler: the title block has one style per line and no logo.
 */
class StreamedExcelWriter
{
    /** Longest text Excel accepts in one cell. */
    protected const MAX_CELL_LENGTH = 32767;

    public function write(BaseReportController $report, string $path): void
    {
        $export = new QueryReportExport($report, 'xlsx');
        $branding = $export->branding();
        $accent = strtoupper(ltrim((string) $branding['accent'], '#'));
        $columnCount = max(1, $export->columns()->count());
        $headingRow = ExcelSheetStyler::TITLE_ROWS + 1;

        $options = $this->options($report, $branding);

        for ($row = 1; $row < $headingRow; $row++) {
            if ($columnCount > 1) {
                $options->mergeCells(0, $row, $columnCount - 1, $row);
            }
        }

        $writer = new Writer($options);
        $writer->openToFile($path);

        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($export->title());
            $sheet->setSheetView(new SheetView(showGridLines: false, freezeRow: $headingRow + 1));
            $sheet->setPrintTitleRows("\${$headingRow}:\${$headingRow}");

            $titleStyles = $this->titleStyles($accent);
            $heading = $this->cellStyles($export, $this->style(true, 'FFFFFF', $accent, $accent), formats: false);
            $plain = $this->cellStyles($export, $this->style(false, '1F2937', null, 'E5E7EB'));
            $striped = $this->cellStyles($export, $this->style(false, '1F2937', 'F3F6F9', 'E5E7EB'));
            $total = $this->cellStyles($export, $this->style(true, '0F172A', 'E8EDF3', $accent));
            $number = 0;

            foreach ($export->generator() as $values) {
                $number++;

                if ($number < $headingRow) {
                    $writer->addRow(new Row([$this->cell($values[0] ?? null, $titleStyles[$number])]));

                    continue;
                }

                $styles = match (true) {
                    $number === $headingRow => $heading,
                    $export->hasTotalRow() => $total,
                    default => ($number - $headingRow) % 2 === 1 ? $plain : $striped,
                };
                $cells = [];

                foreach ($values as $index => $value) {
                    $cells[] = $this->cell($value, $styles[$index]);
                }

                $writer->addRow(new Row($cells));
            }

            foreach (range(1, $columnCount) as $column) {
                $sheet->setColumnWidth(min(60, max(12, ($export->widths()[$column] ?? 12) + 4)), $column);
            }

            $sheet->setAutoFilter(new AutoFilter(0, $headingRow, $columnCount - 1, max($headingRow, $number - ($export->hasTotalRow() ? 1 : 0))));
        } finally {
            // Also after a failure: closing is what removes the writer's temporary folder.
            $writer->close();
        }
    }

    /**
     * Typed like the normal Excel export: numeric text becomes a number, "0123" and formulas stay text.
     */
    protected function cell(mixed $value, Style $style): Cell
    {
        if ($value === null || $value === '') {
            return new EmptyCell(null, $style);
        }

        if (is_int($value) || is_float($value)) {
            return new NumericCell($value, $style);
        }

        if (is_bool($value)) {
            return new BooleanCell($value, $style);
        }

        $value = (string) $value;

        if ($value[0] !== '=' && is_numeric($value) && DefaultValueBinder::dataTypeForValue($value) === DataType::TYPE_NUMERIC) {
            return new NumericCell($value + 0, $style);
        }

        return new StringCell(mb_strlen($value) > self::MAX_CELL_LENGTH ? mb_substr($value, 0, self::MAX_CELL_LENGTH) : $value, $style);
    }

    /**
     * One style per column, with its number format and alignment.
     *
     * @return array<int, Style>
     */
    protected function cellStyles(QueryReportExport $export, Style $base, bool $formats = true): array
    {
        $styles = [];

        foreach (range(1, max(1, $export->columns()->count())) as $position) {
            $style = $base;

            if ($formats && isset($export->numberFormats()[$position])) {
                $style = $style->withFormat($export->numberFormats()[$position]);
            }

            if (isset($export->alignments()[$position])) {
                $style = $style->withCellAlignment(CellAlignment::tryFrom($export->alignments()[$position]));
            }

            $styles[] = $style;
        }

        return $styles;
    }

    protected function style(bool $bold, string $color, ?string $background, string $border): Style
    {
        return new Style(
            fontBold: $bold,
            fontSize: 10,
            fontColor: $color,
            fontName: 'Calibri',
            border: new Border(new BorderPart(BorderName::BOTTOM, $border, BorderWidth::THIN)),
            backgroundColor: $background,
        );
    }

    /**
     * @return array<int, Style> Style per title row (1-based): organisation, title, meta line, filters
     */
    protected function titleStyles(string $accent): array
    {
        $style = fn (int $size, string $color, bool $bold = false): Style => new Style(fontBold: $bold, fontSize: $size, fontColor: $color, fontName: 'Calibri');

        return [
            1 => $style(16, $accent, true),
            2 => $style(13, '0F172A', true),
            3 => $style(9, '334155'),
            4 => $style(9, '334155'),
        ];
    }

    /**
     * @param  array<string, mixed>  $branding
     */
    protected function options(BaseReportController $report, array $branding): Options
    {
        $name = (string) $branding['name'];
        $title = (string) $branding['title'];
        $escape = fn (string $text): string => str_replace('&', '&&', $text);

        // "&" starts a layout code and is doubled in text. OpenSpout puts the footer into the XML as it is.
        $footer = '&L&8&B'.$escape($name).'&B · '.$escape($title).'&C&8'.$escape((string) $branding['footer_text']).'&R&8Page &P of &N';

        return new Options(
            FALLBACK_STYLE: new Style(fontSize: 10, fontName: 'Calibri'),
            tempFolder: sys_get_temp_dir(),
            pageMargin: new PageMargin(0.6, 0.4, 0.6, 0.4, 0.3, 0.3),
            pageSetup: new PageSetup(
                $report->getOrientation() === 'landscape' ? PageOrientation::LANDSCAPE : PageOrientation::PORTRAIT,
                PaperSize::A4,
                fitToHeight: 0,
                fitToWidth: 1,
            ),
            headerFooter: new HeaderFooter(oddFooter: htmlspecialchars($footer, ENT_XML1)),
            properties: new Properties($title, $title, 'i-reports', $name, $name),
        );
    }
}
