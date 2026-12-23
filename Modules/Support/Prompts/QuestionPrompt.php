<?php

namespace Modules\Support\Prompts;

use Carbon\CarbonInterface;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\UserStateData;
use Modules\Support\Http\Requests\StoreQuestionRequest;
use Modules\Support\Tools\LookupDrivenTrip;
use Modules\Support\Tools\LookupTrip;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;

/**
 * The prompt that asks SupportAgent for a direct answer to the question of a user.
 *
 * No admin reads a direct answer first, so the task says it: the model then writes no marker for an admin.
 *
 * The facts of the request are a block of data, `<request_context>` (RequestContext, ADR 0021): the moment of the
 * question, the app, and the role of the user in it, and the user data block: the state of the user that the caller
 * read before the turn (ReadUserState, ADR 0029). The AI provider has no clock, so "last month" and "today" need
 * the moment, in the time zone of the user. A user who rides and drives is a rider in the user app and a driver in
 * the driver app, and the tool set of the run follows the same rule (ToolSet). The facts change with each request,
 * so they are here and not in the instructions.
 *
 * The help articles that code retrieved for the question are the next block of data, `<help_articles>`
 * (HelpArticlesBlock, ADR 0034). They change with each question, so they are here too. The block is before the text
 * of the user: the question is the last thing that the model reads. Without retrieved articles (null, or the
 * retrieval is off), the prompt has no block.
 *
 * When the user attached a trip, the prompt names its id, so the model knows which trip to read, with LookupTrip
 * or with LookupDrivenTrip. The action read the trip from the trips of the user in that app first: the id in the
 * prompt is always a trip of the user.
 *
 * The SDK stores the prompt as the agent got it: it is the record of what the model read (ADR 0028). questionOf()
 * reads the text of the user back from it, for the transcript and the conversation summary. Code wrote the tags, and
 * UserText removed each tag from the text of the user, so the read is exact. A change of this prompt must keep the
 * tags: QuestionPromptTest reads a stored prompt of each earlier form.
 */
class QuestionPrompt
{
    /**
     * @param  CarbonInterface  $askedAt  the moment of the question, in the time zone of the user
     * @param  UserStateData  $state  the state of the user before this turn, read in the app of the question
     * @param  Channel  $channel  the app of the question: the user app or the driver app
     * @param  ?RetrievedHelpArticlesData  $articles  the help articles that RetrieveHelpArticles found for the question
     */
    public static function for(string $question, CarbonInterface $askedAt, UserStateData $state, ?Trip $trip = null, Channel $channel = Channel::UserApp, ?RetrievedHelpArticlesData $articles = null): string
    {
        $helpArticles = $articles === null ? null : HelpArticlesBlock::for($articles);

        return implode("\n", [
            'Task: write a direct answer to the question below. The user reads your answer in the app. No admin reads it first.',
            '',
            RequestContext::question($askedAt, $channel, $state),
            '',
            ...($helpArticles === null ? [] : [$helpArticles, '']),
            $trip === null
                ? 'The user attached no trip.'
                : sprintf('The user asks about trip %d. Read it with the %s tool before you answer.', $trip->id, self::tripTool($channel)),
            '',
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]);
    }

    /**
     * The tool that reads one trip in the tool set of the channel (ToolSet).
     */
    public static function tripTool(Channel $channel): string
    {
        return class_basename($channel === Channel::DriverApp ? LookupDrivenTrip::class : LookupTrip::class);
    }

    /**
     * The text of the user in a prompt of this class: the text between the tags `<support_request>`. A message
     * without the tags is the text of the user.
     */
    public static function questionOf(string $prompt): string
    {
        return preg_match('/'.preg_quote(UserText::OpeningTag, '/').'\s*(.*?)\s*'.preg_quote(UserText::ClosingTag, '/').'/s', $prompt, $match) === 1
            ? $match[1]
            : trim($prompt);
    }
}
