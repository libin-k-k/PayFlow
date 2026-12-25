<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsPolicyTest extends TestCase
{
    public function test_allowed_control_panel_origin_receives_cors_headers(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:5174']]);

        $this->withHeaders([
            'Origin' => 'http://localhost:5174',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/admin/providers/status')
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174');
    }

    public function test_unknown_origin_gets_no_allow_origin_header(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:5174']]);

        $response = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/admin/providers/status');

        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('https://evil.example', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_wildcard_origin_is_not_used_when_no_origin_is_configured(): void
    {
        config(['cors.allowed_origins' => []]);

        $response = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/health');

        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
