<?php

namespace Rishadblack\IReports\Support;

use Closure;
use Rishadblack\IReports\Traits\StyleMergerTrait;
use Rishadblack\IReports\Views\Column;

/**
 * One CSS class per column instead of a style attribute on every cell.
 *
 * Used by the pages the package renders for a browser (viewer and print), whose layout prints
 * css() once. PDF and Excel read inline styles, and so do columns whose style depends on the row.
 */
class ColumnStyles
{
    use StyleMergerTrait;

    public function __construct(protected ReportContext $context) {}

    /**
     * Whether a layout view prints css(). A copy published before 3.0 does not, so its cells must
     * keep their inline styles.
     */
    public static function printedBy(string $view): bool
    {
        return str_contains((string) file_get_contents(view($view)->getPath()), '$columnCss');
    }

    public function css(): string
    {
        $td = $this->context->defaultStyle('td');
        $zebra = $this->context->defaultStyle('zebra');
        $css = '';

        foreach ($this->context->getColumns() as $column) {
            $class = $this->context->columnClass($column);

            if ($class === null || $column->getStyle() instanceof Closure) {
                continue;
            }

            // The class is repeated to outrank ".i-reports-table tbody tr:nth-child(even) td", as a style attribute did.
            $selector = "td.{$class}.{$class}.{$class}";
            $css .= $selector.' { '.$this->mergeStyles($td, $column->applyStyle())." }\n";

            if ($zebra !== '') {
                $css .= "tr.ir-z > {$selector} { ".$this->mergeStyles($this->mergeStyles($td, $zebra), $column->applyStyle())." }\n";
            }
        }

        // Styles come from the report class, but may never end the <style> element.
        return str_replace('<', '', $css);
    }
}
