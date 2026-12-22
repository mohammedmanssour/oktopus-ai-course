---
title: The refund policy
audience: admin
---

This policy tells an admin when to refund a payment, how much to refund, and how to make the refund in the admin panel. Only an admin makes a refund. The assistant and a draft answer never promise one.

## Before you decide

Read the support request and its trip. For each refund, check these facts in the admin panel:

1. **The trip.** Its status, its estimate, its final fare, and its tariff. Its times: the request, the acceptance, the departure, the pickup, and the completion.
2. **The payments of the trip.** Each payment has a status. Only a payment with the status `succeeded` took money from the rider.
3. **The refunds of the payment.** A payment can already have one or more refunds.

## When to refund

Refund when Oktopus took more money than the rules of Oktopus permit. The usual cases:

| Case | What to check | Refund |
|---|---|---|
| Two payments took the same amount for one trip. | The succeeded payments of the trip, and their sum against the final fare. | The amount above the final fare. |
| The time of the trip is not correct: the driver selected "Complete" long after the drop-off. | The time from the pickup to the completion against the predicted duration and the route of the trip. | The fare for the minutes that were not a part of the trip. |
| The driver selected "Pick up" before the rider was in the car. | The times of the departure and the pickup, and the report of the rider. | The fare for the minutes before the real pickup. |
| A safety report about the trip is confirmed. | The safety report and its answer. | The decision of the admin who handles the safety report. |

## When not to refund

| Case | Reason |
|---|---|
| The final fare is above the estimate because the trip took longer. | The final fare uses the real time. This is the rule of the fare, not an error. |
| The driver took a longer road. | The fare uses the road distance of the request. A longer road adds no amount for the kilometres. Check only the time. |
| The rider cancelled, or the driver cancelled. | A cancellation has no fee. Oktopus gives the reserved amount back without a refund. |
| The rider sees a pending amount after a cancellation. | That amount is a reservation, not a payment. The bank of the rider frees it. |
| The payment has the status `failed`, `released`, `cancelled`, `pending`, or `authorized`. | It took no money. There is nothing to refund. |

## The limits of the panel

- You can refund a payment with the status `succeeded` only. For other payments, the panel shows "Only a succeeded payment can be refunded."
- A refund can be a part of a payment or all of it.
- The sum of the refunds of one payment can never be above the amount of that payment. Oktopus counts each refund, also a refund that the payment provider did not confirm yet. Above the limit, the panel shows "The refund is more than the amount left of the payment."
- A trip with two payments can need a refund for each payment. A refund of one payment never takes money of the other payment.

## Make the refund

1. Open the payment in the admin panel.
2. Type the amount in fils. For example, 12.50 AED is 1250.
3. Type the reason. The reason is required, and it has 1,000 characters or fewer. Write the facts that you checked, and the case of this policy.
4. Send the refund.

Oktopus writes an audit entry with the payment, the amount, and the reason. No admin can change or delete an audit entry.

## The answer of the payment provider

| Answer | What the panel shows | What to do |
|---|---|---|
| Accepted | The refund is confirmed. | Tell the rider. |
| Refused | "The payment provider refused the refund." Oktopus deletes the refund. | Read the payment in the dashboard of the payment provider. A payment that the bank of the rider disputes cannot get a refund. |
| No answer | "The payment provider is unavailable." The refund stays, and it is not confirmed. | Confirm the refund again later. Oktopus sends it with the same key, so the money moves one time only. |

Do not make a second refund for a refund that is not confirmed. Use the confirmation of the first refund.

## Tell the rider

Oktopus sends no message for a refund, and the user app does not show refunds. Tell the rider in the answer to the support request:

- the amount and the trip,
- that the money goes back to the card of the payment,
- that the bank of the rider decides when the money shows on the account.

Do not give a number of days.

## When the rider asks again

If a rider asks for a refund that you refused, read the new facts of the rider. Change the decision only for a new fact. Write the reason of each decision in the refund or in the answer.
