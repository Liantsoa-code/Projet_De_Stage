<?php

namespace App\Support;

use App\Models\Demande;
use App\Models\PeriodeSensible;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Base des tableaux de bord de l'instruction (StatsValidateur, StatsAdmin, StatsObservateur) :
 * dossiers en attente triés par urgence, compteurs et carte des sites.
 *
 * Les durées (délais, attentes, séjours) sont calculées en PHP, en jours calendaires.
 */
abstract class StatsInstruction
{
    /** Un dossier sans décision depuis plus de N jours est en retard. */
    public const JOURS_RETARD = 7;

    /** Un séjour qui commence dans N jours ou moins sans décision est imminent. */
    public const JOURS_IMMINENT = 14;

    /** Demandes prises en compte : hors brouillons, limitées aux sites du validateur. */
    protected Builder $base;

    /** Demandes de la base envoyées pendant la période choisie (toutes si aucune période). */
    protected Builder $recues;

    public function __construct(protected User $user, protected PeriodeStats $periode = new PeriodeStats())
    {
        $this->base = Demande::query()->horsBrouillon()->forStatsViewer($user);
        $this->recues = $periode->appliquer(clone $this->base, 't_demandes.date_soumission');
    }

    /**
     * Données envoyées à la page Dashboard.
     */
    abstract public function donnees(): array;

    /**
     * Dossiers soumis ou en analyse, triés par urgence :
     * séjours imminents (date d'arrivée la plus proche d'abord), puis retards (plus ancien d'abord), puis le reste.
     */
    protected function dossiersEnAttente(): Collection
    {
        $aujourdhui = today();

        return (clone $this->base)
            ->whereHas('statut', fn ($q) => $q->whereIn('code', ['soumise', 'en_analyse']))
            ->with(['user:id,name', 'site:id,nom', 'statut:id,code,libelle'])
            ->withCount(['signalements as signalements_ouverts' => fn ($q) => $q->whereNull('traite_le')])
            ->get(['id', 'user_id', 'site_id', 'statut_id', 'date_arrivee', 'date_debut', 'date_fin', 'date_soumission', 'created_at', 'resultats_analyse'])
            ->map(function (Demande $d) use ($aujourdhui) {
                // Urgence : jours avant l'arrivée de l'équipe sur le terrain
                $avant = $d->arrivee() ? DelaiDecision::joursEntre($aujourdhui, $d->arrivee()) : null;
                $attente = $d->date_soumission ? DelaiDecision::joursEntre($d->date_soumission, $aujourdhui) : 0;
                // Verdict de l'analyse figée à l'envoi : un conflit appelle un arbitrage du validateur
                $verdict = AnalyseDemande::verdict($d->resultats_analyse);

                return [
                    'id' => $d->id,
                    'reference' => $d->reference,
                    'demandeur' => $d->user?->name,
                    'site_id' => $d->site_id,
                    'site' => $d->site?->nom,
                    'statut' => $d->statut?->only(['code', 'libelle']),
                    'date_arrivee' => $d->arrivee()?->toDateString(),
                    'date_debut' => $d->date_debut?->toDateString(),
                    'date_fin' => $d->date_fin?->toDateString(),
                    'jours_avant' => $avant,
                    'attente' => $attente,
                    'imminent' => $avant !== null && $avant <= self::JOURS_IMMINENT,
                    'retard' => $attente > self::JOURS_RETARD,
                    'verdict' => $verdict,
                    'conflit' => $verdict === 'conflit',
                    // Période bloquante : demande de dérogation, à accepter ou non
                    'derogation' => $d->derogation,
                    'signalements' => $d->signalements_ouverts,
                ];
            })
            ->sortBy(fn ($d) => [
                $d['imminent'] ? 0 : ($d['retard'] ? 1 : 2),
                $d['imminent'] ? $d['jours_avant'] : -$d['attente'],
            ])
            ->values();
    }

    /**
     * Statistiques principales sur les demandes reçues pendant la période : en attente d'une décision
     * finale (soumises, en analyse ou chez le demandeur pour complément), validées, rejetées et retirées.
     * Reçues = en attente + validées + rejetées + retirées (tous les statuts hors brouillon).
     */
    protected function principales(): array
    {
        $parCode = (clone $this->recues)
            ->join('t_statuts', 't_statuts.id', '=', 't_demandes.statut_id')
            ->selectRaw('t_statuts.code as code, COUNT(*) as total')
            ->groupBy('t_statuts.code')
            ->pluck('total', 'code')
            ->map(fn ($n) => (int) $n);

        $nb = fn (string ...$codes) => collect($codes)->sum(fn ($code) => $parCode[$code] ?? 0);
        $decidees = $nb('validee', 'rejetee');

        return [
            'recues' => $parCode->sum(),
            // « dont N ce mois-ci » : seulement sans période choisie
            'recues_mois' => $this->periode->active() ? null
                : (clone $this->base)->where('t_demandes.date_soumission', '>=', now()->startOfMonth())->count(),
            'en_attente' => $nb('soumise', 'en_analyse', 'a_completer'),
            'chez_demandeur' => $nb('a_completer'),
            'validees' => $nb('validee'),
            'rejetees' => $nb('rejetee'),
            'retirees' => $nb('retiree'),
            // Sur les seuls dossiers décidés : les dossiers en attente ne font pas baisser le taux.
            'taux_validation' => $decidees > 0 ? (int) round($nb('validee') / $decidees * 100) : null,
            // AJOUT RAPIDE : nouvel indicateur des cartes du tableau de bord, lu par p.nom_indicateur
            // dans Dashboard/Partials/StatsPrincipales.vue. $nb('code', ...) additionne les demandes de ces statuts.
            // 'derogations' => (clone $this->recues)->whereNotNull('t_demandes.derogation_motif')->count(),
        ];
    }

    protected function compteurs(Collection $enAttente): array
    {
        return [
            'en_attente' => $enAttente->count(),
            'non_pris' => $enAttente->where('statut.code', 'soumise')->count(),
            'imminents' => $enAttente->where('imminent', true)->count(),
            'retards' => $enAttente->where('retard', true)->count(),
            'conflits' => $enAttente->where('conflit', true)->count(),
            'attente_demandeur' => (clone $this->base)->whereHas('statut', fn ($q) => $q->where('code', 'a_completer'))->count(),
            // Dossiers avec au moins un signalement ouvert
            'signales' => (clone $this->base)->whereHas('signalements', fn ($q) => $q->whereNull('traite_le'))->count(),
        ];
    }

    /**
     * Carte : sites affichés, charge de chacun et périodes sensibles pour le curseur de date.
     */
    protected function carte(Collection $enAttente): array
    {
        $colonnes = ['t_sites.id', 't_sites.nom', 't_sites.description', 't_sites.polygone_coordonnees', 't_sites.lien_photos'];
        $sites = ($this->user->role === 'validateur' ? $this->user->sites() : Site::query())
            ->select($colonnes)
            ->withCount('photos as nb_photos')
            ->get();

        return [
            'sites' => $sites,
            'charge_sites' => $enAttente->groupBy('site_id')->map(fn ($ds) => [
                'en_attente' => $ds->count(),
                'retards' => $ds->where('retard', true)->count(),
                'conflits' => $ds->where('conflit', true)->count(),
            ]),
            'periodes' => PeriodeSensible::whereIn('site_id', $sites->pluck('id'))
                ->where('date_fin', '>=', today()->toDateString())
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
        ];
    }
}
