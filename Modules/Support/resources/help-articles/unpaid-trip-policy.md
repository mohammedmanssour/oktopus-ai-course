---
title: The policy for an unpaid trip
audience: admin
---

An unpaid trip is a completed trip that is not fully paid. It occurs when the card of the rider refuses the payment of the final fare.

## What Oktopus does

- It sends the rider the email "The payment for your trip failed".
- It refuses each new trip request of the rider until the trip is paid.
- It does not try the payment again by itself.

A rider can have one unpaid trip only, because the rider cannot request a new trip after it.

## What the rider does

The rider settles the trip in the user app, with any of their cards. Then the rider can request a new trip immediately.

## What an admin does

- Do not cancel or change the trip. A completed trip stays completed.
- Do not refund a part of the trip to make it paid. A refund cannot pay a trip.
- If the rider asks why the payment failed, explain that the bank of the rider gives the reason. Oktopus does not keep the code of the bank.

## A rider with many unpaid trips over time

Oktopus has no function to block a rider. The rule of the unpaid trip is the only control: a rider cannot ride again before they pay.
