<?php

namespace Modules\Support\Exceptions;

use RuntimeException;

/**
 * A conversation script is missing, is not JSON, or has a value that the runner cannot use.
 */
class ConversationScriptNotValidException extends RuntimeException {}
