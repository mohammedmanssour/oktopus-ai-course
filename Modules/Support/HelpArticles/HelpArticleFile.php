<?php

namespace Modules\Support\HelpArticles;

use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * One help article file of `Modules/Support/resources/help-articles/` (ADR 0030). The name of the file is the
 * slug. The file starts with a front matter between two lines `---`, with exactly two keys, `title` and
 * `audience`. The Markdown after the front matter is the body.
 *
 *     ---
 *     title: Pay for an unpaid trip
 *     audience: rider
 *     ---
 *
 *     A completed trip that is not fully paid is an unpaid trip. ...
 */
final readonly class HelpArticleFile
{
    public const string Directory = 'resources/help-articles';

    /** The most characters that a title can have: the length of the column. */
    public const int MaxTitleLength = 255;

    private function __construct(
        public string $slug,
        public string $title,
        public HelpArticleAudience $audience,
        public string $body,
    ) {}

    /**
     * @throws HelpArticleFileNotValidException when the name, the front matter, or the body is not valid
     */
    public static function fromPath(string $path): self
    {
        $name = basename($path);
        $slug = basename($path, '.md');

        if (! str_ends_with($name, '.md') || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            throw new HelpArticleFileNotValidException("The file name {$name} is not a slug with .md: use lower-case letters, digits, and hyphens.");
        }

        $content = str_replace("\r\n", "\n", (string) file_get_contents($path));

        if (preg_match('/\A---\n(.*?)\n---\n(.*)\z/s', $content, $parts) !== 1) {
            throw new HelpArticleFileNotValidException("The file {$name} does not start with a front matter between two lines ---.");
        }

        try {
            $front = Yaml::parse($parts[1]);
        } catch (ParseException $exception) {
            throw new HelpArticleFileNotValidException("The front matter of the file {$name} is not valid YAML: {$exception->getMessage()}");
        }

        if (! is_array($front) || array_keys($front) !== ['title', 'audience']) {
            throw new HelpArticleFileNotValidException("The front matter of the file {$name} must have exactly two keys, in this sequence: title, audience.");
        }

        $title = is_string($front['title']) ? trim($front['title']) : '';

        if ($title === '' || mb_strlen($title) > self::MaxTitleLength) {
            throw new HelpArticleFileNotValidException("The file {$name} has no title, or a title above ".self::MaxTitleLength.' characters.');
        }

        $audience = is_string($front['audience']) ? HelpArticleAudience::tryFrom($front['audience']) : null;

        if ($audience === null) {
            $audiences = implode(', ', array_column(HelpArticleAudience::cases(), 'value'));

            throw new HelpArticleFileNotValidException("The file {$name} has no audience, or an audience that is not one of: {$audiences}.");
        }

        $body = trim($parts[2]);

        if ($body === '') {
            throw new HelpArticleFileNotValidException("The file {$name} has no body.");
        }

        return new self($slug, $title, $audience, $body);
    }

    /**
     * The SHA-256 hash of the title, the audience, and the body. The import compares it with the hash of the row:
     * a different hash is a changed article.
     */
    public static function hash(string $title, HelpArticleAudience $audience, string $body): string
    {
        return hash('sha256', json_encode([$title, $audience->value, $body], JSON_THROW_ON_ERROR));
    }

    public function contentHash(): string
    {
        return self::hash($this->title, $this->audience, $this->body);
    }
}
