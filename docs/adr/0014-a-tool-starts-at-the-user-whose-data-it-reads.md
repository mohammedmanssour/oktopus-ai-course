# A tool starts at the user whose data it reads, and takes that user from its constructor

A tool of an agent reads data for one user. The query of the tool starts at that user, as the controller of the API does: `$user->trips()`, never `Trip::query()`. A payment has no user id, so `LookupPayments` starts at the trips of the user: `Payment::query()->whereIn('trip_id', $user->trips()->select('id'))`. A trip of another user and a missing trip give the same sentence, as `TripsController::show()` gives the same 404. A different sentence tells the model, and so the user, that the trip exists.

The user comes from the constructor of the tool. The action that builds the agent decides who that user is, and gives it to the agent, which gives it to each tool. The model never selects the user: the model writes the arguments of a tool call, from the text of a user, from a tool result, or from nothing, and an argument is not a credential. A tool never reads `auth()->user()`: in the draft flow, the user of the request is an admin and the data belongs to the writer of the support request. `DraftSupportRequestAnswer` builds the agent for the writer of a support request from the user app, and for nobody when the support request comes from the driver app, until the driver app has its own tool set.

The tools of `SupportAgent` are the tools of a rider in the user app. A user who is a rider and a driver sees the trips they requested, and not the trips they drove: the channel decides the role, and the role decides the query.

Each tool has a test that the data of another user is not in its result, as each controller has one. The architecture test `tests/Unit/Architecture/ToolsStartAtTheUserTest.php` checks that each class in `Modules/*/Tools/` that implements the `Tool` contract has a constructor parameter of the type `User`. It cannot check the query: the test of the tool does.

## Considered Options

- **`auth()->user()` inside the tool.** Rejected: the tool then reads the data of the logged-in user, and in the draft flow that is an admin, who can read every trip. The agent would read whatever trip the text of the writer names.
- **A check after the query.** Rejected: `Trip::query()->findOrFail($id)` and then a comparison of `rider_id` runs the query for every id, and a forgotten comparison is a leak. A query that starts at the user cannot return a row of another user.
- **The rights of the admin for the draft flow.** Rejected: the text comes from the writer, and the writer can name any trip id. An agent with the rights of an admin gives that trip to the model, and the model writes it into the draft. The admin who reads the draft cannot tell a fact of the attached trip from a fact of another trip.
- **One tool with a role argument.** Rejected: the role would be an argument, and the model writes the arguments. The role comes from the channel, in the action.

## Consequences

- A tool is built for one user and one call. An agent without a user has no tools, and `tools()` says so.
- The action that builds the agent decides the user. Each later agent that works for someone else asks the same question first: the pipeline of Module 23, the dispute investigator of Module 35.
- A support request from the driver app gets a draft answer without tools. Module 7 gives the driver app its own tool set, with `drivenTrips()` in place of `trips()`.
- An agent for an admin, who reads the data of many users, is a different agent with its own tools (Module 35). The rule holds for it: its tools start at the user the admin selected, and take that user from the constructor.
- The architecture test refuses a tool without a `User` in its constructor. A tool that reads data of no user, such as a tool that reads the tariffs of a city, needs an exception in the test with a reason in a comment.
- Personal data in a tool result stays in the context of the run and in the logs of the AI provider. Module 29 decides what personal data enters the context.
