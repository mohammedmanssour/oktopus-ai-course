# An agent with tools names its step limit, and answers on the last step

An agent with tools runs a loop: the model asks for a tool, Oktopus runs it, and the model continues, one request to the AI provider for each step. The model decides how many steps it takes. The SDK stops the loop at a step limit. Without `#[MaxSteps]`, that limit is 1.5 times the count of tools: 5 for the three tools of `SupportAgent`, 6 when a fourth tool comes. Nobody selects it, and it changes when somebody adds a tool.

Each agent with tools has `#[MaxSteps]`, and the comment of the class gives the reason for the number in three parts: the most steps that a good answer needs, as measured; the time of the steps against the 30 seconds of Octane; and the tokens of the steps against the daily budget of a user. `SupportAgent` has 5: its longest good answer that we measured took 4 steps, 5 steps take approximately 20 seconds, and the fifth step is the answer of a run that wanted more. The architecture test `tests/Unit/Architecture/AgentsWithToolsHaveAStepLimitTest.php` refuses an agent with tools and without `#[MaxSteps]`.

On the last step, the SDK does not run a tool call. It ends the run, and the text of the answer is the text of that step: empty when the model wrote only the tool call. The middleware `Modules\Ai\Middleware\AnswerOnTheLastStep` gives the model no tool on the last step (the tool choice "none") and one paragraph of instructions: answer with the facts that you have, and say what you could not check. So a run at the limit ends with an answer. `AgentResponseMetaData` marks that answer with `reached_step_limit` true and `is_complete` false, the app of the rider shows it as partial, and `AskQuestion` writes a warning to the log.

A tool call with a name that no tool has is repaired, with `#[RepairToolCalls]`: the model gets the names of the tools as the tool result, and the run continues. With an explicit `#[MaxSteps]`, the repair adds no step: the corrected call uses a step of the limit.

## Considered Options

- **The default of the SDK.** Rejected: nobody selected it, nothing records why, and a new tool changes it without a review.
- **A rule in the instructions for the limit.** Rejected: the SDK ends the run on the last step, and the model never reads the tool result that says "the agent reached its maximum number of steps". A rule that the model reads before the limit cannot know which step is the last one.
- **A higher limit.** Rejected: each step sends the whole context again, so the tokens and the time of a run grow faster than the count of steps. A question that needs more steps needs a smaller tool result (Module 7), not more steps.
- **`Stop` middleware at the limit.** Rejected: it ends the run before the step, so the user gets no answer at all.

## Consequences

- The step limit is a decision with a reason in the code, and a change of it is a change with a review.
- A run at the limit costs every step and gives a partial answer that says so. The warning in the log counts these runs. A feature where many runs reach the limit needs a better tool result, not a higher limit.
- The worst time of a run is the limit times the timeout of a step: 5 times 20 seconds, above the 30 seconds of Octane. `MaxSteps` does not solve this. Module 6 moves the long runs to a stream and to the queue.
- The paragraph of the last step is in the instructions of that step only. Module 8 caches the instructions: the cache of the last step is different from the cache of the other steps.
- The daily token budget is checked before a run, and one run with tools can use more tokens than the budget. Module 7 makes the tool results smaller, and Module 33 changes the budget to money.

## Note (ADR 0025)

The paragraph of the last step is no longer in the instructions. Module 8 measured the two forms with `claude-sonnet-5-5` and the prompt cache. With the paragraph at the end of the instructions, the last step read only the tool definitions from the cache, and the model wrote one output token and stopped, in 3 runs of 3: the empty answer that this decision was made to prevent. With the paragraph as a `StepInstruction` after the tool results, the step read the instructions from the cache, and the model wrote its answer in 3 runs of 3. `LimitContext` uses the same form. Module 5 measured an answer with the first form in two runs. After that, Module 7 changed the layout of the instructions, and Module 8 added the cache attributes. Module 8 then measured the first form without a cache marker: the answer was empty in 3 runs of 3 too. So the prompt cache is not the cause, and the first form fails with the present instructions. A change of the model must measure the last step again: a fast test cannot see an empty answer of a real model.
