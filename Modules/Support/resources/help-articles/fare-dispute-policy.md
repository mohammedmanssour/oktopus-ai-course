---
title: The policy for a fare dispute
audience: admin
---

A fare dispute is a support request in which a rider thinks that a final fare is not correct. The triage gives it the category `fare`.

## Check the fare

Calculate the final fare again from the trip:

1. Take the tariff of the trip. It is the tariff that was current at the request, not the current tariff of the city.
2. Take the road distance of the request.
3. Take the time from the pickup to the completion, in minutes.
4. Add the base fare, the fare for the distance, and the fare for the time. Use the minimum fare if the sum is below it.

If your amount is the final fare, the calculation is correct.

## The usual reasons of a dispute

| What the rider says | What is true |
|---|---|
| The final fare is above the estimate. | The estimate uses the predicted time. The final fare uses the real time. |
| The estimate was approximate. | The maps service did not answer. The estimate had no time part, so the final fare is above it. |
| The driver took a long road. | The distance does not change. Only the time can change the fare. |
| I paid two times. | Check the payments. A final fare above the estimate has a second payment for the difference. This is not a double payment. |

## Decide

- The calculation is correct, and the times agree with the report of the rider: explain the rule in the answer. Do not refund.
- The times do not agree with the report, for example a late completion: refund the difference. Read the refund policy.

Do not change a tariff or a trip to correct a fare. A tariff never changes, and a refund is the only correction.
