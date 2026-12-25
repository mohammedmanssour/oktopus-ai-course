# The stream holds back a possible marker, and it sends the checked sources as parts at the end

Since ADR 0035 and ADR 0041, the model writes `[SOURCE: slug]` and `[NO_ANSWER]` in its text, and code removes them from the complete text. The chat route sends each text while the model writes it. So two problems stayed:

- **The user read the markers.** The text parts of the stream had `[SOURCE: ask-for-a-refund]` or `[NO_ANSWER]` as their last line. The transcript of the same turn had none, so the text changed when the page loaded again.
- **A check of one delta cannot remove a marker.** In three recorded answers of 2026-12-25, each marker arrived in two or three deltas. `withoutMarkers()` on each delta left `ask-for-a-refund]` and `WER]` on the screen. It also removes an empty line at the end of a delta.

The stream holds back a possible marker, and it sends the checked sources as parts at the end.

- **`MarkerFilter` holds the least text.** It holds the text from a `[` that can still become a marker, and the spaces and the empty lines at the end. It sends each other character at once.
- **One rule for two views.** The filter uses the patterns of `AnswerSources`. For each way to divide a text, the sent text is `withoutMarkers()` of the complete text. `MarkerFilterTest` holds this property.
- **No last step.** What the filter holds when a text ends is a cut marker or empty lines, and `withoutMarkers()` removes the two.
- **A marker has a maximum length.** A source line has 200 bytes at most between its colon and its bracket. A `[` with no end cannot hold the answer.
- **`withoutMarkers()` reads the text one time.** Text that comes together when a marker goes away is not a marker. A stream cannot take back the text that it sent, so the two views need this rule.
- **The patterns read bytes.** With the flag `u`, one wrong byte of a provider made the complete text empty.
- **Each source is one `source-document` part**, after the last step and before the `finish` part. The part is of the protocol of the Vercel AI SDK, and it permits no other field. So the section of a source is in `providerMetadata.oktopus.section`. A refusal has no source part.
- **The transcript has the same parts.** The client reads the sources from the parts of the message, live and after a reload.
- **The `finish` part does not change.** It keeps `sources` and `noAnswer`.

The result, with the same three recorded answers: 10 of 80 deltas had text of a marker, and no delta has it after the filter. The first text of each answer goes out with the same delta as before. The property test tries 15,172 divisions of 17 texts.

## Considered Options

- **The client removes the markers.** Rejected: each client then needs the rule, and it must stay equal to the rule of the server. The user can also read a source that code did not check.
- **The server holds the last line of each answer.** Rejected: code does not know which line is the last one, so it must hold each line until the next one.
- **The server holds the complete answer.** Rejected: the user then waits for the complete run, and the stream has no use.
- **Structured output, with the text and the sources as two fields.** Rejected in ADR 0035: the answer is plain text in a stream.
- **A source part at the moment of the retrieval.** Rejected: the block has articles that the answer does not use. A source that appears and then goes away is worse than a source that comes at the end.
- **The sources in the `finish` part only.** Rejected: the page then needs its own code for them, and the message has them in a different place than each other part.

## Consequences

- The user reads each sentence before a check of the complete answer. The filter removes markers, and it does not check facts. Module 30 works on output checks.
- An answer with a real `[SOURCE: ...]` text loses it. No answer of Oktopus needs this text.
- A stream that fails has no source part and no `finish` part.
- A source of a stored turn has no section (ADR 0041), so its part has no `providerMetadata`.
- A draft answer does not go through this protocol. It keeps its markers for the admin.
- A new marker needs a change of `AnswerSources` only: the two patterns `CompleteMarker` and `OpenMarker`. The property test must get a text with it.
