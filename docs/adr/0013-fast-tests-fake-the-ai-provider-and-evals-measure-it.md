# Fast tests fake the AI provider, and evals measure it

The test suite of Oktopus never reaches the AI provider. Three layers stop a request: `phpunit.xml` sets `ANTHROPIC_API_KEY` to an empty string, `tests/TestCase.php` gives each agent a fake that refuses a prompt without a response (`preventStrayPrompts()`), and `Http::preventStrayRequests()` blocks the HTTP request that would get through the first two. An architecture test keeps the list of agents in `TestCase` complete. A fast test gives the answer of the model with the fake of the SDK and proves what the code does with it: the typed data, the stored row, the retry, the error of the provider. It cannot prove that the answer of the model is correct.

An eval measures the answer of the model. The eval framework is in the Ai module: the interface `AgentEval`, the dataset format, the commands `ai:eval`, `ai:eval:runs` and `ai:eval:show`, and the tables `eval_runs` and `eval_case_results`. Each eval and its dataset are in the module of the feature it measures (`Modules/Support/Evals/TriageEval`, `Modules/Support/resources/evals/triage.json`), and the module registers the eval in its service provider. The dataset is a JSON file in version control, with one case for each support request of the demo data and each edge case, and the values that a human expects. A field without an expected value is not scored. The results are rows in the database: one row for each run, with the version of the instructions, the version of the dataset, the model, the scores of each field, the tokens, the cost, and a note, and one row for each case, with the expected and the actual value of each scored field and the answer of the model.

An eval scores the answer of the model from the action that calls the agent (`WriteTriage`), and not the stored row of the action above it (`TriageSupportRequest`). The code rules of that action, such as the safety rule and the retry, are proven by fast tests. An answer that the app refuses is a failed case, and an error of the provider is a case that is not scored.

Each eval run has a cost limit. The command estimates the cost before the first request, from the number of cases, the mean tokens of the last completed run of the eval, and the prices of the model, and asks before it spends. During the run, the runner adds the cost of each case and stops before the next request when the sum reaches the limit (`evals.max_cost_per_run_usd`, or `--max-cost` for one run). A run that stops is stored with the status `stopped_at_limit`. The prices are in `Modules/Ai/config/prices.php`, with the date they were read. A model without a price cannot run an eval: an unknown price is an error, not a zero.

## Considered Options

- **Tests that call the AI provider with a real key.** Rejected: each run of the suite costs money and takes minutes, CI needs a secret, and the result changes from one run to the next. A test must give the same result each time.
- **One fake for the whole SDK instead of a fake for each agent.** Rejected: the SDK has no such fake. The list of agents in `TestCase` and its architecture test give the same protection.
- **An external eval tool.** Rejected: the SDK has no evals, Oktopus uses PHPUnit, and a run needs a score, a cost and a history, not a pass or a fail. The datasets and the results stay in the application, where Module 28 reads the cost and Module 26 adds the gate in CI.
- **Score the stored triage instead of the answer of the model.** Rejected: the code rule for safety reports would hide a model that misses them.
- **A price table from the SDK, or a request to the price list of the provider.** Rejected: the SDK has no prices, and the provider has no price endpoint. A table in the configuration with a date is explicit, and a release checks it.
- **A cost limit on the whole dataset instead of each run.** Rejected: a run with a bigger model, a longer dataset or a model that writes more reasoning tokens is where the cost surprises. The limit protects each run; Module 33 adds budgets in money for each feature.

## Consequences

- A test that forgets the fake fails with the first ten words of the prompt in its error, and not with an HTTP error.
- The fake gives zero tokens. A test of the cost or the tokens passes a response of the SDK with a `TextUsage`.
- The fake cannot produce a cut or a refused answer. The tests of those two cases build the response of the SDK by hand.
- Two runs compare only when the dataset version is the same. A change of one label changes the version.
- One run of each candidate is a weak comparison. A change of one case is not a result. Module 24 adds the repeats, the range, the hidden set, and a judge for free text.
- The estimate uses the mean tokens of the last completed run. A new model or a new dataset makes it wrong. The limit is the control; the estimate is the information.
- The limit stops the eval, not the feature in production. A stopped run does not decide a change.
- Prices change. Read the price list of the provider before each release, and change the date in the table with the price.
