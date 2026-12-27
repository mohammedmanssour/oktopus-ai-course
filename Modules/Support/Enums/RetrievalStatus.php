<?php

namespace Modules\Support\Enums;

/**
 * How the retrieval of help articles for one question ended (RetrieveHelpArticles, ADR 0034). The prompt says a
 * different thing for each state, so the model knows whether a search ran.
 */
enum RetrievalStatus: string
{
    /** The retrieval gave its result. The result can be empty: no article was near enough, or none did fit. */
    case Completed = 'completed';

    /** The embedding provider failed, and the keyword search found the chunks (ADR 0050). They can be of a near subject. */
    case KeywordsOnly = 'keywords_only';

    /** The embedding provider failed, and no chunk has a word of the question. The question continues with no articles. */
    case Unavailable = 'unavailable';

    /** The small model said that no help article can help, so code made no search (WriteSearchQuestion, ADR 0045). */
    case NotNeeded = 'not_needed';

    /** The retrieval is off in the configuration (`support.articles.context.limit` is 0). The prompt has no block. */
    case Off = 'off';
}
