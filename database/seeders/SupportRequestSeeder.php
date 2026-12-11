<?php

namespace Database\Seeders;

use Database\Seeders\Demo\SupportRequests;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Support\Models\SupportRequest;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;

/**
 * The support requests of the demo data, for development. They belong to the users and the trips of
 * DemoSeeder, so that seeder runs first.
 *
 * Each run writes the same records, with fixed dates. A second run on the same database writes nothing.
 */
class SupportRequestSeeder extends Seeder
{
    public function run(): void
    {
        if (SupportRequest::query()->exists()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (SupportRequests::all() as [$writer, $channel, $tripRequestedAt, $sentAt, $body]) {
                $user = User::query()->where('email', "{$writer}@oktopus.test")->firstOrFail();

                $supportRequest = new SupportRequest([
                    'user_id' => $user->id,
                    'channel' => $channel,
                    'trip_id' => $tripRequestedAt === null ? null : $this->trip($user, $tripRequestedAt)->id,
                    'body' => $body,
                ]);
                $supportRequest->created_at = Carbon::parse($sentAt);
                $supportRequest->updated_at = Carbon::parse($sentAt);
                $supportRequest->save();
            }
        });
    }

    /**
     * The draft set: the first support requests of the demo data, in their order.
     *
     * @return Collection<int, SupportRequest>
     */
    public static function draftSet(): Collection
    {
        return SupportRequest::query()->oldest('id')->limit(SupportRequests::DraftSetSize)->get();
    }

    /**
     * The trip that the user rode or drove, by its request time.
     */
    private function trip(User $user, string $requestedAt): Trip
    {
        return Trip::query()
            ->where('created_at', $requestedAt)
            ->where(fn ($query) => $query->where('rider_id', $user->id)->orWhere('driver_id', $user->id))
            ->firstOrFail();
    }
}
