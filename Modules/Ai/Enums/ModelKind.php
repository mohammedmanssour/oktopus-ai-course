<?php

namespace Modules\Ai\Enums;

/**
 * The kind of model that an eval measures. The kind decides the price table of the model (Pricing).
 *
 * A text model reads a prompt and writes an answer. It has four prices: an input token, an output token, and an input
 * token read from the prompt cache or written to it (ADR 0025). An embedding model reads a text and returns a vector.
 * It has one price, for an input token, and no output and no prompt cache (ADR 0031).
 */
enum ModelKind: string
{
    case Text = 'text';
    case Embedding = 'embedding';
}
