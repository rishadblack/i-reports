<?php

namespace Rishadblack\IReports\Exceptions;

use RuntimeException;

/**
 * The report has more rows than the format allows (i-reports.pdf_max_rows).
 */
class ExportTooLarge extends RuntimeException {}
