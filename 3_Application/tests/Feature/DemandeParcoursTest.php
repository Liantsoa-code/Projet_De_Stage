<?php

namespace Tests\Feature;

use App\Mail\DemandeNotificationMail;
use App\Models\Demande;
use App\Models\Document;
use App\Models\HistoriqueStatut;
use App\Models\Notification;
use App\Models\PeriodeSensible;
use App\Models\Site;
use App\Models\Statut;
use App\Models\TypeDemande;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Brouillons, compléments, analyse des périodes, filtres et export.
 */
class DemandeParcoursTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;
    private TypeDemande $type;
    private int $protocoleId;
    private User $demandeur;
    private User $validateur;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();

        // « brouillon » et « a_completer » sont déjà insérés par la migration
        foreach (['soumise' => 'Soumise', 'en_analyse' => 'En analyse', 'validee' => 'Validée', 'rejetee' => 'Rejetée'] as $code => $libelle) {
            Statut::firstOrCreate(['code' => $code], ['libelle' => $libelle, 'description' => '']);
        }

        $this->site = Site::create(['nom' => 'Andasibe', 'description' => '', 'polygone_coordonnees' => []]);
        $this->type = TypeDemande::create(['libelle' => 'Recherche']);
        $this->protocoleId = $this->type->documentsRequis()->create(['libelle' => 'Protocole'])->id;
        $this->demandeur = User::factory()->create(['role' => 'demandeur', 'name' => 'Rova Demandeur']);
        $this->validateur = User::factory()->create(['role' => 'validateur']);
        $this->validateur->sites()->attach($this->site);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge($this->champsFormulaire($this->demandeur), [
            'site_id' => $this->site->id,
            'type_demande_id' => $this->type->id,
            'date_debut' => now()->addDays(5)->toDateString(),
            'date_fin' => now()->addDays(7)->toDateString(),
            'equipe_nombre' => 3,
            'description' => 'Inventaire de la faune',
            'doc_' . $this->protocoleId => UploadedFile::fake()->create('protocole.pdf', 100, 'application/pdf'),
        ], $overrides);
    }

    private function makeDemande(string $statut, array $attrs = []): Demande
    {
        return Demande::create(array_merge([
            'user_id' => $this->demandeur->id,
            'site_id' => $this->site->id,
            'type_demande_id' => $this->type->id,
            'description' => 'Test',
            'date_debut' => now()->addDays(10)->toDateString(),
            'date_fin' => now()->addDays(12)->toDateString(),
            'equipe_nombre' => 2,
            'statut_id' => Statut::where('code', $statut)->value('id'),
            'date_soumission' => $statut === 'brouillon' ? null : now(),
            'resultats_analyse' => [],
        ], $attrs));
    }

    // ── Tableau de bord demandeur ──

    public function test_le_tableau_de_bord_liste_les_demandes_en_attente_avec_le_dernier_commentaire_du_validateur(): void
    {
        $aCompleter = $this->makeDemande('a_completer');
        HistoriqueStatut::create([
            'demande_id' => $aCompleter->id,
            'user_id' => $this->validateur->id,
            'ancien_statut_id' => Statut::where('code', 'en_analyse')->value('id'),
            'nouveau_statut_id' => $aCompleter->statut_id,
            'commentaire' => "Joindre l'attestation d'assurance",
            'date_changement' => now(),
        ]);
        $this->makeDemande('brouillon');
        $this->makeDemande('validee', ['date_debut' => now()->addDays(3)->toDateString(), 'date_fin' => now()->addDays(6)->toDateString()]);
        $this->makeDemande('validee', ['date_debut' => now()->subDays(9)->toDateString(), 'date_fin' => now()->subDays(6)->toDateString()]);

        $this->actingAs($this->demandeur)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('en_cours', 2)
                ->has('sejours', 1)
                ->has('a_completer', 1)
                ->where('a_completer.0.dernier_commentaire', "Joindre l'attestation d'assurance")
            );
    }

    // ── Brouillons ──

    public function test_le_brouillon_n_exige_que_le_site_et_le_type(): void
    {
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), [
                'site_id' => $this->site->id,
                'type_demande_id' => $this->type->id,
                'action' => 'brouillon',
            ])
            ->assertSessionHasNoErrors();

        $demande = Demande::firstOrFail();
        $this->assertSame('brouillon', $demande->statut->code);
        $this->assertNull($demande->date_soumission);
        $this->assertNull($demande->date_debut);
        // Personne n'est prévenu tant que le brouillon n'est pas soumis
        $this->assertSame(0, Notification::count());
    }

    public function test_le_brouillon_est_invisible_pour_le_validateur(): void
    {
        $brouillon = $this->makeDemande('brouillon');
        Storage::put("demandes/{$brouillon->id}/p.pdf", 'x');
        $document = Document::create(['demande_id' => $brouillon->id, 'nom_fichier' => 'p.pdf', 'chemin' => "demandes/{$brouillon->id}/p.pdf", 'document_requis_id' => $this->protocoleId, 'type_document' => 'Protocole']);

        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.index'))
            ->assertInertia(fn (Assert $page) => $page->has('demandes.data', 0));

        $this->actingAs($this->validateur)->get(route('validateur.demandes.show', $brouillon))->assertNotFound();
        $this->actingAs($this->validateur)->get(route('documents.show', $document))->assertForbidden();
    }

    public function test_le_brouillon_peut_etre_soumis_plus_tard_en_reutilisant_la_piece_deposee(): void
    {
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload(['action' => 'brouillon']))
            ->assertSessionHasNoErrors();
        $demande = Demande::firstOrFail();
        $this->assertSame(1, $demande->documents()->count());

        // Soumission sans renvoyer la pièce déjà fournie
        $payload = $this->payload(['action' => 'soumettre', '_method' => 'put']);
        unset($payload['doc_' . $this->protocoleId]);

        $this->actingAs($this->demandeur)
            ->post(route('demandes.update', $demande), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('demandes.show', $demande));

        $demande->refresh();
        $this->assertSame('soumise', $demande->statut->code);
        $this->assertNotNull($demande->date_soumission);
        $this->assertTrue(Notification::where('user_id', $this->validateur->id)->where('demande_id', $demande->id)->exists());
    }

    public function test_seuls_les_brouillons_peuvent_etre_supprimes(): void
    {
        $brouillon = $this->makeDemande('brouillon');
        $soumise = $this->makeDemande('soumise');

        $this->actingAs($this->demandeur)->delete(route('demandes.destroy', $soumise))->assertForbidden();
        $this->actingAs($this->demandeur)->delete(route('demandes.destroy', $brouillon))->assertRedirect(route('demandes.index'));

        $this->assertModelMissing($brouillon);
        $this->assertModelExists($soumise);
    }

    public function test_une_demande_soumise_ne_peut_pas_etre_modifiee(): void
    {
        $soumise = $this->makeDemande('soumise');

        $this->actingAs($this->demandeur)->get(route('demandes.edit', $soumise))->assertForbidden();
    }

    // ── Compléments ──

    public function test_aller_retour_d_un_complement(): void
    {
        $demande = $this->makeDemande('en_analyse');
        $Acompleter = Statut::where('code', 'a_completer')->firstOrFail();

        // 1. Le validateur demande un complément
        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), [
                'statut_id' => $Acompleter->id,
                'commentaire' => 'Merci de joindre le protocole signé.',
                'partie' => 'piece_manquante',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('a_completer', $demande->fresh()->statut->code);
        $this->assertTrue(Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%complété%')->exists());

        // 2. Le demandeur voit la demande de complément et renvoie son dossier
        $this->actingAs($this->demandeur)
            ->get(route('demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEdit', true)
                ->where('complement.commentaire', 'Merci de joindre le protocole signé.'));

        $this->actingAs($this->demandeur)
            ->post(route('demandes.update', $demande), $this->payload([
                '_method' => 'put',
                'message_complement' => 'Protocole signé ajouté.',
            ]))
            ->assertSessionHasNoErrors();

        // 3. Retour en analyse, historisé, validateur prévenu
        $this->assertSame('en_analyse', $demande->fresh()->statut->code);
        $this->assertTrue(HistoriqueStatut::where('demande_id', $demande->id)
            ->where('user_id', $this->demandeur->id)
            ->where('commentaire', 'Protocole signé ajouté.')
            ->exists());
        $this->assertTrue(Notification::where('user_id', $this->validateur->id)->where('contenu', 'like', '%a complété son dossier%')->exists());
    }

    public function test_un_changement_de_statut_previent_par_email_le_demandeur_et_l_equipe_mais_pas_le_decideur(): void
    {
        Mail::fake();
        $collegue = User::factory()->create(['role' => 'validateur']);
        $collegue->sites()->attach($this->site);
        $autreSite = User::factory()->create(['role' => 'validateur']);
        $admin = User::factory()->create(['role' => 'admin']);
        $demande = $this->makeDemande('soumise');

        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), [
                'statut_id' => Statut::where('code', 'en_analyse')->value('id'),
                'commentaire' => 'Pièces reçues, examen en cours.',
            ])
            ->assertSessionHasNoErrors();

        Mail::assertQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($this->demandeur->email)
            && $mail->lien === route('demandes.show', $demande));
        Mail::assertQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($collegue->email)
            && $mail->lien === route('validateur.demandes.show', $demande)
            && str_contains($mail->contenu, '#'.$demande->id));
        Mail::assertQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($admin->email));
        Mail::assertNotQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($this->validateur->email));
        Mail::assertNotQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($autreSite->email));
        $this->assertTrue(Notification::where('user_id', $collegue->id)->where('demande_id', $demande->id)->exists());
    }

    public function test_la_soumission_alerte_les_validateurs_du_site_et_les_admins(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $autreSite = User::factory()->create(['role' => 'validateur']);

        $this->actingAs($this->demandeur)->post(route('demandes.store'), $this->payload())->assertSessionHasNoErrors();
        $demande = Demande::firstOrFail();

        foreach ([$this->validateur, $admin] as $decideur) {
            $this->assertTrue(Notification::where('user_id', $decideur->id)->where('demande_id', $demande->id)->where('contenu', 'like', 'Nouvelle demande%')->exists());
            Mail::assertQueued(DemandeNotificationMail::class, fn ($mail) => $mail->hasTo($decideur->email)
                && $mail->lien === route('validateur.demandes.show', $demande));
        }
        $this->assertFalse(Notification::where('user_id', $autreSite->id)->exists());
    }

    public function test_le_complement_nomme_la_partie_et_sa_notification_ouvre_cette_etape(): void
    {
        $demande = $this->makeDemande('en_analyse');
        $aCompleter = Statut::where('code', 'a_completer')->value('id');

        // La partie à compléter est obligatoire pour un complément
        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), ['statut_id' => $aCompleter, 'commentaire' => 'Pièce floue.'])
            ->assertSessionHasErrors('partie');

        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), [
                'statut_id' => $aCompleter,
                'commentaire' => 'La copie du passeport est floue.',
                'partie' => 'piece_a_remplacer',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('piece_a_remplacer', HistoriqueStatut::where('demande_id', $demande->id)->latest('id')->value('partie'));
        $notification = Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%Pièce jointe à remplacer%')->sole();
        $this->assertSame('pieces', $notification->etape);

        // La notification amène le demandeur à l'étape des pièces du formulaire
        $this->actingAs($this->demandeur)
            ->post(route('notifications.read', $notification))
            ->assertRedirect(route('demandes.edit', ['demande' => $demande->id, 'etape' => 'pieces']));

        $this->actingAs($this->demandeur)
            ->get(route('demandes.edit', ['demande' => $demande->id, 'etape' => 'pieces']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('etapeInitiale', 'pieces')
                ->where('complementPartie', 'Pièce jointe à remplacer'));

        // Sans lien, la page s'ouvre aussi sur la partie à compléter
        $this->actingAs($this->demandeur)
            ->get(route('demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->where('complementEtape', 'pieces'));
    }

    public function test_un_point_a_preciser_ajoute_une_reponse_obligatoire_a_l_etape_projet(): void
    {
        $demande = $this->makeDemande('en_analyse');

        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), [
                'statut_id' => Statut::where('code', 'a_completer')->value('id'),
                'commentaire' => 'Combien de jours de tournage en forêt ?',
                'partie' => 'clarification',
            ])
            ->assertSessionHasNoErrors();

        // La notification ouvre « Informations sur la demande », où le champ de réponse apparaît
        $this->assertSame('projet', Notification::where('user_id', $this->demandeur->id)->latest('id')->value('etape'));
        $this->actingAs($this->demandeur)
            ->get(route('demandes.edit', $demande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('clarificationDemandee', true)
                ->where('etapeInitiale', 'projet')
                ->where('complement', 'Combien de jours de tournage en forêt ?'));

        // Réponse obligatoire pour renvoyer le dossier
        $this->actingAs($this->demandeur)
            ->post(route('demandes.update', $demande), $this->payload(['_method' => 'put']))
            ->assertSessionHasErrors('clarification');
        $this->assertSame('a_completer', $demande->fresh()->statut->code);

        $this->actingAs($this->demandeur)
            ->post(route('demandes.update', $demande), $this->payload(['_method' => 'put', 'clarification' => 'Trois jours, du lever au coucher du soleil.']))
            ->assertSessionHasNoErrors();

        $demande->refresh();
        $this->assertSame('en_analyse', $demande->statut->code);
        $this->assertSame('Trois jours, du lever au coucher du soleil.', $demande->clarification);
    }

    // ── Durée maximale ──

    public function test_une_demande_ne_peut_pas_durer_plus_de_six_mois_apres_l_arrivee(): void
    {
        $arrivee = now()->addDays(3);
        $payload = fn ($fin) => $this->payload([
            'date_arrivee' => $arrivee->toDateString(),
            'date_fin' => $fin->toDateString(),
        ]);

        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $payload($arrivee->copy()->addMonthsNoOverflow(6)->addDay()))
            ->assertSessionHasErrors('date_fin');
        $this->assertSame(0, Demande::count());

        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $payload($arrivee->copy()->addMonthsNoOverflow(6)))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Demande::count());
    }

    // ── Arrivée sur le terrain ──

    public function test_l_arrivee_est_obligatoire_et_ne_peut_pas_suivre_le_debut_des_activites(): void
    {
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload(['date_arrivee' => '']))
            ->assertSessionHasErrors('date_arrivee');

        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload(['date_arrivee' => now()->addDays(6)->toDateString()]))
            ->assertSessionHasErrors('date_arrivee');
        $this->assertSame(0, Demande::count());

        // Arrivée deux jours avant les activités (début à J+5)
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload(['date_arrivee' => now()->addDays(3)->toDateString()]))
            ->assertSessionHasNoErrors();
        $demande = Demande::firstOrFail();
        $this->assertSame(now()->addDays(3)->toDateString(), $demande->date_arrivee->toDateString());
        $this->assertSame(now()->addDays(5)->toDateString(), $demande->date_debut->toDateString());
    }

    public function test_la_file_du_validateur_compte_les_jours_avant_l_arrivee_sur_site(): void
    {
        // Arrivée dans 2 jours, activités dans 10 jours : le dossier est imminent
        $demande = $this->makeDemande('soumise', [
            'date_arrivee' => now()->addDays(2)->toDateString(),
            'date_debut' => now()->addDays(10)->toDateString(),
            'date_fin' => now()->addDays(12)->toDateString(),
        ]);

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('file.0.id', $demande->id)
                ->where('file.0.jours_avant', 2)
                ->where('file.0.imminent', true));
    }

    // ── Analyse des périodes sensibles ──

    public function test_la_soumission_enregistre_le_chevauchement_d_attention_et_transforme_le_bloquant_en_derogation(): void
    {
        PeriodeSensible::create([
            'site_id' => $this->site->id,
            'date_debut' => now()->addDays(6)->toDateString(),
            'date_fin' => now()->addDays(20)->toDateString(),
            'description' => 'Nidification',
            'niveau_restriction' => 'avertissement',
        ]);

        $this->actingAs($this->demandeur)->post(route('demandes.store'), $this->payload())->assertSessionHasNoErrors();
        $this->assertCount(1, Demande::firstOrFail()->resultats_analyse);

        PeriodeSensible::create([
            'site_id' => $this->site->id,
            'date_debut' => now()->addDays(30)->toDateString(),
            'date_fin' => now()->addDays(40)->toDateString(),
            'description' => 'Fermeture',
            'niveau_restriction' => 'bloquant',
        ]);

        $dates = [
            'date_debut' => now()->addDays(35)->toDateString(),
            'date_fin' => now()->addDays(45)->toDateString(),
        ];

        // Sans justification, la demande de dérogation n'est pas envoyée
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload($dates))
            ->assertSessionHasErrors('derogation_motif');
        $this->assertSame(1, Demande::count());

        // Avec justification, elle est transmise à Fanamby comme demande de dérogation
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload($dates + ['derogation_motif' => 'Seule période de floraison.']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', 'Votre demande de dérogation a été transmise à Fanamby.');

        $derogation = Demande::latest('id')->firstOrFail();
        $this->assertSame('soumise', $derogation->statut->code);
        $this->assertTrue($derogation->derogation);
        $this->assertSame('Seule période de floraison.', $derogation->derogation_motif);
        $this->assertFalse(Demande::oldest('id')->firstOrFail()->derogation);

        $this->assertTrue(Notification::where('user_id', $this->demandeur->id)->where('contenu', 'like', '%demande de dérogation%')->exists());
        $this->assertTrue(Notification::where('user_id', $this->validateur->id)->where('contenu', 'like', 'Demande de dérogation%')->exists());

        // Un validateur du site peut l'accepter : la condition de dérogation figure dans l'autorisation
        $this->actingAs($this->validateur)->post(route('validateur.demandes.update-statut', $derogation), [
            'statut_id' => Statut::where('code', 'en_analyse')->value('id'),
            'commentaire' => 'Pris en charge.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->validateur)->post(route('validateur.demandes.documents.generer', $derogation))->assertSessionHasNoErrors();
        $this->actingAs($this->validateur)->post(route('validateur.demandes.update-statut', $derogation), [
            'statut_id' => Statut::where('code', 'validee')->value('id'),
            'commentaire' => 'Dérogation accordée.',
            'signature' => $this->validateur->name,
        ])->assertSessionHasNoErrors();

        $this->assertSame('validee', $derogation->fresh()->statut->code);
        $conditions = $derogation->documentsOfficiels()->where('type', 'autorisation')->value('contenu');
        $this->assertStringContainsString('Accès accordé par dérogation', json_encode($conditions, JSON_UNESCAPED_UNICODE));
    }

    public function test_la_justification_de_derogation_est_abandonnee_quand_les_dates_ne_bloquent_plus(): void
    {
        $this->actingAs($this->demandeur)
            ->post(route('demandes.store'), $this->payload(['derogation_motif' => 'Texte resté d\'un essai.']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', 'Votre demande a été soumise avec succès.');

        $demande = Demande::firstOrFail();
        $this->assertFalse($demande->derogation);
        $this->assertNull($demande->derogation_motif);
    }

    public function test_le_formulaire_recoit_les_periodes_sensibles_a_venir(): void
    {
        PeriodeSensible::create(['site_id' => $this->site->id, 'date_debut' => now()->subDays(20)->toDateString(), 'date_fin' => now()->subDays(10)->toDateString(), 'description' => 'Passée', 'niveau_restriction' => 'bloquant']);
        PeriodeSensible::create(['site_id' => $this->site->id, 'date_debut' => now()->addDays(10)->toDateString(), 'date_fin' => now()->addDays(20)->toDateString(), 'description' => 'À venir', 'niveau_restriction' => 'bloquant']);

        $this->actingAs($this->demandeur)
            ->get(route('demandes.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('periodes', 1)
                ->where('periodes.0.description', 'À venir'));
    }

    // ── Annulation par le demandeur (statut « Retirée ») ──

    public function test_le_demandeur_peut_retirer_une_demande_envoyee_avec_un_motif(): void
    {
        Mail::fake();
        $demande = $this->makeDemande('en_analyse');

        $this->actingAs($this->demandeur)
            ->get(route('demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->where('canRetirer', true));

        $this->actingAs($this->demandeur)
            ->post(route('demandes.retirer', $demande), ['motif' => 'Tournage reporté à l\'an prochain.'])
            ->assertRedirect(route('demandes.show', $demande))
            ->assertSessionHas('message');

        $this->assertSame('retiree', $demande->fresh()->statut->code);
        $this->assertTrue(HistoriqueStatut::where('demande_id', $demande->id)->where('commentaire', 'Tournage reporté à l\'an prochain.')->exists());
        $this->assertTrue(Notification::where('user_id', $this->validateur->id)->where('contenu', 'like', '%a annulé sa demande%reporté%')->exists());

        // Statut définitif : plus de retrait, de modification ni de décision
        $this->actingAs($this->demandeur)->post(route('demandes.retirer', $demande))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('demandes.edit', $demande))->assertForbidden();
        $this->actingAs($this->validateur)
            ->post(route('validateur.demandes.update-statut', $demande), [
                'statut_id' => Statut::where('code', 'validee')->value('id'),
                'commentaire' => 'OK',
            ]);
        $this->assertSame('retiree', $demande->fresh()->statut->code);
    }

    public function test_le_retrait_est_limite_a_l_auteur_et_aux_demandes_non_decidees(): void
    {
        foreach (['brouillon', 'validee', 'rejetee'] as $statut) {
            $this->actingAs($this->demandeur)->post(route('demandes.retirer', $this->makeDemande($statut)))->assertForbidden();
        }

        $demande = $this->makeDemande('soumise');
        $this->actingAs(User::factory()->create(['role' => 'demandeur']))->post(route('demandes.retirer', $demande))->assertForbidden();
        $this->actingAs($this->validateur)->post(route('demandes.retirer', $demande))->assertForbidden();
        $this->assertSame('soumise', $demande->fresh()->statut->code);
    }

    // ── Filtres, pagination, export ──

    public function test_la_liste_du_validateur_est_filtree_et_paginee(): void
    {
        $this->makeDemande('soumise');
        $this->makeDemande('validee');
        $autre = User::factory()->create(['role' => 'demandeur', 'name' => 'Hery Autre']);
        $this->makeDemande('soumise', ['user_id' => $autre->id]);

        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.index', ['statut' => 'soumise', 'q' => 'Hery']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('demandes.data', 1)
                ->where('demandes.data.0.user.name', 'Hery Autre')
                ->where('demandes.total', 1));
    }

    public function test_la_liste_du_validateur_accepte_plusieurs_statuts(): void
    {
        $this->makeDemande('en_analyse');
        $this->makeDemande('validee');
        $this->makeDemande('soumise');

        $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.index', ['statut' => ['en_analyse', 'validee']]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('demandes.total', 2)
                ->where('filters.statut', ['en_analyse', 'validee']));
    }

    public function test_l_export_csv_contient_les_lignes_filtrees(): void
    {
        $this->makeDemande('validee');
        $this->makeDemande('rejetee');
        $this->makeDemande('brouillon');

        $response = $this->actingAs($this->validateur)
            ->get(route('validateur.demandes.export', ['statut' => 'validee']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));

        $lignes = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertCount(2, $lignes); // en-tête + 1 demande validée
        $this->assertStringContainsString('Demandeur', $lignes[0]);
        $this->assertStringContainsString('Validée', $lignes[1]);
    }

    public function test_le_demandeur_ne_peut_pas_exporter(): void
    {
        $this->actingAs($this->demandeur)->get(route('validateur.demandes.export'))->assertForbidden();
    }

    public function test_l_admin_recherche_des_sites(): void
    {
        Site::create(['nom' => 'Ranomafana', 'description' => '', 'polygone_coordonnees' => []]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.sites.index', ['q' => 'ranoma']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('sites.data', 1)
                ->where('sites.data.0.nom', 'Ranomafana'));
    }

    // ── Référence officielle et limite d'envois ──

    public function test_la_reference_est_calculee_par_le_serveur_pour_les_pages_et_le_tableau_de_bord(): void
    {
        $demande = $this->makeDemande('soumise');
        $attendue = sprintf('FNB-%s-%04d', $demande->created_at->format('Y'), $demande->id);

        $this->actingAs($this->demandeur)
            ->get(route('demandes.show', $demande))
            ->assertInertia(fn (Assert $page) => $page->where('demande.reference', $attendue));

        $this->actingAs($this->validateur)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('file.0.reference', $attendue));
    }

    public function test_les_soumissions_de_demandes_sont_limitees_en_frequence(): void
    {
        $brouillon = ['site_id' => $this->site->id, 'type_demande_id' => $this->type->id, 'action' => 'brouillon'];

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($this->demandeur)->post(route('demandes.store'), $brouillon)->assertSessionHasNoErrors();
        }

        // Au-delà de 20 envois dans la minute : retour au formulaire avec un message, rien n'est enregistré
        $this->actingAs($this->demandeur)
            ->from(route('demandes.create'))
            ->post(route('demandes.store'), $brouillon)
            ->assertRedirect(route('demandes.create'))
            ->assertSessionHas('error');

        $this->assertSame(20, Demande::count());
    }

    // AJOUT RAPIDE : nouveau test, lancé seul par php artisan test --filter=test_le_materiel_est_enregistre
    // Le nom commence par test_ ; payload() fournit un dossier complet prêt à soumettre, à compléter par ses changements.
    // public function test_le_materiel_est_enregistre(): void
    // {
    //     $this->actingAs($this->demandeur)
    //         ->post(route('demandes.store'), $this->payload(['materiel' => 'Drone, trépied']))
    //         ->assertSessionHasNoErrors();
    //
    //     $this->assertSame('Drone, trépied', Demande::first()->materiel);
    // }
}
