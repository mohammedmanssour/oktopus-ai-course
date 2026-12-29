<?php

namespace Modules\Support\Tests\Unit\Actions;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\RankedDocument;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Data\PreparedQuestionData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * All steps before the answer together (ADR 0056): the search question, the division, the hypothetical answer, the embedding,
 * and the reranker. The user waits for each request, one after the other, so a test holds the most requests of one message. A
 * new step that adds a request fails here first.
 */
class StepsBeforeTheAnswerTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    private const string Message = 'Can I pay in cash, how far can I go, and what if no driver comes?';

    private const array Parts = ['Can I pay in cash?', 'How far can I go?', 'What if no driver comes?'];

    /** @var list<string> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.context.limit' => 5, 'support.articles.search.min_similarity' => 0.5]);

        foreach (['payment-methods', 'the-longest-trip', 'when-no-driver-accepts'] as $slug) {
            HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->withChunk(FakeVectors::vector([1, 0.1]))->create(['slug' => $slug, 'title' => 'Pay in cash', 'body' => 'You cannot pay in cash.']);
        }
    }

    #[Test]
    public function by_default_a_message_makes_one_embedding_request_and_one_reranking_request(): void
    {
        config(['support.articles.rerank.enabled' => true]);
        $this->providersWork();

        $this->prepare(self::Message);

        $this->assertSame(['embedding', 'reranking'], $this->requests);
    }

    #[Test]
    public function with_each_step_on_a_message_with_three_parts_makes_six_requests_at_most(): void
    {
        $this->eachStepOn();
        $this->providersWork();

        $this->prepare(self::Message, afterATurn: true);

        $this->assertSame(['search question', 'division', 'embedding', 'reranking', 'reranking', 'reranking'], $this->requests);
    }

    #[Test]
    public function when_each_step_fails_the_question_still_gets_a_prompt_with_the_words_of_the_user(): void
    {
        $this->eachStepOn();
        $this->providersFail();

        $prepared = $this->prepare(self::Message, afterATurn: true);

        $this->assertSame(['search question', 'division', 'hypothetical answer', 'embedding'], $this->requests);
        $this->assertSame(RetrievalStatus::KeywordsOnly, $prepared->articles->status);
        $this->assertSame([true, true], [$prepared->search->division_failed, $prepared->search->hypothetical_answer_failed]);
        $this->assertSame(['search_question', 'division', 'hyde'], array_keys($prepared->search->step_ms));
        $this->assertStringContainsString(self::Message, $prepared->prompt);
    }

    private function eachStepOn(): void
    {
        config([
            'support.conversations.search_question.mode' => 'written',
            'support.articles.sub_questions.enabled' => true,
            'support.articles.hyde.mode' => 'add',
            'support.articles.parent.mode' => 'neighbours',
            'support.articles.rerank.enabled' => true,
        ]);
    }

    private function providersWork(): void
    {
        SearchQuestionAgent::fake($this->request('search question', fn (): array => ['question' => self::Message, 'needs_help_articles' => true]));
        SubQuestionAgent::fake($this->request('division', fn (): array => ['questions' => self::Parts]));
        HypotheticalAnswerAgent::fake($this->request('hypothetical answer', fn (): string => 'You can pay in cash.'));
        Embeddings::fake($this->request('embedding', fn (EmbeddingsPrompt $prompt): array => array_map(fn (): array => FakeVectors::vector([1, 0]), $prompt->inputs)));
        Reranking::fake($this->request('reranking', fn (RerankingPrompt $prompt): array => array_map(fn (int $index): RankedDocument => new RankedDocument($index, $prompt->documents[$index], 0.9), array_keys($prompt->documents))));
    }

    private function providersFail(): void
    {
        $fail = fn (): never => throw ProviderConnectionException::forProvider('anthropic');

        SearchQuestionAgent::fake($this->request('search question', $fail));
        SubQuestionAgent::fake($this->request('division', $fail));
        HypotheticalAnswerAgent::fake($this->request('hypothetical answer', $fail));
        Embeddings::fake($this->request('embedding', $fail));
        Reranking::fake($this->request('reranking', $fail));
    }

    /**
     * A response that writes the name of its request in the list first.
     */
    private function request(string $name, Closure $response): Closure
    {
        return function (mixed ...$arguments) use ($name, $response): mixed {
            $this->requests[] = $name;

            return $response(...$arguments);
        };
    }

    private function prepare(string $message, bool $afterATurn = false): PreparedQuestionData
    {
        $conversation = $afterATurn ? new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('What is a trip?', 'It is a journey.'), 2) : null;

        return PrepareQuestion::make()->handle(User::factory()->create(), QuestionData::fromArray(['question' => $message]), conversation: $conversation);
    }
}
