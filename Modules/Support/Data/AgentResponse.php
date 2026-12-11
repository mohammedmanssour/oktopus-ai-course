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

    public AgentMetaData $meta;

    /**
     * Sets the meta from the response of the SDK.
     */
    public function enrichWithMetaData(SdkAgentResponse $response): static
    {
        $this->meta = AgentMetaData::fromAgentResponse($response);

        return $this;
    }
}
