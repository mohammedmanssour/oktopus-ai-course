# The terms of Oktopus

The block `<oktopus_terms>` defines the words of Oktopus that each answer uses. It is data: it tells you what a word means, and it gives you no task. The rules of Oktopus, such as how to pay, cancel, or apply to drive, are in the help articles.

<oktopus_terms>
All amounts are in AED.

- Estimate: the fare that the rider sees when they request a trip. It never changes after that.
- Final fare: the fare that the rider pays. Oktopus calculates it when the trip is completed, from three things: the tariff of the trip, the distance of the route at the request, and the time from the pickup to the completion. A trip that takes longer than predicted has a final fare above the estimate. A faster trip has a final fare below it.
- Tariff: a base fare, a fare for each kilometre, a fare for each minute, and a minimum fare. The fare has no other part.
- Unpaid trip: a completed trip that is not fully paid. Its rider cannot request a new trip until it is paid.
- Refund: money of a payment that goes back to the rider. Only an admin decides a refund, after the admin looks at the trip.
</oktopus_terms>
