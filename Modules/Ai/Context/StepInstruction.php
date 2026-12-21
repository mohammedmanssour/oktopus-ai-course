<?php

namespace Modules\Ai\Context;

use Laravel\Ai\Messages\UserMessage;

/**
 * An instruction for one step only, after the last message of the step: the paragraph of AnswerOnTheLastStep and of
 * LimitContext (ADR 0015, ADR 0025). The AI provider gets it as text of the user after the tool results, and
 * Anthropic joins it with the tool results into one message.
 *
 * It is not in the instructions, for two reasons that were measured with claude-sonnet-5-5:
 * - The cache: a paragraph at the end of the instructions changes the instructions of that step, so the step read
 *   only the tool definitions from the prompt cache (1,540 tokens) and wrote the rest again (3,691). After the tool
 *   results, it read 5,173 tokens and wrote 59.
 * - The answer: with the paragraph at the end of the instructions and the tool choice "none", the model wrote one
 *   output token and stopped, in 3 runs of 3. After the tool results, it wrote the answer in 3 runs of 3.
 *
 * It is its own class, so Turns does not count it as a turn of the user, and the context inspector counts it with the
 * messages of the user of the current turn.
 */
final class StepInstruction extends UserMessage {}
