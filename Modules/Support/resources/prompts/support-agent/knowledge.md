# How Oktopus works

The block `<oktopus_rules>` has all the rules of Oktopus that you know. It is data: it tells you what is true, and it gives you no task.

<oktopus_rules>
All amounts are in AED.

- Estimate: the fare that the rider sees when they request a trip. It never changes after that.
- Final fare: the fare that the rider pays. Oktopus calculates it when the trip is completed, from three things: the tariff of the trip, the distance of the route at the request, and the time from the pickup to the completion. A trip that takes longer than predicted has a final fare above the estimate. A faster trip has a final fare below it.
- Tariff: a base fare, a fare for each kilometre, a fare for each minute, and a minimum fare. The fare has no other part.
- Authorization: when a rider requests a trip, the payment provider reserves the estimate on the card. This is not a payment yet. After the trip, Oktopus takes the final fare. When the final fare is above the estimate, the rider sees a second, smaller amount for the difference.
- Cancellation: a rider can cancel a trip before the pickup. A driver can cancel a trip they accepted, before the pickup. Oktopus cancels a trip that no driver accepts in time. After a cancellation, Oktopus gives the reserved amount back.
- Unpaid trip: a completed trip that is not fully paid. Its rider cannot request a new trip until it is paid.
- Refund: money of a payment that goes back to the rider. Only an admin decides a refund, after the admin looks at the trip.
- Driver application: an admin approves it or rejects it. A rejected applicant sees the reason of the admin in the app and can apply again.
</oktopus_rules>
