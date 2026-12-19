<?php

namespace Modules\Support\Tests\Unit\Tools\Results;

use Illuminate\Support\Carbon;
use Modules\Support\Tools\Results\Page;
use Modules\Support\Tools\Results\PaymentList;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentListTest extends TestCase
{
    #[Test]
    public function it_gives_the_header_and_one_row_for_each_payment_with_the_id_of_its_trip(): void
    {
        $text = (new PaymentList(
            payments: [
                $this->payment(285, 1.09, 'succeeded', '2026-11-28 10:24:28'),
                $this->payment(285, 44.98, 'succeeded', '2026-11-28 09:57:06'),
            ],
            page: new Page(1, 2, 63),
            filter: null,
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertSame(<<<'TEXT'
            Payments 1 to 2 of 63 that match, newest first. Page 1 of 32: page 2 has older payments.
            Filter: none, each payment of the user.
            Amounts are in AED. Times are in the time zone of the user: Asia/Dubai.

            time | trip | amount | status
            2026-11-28 14:24 | 285 | 1.09 | succeeded
            2026-11-28 13:57 | 285 | 44.98 | succeeded
            TEXT, $text);
    }

    #[Test]
    public function the_last_page_says_that_no_older_payment_matches_and_names_the_filter(): void
    {
        $text = (new PaymentList(
            payments: [$this->payment(266, 82.41, 'released', '2026-11-23 07:21:41')],
            page: new Page(1, 5, 1),
            filter: 'status released, made from 2026-11-01 to 2026-11-30',
            timezone: 'Asia/Dubai',
        ))->text();

        $this->assertStringStartsWith("Payments 1 to 1 of 1 that match, newest first. Page 1 of 1: no older payments match.\nFilter: status released, made from 2026-11-01 to 2026-11-30.\n", $text);
    }

    /**
     * A payment as LookupPayments builds it: the array of PaymentTransformer::transform(), and the id of its trip.
     *
     * @return array<string, mixed>
     */
    private function payment(int $tripId, float $amount, string $status, string $createdAt): array
    {
        return [
            'id' => 9,
            'currency' => 'AED',
            'amount' => ['raw' => (string) round($amount * 100), 'decimal' => $amount, 'currency' => 'AED', 'formatted' => 'AED '.number_format($amount, 2)],
            'status' => $status,
            'created_at' => Carbon::parse($createdAt, 'UTC'),
            'trip_id' => $tripId,
        ];
    }
}
