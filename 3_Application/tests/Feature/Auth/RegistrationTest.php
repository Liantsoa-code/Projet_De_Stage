<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_l_ecran_d_inscription_s_affiche(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_les_nouveaux_utilisateurs_peuvent_s_inscrire(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'Baobab-2026',
            'password_confirmation' => 'Baobab-2026',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }
}
