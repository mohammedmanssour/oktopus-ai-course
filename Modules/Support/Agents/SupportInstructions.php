<?php

namespace Modules\Support\Agents;

use LogicException;
use Modules\Support\Enums\RetrievalMode;
use Modules\Support\Enums\SearchQuestionMode;
use Modules\Support\Enums\SupportTask;
use Modules\Users\Enums\Channel;

/**
 * The instructions of SupportAgent for one channel and one task, joined from the part files of
 * `resources/prompts/support-agent/` (ADR 0021). A run reads only the parts that it can use: a rider who asks one
 * question does not read the tools of a driver, the rules of the draft markers, or the examples of a draft.
 *
 * The parts follow one layout, from the text that never changes to the text of the task:
 *
 * | Part                         | User app, answer | Driver app, answer | User app, draft | Driver app, draft |
 * |------------------------------|------------------|--------------------|-----------------|-------------------|
 * | role                         | yes              | yes                | yes             | yes               |
 * | rules                        | yes              | yes                | yes             | yes               |
 * | rules-search-question (with a mode that is not `own`) | yes | yes         | -               | -                 |
 * | knowledge (`<oktopus_terms>`) | yes              | yes                | yes             | yes               |
 * | tools                        | yes              | yes                | yes             | yes               |
 * | tools-articles-block-and-tool, or tools-articles-tool (by the mode) | yes | yes | yes | yes               |
 * | tools of the channel         | tools-user-app   | tools-driver-app   | tools-user-app  | tools-driver-app  |
 * | tools of a draft             | -                | -                  | user app        | driver app        |
 * | rules of the task            | rules-answer     | rules-answer       | rules-draft     | rules-draft       |
 * | examples of the task         | examples-answer  | examples-answer    | examples-draft  | examples-draft    |
 * | format of the task           | format-answer    | format-answer      | format-draft    | format-draft      |
 *
 * - The role and the hard rules come first. The knowledge is a block of data between delimiters. The format comes
 *   last: it is the last text that the model reads in the instructions, before the messages.
 * - The parts that each combination uses come first, so the start of the text is the same for each combination. The
 *   facts of one request, such as the date, are in the prompt (RequestContext), never here: the cache of Module 8
 *   keeps a start of the instructions that does not change.
 * - A rule is in one file. A change of a rule is one diff with one review, and it changes the version of each
 *   combination that uses the file.
 *
 * The lines of the search tool of the help articles (FindHelpArticles, ADR 0042) follow the retrieval mode
 * (RetrievalMode, ADR 0046). `tools-articles-block-and-tool` says that code already searched. `tools-articles-tool` says
 * that code did not search, and that the model must search before it states a rule. With the mode `block`, no part names
 * the tool: instructions that name a tool that the model does not have make the model call it.
 *
 * The part `rules-search-question` says that code searched with the subject of the conversation (ADR 0045). It is in the
 * instructions of a direct answer when `support.conversations.search_question.mode` is `joined` or `written` and the
 * retrieval mode has a block. With `own`, code searches with the words of the message, as rule 11 says. A draft answers one support request, with no turn before.
 *
 * The tool parts follow the tool sets of ToolSet (ADR 0020). A new tool in a set needs its line in the tool part of
 * that set: SupportInstructionsTest holds it.
 */
final class SupportInstructions
{
    /** The folder of the parts, from the root of the Support module. */
    public const string Directory = 'resources/prompts/support-agent';

    /**
     * @param  list<string>  $parts  the names of the part files, in the sequence of the layout
     */
    private function __construct(
        public readonly Channel $channel,
        public readonly SupportTask $task,
        public readonly array $parts,
        public readonly string $text,
    ) {}

    /**
     * The instructions of the channel and the task.
     *
     * @throws LogicException for the admin panel: it has no chat, and a draft runs in the channel of its writer
     */
    public static function for(Channel $channel, SupportTask $task): self
    {
        $parts = self::parts($channel, $task);

        $text = implode("\n\n", array_map(
            fn (string $part): string => trim((string) file_get_contents(self::path($part))),
            $parts,
        ));

        return new self($channel, $task, $parts, $text);
    }

    /**
     * The names of the part files of the channel and the task, in the sequence of the layout.
     *
     * @return list<string>
     *
     * @throws LogicException for the admin panel
     */
    public static function parts(Channel $channel, SupportTask $task): array
    {
        if ($channel === Channel::AdminPanel) {
            throw new LogicException('SupportAgent has no instructions for the admin panel: it has no chat, and a draft runs in the channel of its writer.');
        }

        $mode = RetrievalMode::configured();
        $articles = $mode->instructionsPart();

        return [
            'role',
            'rules',
            ...($task === SupportTask::Answer && $mode->hasBlock() && SearchQuestionMode::configured() !== SearchQuestionMode::Own ? ['rules-search-question'] : []),
            'knowledge',
            'tools',
            ...($articles === null ? [] : [$articles]),
            "tools-{$channel->value}",
            ...($task === SupportTask::Draft ? ["tools-draft-{$channel->value}"] : []),
            "rules-{$task->value}",
            "examples-{$task->value}",
            "format-{$task->value}",
        ];
    }

    /**
     * The path of a part file.
     */
    public static function path(string $part): string
    {
        return module_path('Support', self::Directory."/{$part}.md");
    }

    /**
     * The first eight characters of the hash of the joined text. It changes when one character of one part of this
     * combination changes, and each combination has its own version.
     */
    public function version(): string
    {
        return substr(hash('sha256', $this->text), 0, 8);
    }
}
