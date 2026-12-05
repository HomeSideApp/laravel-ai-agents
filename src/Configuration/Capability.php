<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Configuration;

/**
 * Capabilities supported by AI models/providers.
 *
 * Split in two families:
 * - Model features the agent can rely on (text, structured output, tools...).
 * - Provider (built-in) tools the provider can run server-side on the
 *   model's behalf (web search, code execution...). The manager uses these
 *   to decide whether a provider tool is safe to send or must be skipped.
 */
enum Capability: string
{
    case Text = 'text';
    case StructuredOutput = 'structured_output';
    case Tools = 'tools';
    case Vision = 'vision';
    case Embeddings = 'embeddings';
    case Reranking = 'reranking';
    case Streaming = 'streaming';
    case AudioInput = 'audio_input';
    case AudioOutput = 'audio_output';

    // Provider (built-in) tools, executed server-side by the provider.
    case WebSearch = 'web_search';
    case WebFetch = 'web_fetch';
    case FileSearch = 'file_search';
    case ToolSearch = 'tool_search';
    case CodeExecution = 'code_execution';

    /**
     * The provider tools this enum can vouch for, keyed by the SDK's
     * provider-tool class basename.
     *
     * Used by AiAgentManager to map a declared provider tool back to a
     * Capability so it can be skipped when the resolved model does not
     * support it.
     *
     * @return array<string, self>
     */
    public static function providerToolMap(): array
    {
        return [
            'WebSearch' => self::WebSearch,
            'WebFetch' => self::WebFetch,
            'FileSearch' => self::FileSearch,
            'FileSearchQuery' => self::FileSearch,
            'ToolSearch' => self::ToolSearch,
            'CodeExecution' => self::CodeExecution,
        ];
    }

    /**
     * Whether this capability can be the primary capability of a stored
     * provider model default (ai_provider_model_defaults).
     *
     * Only operating capabilities make sense as a default: Text,
     * Embeddings and Reranking each select a dedicated model. Features
     * like StructuredOutput, Tools or Streaming are requirements OF a text
     * model, not independent operations — they are expressed as secondary
     * requirements, never as a default of their own.
     */
    public function canBeModelDefault(): bool
    {
        return match ($this) {
            self::Text,
            self::Embeddings,
            self::Reranking => true,

            default => false,
        };
    }

    /**
     * Whether the driver baseline must NOT be trusted to advertise this
     * capability for a specific model.
     *
     * Embeddings and Reranking are served by dedicated models, so a driver
     * that *can* do embeddings (Cohere, OpenAI, ...) does not mean every
     * model of that driver can. These capabilities require explicit
     * per-model support (capabilities_detected / capabilities_override);
     * the driver baseline alone is not enough for model selection.
     */
    public function requiresExplicitModelSupport(): bool
    {
        return match ($this) {
            self::Embeddings,
            self::Reranking => true,

            default => false,
        };
    }

    /**
     * Known default capabilities for each SDK driver.
     * Used as a baseline when there is no detection or manual override.
     *
     * The provider-tool entries are deliberately conservative: only drivers
     * known to expose the corresponding server-side tool advertise it, so
     * the manager skips-built-in-tools default is correct out of the box.
     *
     * @return array<Capability>
     */
    public static function driverBaseline(string $driver): array
    {
        return match ($driver) {
            'openai' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::FileSearch, self::CodeExecution,
            ],
            'anthropic' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::WebFetch, self::CodeExecution, self::ToolSearch,
            ],
            'gemini' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::WebFetch, self::FileSearch, self::CodeExecution,
            ],
            'xai' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::FileSearch,
            ],
            'groq' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::CodeExecution,
            ],
            'azure' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::FileSearch, self::ToolSearch,
            ],
            'openrouter' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::WebSearch, self::WebFetch,
            ],
            'cohere' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
                self::Embeddings, self::Reranking,
            ],
            'mistral' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
            ],
            'deepseek' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
            ],
            'ollama' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
            ],
            'openai-compatible' => [
                self::Text, self::Streaming,
            ],
            // SDK 1.5: the cloud model gateway and the Open Responses driver
            // both speak OpenAI-style text, tools, structured output and
            // streaming. Embeddings stay off the baseline while the SDK
            // providers declare TextProvider only.
            'laravel-cloud', 'open-responses' => [
                self::Text, self::StructuredOutput, self::Tools, self::Streaming,
            ],
            default => [
                self::Text,
            ],
        };
    }
}
