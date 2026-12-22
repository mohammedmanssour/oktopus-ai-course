# The help articles are files in version control, imported into a table, and each article has one audience

At the end of Module 9, Sara asked the assistant "How do I pay it?" about her unpaid trip 260. The answer was "I do not have information on how to pay it". The eight rules of the knowledge part (`knowledge.md`) say what an unpaid trip is. They do not say how a rider pays it. No table of Oktopus holds that text, and no file does.

A service has many rules of this kind. Riders need some, drivers need others, and admins need policies that no rider may read. The rules change, and the person who writes them is usually not a developer.

The help articles of Oktopus are files in version control, imported into a table, and each article has one audience.

- **One file for each article.** `Modules/Support/resources/help-articles/{slug}.md` has a front matter with two keys, `title` and `audience`, and a Markdown body. The name of the file is the slug. `HelpArticleFile` reads a file and refuses a file that is not valid.
- **One table that the application reads.** `help_articles` has the slug (unique), the title, the audience, the body, and a content hash of the title, the audience, and the body. No code reads the files at a request.
- **One import.** `ImportHelpArticles` makes the table agree with the folder: a new file creates a row, a changed file updates its row, and a row with no file is deleted. It reads and checks each file before it writes, in one transaction. One file that is not valid stops the import with no write. An empty folder stops it: an empty folder is an error of the deploy. A second run writes nothing. The command `support:articles:import` runs it, and a deploy runs the command after the migrations. `DatabaseSeeder` runs it for a development database.
- **One audience for each article.** `HelpArticleAudience` has four cases: `rider`, `driver`, `all_users`, and `admin`. An article for riders and drivers has the audience `all_users`. `HelpArticleAudience::readableIn($channel)` gives the audiences of a channel: the user app reads `rider` and `all_users`, the driver app reads `driver` and `all_users`, and the admin panel reads each one. The channel comes from the credential (ADR 0001).
- **The access rule is in the query.** The scope `HelpArticle::readableIn($channel)` adds the audiences to the SQL query. Each read of help articles for a user goes through it.

The first set has 36 articles: 16 for riders, 10 for drivers, 4 for all users, and 6 for admins. The token count endpoint of Anthropic counted 7,883 tokens for the 20 articles of the user app, 5,646 for the 14 articles of the driver app, and 16,450 for all 36. The median article has 371 tokens, and the longest, `refund-policy`, has 1,541. The first import wrote 36 rows, and the second wrote nothing. With the 20 articles in the knowledge part, the context limit refused Sara's first turn before the request: the estimate was 15,848 tokens, against 6,084 without them. With the limit raised for one run, the model answered "How do I pay it?" with the steps of the article, in one step of 13,608 input tokens, 97.2% from the cache, for $0.0052. A keyword query of the user app for Sara's words found no article, and a query for the word "pay" found 13 of the 20 articles, with no rank.

## Considered Options

- **Each article in the instructions.** Rejected: the 20 articles of the user app add 7,883 tokens to each step, and the context limit of one step is 12,000 (ADR 0022). Sara's first step already had 5,301 tokens. The instructions of an app cannot hold an article of a different audience, so each new audience needs its own copy. Each change of an article writes the prompt cache again (ADR 0025).
- **The articles only as files, read at each request.** Rejected: a query cannot filter or search a folder, and Lesson 3 of Module 10 stores a vector for each article in its row.
- **A table that an admin edits through new endpoints.** Rejected for the course: Oktopus has no admin interface, and the endpoints teach nothing about AI. A real service can do it: the table, the hash, and the audience stay the same.
- **A headless CMS.** Rejected for the course: it adds an outside service and an account. The import is the place to read its API.
- **A PHP class with the texts, as the demo support requests.** Rejected: 36 long texts in PHP strings are hard to read and to change, and the owner of an article does not write PHP.
- **A list of audiences for each article.** Rejected: one column is simpler to filter and to index, and four values cover each article. A rule for riders and drivers is `all_users`.
- **An audience for each paragraph.** Rejected: an article with two audiences is two articles.

## Consequences

- A change of an article is a commit and an import. The deploy runs `support:articles:import` after `migrate`.
- The table is the one place that the application reads. A file in the folder that is not imported is not visible.
- The audience is a column that a query can filter. A sentence in the instructions, such as "do not show admin policies to riders", is not an access rule.
- A help article states rules of Oktopus. It is a second copy of a rule: the code holds the first. Each statement of an article was checked against the code at this commit. A change of a rule in the code needs a change of its article in the same commit. The knowledge part of the instructions is a third copy: it says that the payment provider reserves the estimate when the rider requests a trip, and the code reserves it when a driver accepts the trip (`MatchTrip`). The article `the-reserved-amount-on-your-card` states the rule of the code. Module 11 removes most of the knowledge part.
- The import is where Lesson 3 of Module 10 starts the embedding of a changed article, and where Module 12 starts the ingestion pipeline.
- `HelpArticleFilesTest` reads each file of the folder and fails for a file that is not valid, before a deploy does.
- The text of an article comes from an admin. It is more trusted than the text of a rider, and it is still data for the model (Module 30).
