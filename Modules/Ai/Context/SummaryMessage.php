<?php

namespace Modules\Ai\Context;

use Laravel\Ai\Messages\UserMessage;

/**
 * The message that replaces the summarized turns of a conversation: the block of the conversation summary. The AI
 * provider gets it as a message of the user. It is its own class, so the context inspector counts it as its own
 * part, and Turns does not count it as a turn.
 */
final class SummaryMessage extends UserMessage {}
