# AI code lives in its own modules, behind the Laravel AI SDK

The AI features of Oktopus live in two modules: Support, for the features a rider, a driver or an admin uses, and Ai, for the parts those features share. The other modules get no AI code. A feature reaches the data of another module only through that module's existing actions and queries, as a controller does. Code reaches the AI provider only through the Laravel AI SDK (`laravel/ai`): no class calls a provider's HTTP API or a provider's own client. The provider and the model are named in `config/ai.php`, from the environment, so each environment chooses its own and no code names one.

Each call to a model goes through an agent class that sets `MaxTokens` and `Timeout`. The SDK's `agent()` helper is for Tinker and for experiments only: it cannot set an output limit, and without one the SDK asks Anthropic for up to 64,000 output tokens.

## Considered Options

- **Our own `AiProvider` interface with a fake, as Trips has `MapsProvider` and Billing has `PaymentProvider`.** Rejected: the SDK already is that interface for many providers, with failover and with fakes for tests. A second layer would hide the features the app needs from it: tools, structured output, streaming.
- **A provider's own PHP client.** Rejected: it ties each feature to one provider.
- **AI code inside the module it serves**, such as a trip assistant in Trips. Rejected: a model call has its own risks, cost and tests. One place for it keeps those visible, and keeps the money-moving modules free of them.

## Consequences

- A change of provider or model is a change of configuration, not of code. It still needs a check of the answers, because each model behaves differently.
- A model's answer is not a fact. Nothing in Trips or Billing may trust it without a check.
- The Ai module does not exist yet. It arrives with the first shared part.
