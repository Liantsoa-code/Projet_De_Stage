<?php

namespace App\Http\Controllers;

use App\Http\Requests\DemandeRequest;
use App\Models\Demande;
use App\Models\Document;
use App\Models\HistoriqueStatut;
use App\Models\PeriodeSensible;
use App\Models\Site;
use App\Models\Statut;
use App\Models\TypeDemande;
use App\Support\AnalyseDemande;
use App\Support\DelaiDecision;
use App\Support\DemandeDossier;
use App\Support\DemandeNotifications;
use App\Support\DemandeStatutWorkflow;
use App\Support\PartieDossier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Espace demandeur. Les droits d'accès sont dans DemandePolicy, la validation dans DemandeRequest.
 */
class DemandeController extends Controller
{
    public function index(Request $request)
    {
        $statut = $request->string('statut')->toString();

        // Récupère uniquement les demandes de l'utilisateur connecté
        $demandes = Demande::where('user_id', Auth::id())
            ->with(['site:id,nom', 'typeDemande:id,libelle', 'statut:id,code,libelle'])
            ->when($statut !== '', fn ($q) => $q->whereHas('statut', fn ($s) => $s->where('code', $statut)))
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        // Nombre de demandes par statut, pour les onglets de filtre
        $compteurs = Demande::where('t_demandes.user_id', Auth::id())
            ->join('t_statuts', 't_statuts.id', '=', 't_demandes.statut_id')
            ->selectRaw('t_statuts.code as code, COUNT(*) as total')
            ->groupBy('t_statuts.code')
            ->pluck('total', 'code');

        return Inertia::render('Demandes/Index', [
            'demandes' => $demandes,
            'compteurs' => $compteurs,
            'filters' => ['statut' => $statut],
        ]);
    }

    public function show(Demande $demande)
    {
        Gate::authorize('view', $demande);

        $demande->load([
            'site:id,nom', 'typeDemande.documentsRequis', 'statut', 'documents',
            'historiqueStatuts' => fn ($q) => $q->orderBy('date_changement')->orderBy('id'),
            'historiqueStatuts.user:id,name,role',
            'historiqueStatuts.nouveauStatut',
        ]);

        // Dernière demande de complément, mise en avant tant que le dossier n'est pas renvoyé
        $complement = $demande->statut->code === 'a_completer'
            ? $demande->historiqueStatuts->last(fn ($h) => $h->nouveauStatut?->code === 'a_completer')
            : null;

        return Inertia::render('Demandes/Show', [
            'demande' => $demande,
            'complement' => $complement,
            // Partie à compléter et étape du formulaire où l'amène le bouton « Compléter le dossier »
            'complementPartie' => PartieDossier::libelleComplement($complement?->partie),
            'complementEtape' => PartieDossier::etape($complement?->partie),
            // Estimation de la décision sur la timeline, tant que le dossier est en instruction
            'delaiHabituel' => in_array($demande->statut->code, ['soumise', 'en_analyse'], true)
                ? DelaiDecision::habituelParSite()($demande->site_id)
                : null,
            'canEdit' => Gate::allows('update', $demande),
            'canDelete' => Gate::allows('delete', $demande),
            'canRetirer' => Gate::allows('retirer', $demande),
        ]);
    }

    public function create()
    {
        return Inertia::render('Demandes/Create', $this->formProps());
    }

    public function store(DemandeRequest $request)
    {
        $soumission = $request->estSoumission();
        $validated = $request->validated();
        $typeDemande = $request->typeDemande();

        $analyse = $this->analyse($validated, $soumission);

        // Période bloquante : la demande part en demande de dérogation, justification obligatoire.
        if ($erreur = $this->justificationManquante($analyse, $validated)) {
            return $erreur;
        }

        $demande = DB::transaction(function () use ($request, $validated, $typeDemande, $soumission, $analyse) {
            $statutInitial = $this->statutId($soumission ? 'soumise' : 'brouillon');

            $demande = Demande::create($this->champsProjet($validated, $typeDemande, $analyse, $soumission) + [
                'user_id' => Auth::id(),
                'statut_id' => $statutInitial,
                'date_soumission' => $soumission ? now() : null,
                'resultats_analyse' => $analyse['contraintes'], // Fige les résultats dans un JSON
            ]);

            $this->enregistrerCoordonnees($validated);
            DemandeDossier::syncDocuments($demande, $request, $typeDemande, $request->piecesReprises());

            // Un brouillon n'entre dans l'historique qu'au moment de sa soumission.
            if ($soumission) {
                $this->historiser($demande, null, $statutInitial);
            }

            return $demande;
        });

        if (! $soumission) {
            return redirect()->route('demandes.show', $demande)->with('message', 'Brouillon enregistré. Vous pourrez le compléter et le soumettre plus tard.');
        }

        DemandeNotifications::soumission($demande);

        return redirect()->route('demandes.show', $demande)->with('message', $demande->derogation ? 'Votre demande de dérogation a été transmise à Fanamby.' : 'Votre demande a été soumise avec succès.');
    }

    public function edit(Request $request, Demande $demande)
    {
        Gate::authorize('update', $demande);

        $demande->load(['documents', 'statut']);

        $complement = $demande->complementEnCours();

        // Étape ouverte d'emblée : celle demandée par le lien (notification d'un complément ou d'un
        // signalement), à défaut la partie à compléter
        $etape = $request->query('etape');

        return Inertia::render('Demandes/Create', $this->formProps($demande) + [
            'demande' => $demande,
            'complement' => $complement?->commentaire,
            'complementPartie' => PartieDossier::libelleComplement($complement?->partie),
            // Point à clarifier : un champ de réponse apparaît dans « Informations sur la demande »
            'clarificationDemandee' => $complement?->partie === 'clarification',
            'etapeInitiale' => in_array($etape, PartieDossier::ETAPES_FORMULAIRE, true)
                ? $etape
                : PartieDossier::etape($complement?->partie),
        ]);
    }

    public function update(DemandeRequest $request, Demande $demande)
    {
        $ancienStatut = $demande->statut;
        $renvoiComplement = $ancienStatut->code === 'a_completer';
        $soumission = $request->estSoumission();
        $validated = $request->validated();
        $typeDemande = $request->typeDemande();

        $analyse = $this->analyse($validated, $soumission, $demande->id);

        if ($erreur = $this->justificationManquante($analyse, $validated)) {
            return $erreur;
        }

        $statutChange = DB::transaction(function () use ($request, $demande, $validated, $typeDemande, $soumission, $renvoiComplement, $ancienStatut, $analyse) {
            // Verrou : une décision du validateur prise pendant la saisie ne doit pas être écrasée.
            $statutActuel = Demande::whereKey($demande->id)->lockForUpdate()->value('statut_id');
            if ((int) $statutActuel !== (int) $ancienStatut->id) {
                return true;
            }

            $champs = $this->champsProjet($validated, $typeDemande, $analyse, $soumission) + ['resultats_analyse' => $analyse['contraintes']];

            if ($renvoiComplement) {
                // Point à clarifier : la réponse du demandeur, saisie dans « Informations sur la demande »
                if ($demande->clarificationDemandee()) {
                    $champs['clarification'] = trim($validated['clarification']);
                }

                // Le dossier retourne directement en analyse chez le validateur.
                $champs['statut_id'] = $this->statutId('en_analyse');

                $this->historiser($demande, $ancienStatut->id, $champs['statut_id'],
                    trim($validated['message_complement'] ?? '') ?: 'Compléments fournis par le demandeur.');
            } elseif ($soumission) {
                $champs['statut_id'] = $this->statutId('soumise');
                $champs['date_soumission'] = now();

                $this->historiser($demande, $ancienStatut->id, $champs['statut_id']);
            }

            $demande->update($champs);
            $this->enregistrerCoordonnees($validated);
            DemandeDossier::syncDocuments($demande, $request, $typeDemande, $request->piecesReprises());

            return false;
        });

        if ($statutChange) {
            return redirect()->route('demandes.show', $demande)
                ->with('error', "Le statut de cette demande a changé entre-temps : vos modifications n'ont pas été enregistrées.");
        }

        $demande->refresh();

        if ($renvoiComplement) {
            DemandeNotifications::complementRenvoye($demande);

            return redirect()->route('demandes.show', $demande)->with('message', 'Votre dossier complété a été renvoyé pour examen.');
        }

        if ($soumission) {
            DemandeNotifications::soumission($demande);

            return redirect()->route('demandes.show', $demande)->with('message', $demande->derogation ? 'Votre demande de dérogation a été transmise à Fanamby.' : 'Votre demande a été soumise avec succès.');
        }

        return redirect()->route('demandes.show', $demande)->with('message', 'Brouillon mis à jour.');
    }

    public function destroy(Demande $demande)
    {
        Gate::authorize('delete', $demande);

        DemandeDossier::deleteDemande($demande);

        return redirect()->route('demandes.index')->with('message', 'Brouillon supprimé.');
    }

    /**
     * Le demandeur annule sa demande envoyée, avant toute décision : statut « Retirée », définitif.
     * Le motif facultatif est gardé dans l'historique et transmis aux décideurs du site.
     */
    public function retirer(Request $request, Demande $demande)
    {
        Gate::authorize('retirer', $demande);

        $motif = trim((string) ($request->validate(['motif' => 'nullable|string|max:1000'])['motif'] ?? ''));

        $retiree = DB::transaction(function () use ($demande, $motif) {
            // Verrou : une décision du validateur prise entre-temps l'emporte sur le retrait.
            $actuelle = Demande::whereKey($demande->id)->lockForUpdate()->firstOrFail();
            if (! DemandeStatutWorkflow::peutEtreRetiree($actuelle->statut)) {
                return false;
            }

            $statutId = $this->statutId('retiree');
            $this->historiser($actuelle, $actuelle->statut_id, $statutId, $motif !== '' ? $motif : null);
            $actuelle->update(['statut_id' => $statutId]);
            // Documents officiels éventuellement préparés : ils ne serviront plus
            $actuelle->documentsOfficiels()->delete();

            return true;
        });

        if (! $retiree) {
            return redirect()->route('demandes.show', $demande)
                ->with('error', 'Le statut de cette demande a changé entre-temps : elle ne peut plus être annulée.');
        }

        DemandeNotifications::retrait($demande->refresh(), $motif);

        return redirect()->route('demandes.show', $demande)->with('message', 'Votre demande a été annulée.');
    }

    /**
     * Champs de la demande saisis dans le formulaire (section II). La précision du type
     * n'est gardée que si le type de projet la demande (« Autre »).
     */
    private function champsProjet(array $validated, TypeDemande $typeDemande, array $analyse, bool $soumission): array
    {
        $motif = trim($validated['derogation_motif'] ?? '') ?: null;

        return [
            // Justification d'une demande de dérogation : gardée telle quelle dans un brouillon,
            // seulement si une période bloquante est relevée à l'envoi
            'derogation_motif' => ! $soumission || $analyse['bloquant'] ? $motif : null,
            'site_id' => $validated['site_id'],
            'type_demande_id' => $validated['type_demande_id'],
            'titre' => $validated['titre'] ?? null,
            'type_precision' => $typeDemande->precision_requise ? ($validated['type_precision'] ?? null) : null,
            'description' => $validated['description'] ?? null,
            'objectifs' => $validated['objectifs'] ?? null,
            'date_arrivee' => $validated['date_arrivee'] ?? null,
            'date_debut' => $validated['date_debut'] ?? null,
            'date_fin' => $validated['date_fin'] ?? null,
            'equipe_nombre' => $validated['equipe_nombre'] ?? 1,
            // AJOUT RAPIDE : nouveau champ enregistré à la création et à la modification (validé dans DemandeRequest)
            // 'materiel' => $validated['materiel'] ?? null,
        ];
    }

    /**
     * Sections I et V : les coordonnées saisies sont enregistrées sur le compte du demandeur
     * et reprises dans ses demandes suivantes.
     */
    private function enregistrerCoordonnees(array $validated): void
    {
        $coordonnees = array_intersect_key($validated, array_flip(Demande::COORDONNEES));

        if ($coordonnees) {
            Auth::user()->update($coordonnees);
        }
    }

    /**
     * Données communes aux formulaires de création et de modification.
     */
    private function formProps(?Demande $demande = null): array
    {
        return [
            'sites' => Site::withCount('photos as nb_photos')->get(),
            'types' => TypeDemande::with('documentsRequis:id,type_demande_id,libelle,reutilisable')->get(),
            // Section I pré-remplie avec le compte ; section V : engagements à accepter
            'demandeur' => Auth::user()->only(['name', 'email', ...Demande::COORDONNEES]),
            'engagements' => Demande::ENGAGEMENTS,
            // Pièces réutilisables déjà déposées dans un autre dossier, reprises d'office (id de pièce requise => fichier)
            'reutilisables' => DemandeDossier::piecesReutilisables(Auth::id(), $demande?->id)
                ->map(fn (Document $document) => [
                    'id' => $document->id,
                    'nom_fichier' => $document->nom_fichier,
                    'depose_le' => $document->created_at->toDateString(),
                    'reference' => $document->demande->reference,
                ]),
            // Périodes à venir, pour alerter le demandeur avant l'envoi
            'periodes' => PeriodeSensible::where('date_fin', '>=', now()->toDateString())
                ->orderBy('date_debut')
                ->get()
                ->map(fn (PeriodeSensible $p) => [
                    'id' => $p->id,
                    'site_id' => $p->site_id,
                    'date_debut' => $p->date_debut->toDateString(),
                    'date_fin' => $p->date_fin->toDateString(),
                    'niveau_restriction' => $p->niveau_restriction,
                    'description' => $p->description,
                ]),
            // AJOUT RAPIDE : nouvelle donnée envoyée au formulaire (prop à déclarer dans defineProps de Demandes/Create.vue)
            // 'materiels' => ['Drone', 'Trépied', 'Éclairage', 'Micro'],
        ];
    }

    /**
     * Analyse du séjour pendant la saisie (JSON), par le même moteur qu'à l'envoi.
     * L'id de la demande en cours de modification l'exclut de ses propres comparaisons.
     */
    public function analyser(Request $request)
    {
        $validated = $request->validate([
            'site_id' => 'required|integer|exists:t_sites,id',
            'date_debut' => 'required|date',
            'date_fin' => 'required|date|after_or_equal:date_debut',
            'equipe_nombre' => 'nullable|integer|min:1|max:1000',
            'demande_id' => 'nullable|integer',
        ]);

        return response()->json(AnalyseDemande::analyser($validated, Auth::id(), $validated['demande_id'] ?? null));
    }

    /**
     * Dates sur une période bloquante : la demande n'est plus refusée, elle part en demande de dérogation.
     * Le demandeur doit alors expliquer pourquoi ces dates sont indispensables.
     */
    private function justificationManquante(array $analyse, array $validated)
    {
        if (! $analyse['bloquant'] || trim($validated['derogation_motif'] ?? '') !== '') {
            return null;
        }

        return back()->withErrors(['derogation_motif' => 'Vos dates tombent pendant une période d\'interdiction : expliquez pourquoi elles sont indispensables pour demander une dérogation à Fanamby.']);
    }

    /**
     * Analyse du séjour, uniquement pour une soumission (le brouillon peut être incomplet).
     */
    private function analyse(array $validated, bool $soumission, ?int $demandeId = null): array
    {
        if (! $soumission) {
            return ['verdict' => null, 'bloquant' => false, 'contraintes' => []];
        }

        return AnalyseDemande::analyser($validated, Auth::id(), $demandeId);
    }

    /**
     * RG09 : tout changement de statut est conservé, y compris la soumission par le demandeur.
     */
    private function historiser(Demande $demande, ?int $ancienStatutId, int $nouveauStatutId, ?string $commentaire = null): void
    {
        HistoriqueStatut::create([
            'demande_id' => $demande->id,
            'user_id' => Auth::id(),
            'ancien_statut_id' => $ancienStatutId,
            'nouveau_statut_id' => $nouveauStatutId,
            'commentaire' => $commentaire,
            'date_changement' => now(),
        ]);
    }

    private function statutId(string $code): int
    {
        return Statut::where('code', $code)->value('id');
    }

    // AJOUT RAPIDE : nouvelle action du demandeur. Ajouter sa route dans routes/web.php
    // (Route::post('/demandes/{demande}/archiver', [DemandeController::class, 'archiver'])->name('demandes.archiver'))
    // et, si besoin, une règle « archiver » dans DemandePolicy.
    // public function archiver(Demande $demande)
    // {
    //     Gate::authorize('view', $demande);
    //
    //     $demande->update(['archivee' => true]);
    //
    //     return redirect()->route('demandes.index')->with('message', 'Demande archivée.');
    // }
}
