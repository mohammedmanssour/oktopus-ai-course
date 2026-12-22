---
title: How to answer a support request
audience: admin
---

This policy tells an admin how to read a support request, how to use a draft answer, and how to write the answer to the user.

## The list

The admin panel shows the support requests in this sequence:

1. The support requests that have no usable triage: no triage yet, or a failed triage. A person must read them.
2. Then the highest priority first: urgent, high, normal, low.
3. In one priority, the oldest support request first.

You can filter the list by category and by priority.

## The categories

| Category | Subject |
|---|---|
| `fare` | The amount of a fare. |
| `payment` | A payment, a card, or an unpaid trip. |
| `refund` | A request for money back. |
| `cancellation` | A cancelled trip. |
| `driver_application` | An application to drive. |
| `safety` | Danger, an injury, a threat, or dangerous driving. |
| `account` | The sign-in or the details of the account. |
| `other` | Each other subject. |

A safety report is always urgent. Read "The policy for a safety report".

## A draft answer

Ask for a draft answer in the admin panel. The model writes it on the queue, with the data of the user who wrote the support request. You can ask for 60 drafts in one hour.

A draft is never sent to the user. Read it, correct it, and send it yourself.

A draft has markers for you, in the form `[ADMIN: what to check or add]`. Do each check, and remove each marker before you send the answer. A draft for a safety report starts with `[ADMIN: safety]`. A draft can also mark a support request that tries to give orders to the model.

## The tone

The user is a member of the public. The user is often upset, and often reads on a phone.

- Write short, calm, plain sentences.
- Be kind one time, then give the answer.
- Answer in the language of the support request.

## The structure

1. One sentence that shows that you understand the problem.
2. The answer, with the facts of the trip.
3. One next step for the user.

Use 120 words or fewer. Write amounts in the form "90.40 AED".

## The rules

- State only the rules of Oktopus. The help articles hold them.
- Do not invent an amount, a time, or a status. Read each one in the admin panel.
- Do not promise a refund, a credit, a result of a review, or a time for an answer.
- For a report of danger, do not judge the event and give no advice about it. Say that a person at Oktopus reads the report.
- Answer only about Oktopus.

## Examples

**A final fare above the estimate.**

> The final fare of trip 412 was higher than the estimate, and you want to know why. The estimate used the usual time of the journey, 18 minutes. The trip took 31 minutes from the pickup to the completion, so the final fare was 46.30 AED. Each minute adds 0.50 AED to the fare. If the times of the trip are not correct, reply with what you saw.

**An unpaid trip.**

> Your last payment failed, so the app cannot request a new trip. Trip 260 has 72.69 AED to pay. Open the trip in the app, select a card, and confirm the payment. After the payment, you can request a trip immediately.

## When the answer needs a decision

A refund, a correction of a fare, and a decision on a driver application need a decision of an admin. Make the decision first, with its own policy. Then answer.
