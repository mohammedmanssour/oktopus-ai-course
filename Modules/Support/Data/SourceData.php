<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One source of an answer: a help article that the reader of the answer can open, and that the turn of the answer
 * retrieved (AnswerSources, ADR 0035 and ADR 0041). The app opens it at `support/articles/{slug}`.
 *
 * With a section, the app opens the article at `support/articles/{slug}#{anchor}`: the section of the nearest chunk
 * of the article in the turn. The heading is the text of the link. A source has no section when that chunk is the
 * text before the first heading, and when the answer is read again from a stored conversation.
 */
class SourceData
{
    use AsDTO;

    public string $slug;

    public string $title;

    /** The heading of the section, as plain text. */
    public ?string $heading = null;

    /** The name of the section in a link, such as "the-cost". */
    public ?string $anchor = null;

    /**
     * The source as each response gives it: the questions route, the `finish` part of the stream, and the transcript.
     *
     * @return array{slug: string, title: string, section: ?array{heading: string, anchor: string}}
     */
    public function toResponse(): array
    {
        return [
            'slug' => $this->slug,
            'title' => $this->title,
            'section' => $this->section(),
        ];
    }

    /**
     * The source as a part of a message, in the stream and in the transcript (ADR 0048). The type is a part of the
     * protocol of the Vercel AI SDK for a document of the application. That part permits no other field, so the section
     * is in `providerMetadata`.
     *
     * @return array{type: string, sourceId: string, mediaType: string, title: string, providerMetadata?: array{oktopus: array{section: array{heading: string, anchor: string}}}}
     */
    public function toPart(): array
    {
        $section = $this->section();

        return [
            'type' => 'source-document',
            'sourceId' => $this->slug,
            'mediaType' => 'text/markdown',
            'title' => $this->title,
            ...($section === null ? [] : ['providerMetadata' => ['oktopus' => ['section' => $section]]]),
        ];
    }

    /**
     * @return ?array{heading: string, anchor: string}
     */
    private function section(): ?array
    {
        return $this->heading === null || $this->anchor === null ? null : ['heading' => $this->heading, 'anchor' => $this->anchor];
    }
}
