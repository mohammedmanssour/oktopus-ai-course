# The output of a model is validated at one boundary, and a failed triage goes to a human

The answer of an agent with an output schema reaches the app at one place: the `fromAgentResponse()` method of its Data object (`TriageData` for the triage). That method refuses the answer when it stopped at the output limit or when the AI provider refused it, because the SDK then gives an empty array and no exception. Then it validates the array with the Laravel validator, before it changes any value into an enum. The rules come from the `schema()` of the agent through `Illuminate\JsonSchema\ValidationRules`, so a limit is written one time. The SDK removes the limits (`max`, `min`, `pattern`) from the schema that Anthropic gets, so the app is the only part that enforces them. A check that needs data the schema does not have is in the action, after the boundary: each amount of a triage must be a number in the text of the support request.

An answer that fails throws `TriageNotValidException`, with the reason, the names of the failed fields, and the usage. It has no value and no text of the writer. `TriageSupportRequest` sends the prompt one time more. After a second answer that is not valid, it stores a triage with the status `failed`, the reason, and the tokens of the two requests. The list of the admin puts a support request with a failed triage, or with no triage, above each priority, so a human reads it first.

## Considered Options

- **Trust the native structured output of the AI provider.** Rejected: it guarantees the keys and the enum values only. A cut answer, a refused answer, a summary above its limit, and an invented amount all pass it.
- **Write the validation rules by hand next to the schema.** Rejected: two copies of one contract disagree after the first change. The one rule that the generated rules get wrong is written by hand: JSON Schema `required` means "the key is present", and Laravel `required` also refuses an empty list of amounts.
- **Retry until the answer is valid.** Rejected: each retry is a full request. When the cause stays (a text that the provider always refuses, an output limit that is too low), a loop multiplies the cost and the wait. One retry gets most of the benefit, because the answer of a model changes from one call to the next.
- **Give a failed triage a default priority, such as `normal`.** Rejected: a default is an invented fact, and a safety report with a failed triage then waits behind the urgent ones.
- **Store nothing for a failed triage.** Rejected: the support request then looks like one that nobody tried, the cost of the two requests is lost, and the command `support:triage` pays for it again on each run.

## Consequences

- The worst cost of one triage is two times the cost of one request at the output limit.
- A failed triage has null in each field that the model writes. Each reader of a triage must handle the status `failed`.
- The command `support:triage` does not take a support request with a failed triage again. An admin asks for a new triage with the triage endpoint.
- The version of the instructions of an agent with a schema also covers the schema: the model reads the name, the description, and the limits of each field.
- An error of the AI provider (a timeout, an overload) is not a failed triage. It stores nothing, and the support request stays without a triage until the next run.
- Validation cannot find an answer that is valid and false, such as a wrong category. An eval measures that.
