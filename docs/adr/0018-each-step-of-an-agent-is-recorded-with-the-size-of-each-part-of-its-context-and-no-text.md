# Each step of an agent is recorded with the size of each part of its context, and with no text

Omar's question about all of his trips used 66,759 input tokens in four steps, more than the daily token budget of a user. Oktopus had two numbers for it: the sum of the run in the log line, and the sum of the day in the budget. Nothing said which part of the requests used the tokens. A rough calculation explained the instructions only: about 10,000 tokens of 66,759. A run that the rider stopped had no log line at all. A team that does not know which part is large changes the wrong part.

Each agent of Oktopus has the context inspector, `InspectContext`, as the last item of `middleware()`. It records one row in `context_steps` for each step:

- **What the step cost.** The input and the output tokens, the cache tokens, the time, the finish reason, and the class of the exception of a step that failed.
- **What the model had.** The names of the tools that the model had, and the names of the tools that it called.
- **What the context held.** The characters of each part: the instructions, the tool definitions, the output schema, the user messages, the assistant messages (with the reasoning that the gateway sends again), and the tool results of each tool.

The rows of one run have the invocation id of the response. `AgentResponseMetaData` has the same id, so the log line of an answer, a draft answer, and a case of an eval name their run. `ai:context:runs` lists the newest runs with the largest part of each. `ai:context:show` prints one run step by step, with the estimated tokens of each part.

**Last, after each other middleware.** The inspector records the step that the AI provider gets. `AnswerOnTheLastStep` changes the instructions and the tools of the last step, so an inspector before it records a step that never happened. An architecture test holds the rule for each agent.

**A step, also a stopped one.** The row of a step is stored when its response is complete, in a direct run and in a stream. A stream that the client stops keeps the row of each step that ended. A step that throws stores a row with the class of the exception, and the exception continues. In a stream the exception comes while the loop reads the events, so the inspector watches the events that it gives to the loop.

**Sizes and names, never text.** The row has no question, no answer, and no tool result. So the table has no personal data, and each developer can read it.

**The shares are estimates.** The AI provider counts one number of input tokens for each step. A report gives each part its share of that number, in proportion to its characters, so the parts of a step add up to the real number. A real count of Omar's run with the token counting endpoint of the AI provider put the tool results at about 71 percent of the run, and the estimate at 66 percent: English text has fewer tokens for each character than JSON. The sequence of the parts was the same.

**It never fails a run.** An error of the store is reported, and the answer continues. The rows stay for `inspector.keep_days` (14 days), and the scheduler prunes them each day.

## Considered Options

- **The log line of the run only.** Rejected: it is the failure. One sum for each run names no part, and a stopped run has no line.
- **A listener on `StepCompleted`.** Rejected: the event has the response and the time, but not the instructions, the tool definitions, and the messages that the step sent. The budget stays on the event (Module 6), because it needs only the tokens.
- **A record of the whole request.** Rejected for now: the instructions, the messages, and the tool results hold the text of riders. A table of that text needs rules for who reads it and how long it stays. Module 27 adds traces with content, and Module 29 decides what personal data they keep.
- **An external platform for traces.** Rejected for now: it sends the context of each step to a third party, and it adds a service before Oktopus knows which numbers it needs. The rows of the inspector can feed such a platform later.
- **The real count of each part from the AI provider.** Rejected: the token counting endpoint is one more request for each part of each step, and the SDK has no call for it. A real count is a check by hand, when a decision depends on the exact number.
- **A sample of the steps.** Rejected: one insert for each step costs little, and a sample misses the rare run that is the expensive one.

## Consequences

- Each agent has the inspector as its last middleware. A new agent without it fails an architecture test.
- `context_steps` grows by one row for each step. The prune period is the window of comparison: a change and the week before it.
- The shares are estimates for finding the largest part. They do not bill a user, and the totals of each step are the real numbers.
- A run that the client stopped has rows. The budget (Module 6) and the inspector agree on the steps that ended.
- `ai:eval:compare` compares two eval runs case by case, with the tokens and the steps, and it fails when a case that passed now fails. A change that makes the context smaller must keep the score.
- The inspector stores the sizes of the context and not its content. Module 27 adds the content and the links to the user, the job, and the request.
