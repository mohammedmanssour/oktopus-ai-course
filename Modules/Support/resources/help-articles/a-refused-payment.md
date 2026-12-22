---
title: When your card refuses a payment
audience: rider
---

Your bank can refuse a reservation or a payment. Oktopus then shows a short message. It does not show the reason of the bank.

## The messages

| When | Message |
|---|---|
| You settle an unpaid trip | Your payment method was refused. Try another payment method. |
| A driver accepts your trip | The driver cannot accept the trip. Your trip waits for a different driver. |
| The final fare is taken | Oktopus sends the email "The payment for your trip failed", and the trip becomes unpaid. |

## The reasons of a bank

The payment provider gives a code for each refusal. Your bank can tell you which code it sent. The usual codes are:

| Code | Meaning | What to do |
|---|---|---|
| `insufficient_funds` | The account has not enough money. | Add money, or use a different card. |
| `expired_card` | The card is past its expiry date. | Add your new card. |
| `card_declined` | The bank refused and gave no other reason. | Call your bank, or use a different card. |
| `authentication_required` | The bank asked for a confirmation, and you were not in the app at that moment. | Use a different card, or ask your bank to permit payments that you do not confirm each time. |

`authentication_required` occurs because Oktopus takes the final fare after the trip, when you do not use the app.

## When the payment provider does not answer

This is not a refusal. The app shows "The payment provider is unavailable." Wait a short time, and try again. Oktopus does not take the amount two times.
