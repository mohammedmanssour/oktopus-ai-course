# AI runs that nobody reads live run on the queue, and Oktopus broadcasts AI events only

A run of an agent waits for the AI provider for seconds. In an HTTP request, that wait holds one worker of Octane, and a worker serves one request at a time. A draft answer for an admin took 5.5 seconds in the request. With four workers, four draft answers at the same moment held each worker, and a rider who opened the list of trips waited 1.6 to 3.7 seconds for a response that takes 0.02 seconds. The worst run of `SupportAgent` is 5 steps of 20 seconds, 100 seconds, and Octane stops a request at 30.

A run that a human reads while the model writes it stays in the request, as a stream: the chat of a rider. Each other run is a queued run. The request stores a pending record, puts the run on the AI queue, and returns 202. A worker of the AI queue does the run, and the run ends in the record: completed with its result, or failed with a reason. The draft answer is the first queued run (`QueueSupportRequestDraft`).

The AI queue is the connection `ai` and the queue `ai` (`Modules\Ai\Support\AiQueue`), with its own supervisor in Horizon, `supervisor-ai`. Three numbers depend on each other, and `tests/Unit/AiQueueConfigTest.php` checks their order:

- The timeout of the workers, 120 seconds, is above the worst run of the agent, 100 seconds.
- `retry_after` of the connection, 150 seconds, is above the timeout. Below it, a second worker starts a run that still runs, and Oktopus pays for the run two times.
- A queued run has one try. A second try of a run with tools pays for each step again.

`maxProcesses` of the supervisor is the most AI runs at the same moment: 3 in a local environment, 5 in production. More runs wait in the queue, and no rider waits behind them.

An admin who asked for a draft answer waits for it, so Oktopus pushes the events of the run to that admin: the worker runs the agent as a stream and broadcasts each event (`broadcastOnQueue()` of the SDK), through Laravel Reverb. The channel is private, `admins.{id}`: one admin, with a credential of the admin panel (ADR 0001). The route that authorizes a channel is `POST /api/admin/broadcasting/auth`, in the `admin-panel` middleware group. Oktopus broadcasts AI events only. Each other feature keeps polling, and ADR 0009 does not change.

A broadcast is information, and the record is the result. Each queued run with a broadcast has a GET route for its record (`GET admin/support/requests/{id}/drafts/{draft}`), and each event has the invocation id that the record has. The result of a tool is not broadcast (`#[WithoutBroadcasting(ToolResult::class)]` on the agent): it is the data of a rider, and one page of `ListTrips` is above the 10,000 bytes that Reverb accepts for one message.

## Considered Options

- **The run in the request, with a stream.** Rejected for a draft answer: a stream holds a worker of Octane for the whole run, as a direct call does. That is acceptable for a rider who reads the answer, because the rate limit and the token budget limit the questions. An admin who asks for ten draft answers and reads the first one holds ten workers.
- **More workers of Octane.** Rejected: each worker is a PHP process with the application in memory, and the AI provider decides how long it waits. The limit of AI runs at the same moment would be the capacity of the API.
- **Polling only.** A client reads the record with a GET every 2 seconds. It needs no new service. Rejected as the only way: for a run of 6 seconds, it is 3 requests, and the admin sees nothing until the end. For the worst run, it is 50 requests. Each request uses a worker of Octane. It stays as the second way, for a client without a WebSocket connection, and for the time that Reverb is down.
- **Broadcasting for each event of Oktopus.** Rejected: the roadmap keeps real-time push out of scope (ADR 0009), and the clients of the trips work with polling. An AI run is different: it is long, it has progress, and one human waits for it.
- **Pusher in place of Reverb.** Rejected: it needs an account, and each event with the text of a draft answer would leave the infrastructure of Oktopus.

## Consequences

- Reverb is a new service in each environment, with its own secret. When it is down, each broadcast fails and is reported, and the run continues: the record and the GET route still work. A run without Reverb is slower, because each event waits for a connection error.
- The response of the draft route changed from 201 with the text to 202 with a pending draft. A client that read the text from the response must read the record, or listen to the channel.
- A queued run fails where no user sees it. Each queued run has a record with a status, and its job has a `catch()` callback that marks the record failed. A queue that refuses the job marks the record failed in the request.
- `then()` and `catch()` of a queued run are closures that the SDK stores in the job. They are static, and they hold ids, not models.
- The count of workers of the AI queue is a limit of cost also. Module 33 revisits it with the cost data.
- `support:draft-set` keeps the direct call (`DraftSupportRequestAnswer`): a console command has no request to hold.

## Note (ADR 0028)

A run in the request, as a stream, stopped when the client closed the connection: Octane stops the generator of the response. With a stored conversation (ADR 0026), that loses a paid turn, and the next turn misses its question and its answer. From Module 9, Lesson 3, the chat route reads its run to the end after the client leaves, and the SDK stores the turn. The worker of Octane is busy for the whole run in each case, so the limits of this decision do not change: the rate limit and the daily token budget limit the runs of a rider.
