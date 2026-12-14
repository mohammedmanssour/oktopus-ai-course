<?php

namespace Modules\Ai\Exceptions;

use RuntimeException;

/**
 * The file of an eval dataset cannot be read as a dataset: it does not exist, it is not JSON, a case misses a
 * key, or two cases have one id. An eval does not run on a dataset that is not valid.
 */
class DatasetNotValidException extends RuntimeException {}
