<?php

namespace Tests\Unit;

use App\Models\Demande;
use App\Models\Site;
use App\Models\Statut;
use App\Models\TypeDemande;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class DemandePolicyTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        // « brouillon » et « a_completer » sont déjà créés par une migration
        foreach (['brouillon', 'soumise', 'a_completer', 'validee'] as $code) {
            Statut::firstOrCreate(['code' => $code], ['libelle' => $code, 'description' => '']);
        }

        $this->site = Site::create(['nom' => 'Site A', 'description' => '', 'polygone_coordonnees' => []]);
    }

    private function makeDemande(User $creator, string $statut = 'soumise', ?Site $site = null): Demande
    {
        return Demande::create([
            'user_id' => $creator->id,
            'site_id' => ($site ?? $this->site)->id,
            'type_demande_id' => TypeDemande::firstOrCreate(['libelle' => 'Test'])->id,
            'description' => 'Test',
            'date_debut' => now()->toDateString(),
            'date_fin' => now()->addDay()->toDateString(),
            'equipe_nombre' => 1,
            'statut_id' => Statut::where('code', $statut)->value('id'),
            'date_soumission' => now(),
        ]);
    }

    private function validateurDuSite(?Site $site = null): User
    {
        $validateur = User::factory()->create(['role' => 'validateur']);
        $validateur->sites()->attach($site ?? $this->site);

        return $validateur;
    }

    // ── Décision : jamais sur sa propre demande ──

    public function test_l_admin_ne_peut_pas_decider_sur_sa_propre_demande(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $demande = $this->makeDemande($admin);

        $this->assertFalse($admin->can('decider', $demande));
    }

    public function test_un_autre_admin_peut_decider_sur_la_demande_d_un_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $demande = $this->makeDemande($admin);

        $this->assertTrue($otherAdmin->can('decider', $demande));
    }

    public function test_le_validateur_du_site_peut_decider_sur_la_demande_d_un_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $demande = $this->makeDemande($admin);

        $this->assertTrue($this->validateurDuSite()->can('decider', $demande));
    }

    public function test_le_validateur_ne_peut_pas_decider_sur_sa_propre_demande(): void
    {
        $validateur = $this->validateurDuSite();
        $demande = $this->makeDemande($validateur);

        $this->assertFalse($validateur->can('decider', $demande));
    }

    // ── Instruction : sites assignés, brouillons invisibles ──

    public function test_un_validateur_d_un_autre_site_ne_peut_pas_ouvrir_le_dossier(): void
    {
        $autreSite = Site::create(['nom' => 'Site B', 'description' => '', 'polygone_coordonnees' => []]);
        $demande = $this->makeDemande(User::factory()->create(['role' => 'demandeur']));

        $this->assertFalse($this->validateurDuSite($autreSite)->can('instruire', $demande));
        $this->assertFalse($this->validateurDuSite($autreSite)->can('consulterFichiers', $demande));
    }

    public function test_un_brouillon_n_existe_pas_pour_les_decideurs_mais_reste_lisible_par_son_auteur(): void
    {
        $demandeur = User::factory()->create(['role' => 'demandeur']);
        $admin = User::factory()->create(['role' => 'admin']);
        $brouillon = $this->makeDemande($demandeur, 'brouillon');

        $reponse = Gate::forUser($admin)->inspect('instruire', $brouillon);
        $this->assertTrue($reponse->denied());
        $this->assertSame(404, $reponse->status());
        $this->assertFalse($admin->can('consulterFichiers', $brouillon));
        $this->assertTrue($demandeur->can('consulterFichiers', $brouillon));
    }

    // ── Espace demandeur : modification et suppression selon le statut ──

    public function test_l_auteur_ne_modifie_que_brouillons_et_dossiers_a_completer_et_ne_supprime_que_les_brouillons(): void
    {
        $demandeur = User::factory()->create(['role' => 'demandeur']);

        $this->assertTrue($demandeur->can('update', $this->makeDemande($demandeur, 'brouillon')));
        $this->assertTrue($demandeur->can('update', $this->makeDemande($demandeur, 'a_completer')));
        $this->assertFalse($demandeur->can('update', $this->makeDemande($demandeur, 'soumise')));

        $this->assertTrue($demandeur->can('delete', $this->makeDemande($demandeur, 'brouillon')));
        $this->assertFalse($demandeur->can('delete', $this->makeDemande($demandeur, 'a_completer')));
    }

    public function test_seul_l_auteur_utilise_l_espace_demandeur(): void
    {
        $demande = $this->makeDemande(User::factory()->create(['role' => 'demandeur']), 'brouillon');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->assertFalse($admin->can('view', $demande));
        $this->assertFalse($admin->can('update', $demande));
        $this->assertFalse($admin->can('delete', $demande));
    }

    // ── PDF officiels ──

    public function test_le_pdf_officiel_est_reserve_a_une_demande_validee(): void
    {
        $demandeur = User::factory()->create(['role' => 'demandeur']);

        $this->assertFalse($demandeur->can('telechargerPdf', $this->makeDemande($demandeur, 'soumise')));
        $this->assertTrue($demandeur->can('telechargerPdf', $this->makeDemande($demandeur, 'validee')));
        $this->assertTrue($this->validateurDuSite()->can('telechargerPdf', $this->makeDemande($demandeur, 'validee')));
    }
}
