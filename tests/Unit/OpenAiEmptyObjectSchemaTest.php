<?php

namespace Tests\Unit;

use App\Agent\Providers\OpenAiProvider;
use Tests\TestCase;

/** Live 2026-12-11: Borminto rejects `"properties": {}` - a free-form object goes without the key. */
class OpenAiEmptyObjectSchemaTest extends TestCase
{
    public function test_an_object_with_no_properties_is_sent_without_the_key(): void
    {
        $schema = (new \ReflectionMethod(OpenAiProvider::class, 'schema'))->invoke(app(OpenAiProvider::class), [
            'type' => 'OBJECT', 'properties' => ['fields' => ['type' => 'OBJECT', 'properties' => []], 'id' => ['type' => 'INTEGER']],
        ]);

        $this->assertSame(['type' => 'object'], $schema['properties']['fields']);
        $this->assertSame('integer', $schema['properties']['id']['type']);
        $this->assertSame(['type' => 'object'], (new \ReflectionMethod(OpenAiProvider::class, 'schema'))->invoke(app(OpenAiProvider::class), ['type' => 'object', 'properties' => []]));
        // tools write an empty object as new \stdClass() too
        $this->assertSame(['type' => 'object'], (new \ReflectionMethod(OpenAiProvider::class, 'schema'))->invoke(app(OpenAiProvider::class), ['type' => 'object', 'properties' => new \stdClass()]));
    }
}
