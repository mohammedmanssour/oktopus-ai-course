<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\Http\Requests\SearchHelpArticlesRequest;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Transformers\FoundHelpArticleTransformer;
use Modules\Support\Transformers\HelpArticleTransformer;
use Modules\Users\Data\CredentialData;

/**
 * The help articles of an app (ADR 0033). The three apps use this controller. The channel of the credential selects
 * the audiences that a request can read (HelpArticleAudience::readableIn()): a rider never gets an admin policy.
 */
class HelpArticlesController extends Controller
{
    /**
     * The articles that are nearest in meaning to `question`, the nearest first. An empty list is a 200: no article
     * is near enough, and the client shows the way to send a support request.
     *
     * When the embedding provider fails, the articles come from the keyword search, and `similarity` is null (ADR 0050).
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question, and no article has a word of it: 503
     */
    public function index(SearchHelpArticlesRequest $request): JsonResponse
    {
        $result = SearchHelpArticles::make()->handle($this->credential($request)->channel, $request->toDTO());

        return fractal()
            ->collection($result->articles)
            ->transformWith(new FoundHelpArticleTransformer)
            ->respond();
    }

    /**
     * One article, by its slug. An article of an audience that the app cannot read gives the same 404 as an unknown
     * slug, so a client cannot learn which admin policies exist. It makes no request to the AI provider.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $article = HelpArticle::query()->readableIn($this->credential($request)->channel)->where('slug', $slug)->firstOrFail();

        return fractal()
            ->item($article)
            ->transformWith(new HelpArticleTransformer)
            ->respond();
    }

    private function credential(Request $request): CredentialData
    {
        $credential = $request->credential();
        assert($credential instanceof CredentialData);

        return $credential;
    }
}
