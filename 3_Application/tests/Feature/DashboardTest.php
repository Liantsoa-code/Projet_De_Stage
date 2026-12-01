<?php

namespace Tests\Feature;

use App\Models\Demande;
use App\Models\Document;
use App\Models\HistoriqueStatut;
use App\Models\Site;
use App\Models\Statut;
use App\Models\TypeDemande;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Tableau de bord adapté à chaque rôle (DashboardController).
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;
    private Site $autreSite;
    private TypeDemande $type;
    private User $demandeur;
    private User $validateur;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['soumise' => 'Soumise', 'en_analyse' => 'En analyse', 'validee' => 'Validée', 'rejetee' => 'Rejetée'] as $code => $libelle) {
            Statut::firstOrCreate(['code' => $code], ['libelle' => $libelle, 'description' => '']);
        }

        $this->site = Site::create(['nom' => 'Andasibe', 'description' => '', 'polygone_coordonnees' => []]);
        $this->autreSite = Site::create(['nom' => 'Isalo', 'description' => '', 'polygone_coordonnees' => []]);
        $this->type = TypeDemande::create(['libelle' => 'Recherche']);
        $this->type->documentsRequis()->createMany([['libelle' => 'Protocole'], ['libelle' => 'Assurance']]);
        $this->demandeur = User::factory()->create(['role' => 'demandeur', 'name' => 'Rova Demandeur']);
        $this->validateur = User::factory()->create(['role' => 'validateur']);
        $this->validateur->sites()->attach($this->site);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function makeDemande(string $statut, array $attrs = []): Demande
    {
        return Demande::create(array_merge([
            'user_id' => $this->demandeur->id,
            'site_id' => $this->site->id,
            'type_demande_id' => $this->type->id,
            'description' => 'Test',
            'date_debut' => now()->addDays(40)->toDateString(),
            'date_fin' => now()->addDays(42)->toDateString(),
            'equipe_nombre' => 2,
            'statut_id' => Statut::where('code', $statut)->value('id'),
            'date_soumission' => $statut === 'brouillon' ? null : now(),
            'resultats_analyse' => [],
        ], $attrs));
    }

    /** Dossier décidé aujourd'hui, N jours après sa soumission. */
    private function decision(string $code, int $jours, ?string $passeParComplement = null): Demande
    {
        $demande = $this->makeDemande($code, [
            'date_soumission' => now()->subDays($jours),
            'date_debut' => now()->subDays(20)->toDateString(),
            'date_fin' => now()->subDays(18)->toDateString(),
        ]);
        if ($passeParComplement) {
            HistoriqueStatut::create([
                'demande_id' => $demande->id, 'user_id' => $this->validateur->id,
                'ancien_statut_id' => Statut::where('code', 'soumise')->value('id'),
                'nouveau_statut_id' => Statut::where('code', 'a_completer')->value('id'),
                'commentaire' => $passeParComplement, 'date_changement' => now(),
            ]);
        }
        HistoriqueStatut::create([
            'demande_id' => $demande->id, 'user_id' => $this->validateur->id,
            'ancien_statut_id' => Statut::where('code', 'en_analyse')->value('id'),
            'nouveau_statut_id' => $demande->statut_id,
            'commentaire' => 'Décision', 'date_changement' => now(),
        ]);

        return $demande;
    }

    public function test_la_file_du_validateur_est_triee_par_urgence_et_limitee_a_ses_sites(): void
    {
        $normal = $this->makeDemande('soumise');
        $retard = $this->makeDemande('en_analyse', ['date_soumission' => now()->subDays(10)]);
        $imminent = $this->makeDemande('soumise', ['date_debut' => now()->addDays(3)->toDateString(), 'date_fin' => now()->addDays(5)->toDateString()]);
        $this->makeDemande('soumise', ['site_id' => $this->autreSite->id]);
        $this->makeDemande('a_completer');

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('file', 3)
                ->where('file.0.id', $imminent->id)
                ->where('file.0.jours_avant', 3)
                ->where('file.1.id', $retard->id)
                ->where('file.1.retard', true)
                ->where('file.2.id', $normal->id)
                ->where('compteurs.en_attente', 3)
                ->where('compteurs.non_pris', 2)
                ->where('compteurs.imminents', 1)
                ->where('compteurs.retards', 1)
                ->where('compteurs.attente_demandeur', 1)
                ->has('attente_demandeur', 1)
                ->missing('qualite')
            );
    }

    public function test_les_statistiques_principales_comptent_les_demandes_recues_en_attente_et_validees(): void
    {
        $this->makeDemande('soumise');
        $this->makeDemande('en_analyse');
        $this->makeDemande('a_completer');
        $this->makeDemande('validee', ['date_soumission' => now()->subMonths(2)]);
        $this->makeDemande('rejetee');
        // Ni les brouillons ni les demandes d'une autre aire protégée ne comptent pour le validateur.
        $this->makeDemande('brouillon', ['date_soumission' => null]);
        $this->makeDemande('validee', ['site_id' => $this->autreSite->id]);

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('principales.recues', 5)
                ->where('principales.recues_mois', 4)
                ->where('principales.en_attente', 3)
                ->where('principales.chez_demandeur', 1)
                ->where('principales.validees', 1)
                ->where('principales.rejetees', 1)
                ->where('principales.taux_validation', 50)
            );

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('principales.recues', 6)
                ->where('principales.validees', 2)
                ->where('principales.taux_validation', 67)
            );
    }

    public function test_le_validateur_voit_son_activite_du_mois(): void
    {
        $this->decision('validee', 2);
        $this->decision('rejetee', 4, 'Pièce manquante');

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('activite.validee', 1)
                ->where('activite.rejetee', 1)
                ->where('activite.a_completer', 1)
                ->where('delai_median', 3)
            );
    }

    public function test_l_admin_voit_la_qualite_de_service_avec_le_taux_de_validation_sur_les_seuls_dossiers_decides(): void
    {
        $this->decision('validee', 6);
        $this->decision('validee', 2, 'Préciser le protocole');
        $this->decision('rejetee', 20);
        // Un dossier en attente ne doit pas faire baisser le taux de validation
        $this->makeDemande('soumise');

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('qualite.decisions', 3)
                ->where('qualite.delai_median', 6)
                ->where('qualite.taux_validation', 67)
                ->where('qualite.pct_objectif', 67)
                ->where('qualite.pct_complement', 33)
                ->has('par_mois.courante', 12)
                ->missing('file')
            );
    }

    public function test_l_admin_voit_l_organisation_et_la_presence_sur_le_terrain(): void
    {
        // Séjour en cours : 4 personnes pendant 4 jours
        $this->makeDemande('validee', [
            'equipe_nombre' => 4,
            'date_debut' => now()->subDay()->toDateString(),
            'date_fin' => now()->addDays(2)->toDateString(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('terrain.sejours', 1)
                ->where('terrain.personnes', 4)
                ->has('sites_sans_validateur', 1)
                ->where('sites_sans_validateur.0.nom', 'Isalo')
                ->where('frequentation.0.nom', 'Andasibe')
                ->where('frequentation.0.personnes_jours', 16)
                ->where('charge_validateurs.0.sites', 1)
            );
    }

    public function test_les_demandes_recues_s_additionnent_retirees_comprises_et_par_aire_protegee(): void
    {
        $this->makeDemande('soumise');
        $this->makeDemande('a_completer');
        $this->makeDemande('validee');
        $this->makeDemande('rejetee', ['site_id' => $this->autreSite->id]);
        $this->makeDemande('retiree');

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                // Reçues = en attente + validées + rejetées + retirées
                ->where('principales.recues', 5)
                ->where('principales.en_attente', 2)
                ->where('principales.validees', 1)
                ->where('principales.rejetees', 1)
                ->where('principales.retirees', 1)
                // La synthèse par aire protégée redonne les mêmes totaux
                ->has('par_site', 2)
                ->where('par_site', fn ($lignes) => collect($lignes)->sum('recues') === 5
                    && collect($lignes)->sum('retirees') === 1
                    && collect($lignes)->sum('en_attente') === 2)
                ->where('par_site.0.nom', 'Andasibe')
                ->where('par_site.0.recues', 4)
                ->where('par_site.0.taux_validation', 100)
                ->where('par_site.1.taux_validation', 0)
            );
    }

    public function test_la_periode_limite_les_indicateurs_de_flux_aux_demandes_envoyees_pendant_celle_ci(): void
    {
        $this->decision('validee', 3);
        $this->makeDemande('soumise');
        // Hors période : envoyée il y a 14 mois
        $this->makeDemande('validee', ['date_soumission' => now()->subMonths(14)]);

        $periode = ['du' => now()->subMonth()->toDateString(), 'au' => today()->toDateString()];

        $this->actingAs($this->admin)
            ->get(route('dashboard', $periode))
            ->assertInertia(fn (Assert $page) => $page
                ->where('periode.du', $periode['du'])
                ->where('periode.au', $periode['au'])
                ->where('principales.recues', 2)
                ->where('principales.recues_mois', null)
                ->where('principales.validees', 1)
                ->where('qualite.decisions', 1)
                ->where('par_type.0.total', 2)
                ->where('par_site.0.recues', 2)
                // Indicateur du jour : non concerné par la période
                ->where('compteurs.en_attente', 1)
            );

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('periode.libelle', null)
                ->where('principales.recues', 3)
            );
    }

    public function test_une_periode_invalide_est_ignoree_et_des_bornes_inversees_sont_permutees(): void
    {
        $this->actingAs($this->admin)
            ->get(route('dashboard', ['du' => '2026-02-31', 'au' => 'demain']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('periode.du', null)->where('periode.au', null));

        $this->actingAs($this->admin)
            ->get(route('dashboard', ['du' => '2026-06-30', 'au' => '2026-01-01']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('periode.du', '2026-01-01')
                ->where('periode.au', '2026-06-30')
                ->where('periode.libelle', 'du 01/01/2026 au 30/06/2026')
                ->where('par_mois.annee', 2026)
            );
    }

    public function test_la_frequentation_sur_une_periode_ne_compte_que_ses_propres_jours(): void
    {
        // 4 personnes sur place 10 jours, dont 3 dans la période
        $this->makeDemande('validee', [
            'equipe_nombre' => 4,
            'date_debut' => now()->subDays(5)->toDateString(),
            'date_fin' => now()->addDays(4)->toDateString(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard', ['du' => now()->subDay()->toDateString(), 'au' => now()->addDay()->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('frequentation.0.sejours', 1)
                ->where('frequentation.0.personnes_jours', 12)
            );
    }

    public function test_le_rapport_d_activite_pdf_est_reserve_a_l_admin_et_a_l_observateur(): void
    {
        $this->decision('validee', 3);
        $observateur = User::factory()->create(['role' => 'observateur']);

        foreach ([$this->admin, $observateur] as $user) {
            $this->actingAs($user)
                ->get(route('dashboard.rapport', ['du' => now()->subMonth()->toDateString()]))
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
        }

        $this->actingAs($this->validateur)->get(route('dashboard.rapport'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('dashboard.rapport'))->assertForbidden();
    }

    public function test_l_equipe_est_sur_site_des_son_arrivee_avant_les_activites(): void
    {
        // Arrivée hier, activités dans 2 jours : l'équipe est déjà sur le terrain (2 personnes × 5 jours)
        $this->makeDemande('validee', [
            'equipe_nombre' => 2,
            'date_arrivee' => now()->subDay()->toDateString(),
            'date_debut' => now()->addDays(2)->toDateString(),
            'date_fin' => now()->addDays(3)->toDateString(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('terrain.sejours', 1)
                ->where('terrain.personnes', 2)
                ->where('frequentation.0.personnes_jours', 10));
    }

    public function test_le_demandeur_voit_les_pieces_manquantes_et_le_delai_habituel(): void
    {
        $brouillon = $this->makeDemande('brouillon');
        Document::create(['demande_id' => $brouillon->id, 'nom_fichier' => 'p.pdf', 'chemin' => 'x', 'document_requis_id' => $this->type->documentsRequis->first()->id, 'type_document' => 'Protocole']);
        $this->makeDemande('soumise', ['date_soumission' => now()->subDays(2)]);
        // Le brouillon est le plus récemment modifié : il arrive en tête de liste
        $brouillon->updated_at = now()->addMinute();
        $brouillon->save();
        foreach ([4, 6, 8] as $jours) {
            $this->decision('validee', $jours);
        }

        $this->actingAs($this->demandeur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('en_cours', 2)
                ->where('en_cours.0.pieces_manquantes', 1)
                ->where('en_cours.1.attente', 2)
                ->where('en_cours.1.delai_habituel', 6)
                ->missing('en_cours.0.documents')
            );
    }
}
