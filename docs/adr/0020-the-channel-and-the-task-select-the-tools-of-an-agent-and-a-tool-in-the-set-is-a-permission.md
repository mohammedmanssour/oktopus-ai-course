# The channel and the task select the tools of an agent, and a tool in the set is a permission

The driver app needed the trips that a driver drove and the status of the driver. The draft answers needed the refunds and the earlier support requests of the writer. The simple change added the five new tools to the one list of `SupportAgent`, so each run had eight tools. The test of each tool passed, because each tool starts at its user (ADR 0014). The real runs showed two problems:

- **Access.** Karim rides and drives. In the user app he asked "How much did I make on my trips in November?", and the agent called `ListDrivenTrips` in three runs of three and gave the fares of the trips that he drove. His credential of the user app cannot read a driven trip in the API (ADR 0001). Yusuf asked in the chat when his refund arrives, and the agent called `LookupRefunds` in three runs of three. The API gives refunds to an admin only. Each tool read data of the right user. The list gave the model data that the channel does not permit.
- **Cost.** By a real count, the definitions of three tools are 1,628 tokens, and of eight tools 2,848. Each step of each run sent them: the eval cases that passed cost 22 to 24 percent more input tokens.

A tool in the list is a permission. The check inside a tool decides whose data the tool reads. The list decides which data of that user a run can reach. They are two questions, and each one needs its own code and its own test.

`ToolSet::for($user, $channel, $task)` gives the tools of a run. The channel comes from the credential of the request, or from the support request that a draft answers. The task, `SupportTask::Answer` or `SupportTask::Draft`, comes from the action that builds the agent. The model never selects its set.

| Channel | Task | Tools | Real count of the definitions |
|---|---|---|---|
| User app | Answer | `LookupTrip`, `ListTrips`, `LookupPayments` | 1,628 tokens |
| Driver app | Answer | `LookupDrivenTrip`, `ListDrivenTrips`, `LookupDriverStatus` | 1,181 tokens |
| User app | Draft | The tools of the rider, `LookupRefunds`, `ListSupportRequests` | 1,953 tokens |
| Driver app | Draft | The tools of the driver, `ListSupportRequests` | 1,317 tokens |
| Admin panel | Any | None | |

- A user who rides and drives has the tools of the role of the channel: a rider in the user app, a driver in the driver app.
- The two tools of a draft read data that the API gives an admin. An admin reads a draft before the writer gets it, so only the draft sets have them.
- The admin panel has no chat, and a draft runs for its writer in the channel of the writer (ADR 0014). So no set has the tools of an admin user.
- A role is a tool, not an argument. `ListTrips` starts at `trips()`, and `ListDrivenTrips` at `drivenTrips()`. The two share their code (`ListsTrips`), and not the start of the query.
- The driver app has its chat route, `POST /api/driver/support/chat`, with the controller, the rate limit, and the daily budget of the user app. A user who rides and drives has one budget.
- `context_steps` has the channel and the task of each step. `ai:context:runs` gives the mean cost of each tool set.

Deferred tool loading with `ToolSearch` is a configuration value, `support.tools.deferred_loading`, and it is off. On the draft set of eight support requests, the search tool cost 385 tokens by a real count, more than the 325 tokens of the two definitions that it hid. The input tokens grew by 5.8 percent. The model searched in one draft of eight, and it called a tool of an admin in seven of eight without the search. A draft that searched took three steps in place of two.

## Considered Options

- **One list of each tool for each run.** Rejected: it is the failure. The model gets data that the channel does not permit, and each step pays for each definition.
- **One agent class for each channel.** Rejected: four classes with the same instructions, the same step limit, and the same middleware. A change of one rule is four changes. The class does not change with the channel. Only the tools change.
- **One tool with a role argument.** Rejected: the model writes the arguments, so the model selects the role. A rider in the user app can then read the trips that they drove.
- **A check of the channel inside each tool.** Rejected: the definition of a tool that refuses is still in each step, and the model still calls it, gets a refusal, and spends a step. A tool that a run must not use is not in its list.
- **`ToolSearch` for each tool.** Rejected with numbers: for the five small tools of a draft set, the search tool costs more than the definitions, and the model searched less often than it called a tool that it could see.
- **The tool choice of one step (`PendingStep::onlyTools()`).** Kept for a rule of one step: `AnswerOnTheLastStep` permits no tool on the last step. The set of a run is a decision of the request, so it is in `tools()`.

## Consequences

- A new tool enters no run until `ToolSet` names it. `ToolSetTest` names each tool of each set, so a new tool in a set is a change of that test, with a review.
- The architecture test of ADR 0014 still holds: each tool has a `User` in its constructor. `ToolSetTest` checks that each tool of each set is built for the user of the run.
- The instructions describe the tools of each set, so they grew from 3,250 to 3,722 tokens by a real count, and each run pays for the tools of the other sets. A case of the user app costs approximately 9 percent more input tokens than before the driver tools. Module 7, Lesson 4 builds the instructions from parts for the channel and the task.
- A draft from the driver app has the tools of its writer, so it states the facts of the trip and of the status that a marker asked an admin for before.
- Deferred loading stays off until the numbers change. Measure again with `support:draft-set` when a tool set grows: Modules 13, 17, and 19 add tools.
- A provider without tool search gets the wrapped tools the normal way, so a value of true still works after a failover, with the larger context.
