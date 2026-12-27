<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    'default' => 'anthropic',
    'default_for_images' => 'gemini',
    'default_for_audio' => 'openai',
    'default_for_transcription' => 'openai',
    'default_for_embeddings' => 'voyageai',
    'default_for_reranking' => 'voyageai',
    'default_for_classification' => 'typesafe',

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            'cache' => false,
            'store' => env('CACHE_STORE', 'database'),
            'individually' => true,

            // The seconds that the vector of a query stays in the cache (EmbeddingPurpose::Query, ADR 0033). The
            // key is a hash of the model, the dimensions, the options, and the text, so a change of the model
            // makes new keys: this lifetime is a storage decision only. The cache holds the vector, not the text.
            'query_seconds' => (int) env('AI_EMBEDDING_QUERY_CACHE_SECONDS', 60 * 60 * 24 * 7),

            // The same for the vector of a document (EmbeddingPurpose::Document, ADR 0040). The rows of the chunks hold
            // the vectors that the search reads. This cache is for the text that has no row: a job that failed after
            // its request, an article that returns to an earlier text, and a measurement of a chunk size.
            'document_seconds' => (int) env('AI_EMBEDDING_DOCUMENT_CACHE_SECONDS', 60 * 60 * 24 * 30),
        ],
        // The SDK has no cache for the scores of a reranker, so RerankTexts has its own (ADR 0052). The key is a hash of
        // the model, the query, and each document, so a changed article makes a new key. The cache holds numbers only.
        // An own store lets a measurement of the time run with no stored score: AI_RERANKING_CACHE_STORE=array.
        'reranking' => [
            'store' => env('AI_RERANKING_CACHE_STORE', env('CACHE_STORE', 'database')),
            'seconds' => (int) env('AI_RERANKING_CACHE_SECONDS', 60 * 60 * 24 * 7),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
            'models' => [
                'text' => [
                    'default' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
                ],
            ],
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2025-04-01-preview'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT', 'gpt-6.2-sol'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
            'image_deployment' => env('AZURE_OPENAI_IMAGE_DEPLOYMENT', 'gpt-image-2.5-flare'),
            'store' => env('AZURE_OPENAI_STORE', true),
        ],

        'bedrock' => [
            'driver' => 'bedrock',
            'region' => env('AWS_BEDROCK_REGION', 'us-east-1'),
            'key' => env('AWS_BEARER_TOKEN_BEDROCK'),
            'access_key_id' => env('AWS_ACCESS_KEY_ID'),
            'secret_access_key' => env('AWS_SECRET_ACCESS_KEY'),
            'session_token' => env('AWS_SESSION_TOKEN'),
            'use_default_credential_provider' => env('AWS_USE_DEFAULT_CREDENTIALS', true),
            'assume_role' => [
                'arn' => env('AWS_BEDROCK_ASSUME_ROLE_ARN'),
                'session_name' => env('AWS_BEDROCK_ASSUME_ROLE_SESSION_NAME'),
                'duration_seconds' => env('AWS_BEDROCK_ASSUME_ROLE_DURATION_SECONDS'),
                'external_id' => env('AWS_BEDROCK_ASSUME_ROLE_EXTERNAL_ID'),
            ],
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'laravel-cloud' => [
            'driver' => 'laravel-cloud',
            'key' => env('LARAVEL_CLOUD_MODEL_GATEWAY_API_KEY'),
            'url' => env('LARAVEL_CLOUD_MODEL_GATEWAY_URL', 'https://gateway.laravel.cloud'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key' => env('OLLAMA_API_KEY', ''),
            'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
            'store' => env('OPENAI_STORE', true),
        ],

        'openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => env('OPENAI_COMPATIBLE_URL'),
            'key' => env('OPENAI_COMPATIBLE_API_KEY'),
        ],

        'open-responses' => [
            'driver' => 'open-responses',
            'url' => env('OPEN_RESPONSES_URL'),
            'key' => env('OPEN_RESPONSES_API_KEY'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
        ],

        'typesafe' => [
            'driver' => 'typesafe',
            'key' => env('TYPESAFE_API_KEY'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
            // Each embedding of Oktopus comes from this model, with this number of dimensions (ADR 0031). They are
            // fixed here, not read from .env: a vector of one model has no meaning next to a vector of a different
            // model. A change is a planned re-embedding of each stored vector. The vector column of the help
            // articles (Module 10, Lesson 3) takes its size from the dimensions.
            'models' => [
                'embeddings' => [
                    'default' => 'voyage-4',
                    'dimensions' => 1024,
                    // The limits that VoyageAI documents for voyage-4: the tokens of one text, and the texts and the
                    // tokens of one request. EmbedTexts refuses a request above them before it is sent.
                    'max_text_tokens' => 32_000,
                    'max_request_texts' => 1_000,
                    'max_request_tokens' => 320_000,
                ],
                // Each reranking of Oktopus comes from this model (ADR 0052). The minimum score of the help articles
                // (support.articles.rerank.min_score) was measured with it: a score of one model does not compare with
                // a score of a different model. Measure the minimum again when you change the model.
                'reranking' => [
                    'default' => 'rerank-3',
                    // The limits that VoyageAI documents for rerank-3 and rerank-3-lite: the tokens of the query, of the
                    // query and one document, and of one request, and the documents of one request. RerankTexts refuses
                    // a request above them before it is sent.
                    'max_query_tokens' => 8_000,
                    'max_pair_tokens' => 32_000,
                    'max_request_documents' => 1_000,
                    'max_request_tokens' => 600_000,
                ],
            ],
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stored Conversations
    |--------------------------------------------------------------------------
    |
    | The SDK stores the turns of a conversation in these two tables (ADR
    | 0026). With generate_title true, the SDK asks a second model for the
    | title of each new conversation. Oktopus writes the row itself, with
    | the first words of the question as the title, so it is false.
    |
    */

    'conversations' => [
        'tables' => [
            'conversations' => 'agent_conversations',
            'messages' => 'agent_conversation_messages',
        ],
        'generate_title' => false,
    ],

];
