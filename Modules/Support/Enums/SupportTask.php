<?php

namespace Modules\Support\Enums;

/**
 * What SupportAgent writes in a run, and for whom. The action that builds the agent names it, never the model.
 *
 * With the channel of the credential, the task selects the tool set of the run (ToolSet, ADR 0020): a draft answer
 * has the tools of an admin, because an admin reads it before the writer gets it.
 */
enum SupportTask: string
{
    /** A direct answer to a user, in the chat or on the questions route. No admin reads it first. */
    case Answer = 'answer';

    /** A draft answer to a support request. An admin reads it, corrects it, and sends it. */
    case Draft = 'draft';
}
