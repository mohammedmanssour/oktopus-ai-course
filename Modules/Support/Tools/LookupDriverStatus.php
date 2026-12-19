<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Drivers\Data\DriverStatusData;
use Modules\Drivers\Models\DriverStatusChange;
use Modules\Drivers\Transformers\DriverStatusTransformer;
use Modules\Support\Tools\Results\DriverStatusHistory;
use Modules\Users\Models\User;

/**
 * Reads the driver status of the user for SupportAgent: the status now, and the newest changes of the status
 * history, for the questions of a driver about the status: "the app sets me offline".
 *
 * The tool starts at the user (ADR 0014): `$this->user->driverStatusChanges()`. It has no argument, so the model
 * cannot ask for the history of a different driver. The history is insert-only (ADR 0007): a row has the status and
 * its time, and no reason. The result is made for the model (DriverStatusHistory, ADR 0019), with each status read
 * through the driver status transformer of the driver API.
 */
final class LookupDriverStatus implements Tool
{
    /**
     * The most characters of a result: DriverStatusHistory::MaxChanges changes and the header, and a margin. A test
     * holds it.
     */
    public const int MaxResultCharacters = 900;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Reads the driver status of the user: online, busy, or offline now, and the newest changes of the status with '
            .'their times. It has no reason for a change. Call it when a driver asks about the status in the driver app: '
            .'"the app sets me offline", "I get no trip requests".';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        $transformer = new DriverStatusTransformer;
        $changes = $this->user->driverStatusChanges()->latest('id')->limit(DriverStatusHistory::MaxChanges)->get();

        return (new DriverStatusHistory(
            current: $transformer->transform(DriverStatusData::fromModel($changes->first())),
            changes: array_values($changes->map(fn (DriverStatusChange $change): array => $transformer->transform(DriverStatusData::fromModel($change)))->all()),
            allChanges: $this->user->driverStatusChanges()->count(),
            timezone: $this->user->getTimezone(),
        ))->text();
    }
}
