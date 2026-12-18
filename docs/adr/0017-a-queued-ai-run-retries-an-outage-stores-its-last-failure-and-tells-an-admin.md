# A queued AI run retries an outage, stores its last failure, and tells an admin

A rider or a driver sends a support request with `POST support/requests`, and its triage is a queued run: nobody waits for it. In a request, a failure has a reader, because the client gets a 503. On the queue, a failure has none. The first version of the queued triage had one try and no `failed()` method. During an outage of the AI provider, the safety report of a driver got 201, the job failed after 0.26 seconds, and the support request stayed without a triage. The failure was one row in the failed jobs and one line in the log. No admin reads those, and nothing ran the job again when the AI provider answered.

A queued AI run that nobody waits for is a queued listener around an action (`TriageNewSupportRequest` around `TriageSupportRequest`), and it obeys three rules.

**It retries what time can correct, and only that.** An error of the AI provider (`AiProviderUnavailableException`, `AiProviderTimeoutException`) releases the job: 4 tries, with a delay of 30, 120, and 600 seconds. Each other error fails the job at once. An answer that is not valid is not an error of the job: the action makes its one retry and stores a failed triage (ADR 0012). The listener returns at once for a support request that has a triage, so a job that runs two times pays one time.

**Its last failure is a record.** After the last try, `failed()` stores a failed triage with the reason `provider_error`, or `error` for a defect and for a worker that stopped each try. The row has no model and zero tokens. The list of the admin puts a failed triage above each priority, so the support request is first, with a reason. The command `support:triage` takes a support request with one of these two reasons again: it is the backfill after a long outage.

**It tells a human, at the speed of the risk.** A support request without a usable triage can be a safety report. So the listener broadcasts `support_request.needs_a_human` after a failed triage, and `support_request.urgent` after a triage with the priority urgent, to the private channel `admins.support`. Each admin with a credential of the admin panel can listen (ADR 0001, ADR 0016). The payload has ids, the app of the writer, the status, the reason, the category, and the priority. It never has the text of the writer or the summary of the model: the admin panel reads those from the API. The events are broadcast in the worker (`ShouldBroadcastNow`), and a broadcast that fails is reported and does not fail the job.

The triage on demand of an admin (`POST admin/support/requests/{id}/triages`) stays a direct call: it is one or two requests, and the admin needs the result in the response.

## Considered Options

- **The log and the failed jobs only.** Rejected: it is the failure. A developer reads them the next day, and a safety report waits for the next admin who opens the list.
- **`queue()` of the SDK with `then()` and `catch()`.** Rejected for the triage: `queue()` runs one prompt and gives the response to a closure. The triage is more than one prompt: two attempts, the check of the amounts, the safety rule, and the stored row are in the action. A listener calls the action, and it has `tries`, `backoff()`, `timeout`, and `failed()` as each other queued listener of Oktopus. `queue()` and `broadcastOnQueue()` fit a run whose result is the response, as the draft answer (ADR 0016).
- **A retry without a limit.** Rejected: the support request has no record while the job waits, so an admin sees a support request that nobody tried. A defect that looks like an outage would run for all time.
- **A retry of each error.** Rejected: time does not correct a defect or an answer that is not valid. A second try of a run that got an answer pays for the same result.
- **A mail to the admins.** Rejected: a mail arrives in minutes, and nobody reads it during a shift in the admin panel. It also needs a list of receivers that somebody must maintain.
- **A notification in the database.** Rejected: the failed triage is that record already, and the list shows it first. A second table says the same thing.
- **The text of the support request in the event.** Rejected: a broadcast goes through Reverb to each browser that listens, and it has a size limit. The event names the support request, and the API gives the text to an admin.

## Consequences

- Each queued AI job of Oktopus has a `failed()` method that stores a record. A queued job without one is a failure that nobody sees.
- A safety report during an outage waits 750 seconds at most before an admin gets a broadcast: three delays, then the failed triage. A shorter limit is a product decision, and it is one line in `backoff()`.
- A provider failure costs no tokens. The retries cost a run only when the AI provider answers.
- `support_request_triages.model` can be null, and `TriageFailureReason` has two reasons that are about the run and not about an answer. Each reader of a triage must handle them.
- The channel `admins.support` is registered before `admins.{adminId}` in `routes/channels.php`, because the pattern of the second matches the name of the first. `ChannelsTest` checks the sequence.
- A broadcast is information. An admin who was not online reads the list, and Reverb that is down loses the event and not the record.
- The alert on the rate of failed AI jobs is not here. Module 28 adds it.
