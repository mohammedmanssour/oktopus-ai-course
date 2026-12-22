---
title: How a tariff makes a fare
audience: rider
---

A tariff is the list of prices that Oktopus uses to calculate a fare. Each city has a tariff. All amounts are in AED.

## The four prices of a tariff

| Price | What it is |
|---|---|
| Base fare | An amount that each trip pays. |
| Fare for each kilometre | An amount for each kilometre of the road distance. |
| Fare for each minute | An amount for each minute of the time. |
| Minimum fare | The lowest fare of a trip. |

A fare has no other part. Oktopus adds no fee for a busy time, for the airport, or for a cancellation.

## The calculation

Oktopus adds three amounts:

1. The base fare.
2. The fare for each kilometre, times the road distance in kilometres.
3. The fare for each minute, times the time in minutes.

If the sum is below the minimum fare, the fare is the minimum fare. Oktopus rounds each amount to the nearest fils.

## The tariffs of Dubai

| From | Base fare | Each kilometre | Each minute | Minimum fare |
|---|---|---|---|---|
| 1 August 2026 | 5.00 AED | 1.80 AED | 0.40 AED | 12.00 AED |
| 15 October 2026 | 6.00 AED | 2.00 AED | 0.50 AED | 15.00 AED |

The tariff from 15 October 2026 is the current tariff.

## Which tariff a trip uses

A trip uses the tariff that is current at the moment of the request. Oktopus keeps that tariff with the trip. If the city gets a new tariff while your trip is open, your trip keeps its tariff. Oktopus never changes a tariff. A new price is always a new tariff with a new start date.

## Which distance and which time

The estimate and the final fare use the road distance at the moment of the request. Oktopus does not measure the distance again during the trip.

The time is different for the two amounts:

- The estimate uses the time that the journey usually takes, from the maps service.
- The final fare uses the real time from the pickup to the completion. The time while the driver comes to you is not in the fare.

## Examples with the current tariff

**A trip of 12.4 kilometres that takes 18 minutes:**

| Part | Amount |
|---|---|
| Base fare | 6.00 AED |
| 12.4 km × 2.00 AED | 24.80 AED |
| 18 min × 0.50 AED | 9.00 AED |
| Fare | 39.80 AED |

If the same trip takes 30 minutes because of traffic, the time part is 15.00 AED, and the final fare is 45.80 AED.

**A short trip of 2 kilometres that takes 5 minutes:**

| Part | Amount |
|---|---|
| Base fare | 6.00 AED |
| 2 km × 2.00 AED | 4.00 AED |
| 5 min × 0.50 AED | 2.50 AED |
| Sum | 12.50 AED |
| Fare | 15.00 AED: the minimum fare |

**An approximate estimate.** When the maps service does not answer, Oktopus uses the straight-line distance and no time. For a straight-line distance of 10 kilometres, the estimate is 6.00 + 20.00 = 26.00 AED. The final fare of this trip still adds the real time.

## The platform fee

A tariff also has a platform fee: the part of the fare that Oktopus keeps. In Dubai it is 20%. It is not added to your fare. Your fare is the same with or without it.

## Questions about a fare

If you think that a final fare is not correct, send a support request from the app, and name the trip. An admin compares the estimate, the final fare, and the times of the trip.
