<?php

namespace Modules\Support\Exceptions;

use RuntimeException;

/**
 * A help article file has a name, a front matter, or a body that the import cannot use. The import stops before
 * it writes a row.
 */
class HelpArticleFileNotValidException extends RuntimeException {}
