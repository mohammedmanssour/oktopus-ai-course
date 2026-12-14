<?php

namespace Modules\Ai\Evals;

use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The evals of Oktopus, by name. A feature module registers the class of each eval in the boot method of
 * its service provider; the command ai:eval finds an eval by its name.
 *
 * The registry keeps class names and builds only the eval that a command asks for, so a module registers its
 * evals in any sequence, before or after the Ai module boots.
 */
final class EvalRegistry
{
    /** @var array<string, class-string<AgentEval>> by name */
    private array $evals = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<AgentEval>  $eval
     *
     * @throws LogicException when a different eval has the same name
     */
    public function register(string $eval): void
    {
        $name = $eval::name();

        if (($this->evals[$name] ?? $eval) !== $eval) {
            throw new LogicException("Two evals have the name {$name}: {$this->evals[$name]} and {$eval}.");
        }

        $this->evals[$name] = $eval;
    }

    public function find(string $name): ?AgentEval
    {
        return isset($this->evals[$name]) ? $this->container->make($this->evals[$name]) : null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->evals);
    }
}
