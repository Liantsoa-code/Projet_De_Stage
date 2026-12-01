<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_l_application_renvoie_une_reponse_reussie(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }
}
