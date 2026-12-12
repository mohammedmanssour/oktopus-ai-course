<?php

namespace Modules\Support\Enums;

/**
 * What a support request is about. The triage of a support request names one category.
 *
 * The cases are the permitted values of the output schema of SupportRequestTriageAgent, and the instructions
 * of that agent give the meaning of each one. A new case needs its meaning there: a test compares the two.
 */
enum SupportRequestCategory: string
{
    case Fare = 'fare';
    case Payment = 'payment';
    case Refund = 'refund';
    case Cancellation = 'cancellation';
    case DriverApplication = 'driver_application';
    case Safety = 'safety';
    case Account = 'account';
    case Other = 'other';
}
