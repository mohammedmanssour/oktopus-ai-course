<?php

namespace Modules\Ai\Evals;

use Illuminate\Contracts\Container\Container;

/**
 * The evals of Oktopus, by name. A feature module registers the class of each eval in the boot method of
 * its service provider; the command ai:eval finds an eval by its name.
 *
 * The registry keeps class names and builds an eval when a command asks for it, so a module registers its
 * evals in any sequence, before or after the Ai module boots.
 */
final class EvalRegistry
{
    /** @var list<class-string<AgentEval>> */
    private array $evals = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<AgentEval>  $eval
     */
    public function register(string $eval): void
    {
        $this->evals[] = $eval;
    }

    public function find(string $name): ?AgentEval
    {
        foreach ($this->all() as $eval) {
            if ($eval->name() === $name) {
                return $eval;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(fn (AgentEval $eval): string => $eval->name(), $this->all());
    }

    /**
     * @return list<AgentEval>
     */
    private function all(): array
    {
        return array_map(fn (string $eval): AgentEval => $this->container->make($eval), $this->evals);
    }
}
