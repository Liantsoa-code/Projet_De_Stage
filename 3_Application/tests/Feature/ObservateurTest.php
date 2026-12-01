<?php

namespace Tests\Feature;

use App\Models\Demande;
use App\Models\Document;
use App\Models\Notification;
use App\Models\Signalement;
use App\Models\Site;
use App\Models\Statut;
use App\Models\TypeDemande;
use App\Models\User;
use App\Support\DocumentsOfficiels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Rôle observateur : suit tous les dossiers en lecture seule, sans jamais décider, et signale les problèmes.
 * Signalements internes : traités par un validateur du site ou un admin, invisibles pour le demandeur.
 */
class ObservateurTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;
    private Site $autreSite;
    private TypeDemande $type;
    private User $demandeur;
    private User $validateur;
    private User $observateur;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Mail::fake();

        foreach (['soumise' => 'Soumise', 'en_analyse' => 'En analyse', 'validee' => 'Validée', 'rejetee' => 'Rejetée'] as $code => $libelle) {
            Statut::firstOrCreate(['code' => $code], ['libelle' => $libelle, 'description' => '']);
        }

        $this->site = Site::create(['nom' => 'Andasibe', 'description' => '', 'polygone_coordonnees' => []]);
        $this->autreSite = Site::create(['nom' => 'Isalo', 'description' => '', 'polygone_coordonnees' => []]);
        $this->type = TypeDemande::create(['libelle' => 'Recherche']);
        $this->demandeur = User::factory()->create(['role' => 'demandeur']);
        $this->validateur = User::factory()->create(['role' => 'validateur', 'name' => 'Hery Rakoto']);
        $this->validateur->sites()->attach($this->site);
        $this->observateur = User::factory()->create(['role' => 'observateur', 'name' => 'Nirina Suivi']);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function makeDemande(string $statut = 'en_analyse', ?Site $site = null): Demande
    {
        return Demande::create([
            'user_id' => $this->demandeur->id,
            'site_id' => ($site ?? $this->site)->id,
            'type_demande_id' => $this->type->id,
            'description' => 'Inventaire',
            'date_debut' => now()->addDays(10)->toDateString(),
            'date_fin' => now()->addDays(12)->toDateString(),
            'equipe_nombre' => 2,
            'statut_id' => Statut::where('code', $statut)->value('id'),
            'date_soumission' => now(),
            'resultats_analyse' => [],
        ]);
    }

    private function signaler(User $user, Demande $demande, array $donnees = [])
    {
        return $this->actingAs($user)->post(route('validateur.demandes.signalements.store', $demande), $donnees + [
            'partie' => 'pieces',
            'message' => 'La copie du passeport est illisible.',
        ]);
    }

    // ── Lecture seule ──

    public function test_l_observateur_voit_tous_les_sites_en_lecture_seule(): void
    {
        $ici = $this->makeDemande();
        $ailleurs = $this->makeDemande('soumise', $this->autreSite);

        $this->actingAs($this->observateur)
            ->get(route('validateur.demandes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demandes.total', 2)
                ->where('lectureSeule', true)
                ->where('viewAllDemandes', true));

        $this->actingAs($this->observateur)
            ->get(route('validateur.demandes.show', $ailleurs))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lectureSeule', true)
                ->where('canDecideOnDemande', false)
                ->where('peutTelechargerWord', false)
                ->where('peutSignaler', true)
                ->where('peutTraiterSignalements', false));

        $this->actingAs($this->observateur)->get(route('validateur.demandes.export'))->assertOk();
        $this->actingAs($this->observateur)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->has('file', 2)->has('signalements'));
        $this->assertNotNull($ici);
    }

    public function test_l_observateur_ne_peut_jamais_decider_ni_modifier_les_documents(): void
    {
        $demande = $this->makeDemande();

        $this->actingAs($this->observateur)->post(route('validateur.demandes.update-statut', $demande), [
            'statut_id' => Statut::where('code', 'rejetee')->value('id'),
            'commentaire' => 'Non',
        ])->assertForbidden();
        $this->actingAs($this->observateur)->post(route('validateur.demandes.documents.generer', $demande))->assertForbidden();
        $this->assertSame('en_analyse', $demande->fresh()->statut->code);

        // Documents préparés par le validateur : l'observateur les lit en PDF, jamais en Word
        $this->actingAs($this->validateur)->post(route('validateur.demandes.documents.generer', $demande));
        $this->actingAs($this->observateur)->put(route('validateur.demandes.documents.modifier', $demande), [])->assertForbidden();
        $this->actingAs($this->observateur)->delete(route('validateur.demandes.documents.annuler', $demande))->assertForbidden();
        $this->actingAs($this->observateur)->get(route('validateur.demandes.documents.apercu', [$demande, 'autorisation']))->assertOk();
        $this->actingAs($this->observateur)->get(route('validateur.demandes.documents.apercu', [$demande, 'autorisation', 'format' => 'docx']))->assertForbidden();
        $this->actingAs($this->observateur)
            ->get(route('validateur.demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->where('documentsGeneres.contenu.autorisation.signataire', DocumentsOfficiels::TEXTES['signataire']));
        $this->assertSame(3, $demande->documentsOfficiels()->count());
    }

    public function test_l_observateur_telecharge_les_pieces_jointes_et_les_pdf_officiels_mais_pas_le_word(): void
    {
        $demande = $this->makeDemande('validee');
        Storage::put("demandes/{$demande->id}/protocole.pdf", 'contenu');
        $document = Document::create(['demande_id' => $demande->id, 'nom_fichier' => 'protocole.pdf', 'chemin' => "demandes/{$demande->id}/protocole.pdf", 'type_document' => 'Protocole']);

        $this->actingAs($this->observateur)->get(route('documents.show', $document))->assertOk();
        $this->actingAs($this->observateur)->get(route('demandes.pieces.zip', $demande))->assertOk();
        $this->actingAs($this->observateur)->get(route('demandes.pdf.convention', $demande))->assertOk();
        $this->actingAs($this->observateur)->get(route('demandes.pdf.autorisation', [$demande, 'format' => 'docx']))->assertForbidden();
    }

    public function test_l_observateur_n_accede_ni_aux_references_ni_a_l_administration(): void
    {
        $this->actingAs($this->observateur)->get(route('references.index'))->assertForbidden();
        $this->actingAs($this->observateur)->get(route('admin.sites.index'))->assertForbidden();
        $this->actingAs($this->observateur)->get(route('admin.users.index'))->assertForbidden();
    }

    public function test_un_brouillon_n_existe_pas_pour_l_observateur(): void
    {
        $brouillon = Demande::create([
            'user_id' => $this->demandeur->id, 'site_id' => $this->site->id, 'type_demande_id' => $this->type->id,
            'statut_id' => Statut::where('code', 'brouillon')->value('id'), 'equipe_nombre' => 1,
        ]);

        $this->actingAs($this->observateur)->get(route('validateur.demandes.show', $brouillon))->assertNotFound();
    }

    public function test_les_observateurs_sont_notifies_des_nouvelles_demandes(): void
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), array_merge($this->champsFormulaire($this->demandeur), [
            'site_id' => $this->autreSite->id,
            'type_demande_id' => $this->type->id,
            'date_debut' => now()->addDays(5)->toDateString(),
            'date_fin' => now()->addDays(7)->toDateString(),
            'equipe_nombre' => 2,
            'description' => 'Inventaire',
        ]))->assertSessionHasNoErrors();

        $this->assertTrue(Notification::where('user_id', $this->observateur->id)->where('contenu', 'like', 'Nouvelle demande pour « Isalo »%suivre%')->exists());
    }

    public function test_un_admin_peut_nommer_quelqu_un_observateur(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $this->demandeur), ['role' => 'observateur', 'sites' => []])
            ->assertSessionHasNoErrors();

        $this->assertSame('observateur', $this->demandeur->fresh()->role);
    }

    // ── Signalements ──

    public function test_un_signalement_notifie_les_decideurs_du_site_et_le_demandeur(): void
    {
        $demande = $this->makeDemande();
        $validateurAilleurs = User::factory()->create(['role' => 'validateur']);
        $validateurAilleurs->sites()->attach($this->autreSite);

        $this->signaler($this->observateur, $demande)->assertSessionHasNoErrors();

        $signalement = Signalement::sole();
        $this->assertSame('pieces', $signalement->partie);
        $this->assertTrue($signalement->auteur->is($this->observateur));
        foreach ([$this->validateur, $this->admin] as $decideur) {
            $this->assertTrue(Notification::where('user_id', $decideur->id)->where('contenu', 'like', 'Nirina Suivi signale un problème%Pièces jointes%illisible%')->exists());
        }
        $this->assertFalse(Notification::where('user_id', $validateurAilleurs->id)->exists());

        // Le demandeur est prévenu sans le nom de l'auteur, et sa notification vise les pièces jointes
        $pourDemandeur = Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%signale un point à revoir%Pièces jointes%illisible%')->sole();
        $this->assertStringNotContainsString('Nirina', $pourDemandeur->contenu);
        $this->assertSame('pieces', $pourDemandeur->etape);
    }

    public function test_la_notification_de_signalement_mene_le_demandeur_a_la_partie_tant_que_le_dossier_est_modifiable(): void
    {
        $demande = $this->makeDemande();
        $demande->update(['statut_id' => Statut::where('code', 'a_completer')->value('id')]);

        $this->signaler($this->observateur, $demande)->assertSessionHasNoErrors();
        $notification = Notification::where('user_id', $this->demandeur->id)->sole();

        $this->actingAs($this->demandeur)
            ->post(route('notifications.read', $notification))
            ->assertRedirect(route('demandes.edit', ['demande' => $demande->id, 'etape' => 'pieces']));

        // Dossier en instruction : plus modifiable, la notification ouvre la fiche
        $demande->update(['statut_id' => Statut::where('code', 'en_analyse')->value('id')]);
        $this->actingAs($this->demandeur)
            ->post(route('notifications.read', $notification))
            ->assertRedirect(route('demandes.show', $demande));
    }

    public function test_les_validateurs_peuvent_signaler_mais_ni_le_demandeur_ni_un_autre_site(): void
    {
        $demande = $this->makeDemande();

        $this->signaler($this->validateur, $demande, ['partie' => 'sejour', 'message' => 'Dates à vérifier.'])->assertSessionHasNoErrors();
        $this->assertTrue(Notification::where('user_id', $this->admin->id)->where('contenu', 'like', 'Hery Rakoto signale%')->exists());
        $this->assertFalse(Notification::where('user_id', $this->validateur->id)->where('contenu', 'like', '%signale%')->exists());

        $validateurAilleurs = User::factory()->create(['role' => 'validateur']);
        $validateurAilleurs->sites()->attach($this->autreSite);
        $this->signaler($validateurAilleurs, $demande)->assertForbidden();
        $this->signaler($this->demandeur, $demande)->assertForbidden();
        $this->signaler($this->observateur, $demande, ['partie' => 'inconnue'])->assertSessionHasErrors('partie');
        $this->signaler($this->observateur, $demande, ['message' => ''])->assertSessionHasErrors('message');

        $this->assertSame(1, Signalement::count());
    }

    public function test_un_validateur_du_site_traite_un_signalement_et_l_observateur_est_prevenu(): void
    {
        $demande = $this->makeDemande();
        $this->signaler($this->observateur, $demande);
        $signalement = Signalement::sole();

        // L'observateur ne traite pas les signalements
        $this->actingAs($this->observateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['reponse' => 'Vu'])
            ->assertForbidden();

        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['reponse' => 'Complément demandé au demandeur.'])
            ->assertSessionHasNoErrors();

        $signalement->refresh();
        $this->assertNotNull($signalement->traite_le);
        $this->assertTrue($signalement->traitePar->is($this->validateur));
        $this->assertTrue(Notification::where('user_id', $this->observateur->id)->where('contenu', 'like', '%a été traité par Hery Rakoto%Complément demandé%')->exists());

        // Déjà traité : pas de seconde réponse
        $this->actingAs($this->admin)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['reponse' => 'Autre'])
            ->assertSessionHas('error');
        $this->assertSame('Complément demandé au demandeur.', $signalement->fresh()->reponse);
    }

    public function test_les_signalements_apparaissent_sur_le_dossier_et_les_tableaux_de_bord_mais_jamais_pour_le_demandeur(): void
    {
        $demande = $this->makeDemande('soumise');
        $this->signaler($this->observateur, $demande);

        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page
                ->has('signalements', 1)
                ->where('signalements.0.ouvert', true)
                ->where('signalements.0.partie_libelle', 'Pièces jointes')
                ->where('peutTraiterSignalements', true));

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('file.0.signalements', 1)->where('compteurs.signales', 1));

        $this->actingAs($this->observateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('signalements.0.reference', $demande->reference)->where('signalements.0.ouvert', true));

        $this->actingAs($this->demandeur)
            ->get(route('demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->missing('signalements'));
    }

    public function test_un_signalement_peut_renvoyer_le_dossier_pour_que_le_demandeur_le_corrige(): void
    {
        $demande = $this->makeDemande();
        $this->signaler($this->observateur, $demande);
        $signalement = Signalement::sole();

        // Avant : le demandeur est prévenu mais ne peut pas modifier un dossier en instruction
        $this->assertTrue(Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%l\'équipe vous renverra le dossier%')->exists());
        $this->actingAs($this->demandeur)->get(route('demandes.edit', $demande))->assertForbidden();

        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('peutDemanderComplement', true)
                ->where('signalements.0.partie_complement', 'piece_a_remplacer'));

        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), [
                'demander_complement' => true,
                'partie' => 'piece_a_remplacer',
                'reponse' => '',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message');

        // Le dossier passe « à compléter », historisé avec la partie et le problème signalé
        $demande->refresh();
        $this->assertSame('a_completer', $demande->statut->code);
        $historique = $demande->complementEnCours();
        $this->assertSame('piece_a_remplacer', $historique->partie);
        $this->assertSame('La copie du passeport est illisible.', $historique->commentaire);
        $this->assertTrue($historique->user->is($this->validateur));

        // Signalement traité, son auteur prévenu
        $signalement->refresh();
        $this->assertNotNull($signalement->traite_le);
        $this->assertStringContainsString('Complément demandé au demandeur (Pièce jointe à remplacer)', $signalement->reponse);
        $this->assertTrue(Notification::where('user_id', $this->observateur->id)->where('contenu', 'like', '%a été traité%Complément demandé%')->exists());

        // Le demandeur peut maintenant corriger : sa notification l'amène aux pièces jointes
        $notification = Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%doit être complété%')->sole();
        $this->assertSame('pieces', $notification->etape);
        $this->actingAs($this->demandeur)
            ->post(route('notifications.read', $notification))
            ->assertRedirect(route('demandes.edit', ['demande' => $demande->id, 'etape' => 'pieces']));
    }

    public function test_seul_un_decideur_peut_renvoyer_un_signalement_et_seulement_pendant_l_examen_du_dossier(): void
    {
        $demande = $this->makeDemande();
        $this->signaler($this->observateur, $demande);
        $signalement = Signalement::sole();
        $renvoi = ['demander_complement' => true, 'partie' => 'pieces'];

        // Partie inconnue des compléments, puis partie absente
        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), $renvoi)
            ->assertSessionHasErrors('partie');
        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['demander_complement' => true])
            ->assertSessionHasErrors('partie');

        // L'observateur ne décide pas
        $this->actingAs($this->observateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['demander_complement' => true, 'partie' => 'autre'])
            ->assertForbidden();

        // Dossier déjà validé : plus de renvoi possible, le signalement reste ouvert
        $demande->update(['statut_id' => Statut::where('code', 'validee')->value('id')]);
        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, $signalement]), ['demander_complement' => true, 'partie' => 'autre'])
            ->assertSessionHas('error');
        $this->assertNull($signalement->fresh()->traite_le);
        $this->assertSame('validee', $demande->fresh()->statut->code);
        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->where('peutDemanderComplement', false));
    }

    public function test_le_signalement_d_un_autre_dossier_ne_peut_pas_etre_traite_via_celui_ci(): void
    {
        $demande = $this->makeDemande();
        $autre = $this->makeDemande();
        $this->signaler($this->observateur, $autre);

        $this->actingAs($this->validateur)
            ->put(route('validateur.demandes.signalements.traiter', [$demande, Signalement::sole()]), ['reponse' => 'Vu'])
            ->assertNotFound();
    }

    public function test_les_signalements_survivent_a_la_suppression_de_leur_auteur(): void
    {
        $demande = $this->makeDemande();
        $this->signaler($this->observateur, $demande);

        $this->observateur->delete();

        $this->assertNull(Signalement::sole()->user_id);
    }
}
