<?php

namespace Modules\Support\Enums;

/**
 * How the assistant gets the help articles of a message (ADR 0046). The mode selects three things together: the block of
 * the prompt (RetrieveHelpArticles), the search tool (ToolSet), and the lines about the search in the instructions
 * (SupportInstructions). When one of them does not follow the mode, the instructions tell the model a false thing.
 */
enum RetrievalMode: string
{
    /** Code searches before the prompt, for each message. The model cannot search. */
    case Block = 'block';

    /** The model searches with the search tool when it decides to. Code does not search before the prompt. */
    case Tool = 'tool';

    /** Code searches before the prompt, and the model can search again with its own query. */
    case BlockAndTool = 'block_and_tool';

    /**
     * The mode of the configuration. A value that is not a mode is an error of the deployment, so it throws.
     */
    public static function configured(): self
    {
        return self::from((string) config('support.articles.mode'));
    }

    /**
     * True when code searches before the prompt, and the prompt has the result as a block.
     */
    public function hasBlock(): bool
    {
        return $this !== self::Tool;
    }

    /**
     * True when the model has the search tool.
     */
    public function hasTool(): bool
    {
        return $this !== self::Block;
    }

    /**
     * The part of the instructions about the search tool, or null when the model does not have the tool. The two parts are
     * different: after a block, a search is the exception. With no block, it is the only way to a rule.
     */
    public function instructionsPart(): ?string
    {
        return match ($this) {
            self::Block => null,
            self::Tool => 'tools-articles-tool',
            self::BlockAndTool => 'tools-articles-block-and-tool',
        };
    }
}
