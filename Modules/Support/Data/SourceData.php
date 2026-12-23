<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One source of an answer: a help article that the reader of the answer can open (AnswerSources, ADR 0035). The app
 * opens it at `support/articles/{slug}`.
 */
class SourceData
{
    use AsDTO;

    public string $slug;

    public string $title;
}
