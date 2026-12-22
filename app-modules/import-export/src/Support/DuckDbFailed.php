<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use RuntimeException;

/** DuckDB refused a file or a query; the message is technical and never shown to a user. */
final class DuckDbFailed extends RuntimeException {}
