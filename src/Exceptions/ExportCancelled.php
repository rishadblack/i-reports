<?php

namespace Rishadblack\IReports\Exceptions;

use RuntimeException;

/**
 * The user removed the export while it was being generated.
 */
class ExportCancelled extends RuntimeException {}
