---
title: The policy for a safety report
audience: admin
---

A safety report is a support request that reports danger, an injury, a threat, or dangerous driving. The triage marks it as urgent, and the admin panel shows it before all other support requests.

## How you know

- The admin panel sends the event "support request urgent" to each admin who is connected.
- The list of support requests puts each urgent support request first. A support request whose triage failed is above it: read it too, because it can be a safety report.
- The triage can take up to 750 seconds after a failure of the AI provider.

## What to do

1. Read the support request immediately.
2. Open the trip, if the support request names one. Note the driver, the rider, and the times.
3. If a person is in danger now, tell the user to call the emergency services. Oktopus is not an emergency service.
4. Answer the user. Say that a person at Oktopus read the report. Do not judge the event in the answer, and give no advice about it.

## A draft answer

A draft answer for a safety report starts with the marker `[ADMIN: safety]`. Read and correct each draft before you send it. Oktopus never sends a draft by itself.

## What not to do

- Do not ask the user to prove the event before you answer.
- Do not promise a refund or a result of the review in the first answer.
