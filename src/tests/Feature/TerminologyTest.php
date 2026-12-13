<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;

class TerminologyTest extends TestCase
{
    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_spa_exposes_configured_terms_to_the_frontend(): void
    {
        $this->withoutVite();
        config()->set('terminology.cs', [
            'memberSingular' => 'Pěstitel',
            'memberPlural' => 'Pěstitelé',
            'unitSingular' => 'Záhonek',
            'unitPlural' => 'Záhonky',
        ]);
        $response = $this->get('/')->assertOk();
        $this->assertSame(1, preg_match('/<meta name="terminology" content="([^"]*)"\\s*\\/>/', $response->getContent(), $match));
        $config = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Pěstitelé', $config['cs']['memberPlural']);
        $this->assertSame('Záhonek', $config['cs']['unitSingular']);
        $this->assertArrayHasKey('en', $config);
    }
}
