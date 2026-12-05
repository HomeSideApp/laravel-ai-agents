<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Enums;

use HomeSide\AiAgents\Configuration\Capability;
use HomeSide\AiAgents\Enums\AiDriver;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Providers\DynamicProviderRegistrar;
use HomeSide\AiAgents\Tests\TestCase;

/**
 * The SDK 1.5 drivers (cloud gateway and Open Responses) must be
 * first-class instead of degrading to openai-compatible.
 */
final class AiDriverTest extends TestCase
{
    public function test_new_sdk_drivers_resolve_from_the_stored_column(): void
    {
        $this->assertSame(AiDriver::LaravelCloud, AiDriver::fromColumn('laravel-cloud'));
        $this->assertSame(AiDriver::OpenResponses, AiDriver::fromColumn('open-responses'));
    }

    public function test_new_sdk_drivers_map_to_the_sdk_driver_names(): void
    {
        $this->assertSame('laravel-cloud', AiDriver::LaravelCloud->toSdkDriver());
        $this->assertSame('open-responses', AiDriver::OpenResponses->toSdkDriver());
    }

    public function test_new_sdk_drivers_are_connectable_through_the_registrar(): void
    {
        $supported = DynamicProviderRegistrar::supportedDrivers();

        $this->assertArrayHasKey('laravel-cloud', $supported);
        $this->assertArrayHasKey('open-responses', $supported);
    }

    public function test_new_sdk_drivers_get_human_labels(): void
    {
        $this->assertNotSame('laravel-cloud', AiDriver::LaravelCloud->label());
        $this->assertNotSame('open-responses', AiDriver::OpenResponses->label());
    }

    public function test_new_sdk_drivers_default_to_cloud_privacy(): void
    {
        $this->assertSame(PrivacyLevel::Cloud, AiDriver::LaravelCloud->defaultPrivacyLevel());
        $this->assertSame(PrivacyLevel::Cloud, AiDriver::OpenResponses->defaultPrivacyLevel());
    }

    public function test_new_sdk_drivers_get_a_text_capability_baseline(): void
    {
        $cloud = Capability::driverBaseline('laravel-cloud');
        $responses = Capability::driverBaseline('open-responses');

        foreach ([$cloud, $responses] as $baseline) {
            $this->assertContains(Capability::Text, $baseline);
            $this->assertContains(Capability::Tools, $baseline);
            $this->assertContains(Capability::StructuredOutput, $baseline);
            $this->assertContains(Capability::Streaming, $baseline);
            $this->assertNotContains(Capability::Embeddings, $baseline);
            $this->assertNotContains(Capability::Reranking, $baseline);
        }
    }

    public function test_new_sdk_drivers_need_explicit_embedding_dimensions(): void
    {
        $this->assertFalse(AiDriver::LaravelCloud->supportsNativeEmbeddingDimensions());
        $this->assertFalse(AiDriver::OpenResponses->supportsNativeEmbeddingDimensions());
    }

    public function test_unknown_columns_still_fall_back_to_openai_compatible(): void
    {
        $this->assertSame(AiDriver::OpenAICompatible, AiDriver::fromColumn('some-future-driver'));
        $this->assertSame(AiDriver::OpenAICompatible, AiDriver::fromColumn(null));
    }
}
