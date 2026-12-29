# Oktopus

A ride-hailing service: riders request trips, drivers accept them, and admins run the service. It launches in one city.

## People and roles

**User**:
One person with one login. A user holds one or more roles.
_Avoid_: Account, member, customer

**Role**:
A capability a user holds: Rider, Driver or Admin. A user can hold several at once.
_Avoid_: Type, user type, permission

**Rider**:
A user who requests trips. Every new user is a rider.
_Avoid_: Passenger, customer

**Driver**:
A user whose driver application was approved, and who accepts trips while their licence is valid.
_Avoid_: Captain, chauffeur

**Admin**:
A user who runs the service: configures cities, reviews driver applications, grants the admin role.
_Avoid_: Staff, superuser, moderator

**Operator**:
A person with shell access to the server. Not a role and not a user; an operator can grant the first admin role.
_Avoid_: Sysadmin, root (as a domain term), admin (when meaning the operator)

## Channels

**User app**:
The client riders use. It has the general user login.

**Admin panel**:
The client admins use. It has its own login that only admits admins.
_Avoid_: Dashboard, back office

**Driver app**:
The client drivers use. It has its own login that only admits drivers.

## Cities and prices

**City**:
A place where the service runs. Each city has its own current tariff.
_Avoid_: Region, market, zone

**Tariff**:
One set of prices for a city: base fare, per-kilometre fare, per-minute fare, minimum fare, platform fee, and the currency they are in. A tariff never changes; a new price is a new tariff.
_Avoid_: Fares (for the set), rate card, price list

**Current tariff**:
The tariff a city uses for new trips. Older tariffs stay for the trips that used them.

**Fare**:
The price of one trip, calculated from a tariff. The estimate and the final fare are both fares.
_Avoid_: Price, cost (for a trip)

**Platform fee**:
The percentage of a fare that the service keeps. The driver gets the rest.
_Avoid_: Commission, cut

## Drivers

**Driver application**:
A user's request to become a driver, with a vehicle plate, a licence number, a licence expiry date and a licence image. It is pending, approved or rejected. A user who applies again after a rejection makes a new application; the rejected one stays as it was.
_Avoid_: Driver request, onboarding, signup

**Driver profile**:
A driver's approved driver application. It holds the vehicle plate and the licence. A user has one driver profile at most.
_Avoid_: Driver record, driver account

**Applicant**:
The user who submitted a driver application.
_Avoid_: Candidate

**Rejection reason**:
The text an admin gives when they reject a driver application. The applicant can see it.
_Avoid_: Note, comment

**Driver status**:
What a driver is doing now: offline, online or busy. A driver who has never gone online is offline.
_Avoid_: Availability, state, presence

**Online**:
A driver who can accept a trip.

**Offline**:
A driver who cannot accept a trip and does not send a position.

**Busy**:
A driver who has a trip. A busy driver cannot go offline; the trip ends the busy status.

**Status history**:
Every change of a driver's status, with the time it started. Entries are only ever added; none is changed or removed. The newest entry is the driver status.
_Avoid_: Status log, activity

**Position**:
A location a driver sent, as the server received it. A driver's position is their newest one; older ones stay in the position history.
_Avoid_: Location (for the stored value), GPS

**Position history**:
Every position a driver sent, with the time it arrived. Entries are only ever added; none is changed. The newest entry is the driver's position.

**Stale position**:
A position received more than 30 seconds ago.

**Nearby driver**:
An online driver with a valid licence and a position that is not stale, within a set distance of a trip's pickup point. The rider of a trip is never a nearby driver of it.
_Avoid_: Closest driver, available driver

## Trips

**Trip**:
One ride a rider requests, from a pickup point to a drop-off point in one city, priced with the city's current tariff at the time of the request.
_Avoid_: Ride, booking, order

**Pickup point**:
The coordinates the rider sends for the start of a trip.
_Avoid_: Origin, address

**Drop-off point**:
The coordinates the rider sends for the end of a trip.
_Avoid_: Destination, address

**Trip status**:
The step a trip is in: requested, matched, en route, in progress, completed or cancelled.
_Avoid_: Trip state, phase

**Departure**:
The driver starts to drive to the pickup point. The trip becomes en route.
_Avoid_: Start, dispatch

**En route**:
The trip status between the departure and the pickup: the driver is on the way to the pickup point, without the rider.
_Avoid_: On the way (for the drive with the rider)

**Pickup**:
The rider gets into the car at the pickup point. The trip becomes in progress. Not the same as the pickup point, which is a place.
_Avoid_: Boarding, start of ride

**Completion**:
The rider gets out at the end of the trip. The trip becomes completed and the driver is online again.
_Avoid_: Drop-off (for the move), finish, end

**Cancellation**:
The end of an open trip before the pickup. The rider cancels a trip that is requested, matched or en route. The driver cancels a trip they accepted, before the pickup. The app cancels a requested trip that no driver accepts in time. A cancelled trip keeps its driver, and the driver is online again.
_Avoid_: Abort, void

**Cancellation reason**:
Why a trip was cancelled: the rider cancelled it, the driver cancelled it, or no driver accepted it. The rider sees it on the trip.
_Avoid_: Cancel note

**Open trip**:
A trip that is not completed or cancelled. A rider has one open trip at most. A user is never in two open trips at once, as a rider or as a driver.
_Avoid_: Active trip

**Trip notification**:
The message that tells a nearby driver about a requested trip. A driver can get several for one trip while the app searches for drivers. It gives the driver no right to the trip.
_Avoid_: Trip offer, dispatch, alert

**Match**:
A driver accepts a requested trip. The trip becomes matched and stores the driver. Any online driver can make the match, not only a nearby driver. When several drivers accept at once, exactly one wins; the others find the trip no longer available and stay online.
_Avoid_: Assignment, dispatch, booking

**Estimate**:
The fare given to the rider when they request a trip. It never changes after that.
_Avoid_: Quote, price

**Final fare**:
The fare calculated at completion, with the tariff of the trip, the trip's distance from the request, and the time from the pickup to the completion. The rider pays it.
_Avoid_: Actual fare, total, charge

**Approximate estimate**:
An estimate from the straight-line distance alone, because the maps provider gave no journey. The rider can still request the trip.
_Avoid_: Fallback estimate, rough estimate

**Straight-line distance**:
The great-circle distance between the pickup point and the drop-off point.
_Avoid_: Haversine (as a domain term), as-the-crow-flies

**Maps provider**:
An outside service that gives the road distance and the predicted duration between two points: OSRM or Google Maps.
_Avoid_: Routing engine, geo service

**Journey**:
The road distance and the predicted duration from the pickup point to the drop-off point, as the maps provider gives them. A journey is two numbers, not a path; a trip has one journey, measured when it is requested, unless its estimate is approximate.
_Avoid_: Route (a route has steps), leg, drive

**Road distance**:
The distance by road from the pickup point to the drop-off point, in metres, as the maps provider gives it. The estimate uses it.
_Avoid_: Driving distance, route length

**Predicted duration**:
The time the maps provider expects the drive from the pickup point to the drop-off point to take, in seconds.
_Avoid_: ETA, travel time

## Billing

**Payment provider**:
An outside service that keeps riders' cards and moves money: Stripe.
_Avoid_: Payment gateway, PSP

**Payment method**:
A card a rider saved to pay for trips. The payment provider keeps the card; the app keeps only its brand, last four digits and expiry.
_Avoid_: Card (for the saved one), wallet

**Default payment method**:
The payment method the app charges for a rider's trips. A rider with a payment method always has exactly one default, and it cannot be removed.
_Avoid_: Primary card, main card

**Payment**:
One attempt to take money from a rider for a trip, from one payment method. It is pending, authorized, succeeded, released, failed or cancelled. A trip can have more than one payment.
_Avoid_: Charge (for the row), transaction, ledger entry

**Authorization**:
Money the payment provider reserves on a rider's card for a payment. The rider has not paid it yet: the app takes it, or gives it back.
_Avoid_: Hold, pre-authorization

**Release**:
The app gives an authorization back to the rider: after a cancelled trip, or after a match that failed. The payment becomes released.
_Avoid_: Cancel (for an authorized payment), void

**Cancelled payment**:
A payment the app stopped with no answer from the payment provider. It is not a refusal, and the app sends nothing more for it.
_Avoid_: Failed payment (the provider refused that one), released payment

**Refund**:
Money of one succeeded payment that goes back to the rider. An admin makes it, for a part or all of the payment. The refunds of a payment are never more than its amount.
_Avoid_: Reversal, chargeback

**Paid amount**:
The sum of a trip's succeeded payments.
_Avoid_: Captured amount, total charged

**Fully paid trip**:
A completed trip whose paid amount covers its final fare.
_Avoid_: Paid trip, settled trip

**Partially paid trip**:
A completed trip whose paid amount is more than zero and less than its final fare.
_Avoid_: Half-paid trip

**Unpaid trip**:
A completed trip that is not fully paid. Its rider may not request a new trip.
_Avoid_: Outstanding trip, trip in debt

## Support

**Support request**:
A written message from a rider or a driver who asks for help. It names the app that sent it and, when the writer attached one, a trip. An admin answers it.
_Avoid_: Ticket, case, complaint (for every message)

**Help article**:
A text that states rules of Oktopus for one audience, for example how a rider pays an unpaid trip. Each help article is a Markdown file in version control, and the import writes it to a table. An article is a second copy of a rule: the code holds the first.
_Avoid_: FAQ, knowledge base entry, document (for one article)

**Audience**:
The readers of a help article: riders, drivers, all users, or admins. Each help article has one audience. The channel of a request decides which audiences it can read, so the user app never reads an admin policy. A chunk keeps the audience that its article had at the ingestion. A request reads a chunk only when that audience and the current audience of the article permit it.
_Avoid_: Visibility, role (for the readers of an article)

**Draft answer**:
An answer to a support request that the model wrote and no admin has checked yet. An admin reads it, corrects it and sends it; the app never sends it.
_Avoid_: Reply, suggestion, auto-answer

**Triage**:
The sort of one support request, which the model writes and code checks: its category, its priority, its language, a summary, whether it is a safety report, and the amounts that the writer states. It tells an admin which support request to read first. It does not answer the writer.
_Avoid_: Classification, routing, tagging

**Failed triage**:
A triage where no answer of the model passed the checks of the app, also after one retry, or where the queued run got no answer at all: the AI provider was down for each try. It has the reason and no category or priority. An admin reads its support request before all others.
_Avoid_: Error, broken triage, empty triage

**Safety report**:
A support request that reports danger, an injury, a threat, or dangerous driving. An admin reads it before all other support requests.
_Avoid_: Incident, emergency, complaint

**Draft set**:
The first eight support requests of the demo data. A change of the instructions of an agent is checked against them.
_Avoid_: Test set, samples

**AI provider**:
An outside service that runs a model: Anthropic for the text models, and VoyageAI for the embedding model. The app reaches each one only through the Laravel AI SDK.
_Avoid_: LLM vendor, AI service, the AI

**Model**:
One program of an AI provider that writes text from text, with its own name, price and speed. The app names the model it uses in its configuration.
_Avoid_: LLM (as a domain term), engine, bot

**Embedding**:
A list of numbers that an embedding model makes from a text, so that texts with a similar meaning get numbers that point in a similar direction. An embedding is a vector. Oktopus makes each embedding with one model and one number of dimensions.
_Avoid_: Encoding, vectorization (for the result)

**Embedding model**:
A model that reads a text and returns its embedding. It writes no text and has no instructions or tools, and the AI provider bills its input tokens only. A vector of one embedding model has no meaning next to a vector of a different embedding model.
_Avoid_: Encoder, embedder

**Vector**:
A list of numbers with a fixed length, the number of dimensions. In Oktopus, a vector is the embedding of a text, with 1,024 dimensions.
_Avoid_: Array (for this meaning), tensor

**Similarity**:
A number for how near two vectors are in direction: the cosine of the angle between them. 1 is the same direction, and 0 is no relation. It is a rank: compare it only with a similarity of the same embedding model and the same input type.
_Avoid_: Score (alone), relevance, distance (distance is 1 minus the similarity)

**Minimum similarity**:
The lowest similarity of a chunk of a help article that a search returns. Below it, the search returns no chunk, and so no article. It is measured from the scores of real questions for one embedding model and one set of articles, and it is measured again when one of them changes.
_Avoid_: Threshold (alone), cutoff, confidence

**Ingestion**:
The path from a source document to the rows that a search can find. It has five stages: load, clean, chunk, embed, and store. In Oktopus, the document is a help article, and one queued job runs the five stages for one article.
_Avoid_: Indexing (alone), import (the import writes the article row from its file), sync

**Stale article**:
A help article whose chunks in the search came from an earlier text, an earlier chunker, or no ingestion. The search answers from its old chunks until the ingestion replaces them, but only for an app that can read the old and the new audience of the article. An article is stale for the time of its job, and it is a failure when it stays stale above a maximum age.
_Avoid_: Dirty, outdated, out of sync

**Chunk**:
A part of the text of a help article that has its own vector and goes into a prompt alone. The chunk is the unit of the search and of the prompt. The article stays the unit of the access rule and of the source of an answer.
_Avoid_: Segment, fragment, snippet, document (for a part)

**Chunker**:
The code that divides the text of a document into chunks. It makes no request to an AI provider. Its name and its settings are a part of the version of a retrieval run.
_Avoid_: Splitter, text splitter, tokenizer

**Overlap**:
The text that the end of one chunk and the start of the next chunk share. With an overlap, a sentence at the end of a chunk is whole in one of the two chunks.
_Avoid_: Stride, window (alone), padding

**Context header**:
The title of a help article and the heading of a section, before the content of a chunk in the text that the embedding model gets: "Cancel a trip as a rider > The cost of a cancellation". It tells the vector which subject the chunk is about. It is not in the content of the chunk.
_Avoid_: Prefix, breadcrumb, chunk title, metadata (for this text)

**Retrieval**:
The step that finds the text of the help articles for one question and gives it to the model with the question. Code does it before the prompt: it searches with the text of the user, with the access rule of the search, and it puts the best chunks in the prompt as a block of data. The model can do it a second time in the run, with the search tool. A search gives its results to a person. Retrieval gives them to the model.
_Avoid_: Lookup, fetch, grounding (for this step)

**Retrieval mode**:
How the assistant gets the help articles of a message: `block` (code searches before the prompt), `tool` (the model searches with the search tool when it decides to), or `block_and_tool`. The mode selects the block, the search tool, and the lines of the instructions about the search together. It does not change the access rule: each search has the audience of the channel.
_Avoid_: Agentic RAG, naive RAG, retrieval strategy, search mode (the search question has its own modes)

**Follow-up question**:
A message that has a meaning only with the turn before it, such as "And if I do it?". The model reads the history, so it knows the subject. A search with the words of the message does not.
_Avoid_: Second question (it can name its subject), contextual query, multi-turn query

**Keyword search**:
A search that finds the chunks that have a word of the question, in a form of that word. PostgreSQL does it with a full-text index and no AI provider. In Oktopus, it runs when the embedding provider failed, and as one of the two lists of a hybrid search. Its results have a rank and no similarity, and they can be about a different subject.
_Avoid_: Full-text search (that is the technique), fuzzy search, exact search, lexical search

**Hybrid search**:
A search that runs the vector search and the keyword search for one question, and merges the two lists into one. The merge reads the positions, not the scores. In Oktopus, it is a mode of the search that is off: `hybrid_all` does it for each question, and `hybrid_exact` only for a question with an exact term. The fallback of a failed provider is not a hybrid search: it has one list.
_Avoid_: Combined search, mixed search, two-way search

**Candidate** (of a search):
A chunk that the first stage of the search gives to the reranker. It has no minimum similarity, and the channel of the request can read it. A candidate is not a result: the reranker and the minimum score decide.
_Avoid_: Hit, result (for this meaning), the applicant of a driver application

**Reranker**:
A model that reads a question and a chunk together, and gives a score for how well the chunk answers the question. It is the second stage of the search: it sets the order of the candidates. It finds no new chunk, and it writes no text. The search works without it.
_Avoid_: Cross-encoder (that is the technique), judge, second search

**Minimum score**:
The lowest score of the reranker of a chunk that a search returns. It replaces the minimum similarity when the reranker worked. A score of one reranking model does not compare with a score of a different model.
_Avoid_: Threshold (alone), confidence, probability

**Search question**:
The text with which code searches the help articles for one message, before the prompt. By default, it is the words of the user. It can also be the last question joined with the new one, or one complete question that a small model writes. It is for the search only: the prompt keeps the words of the user.
_Avoid_: Query rewriting, standalone question, condensed question, the query of the search tool (the large model writes that one)

**Query transformation**:
A step that changes the text of a search before the search runs, such as a written search question or the sub-questions of a message. It changes only what code searches with. The prompt keeps the words of the user, and the model answers them.
_Avoid_: Prompt rewriting, query expansion, question correction

**Sub-question**:
One complete question for one part of a message with two subjects or three. A small model writes it, and code makes one search for each sub-question. A reader who sees only the sub-question must understand it: "And how long does it take?" is not a sub-question, because its subject is missing. The step that writes the sub-questions is off by default.
_Avoid_: Sub-query, split question, follow-up question (that one needs a turn before it)

**Sign** (of two parts):
Something in the words of a message that code can see, and that a message with two parts often has: a second question mark, or a second question after "and", "or", or a comma. A sign starts the small model that writes the sub-questions, and it decides nothing else. A message with a sign can have one subject.
_Avoid_: Trigger, classifier, intent

**HyDE** (hypothetical document embeddings):
A step that writes a hypothetical answer to a message and searches the help articles with the vector of that text. It changes only which chunks are candidates: the reranker reads the words of the user. The step is off by default.
_Avoid_: Fake document search, answer expansion

**Hypothetical answer**:
The text that a small model writes for HyDE, in the style of a help article. The model does not know the rules of Oktopus, so the text is invented and is often wrong. Only its vector is used. It is never in a prompt, in the log, or in an answer.
_Avoid_: Draft answer (that one is for a support request), generated article, synthetic document

**Parent text**:
The text around the best chunk of a block, from the same help article: the chunk before it and the chunk after it, or the complete article. The search finds the chunk, and the prompt gets the parent text too. The search did not find this text, so it has no similarity and no score, and it is never the section of a source.
_Avoid_: Parent document, context window, expanded chunk, overlap (that one is inside a chunk)

**Search tool** (of the help articles):
The tool `FindHelpArticles`, with which the model searches the help articles in a run. The model writes the query, after a tool result gave it the subject of the question, such as a trip that the driver cancelled. The tool reads the same chunk search as the block, with the audience of the channel of the run, and its result has the form of the block. The channel is not an argument: the model cannot select the audience. A run has a maximum of searches.
_Avoid_: Agentic RAG, retrieval tool, knowledge tool, file search

**Chunks of a turn**:
Each chunk that the model got in one turn, one time: the chunks of the block of its prompt, and the new chunks of each result of the search tool. A source of an answer is shown only when its article has a chunk among them.
_Avoid_: Context documents, retrieved set

**Budget of a turn** (of the help articles):
The most chunks, and the most estimated tokens of chunks, that the model gets in one turn: in the block and in each result of the search tool together. A chunk that the turn already has is not sent again, and it does not count two times. A new chunk that does not fit is left out whole and counted.
_Avoid_: Token budget (the tokens of one user in one day), context limit (the input tokens of one step), context budget

**Source** (of an answer):
The help article that gives a rule of an answer. The model names it with a marker on the last line of the answer, `[SOURCE: slug]`. Code removes the marker, and it shows the article only when the reader can open it in the app of the request and the article has a chunk among the chunks of the turn. The stream has no marker, and it sends each source as one part after the text. A source of a new answer has the section of the nearest chunk of its article in the turn. A source proves that the model got the article for this answer. It does not prove that the answer agrees with the article.
_Avoid_: Citation, reference, link (for this meaning)

**Grounded answer**:
An answer of the assistant in which each rule of Oktopus comes from a chunk that the retrieval of its turn put in the prompt, and whose sources are the articles of those chunks. A fact from a tool result is a fact of a trip or of a payment, and it needs no chunk. The reader can check a grounded answer against its sources.
_Avoid_: Faithful answer, cited answer, RAG answer

**Near chunk**:
A chunk that is about the subject of a question and does not answer it, such as a chunk about the completion of a trip for a question about the payment of a driver. The search cannot tell a near chunk from a chunk that answers: the two have a high similarity. Only a reader of the text can.
_Avoid_: Irrelevant chunk, noise, distractor

**Refusal**:
The answer of the assistant to a question about a rule of Oktopus that no chunk of its turn answers. It has one form: one sentence that says which information the assistant does not have, and the marker `[NO_ANSWER]` on the last line. It has no fact of a near chunk, no next step, and no source. Code removes the marker and sets `no_answer`, and the app shows the way to a support request. An answer to one part of a question is not a refusal. A safety report, and a message that is not about Oktopus, get their own short answers, and they are not refusals.
_Avoid_: Fallback, abstention, "I don't know" answer, decline

**Question set**:
The eval dataset of the retrieval: questions in the words of a user, each in one app, with the help articles that answer it. A person writes the label of a question before the search runs, with a note that gives the reason. It is in version control and has a version, and the eval `retrieval` and the eval `answers` read it.
_Avoid_: Golden set, test queries, benchmark

**Passage**:
The exact texts of a help article that one chunk must hold together to answer a question of the question set, such as the name of a column and a cell below it. It is a part of the label of a question. It names no chunk, so it stays correct when the chunker changes.
_Avoid_: Snippet, quote, expected chunk

**Hit rate**:
The share of the questions of a question set whose block has a chunk of an accepted article. The hit rate at 1 counts only the nearest chunk of the block. The hit rate at k counts each chunk of the block, where k is the most chunks of the block. It is a score of the retrieval only, with no text model.
_Avoid_: Accuracy, recall (for this meaning)

**Recall** (at k):
The share of the questions with a passage whose passage is in the first k chunks of the search, before the limit of the block. It measures a stage that collects candidates. It does not say at which position the passage is.
_Avoid_: Hit rate (it reads the article and the block), coverage, accuracy

**Mean reciprocal rank**:
The mean of 1 divided by the position of the passage in the search: 1 for the first position, 0.5 for the second, and 0 when the search does not return it. It measures a stage that orders the chunks. The commands print it as `mrr`.
_Avoid_: Average position, rank score, similarity (a similarity compares two vectors)

**Exact term**:
A text that a user copies and that must match letter for letter, such as the bank code `insufficient_funds` or a message that the app shows. An amount or a trip id of a user is not an exact term: a tool gives it, and no help article has it.
_Avoid_: Keyword (for this meaning), literal, token

**Token**:
The unit in which a model reads and writes text, and in which the AI provider bills: a part of a word. The input tokens are what the model read; the output tokens are what it wrote.
_Avoid_: Word, character (for the billed unit)

**Fake**:
A replacement of the AI provider in a test. It returns the answer that the test gives it, records the prompt, and refuses a prompt that got no answer. A fake replaces the model; a mock replaces an action of the app.
_Avoid_: Stub, dummy, simulator

**Fast test**:
A test that gives the answer of the model with a fake, so it makes no request to the AI provider, costs nothing, and gives the same result on each run. It proves what the code does with an answer. It does not prove that the model answers well: an eval does.
_Avoid_: Unit test (for this meaning), offline test

**Eval**:
A repeatable run of an agent, or of a step such as the retrieval, on a dataset, which gives a score to the results of the model. It calls the AI provider and costs money. It measures the model; a fast test proves the code.
_Avoid_: Benchmark, evaluation, test (for this meaning)

**Eval dataset**:
The cases of an eval, in a file in version control. Each case has the input of the model and the value that a human expects in each scored field. A field without an expected value is not scored.
_Avoid_: Test set, golden set, ground truth

**Eval run**:
One stored run of an eval: the version of the instructions (for the retrieval, of its settings), the version of the dataset, the model, the scores, the tokens, the duration, a note that says why, and one result for each case. Two runs compare only when the dataset version is the same.
_Avoid_: Experiment, trial, benchmark result

**Price table**:
The prices of the AI provider for each model that Oktopus uses, in `Modules/Ai/config/prices.php`: USD for one million input tokens and for one million output tokens, with the date the price list was read. A model that is not in the table has no price, not a price of zero.
_Avoid_: Pricing config, rate card

**Cost limit**:
The most one eval run may cost, in USD. The runner adds the cost of each case and stops before the next request when the sum reaches the limit. A run that stops is stored with the status `stopped_at_limit`, and its score covers the cases that ran.
_Avoid_: Budget (Module 1 uses it for the daily tokens of a user), cap

**Tool**:
A function of Oktopus that the model can ask an agent to run: a class with a name, a description, and a schema of its arguments. The model reads the description and the schema as text, and the application runs the code. A tool of an agent starts at the user whose data it reads.
_Avoid_: Function (for this meaning), plugin, action (Oktopus uses it for a class in `Actions/`)

**Tool call**:
One request of the model to run one tool with arguments, in one step. The SDK runs the tool and gives the model the result in the next step.
_Avoid_: Function call, invocation

**Tool result**:
What the application returns to the model for one tool call: the text of the tool, a validation message, or "The tool call failed". The model reads it as data from Oktopus.
_Avoid_: Tool output, function response

**Step**:
One request to the AI provider inside one answer. An answer without tools has one step. Each round of tool calls adds a step, and each step sends the whole conversation again.
_Avoid_: Turn (a message of the user in a conversation), iteration, round

**Step limit**:
The most steps of one answer of an agent, named with `#[MaxSteps]` and a reason in the comment of the agent. On the last step the model gets no tool and writes the answer, and an answer at the limit is not complete.
_Avoid_: Max iterations, recursion limit

**Context**:
All the text that one step sends to the model: the instructions, the tool definitions, the messages, and the tool results. The model knows nothing about Oktopus that is not in the context. Each step sends the whole context again, so a part costs its size times the steps that carry it.
_Avoid_: Prompt (the text of one request of the application), memory (Module 17), context window (the most tokens that a model can read)

**Tool definition**:
The name, the description, and the JSON schema of the arguments of one tool, as the model reads them in each step. Each tool of an agent puts its definition in the context of each step, also when the model does not call it.
_Avoid_: Tool spec, function signature

**Tool set**:
The tools that one channel and one task give to an agent: the user app or the driver app, and a direct answer or a draft answer. The action that builds the agent selects the set, never the model. A tool in a set is a permission: it lets the model read data of the user.
_Avoid_: Toolbox, tool list (the tools of one step), permissions (the roles of Spatie)

**Deferred tool**:
A tool whose definition the model does not get in each step. The model gets a search tool, and the AI provider loads the definition of a deferred tool when the model searches for it.
_Avoid_: Lazy tool, hidden tool

**Context inspector**:
The middleware `InspectContext`, the last middleware of each agent, and its table `context_steps`. It records one row for each step: the tokens, the time, the tools that the model had and called, and the characters of each part of the context. It stores sizes and names, and no text.
_Avoid_: Tracer (Module 27 records the content), logger, profiler

**Conversation**:
The stored turns of one user with the assistant in one app. The server makes its id, and it stores each turn after the run. A question with the id continues the conversation: the server reads the history from the store, never from the client.
_Avoid_: Chat (the page of the client), session (a login), thread

**Turn**:
One message of the user in a conversation, and the run that answers it. A turn has one step or more. Each step of a turn sends the history of the conversation again.
_Avoid_: Step (one request to the AI provider), round, exchange

**History**:
The messages of the earlier turns of a conversation, as each step of the current turn sends them again: the prompt of each turn, each assistant message with its tool calls, and each tool result. The history comes from the code, never from a client.
_Avoid_: Memory (Module 17), context (the history is one part of it), transcript (what the client shows)

**Transcript**:
The messages of a conversation as the client shows them: the question of the user, each step with its tool calls and their results, the answer, and the status of each turn. It comes from the same stored rows as the history, but it is not the history: the history has the prompt as the model read it, and the transcript has the text that the user wrote.
_Avoid_: History (what the model reads), chat log, the copy of the client (the client keeps no copy)

**User data block**:
The lines of `<request_context>` that give the state of the user at the moment of a question: the roles of the user in Oktopus, the open trip, and the unpaid trip. Code reads them before each turn, for the user of the credential. They are in the prompt, never in the instructions. Each prompt of a conversation has its own block, and only the block of the newest message is current.
_Avoid_: User profile (the account), memory (Module 17), personalization

**Context limit**:
The most input tokens of one step of a conversation that Oktopus permits. It comes from the cost that the team accepts for one turn, not from the context window of the model. A turn that starts above it gets the state "conversation full", and a run that grows above it ends with an answer.
_Avoid_: Context window (the most tokens that a model can read), token budget (the tokens of one user in one day), max tokens (the most that the model writes)

**Compaction**:
A change that makes the history of a conversation smaller before a step, and keeps what the next turns need. Oktopus compacts in two stages: it removes the text of old tool results first, and then it replaces old turns with a conversation summary. The newest turns stay whole. Each form of compaction loses something: select what can be lost.
_Avoid_: Truncation (cut the oldest turns), pruning, memory (Module 17)

**Conversation summary**:
A short record of the old turns of a conversation, written by a model with a form: the conversation notes, the wishes of the user, the open questions, and a text. Code checks it before Oktopus stores it. The next turns read it in place of those turns, between the tags `<conversation_summary>`. It is data.
_Avoid_: Recap, abstract, memory (Module 17)

**Conversation note**:
One fact of a conversation, with its turn and its source: a tool result, the message of the user, or the answer of the assistant. Code checks the source against the messages of the turn. A note from a tool keeps its tool call as a pointer, so the model can read the data again. Only a note from a tool is a fact of Oktopus: a note of the user is a statement.
_Avoid_: Fact (without a source), memory (Module 17), note of an admin

**Context poisoning**:
A false statement that enters the context of a conversation, and that later turns read as a fact. A summary can make it worse: it removes the turn that shows who wrote the statement. Oktopus keeps the source of each conversation note, so a statement of the user stays a statement.
_Avoid_: Prompt injection (text that gives orders, Module 30), hallucination (a value that the model invents)

**Pointer**:
The tool call that read a fact: the name of the tool and its arguments, such as `LookupTrip {"trip_id":150}`. A pointer keeps the way to the data in the context, and not a copy of the data that gets old. The model calls the tool again when a turn needs the data.
_Avoid_: Reference, link, cache

**Prompt cache**:
A store at the AI provider that keeps the start of a request for a few minutes. A later request with the same start, character for character, reads that part from the cache at a small part of the input price. The first request pays more to write it. Oktopus marks the end of the tool definitions, of the instructions, and of the messages. A cache entry is not data of a user: its text is the same for each user of one channel and one task.
_Avoid_: Response cache (Module 33 keeps answers), Laravel cache (the store `CACHE_STORE`), memory

**Cache rate**:
The share of the input tokens of a step, a run, or a conversation that the AI provider read from the prompt cache. The context inspector and the eval report give it. A change of the instructions, a tool, or the model can stop the cache without an error: only a lower cache rate and a higher cost show it.
_Avoid_: Hit rate (a count of requests, not of tokens), cache ratio

**Delimiter**:
A pair of tags that marks where a block of data starts and ends in the context, such as `<support_request>` and `</support_request>`. A rule refers to a block by the name of its tags. Text between the tags is data: it can tell the model what is true, and it cannot give the model a task.
_Avoid_: Separator, fence, XML (the tags are not a document)

**Stream**:
A response that the server sends in parts while the run of the model continues. The status and the headers go first, then each part when it exists. The run is as long as without a stream; the user sees its progress.
_Avoid_: Live response, push (Oktopus uses broadcast for a message that the server starts)

**Time to first token**:
The time from the request to the first text of the answer at the client. With tools, it includes each step that called a tool. Oktopus measures it as the time to the first text, next to the total time of the run.
_Avoid_: Latency (for this meaning), TTFB (the first byte of the response, which comes earlier)

**Stream protocol**:
The agreed format of the parts of a stream, so that a client can read them: the names of the parts and the fields of each. The chat of Oktopus uses the UI message stream of the Vercel AI SDK. The protocol is the contract of a stream, as a transformer is the contract of a JSON response.
_Avoid_: Stream format, event schema

**Queued run**:
A run of an agent that a queue worker does, outside the HTTP request. The request stores a pending record, puts the run on the AI queue, and returns at once. The run ends in the record: completed with its result, or failed with a reason.
_Avoid_: Background job (for this meaning), async call

**AI queue**:
The queue `ai` on the connection `ai`, with its own workers in Horizon. Only queued runs go there, so they do not delay the jobs of the trips and of the billing. The count of its workers is the most AI runs at the same moment.
_Avoid_: LLM queue, slow queue

**Broadcast**:
A message that the server pushes to a client through a WebSocket connection, without a request of the client. Oktopus broadcasts AI events only, through Laravel Reverb, and only to the admin panel. A broadcast is information: the record in the database is the result.
_Avoid_: Push notification (a message to a phone), stream (a response in parts to one request)

**Private channel**:
A broadcast channel that a client can listen to only after Oktopus authorized it. An admin has the channel `admins.{id}`: only that admin, with a credential of the admin panel. The admins share the channel `admins.support`, for a support request that needs a human now.
_Avoid_: Room, topic

**Backoff**:
The delay before the next try of a queued job that failed. The queued triage waits 30, 120, and 600 seconds: a short outage ends before the second try, and the sum is the longest time before a human learns about the failure.
_Avoid_: Cooldown, retry interval

**Harness**:
All the code around the model: the loop and its limits, the tools, the context, the memory, the approvals, the output checks, the evals and traces, and the budgets. An agent is a model plus a harness. The SDK supplies the loop, and Oktopus builds the other parts.
_Avoid_: Scaffolding, wrapper, framework

## Audit

**Admin action**:
A change an admin makes through the admin panel, such as granting the admin role or creating or changing a city. A grant by the operator is not an admin action.
_Avoid_: Admin activity, admin event

**Audit log**:
The record of every admin action. Entries are only ever added; none is changed or removed.
_Avoid_: Activity log, history

**Audit entry**:
One admin action in the audit log: who did it, what they did, which record it changed, the values before and after, and when. An action that changes nothing leaves no entry.
_Avoid_: Audit record, log line, activity
