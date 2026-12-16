<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\AgentResponse as SdkAgentResponse;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The answer of an agent, with its meta. The Data object of one agent extends this one, adds its own values
 * and its own fromAgentResponse().
 */
class AgentResponse
{
    use AsDTO;

    public AgentResponseMetaData $meta;

    /**
     * Sets the meta from the response of the SDK, with the step limit of the agent when it has tools.
     */
    public function enrichWithMetaData(SdkAgentResponse $response, ?int $maxSteps = null): static
    {
        $this->meta = AgentResponseMetaData::fromAgentResponse($response, $maxSteps);

        return $this;
    }
}
