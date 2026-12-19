# A tool result is made for the model, from the transformer of the API

The context inspector (ADR 0018) showed where Omar's question about all of his trips spent its 66,590 input tokens: 58% went to the three pages of `ListTrips`, and each later step sent each earlier page again. One page of 20 trips was 15,424 characters, 7,822 tokens by a real count. It was the JSON that the API gives the app of the rider: 18 fields and a city for each trip, four values for each amount, coordinates that the model cannot change into a place, and times in UTC that the instructions told the model to convert. The question needed two fields of each trip: the status and the final fare. The model added 37 amounts from three pages, and one run of five gave a wrong total.

The API serves an app that draws a screen. The model is a second reader, with different needs. Each tool of `SupportAgent` returns text that is made for the model:

- **Built from the transformer.** A result class (`TripList`, `TripDetail`, `PaymentList` in `Modules/Support/Tools/Results/`) reads the arrays of the trip transformer and of the payment transformer, the arrays that the API gives the rider. A column that the transformer does not give cannot enter a result. The model reads less than the rider sees, never more.
- **One question for each field.** A field is in a result when a question of a user needs it, and only in the result of the tool that answers that question. A row of the trip list has the id, the request time, the status, the estimate, the final fare, and the paid state. The detail of one trip adds the times of the match, the departure, the pickup, the completion, and the cancellation, the distance, the predicted and the real time, and the payments. No result has the coordinates, the city, or the `raw` and `formatted` forms of an amount.
- **The units of the answer.** Amounts are decimal numbers, with the currency one time in the header. Times are in the time zone of the user. A duration is minutes and seconds, a distance is kilometres. The model converts nothing.
- **A header with the facts of the whole filter.** A list starts with the count of the rows that match, the page, and whether older rows exist. The trip list also has the count of the completed trips that match and the sum of their final fares, from the database on the whole filter. The model copies a total and does not calculate it.
- **A period as arguments.** `ListTrips` and `LookupPayments` take `from` and `to`, two dates in the time zone of the user. The prompt of a question gives the moment of the question, and the prompt of a draft answer gives the moment when the writer sent the support request.
- **A table, selected with numbers.** One page of Omar's 20 trips, by a real count: the JSON of the API 7,822 tokens, a small JSON with the same fields as the table 1,158 tokens, the table 751 tokens. The table has one header line, and JSON repeats each key in each row.
- **A maximum size.** Each tool names `MaxResultCharacters`, and its test holds that the largest result is below it. An architecture test refuses a tool without it. A tool does not cut a result: a cut list gives a false fact. The limit, the pages, and the header keep the size.

## Considered Options

- **The JSON of the API.** Rejected: it is the failure. It is written for a screen, it repeats each key, and it leaves the conversions and the sum to the model.
- **A second transformer for the model, on the model class.** Rejected: it reads the model class, so a new column of the table can enter the context of the model without a review. The result classes read the arrays of the API transformer, which already decide what a rider may see.
- **A list of fields in the arguments of the tool.** Rejected: the model then decides what it reads, in each call, and the schema of each tool grows in each step. A field that no question needs costs a definition in each step and gives nothing.
- **A summary of the result by a second model.** Rejected: one more request for each tool call, a second cost and a second time, and a summary can lose or change a number. The facts come from the database, so code can shape them.
- **A separate tool for a total.** Rejected: one more tool definition in each step of each run, for one kind of question. The header of the list gives the same fact.

## Consequences

- Each tool has a result class with a test of its exact text, and a test that its largest result is below `MaxResultCharacters`.
- A new field of the API does not enter a tool result until a question needs it. Before a field leaves a result, an eval case holds the question that it answered.
- The model reads less than the user, never more. The stream of a run sends each tool result to the page of the rider, so the stream is smaller too: 5,253 bytes for Omar's question, in place of 43,049.
- The fixed parts of each step grew: the instructions by 121 tokens and the tool definitions by 268, for the header, the period, and the descriptions. A question about one trip costs 3 to 9 percent more input tokens. A question about a list costs much less: Omar's question 10,909 input tokens in two steps, in place of 66,590 in four. The eval run of 16 cases used 30.5% fewer input tokens, and no case that passed before failed.
- The model does not know the date from the AI provider. The moment of the question is a part of each prompt, so a question about "last month" has one correct answer, and an eval case has a fixed moment.
