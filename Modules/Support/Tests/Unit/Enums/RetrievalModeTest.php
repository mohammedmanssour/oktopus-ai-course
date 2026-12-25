<?php

namespace Modules\Support\Tests\Unit\Enums;

use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Enums\RetrievalMode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ValueError;

class RetrievalModeTest extends TestCase
{
    #[Test]
    public function each_mode_has_its_ways_of_retrieval_and_its_part_of_the_instructions(): void
    {
        $modes = [];

        foreach (RetrievalMode::cases() as $mode) {
            $modes[$mode->value] = [$mode->hasBlock(), $mode->hasTool(), $mode->instructionsPart()];
        }

        $this->assertSame([
            'block' => [true, false, null],
            'tool' => [false, true, 'tools-articles-tool'],
            'block_and_tool' => [true, true, 'tools-articles-block-and-tool'],
        ], $modes);
    }

    #[Test]
    public function the_part_of_each_mode_is_a_file(): void
    {
        foreach (RetrievalMode::cases() as $mode) {
            if ($mode->instructionsPart() !== null) {
                $this->assertFileExists(SupportInstructions::path($mode->instructionsPart()));
            }
        }
    }

    #[Test]
    public function a_value_that_is_not_a_mode_is_an_error_of_the_deployment(): void
    {
        config(['support.articles.mode' => 'both']);

        $this->expectException(ValueError::class);

        RetrievalMode::configured();
    }
}
