<?php

namespace Modules\Ai\Tests\Unit\Evals;

use LogicException;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\Output;
use Modules\Support\Evals\TriageEval;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvalRegistryTest extends TestCase
{
    #[Test]
    public function it_finds_an_eval_by_its_name_and_lists_the_names(): void
    {
        $registry = new EvalRegistry($this->app);
        $registry->register(TriageEval::class);

        $this->assertInstanceOf(TriageEval::class, $registry->find('triage'));
        $this->assertNull($registry->find('drafts'));
        $this->assertSame(['triage'], $registry->names());
    }

    #[Test]
    public function the_same_eval_two_times_is_one_eval(): void
    {
        $registry = new EvalRegistry($this->app);
        $registry->register(TriageEval::class);
        $registry->register(TriageEval::class);

        $this->assertSame(['triage'], $registry->names());
    }

    #[Test]
    public function two_evals_with_one_name_are_refused(): void
    {
        $other = new class implements AgentEval
        {
            public static function name(): string
            {
                return 'triage';
            }

            public function dataset(): Dataset
            {
                return (new TriageEval)->dataset();
            }

            public function instructionsVersion(): string
            {
                return 'a1b2c3d4';
            }

            public function modelKind(): ModelKind
            {
                return ModelKind::Text;
            }

            public function model(?string $model): string
            {
                return $model ?? 'claude-sonnet-5-5';
            }

            public function task(EvalCase $case, ?string $model): Output
            {
                return Output::of([], 0, 0);
            }

            public function scorers(): array
            {
                return [];
            }
        };

        $registry = new EvalRegistry($this->app);
        $registry->register(TriageEval::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Two evals have the name triage');

        $registry->register($other::class);
    }
}
