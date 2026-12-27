<?php

namespace Modules\Support\Tests\Feature\Http\Controllers;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Embeddings;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The search runs the real action, with fixed vectors (FakeVectors): the question has the direction [1, 0], and the
 * admin policy is the nearest article. So a test of the user app proves that the filter is in the query.
 */
class HelpArticlesControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    private const string QUESTION = 'Can I get my money back?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.search.min_similarity' => 0.5]);
        FakeVectors::fake(['can i get my money back?' => [1, 0]]);

        $this->article('refund-policy', 'Refund policy', HelpArticleAudience::Admin, [1, 0], "## When to approve a refund\n\nApprove a **refund** when the driver did not complete the trip.");
        $this->article('ask-for-a-refund', 'Ask for a refund', HelpArticleAudience::Rider, [1, 0.1], "## Send a support request\n\n1. Open the trip.\n2. Select *Help*.");
        HelpArticle::query()->where('slug', 'ask-for-a-refund')->sole()->chunks()->update(['heading' => 'Send a support request', 'anchor' => 'send-a-support-request']);
        $this->article('send-a-support-request', 'Send a support request', HelpArticleAudience::AllUsers, [1, 0.3], 'A person of Oktopus reads each support request.');
        $this->article('request-a-trip', 'Request a trip', HelpArticleAudience::Rider, [0, 1], 'Select a destination.');
    }

    #[Test]
    public function a_rider_gets_the_nearest_articles_of_the_user_app_with_the_section_of_their_best_chunk_their_similarity_and_no_vector(): void
    {
        $this->search(Channel::UserApp)
            ->assertOk()
            ->assertExactJson(['data' => [
                [
                    'slug' => 'ask-for-a-refund',
                    'title' => 'Ask for a refund',
                    'audience' => 'rider',
                    'extract' => 'Send a support request. Open the trip. Select Help.',
                    'section' => ['heading' => 'Send a support request', 'anchor' => 'send-a-support-request'],
                    'similarity' => 0.995,
                ],
                [
                    'slug' => 'send-a-support-request',
                    'title' => 'Send a support request',
                    'audience' => 'all_users',
                    'extract' => 'A person of Oktopus reads each support request.',
                    'section' => null,
                    'similarity' => 0.958,
                ],
            ]]);
    }

    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('apps')]
    public function each_app_gets_only_its_audiences_also_when_the_admin_policy_is_the_nearest_article(Channel $channel, array $expected): void
    {
        $this->assertSame($expected, $this->search($channel)->assertOk()->json('data.*.slug'));
    }

    /**
     * @return array<string, array{Channel, list<string>}>
     */
    public static function apps(): array
    {
        return [
            'the user app' => [Channel::UserApp, ['ask-for-a-refund', 'send-a-support-request']],
            'the driver app' => [Channel::DriverApp, ['send-a-support-request']],
            'the admin panel' => [Channel::AdminPanel, ['refund-policy', 'ask-for-a-refund', 'send-a-support-request']],
        ];
    }

    #[Test]
    public function the_limit_of_the_request_is_used(): void
    {
        $this->assertSame(['refund-policy'], $this->search(Channel::AdminPanel, ['limit' => 1])->assertOk()->json('data.*.slug'));
    }

    #[Test]
    public function no_article_near_enough_is_a_200_with_an_empty_list(): void
    {
        FakeVectors::fake(['what is the weather today?' => [0, 0, 1]]);

        $this->search(Channel::UserApp, ['question' => 'What is the weather today?'])
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[Test]
    #[DataProvider('invalidSearches')]
    public function a_search_that_is_not_valid_gives_422_and_makes_no_embedding_request(array $query, string $field): void
    {
        $this->search(Channel::UserApp, $query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        Embeddings::assertNothingGenerated();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidSearches(): array
    {
        return [
            'no question' => [['question' => ''], 'question'],
            'a question that is too short' => [['question' => 'ok'], 'question'],
            'a question that is too long' => [['question' => str_repeat('a', 301)], 'question'],
            'a limit of zero' => [['limit' => 0], 'limit'],
            'a limit above the maximum' => [['limit' => 11], 'limit'],
            'a limit that is not a number' => [['limit' => 'all'], 'limit'],
        ];
    }

    #[Test]
    public function an_ai_provider_that_fails_gives_503_without_the_text_of_the_provider(): void
    {
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit of org-123 exceeded.')));

        $response = $this->search(Channel::UserApp)
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'The search of help articles is unavailable. Try again later.');

        $this->assertStringNotContainsString('org-123', (string) $response->getContent());
    }

    /**
     * The admin policy has the word "refund" three times. The filter is in the keyword query too.
     */
    #[Test]
    public function when_the_ai_provider_fails_a_rider_gets_the_articles_with_a_word_of_the_question_and_no_similarity(): void
    {
        EmbedTexts::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new Exception('Rate limit of org-123 exceeded.')));

        $this->search(Channel::UserApp, ['question' => 'How do I get a refund for an open trip?'])
            ->assertOk()
            ->assertJsonPath('data.*.slug', ['ask-for-a-refund'])
            ->assertJsonPath('data.0.similarity', null);
    }

    #[Test]
    public function the_rate_limit_stops_a_user_in_the_three_apps_together_and_not_a_different_user(): void
    {
        config(['support.articles.search.rate_limit_per_hour' => 2]);
        $user = $this->userWithRole(Role::Driver);

        $this->search(Channel::UserApp, user: $user)->assertOk()->assertHeader('X-RateLimit-Remaining', 1);
        $this->search(Channel::DriverApp, user: $user)->assertOk()->assertHeader('X-RateLimit-Remaining', 0);
        $this->search(Channel::UserApp, user: $user)->assertTooManyRequests();

        $this->search(Channel::UserApp)->assertOk();
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        $this->getJson(route('support.articles.index', ['question' => self::QUESTION]))->assertUnauthorized();
        $this->getJson(route('support.articles.show', ['slug' => 'ask-for-a-refund']))->assertUnauthorized();

        Embeddings::assertNothingGenerated();
    }

    #[Test]
    public function a_driver_app_token_is_forbidden_on_the_route_of_the_user_app(): void
    {
        $this->withToken($this->tokenFor($this->userWithRole(Role::Driver), Channel::DriverApp))
            ->getJson(route('support.articles.index', ['question' => self::QUESTION]))
            ->assertForbidden();
    }

    #[Test]
    public function a_user_reads_one_article_of_the_app_with_its_body(): void
    {
        $this->show(Channel::UserApp, 'ask-for-a-refund')
            ->assertOk()
            ->assertJsonPath('data.slug', 'ask-for-a-refund')
            ->assertJsonPath('data.audience', 'rider')
            ->assertJsonPath('data.body', "## Send a support request\n\n1. Open the trip.\n2. Select *Help*.")
            ->assertJsonMissingPath('data.embedding');

        Embeddings::assertNothingGenerated();
    }

    #[Test]
    public function an_article_of_a_different_audience_and_an_unknown_slug_give_the_same_404(): void
    {
        $hidden = $this->show(Channel::UserApp, 'refund-policy')->assertNotFound();
        $unknown = $this->show(Channel::UserApp, 'no-such-article')->assertNotFound();

        $this->assertSame($unknown->json('message'), $hidden->json('message'));
        $this->show(Channel::AdminPanel, 'refund-policy')->assertOk();
    }

    /**
     * @param  list<float|int>  $direction
     */
    private function article(string $slug, string $title, HelpArticleAudience $audience, array $direction, string $body): void
    {
        HelpArticle::factory()->forAudience($audience)->withChunk(FakeVectors::vector($direction))->create(['slug' => $slug, 'title' => $title, 'body' => $body]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function search(Channel $channel, array $query = [], ?User $user = null): TestResponse
    {
        return $this->asUserOf($channel, $user)->getJson(route($this->routePrefix($channel).'support.articles.index', [
            'question' => self::QUESTION,
            ...$query,
        ]));
    }

    /**
     * @return TestResponse<Response>
     */
    private function show(Channel $channel, string $slug): TestResponse
    {
        return $this->asUserOf($channel)->getJson(route($this->routePrefix($channel).'support.articles.show', ['slug' => $slug]));
    }

    private function asUserOf(Channel $channel, ?User $user = null): static
    {
        $this->app['auth']->forgetGuards();
        $user ??= match ($channel) {
            Channel::UserApp => User::factory()->create(),
            Channel::DriverApp => $this->userWithRole(Role::Driver),
            Channel::AdminPanel => $this->userWithRole(Role::Admin),
        };

        return $this->withToken($this->tokenFor($user, $channel));
    }

    private function routePrefix(Channel $channel): string
    {
        return match ($channel) {
            Channel::UserApp => '',
            Channel::DriverApp => 'driver.',
            Channel::AdminPanel => 'admin.',
        };
    }
}
