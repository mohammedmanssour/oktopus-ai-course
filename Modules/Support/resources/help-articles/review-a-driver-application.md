---
title: Review a driver application
audience: admin
---

An admin approves or rejects each driver application. The list of the admin panel shows the applications with their status.

## What to check

1. **The licence image.** Each word and number is easy to read.
2. **The licence number.** It agrees with the image.
3. **The expiry date.** It agrees with the image, and it is today or later.
4. **The vehicle plate.** It is present.

## Approve

Approve when each check passes. Oktopus gives the applicant the role of a driver, and sends the email "Your application to become a driver is approved. You are now a driver."

The panel refuses an approval in these cases:

- "The driver application is already decided." A different admin decided it first.
- "You cannot decide your own driver application." A different admin must decide it.
- "The licence has expired. Reject the application instead."

## Reject

Reject when a check fails. The reason is required, and it has 1,000 characters or fewer. The applicant reads the reason in the app and in an email, so:

- Write one clear reason that the applicant can correct.
- Write it to the applicant, for example "The licence image is not readable."
- Do not write a guess about the person.

The applicant can apply again immediately.

## Records

Oktopus writes an audit entry for each approval and each rejection, with the admin and the changes.
