<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\PartSigns;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The signs of a message with two parts (ADR 0056). The last two tests read the question set, so a change of the signs shows
 * its effect here, with no request.
 */
class PartSignsTest extends TestCase
{
    #[Test]
    #[TestWith(['Can I pay in cash, and how do I change my email address?'])]
    #[TestWith(['Can I pay in cash and can I tip'])]
    #[TestWith(['Can I pay in cash, how far can I go?'])]
    #[TestWith(['Why is my fare higher? How long does a refund take?'])]
    #[TestWith(["Can I pay in cash\nand how do I tip"])]
    #[TestWith(['كيف ألغي الرحلة، وهل أقدر أدفع كاش؟'])]
    #[TestWith(['ليش ألغى؟ متى يرجع المبلغ؟'])]
    public function a_second_question_is_a_sign(string $message): void
    {
        $this->assertTrue(PartSigns::in($message));
    }

    #[Test]
    #[TestWith(['How do I pay it?'])]
    #[TestWith(['He went through a red light and shouted at me.'])]
    #[TestWith(['The rider was not there and did not answer.'])]
    #[TestWith(['And when the driver cancels?'])]
    #[TestWith(['Why was my card refused??'])]
    #[TestWith(['Why was my card refused? ?!'])]
    #[TestWith(['The app says "Do you want to pay? Which card?" and nothing occurs'])]
    #[TestWith(['card_declined'])]
    #[TestWith(['ومن يدفع؟'])]
    #[TestWith(['قدمت طلب وما وصلني أي رد. كم ياخذ الوقت؟'])]
    #[TestWith([''])]
    public function one_question_has_no_sign(string $message): void
    {
        $this->assertFalse(PartSigns::in($message));
    }

    /**
     * The two messages with no sign have their two parts in the block of one search, so they lose nothing.
     */
    #[Test]
    public function in_the_question_set_two_messages_with_two_parts_have_no_sign(): void
    {
        $this->assertSame(['two-password-and-card', 'two-who-cancels'], $this->ids(fn (string $group, string $id): bool => $group === 'two_part' && ! str_starts_with($id, 'control-'), false));
    }

    #[Test]
    public function in_the_question_set_few_other_messages_have_a_sign(): void
    {
        $this->assertSame([
            'hana-driver-cancelled-ar',
            'layla-below-estimate',
            'long-apply-pdf-licence',
            'around-refused-request',
            'around-nobody-accepted',
            'around-wrong-amount',
            'around-cannot-cancel',
        ], $this->ids(fn (string $group, string $id): bool => $group !== 'two_part' || str_starts_with($id, 'control-'), true));
    }

    /**
     * @param  callable(string, string): bool  $selected
     * @return list<string>
     */
    private function ids(callable $selected, bool $hasSign): array
    {
        $ids = [];

        foreach ((new RetrievalEval)->dataset()->cases as $case) {
            if ($selected((string) $case->group, $case->id) && PartSigns::in(RetrievalEval::question($case)) === $hasSign) {
                $ids[] = $case->id;
            }
        }

        return $ids;
    }
}
