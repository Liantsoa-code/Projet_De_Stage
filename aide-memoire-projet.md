# Aide-mémoire de projet — Plateforme FANAMBY

**Projet :** Plateforme d'accès aux aires protégées (Association FANAMBY)
**Stack :** Laravel 13 · Inertia 2 · Vue 3 (`<script setup>`) · Tailwind 3 · MySQL/MariaDB (XAMPP) · Chart.js · DomPDF · PhpWord
**Date :** 17/11/2026 — chemins relatifs à `3_Application/`

> Interface = « aire protégée » ; code = `Site` (`t_sites`, `site_id`, `admin.sites.*`). **Toutes les tables commencent par `t_`.**

---

## 1. Carte de flux et de données

### 1.1 Trajet d'une requête (exemple : liste des périodes sensibles)

```
[Navigateur]   URL : /admin/periode-sensibles
     ▼
[Routeur]      routes/web.php   groupe middleware(['auth','can:is-admin'])->prefix('admin')->name('admin.')
     ▼                          Route::resource('periode-sensibles', PeriodeSensibleController::class)
[Contrôleur]   app/Http/Controllers/Admin/PeriodeSensibleController@index
     ▼         validation : $request->validate() ou app/Http/Requests/*Request.php
     ▼         droits      : app/Policies/DemandePolicy.php  (Gate::authorize('suivre', $demande))
[Service]      app/Support/  (AnalyseDemande, Stats*, DecisionDemande, DelaiDecision…)
     ▼
[Modèle]       app/Models/PeriodeSensible.php   ($table = 't_periode_sensibles')
     ▼
[BDD]          t_periode_sensibles (+ t_sites)
     ▼
[Vue]          Inertia::render('Admin/PeriodeSensibles/Index', [...])
               → resources/js/Pages/Admin/PeriodeSensibles/Index.vue  (dans <AuthenticatedLayout>)
```

| Rôle | Chemin |
|---|---|
| Routes | `routes/web.php` (auth : `routes/auth.php`, commandes : `routes/console.php`) |
| Contrôleurs | `app/Http/Controllers/` · `Admin/` · `Validateur/` |
| Validation | `app/Http/Requests/` (`DemandeRequest`, `DecisionRequest`…) |
| Règles métier / stats | `app/Support/` (`AnalyseDemande`, `StatsAdmin`, `StatsInstruction`, `DelaiDecision`) |
| Droits | `app/Providers/AppServiceProvider.php` (gates) · `app/Policies/DemandePolicy.php` |
| Modèles | `app/Models/` |
| Pages / composants | `resources/js/Pages/` · `resources/js/Components/` · menu : `resources/js/Layouts/AuthenticatedLayout.vue` |
| JS utilitaire | `resources/js/utils/` (`statut.js`, `analyse.js`) · `resources/js/composables/useListFilters.js` |
| Gabarits PDF / mail | `resources/views/pdf/*.blade.php` · `resources/views/mail/` |
| Migrations / données | `database/migrations/` · `database/donnees_test.sql` · `database/schema.dbml` |
| Configuration | `.env` (DB_DATABASE=projet_stage) · `config/` |
| CSS | `resources/css/app.css` (classes `glass-table`, `gf-input`, `btn-accent`…) |

### 1.2 Schéma de données

```
t_users 1──N t_demandes N──1 t_sites            (site : delete RESTRICT)
               │ N──1 t_type_demandes 1──N t_documents_requis, t_regles_specifiques
               │ N──1 t_statuts   (code : brouillon, soumise, en_analyse, a_completer, validee, rejetee, retiree)
               ├─1──N t_documents            (document_requis_id → t_documents_requis, set null)
               ├─1──N t_historique_statuts   (ancien_statut_id / nouveau_statut_id → t_statuts, user_id)
               ├─1──N t_signalements         (user_id, traite_par → t_users)
               ├─1──N t_documents_officiels  (genere_par → t_users)
               └─1──N t_notifications        (user_id → t_users)
t_users N──N t_sites   via t_site_user  (aires assignées à un validateur)
t_sites 1──N t_periode_sensibles, t_conditions_site, t_photos_site
Indépendantes : t_modeles_reference, t_documents_reference (page Références)
```

**Champs à ne pas oublier :**
- Statut = **clé étrangère** `statut_id` → filtrer par `whereHas('statut', fn ($q) => $q->where('code', 'validee'))`, jamais par libellé.
- `t_users.role` = enum `demandeur | validateur | admin | observateur` (changer l'enum = migration `->change()`).
- `date_arrivee` peut être null → toujours `$d->arrivee()` (sinon `date_debut`). `date_soumission` null = brouillon.
- `resultats_analyse` = JSON (`$casts` array). `reference` FNB-AAAA-NNNN **calculée** (accesseur), pas en base.
- Stats : toujours exclure les brouillons → `Demande::query()->horsBrouillon()->forStatsViewer($user)`.
- Pas de soft delete. Date de décision = `t_historique_statuts.date_changement`.

---

## 2. ⚑ Index inversé — « Je veux… donc je touche… »

| # | Je veux… | Fichiers à toucher, **dans l'ordre** | Piège / à ne pas oublier |
|---|---|---|---|
| 1 | Ajouter un champ | `php artisan make:migration ajouter_x_demandes` (`Schema::table`, `->nullable()->after('…')`) → `php artisan migrate` → modèle `$fillable` (+ `$casts` si date/JSON) → règle dans `…Request::rules()` ou `valider()` → `Create.vue`/`Edit.vue` : clé dans `useForm({...})` + champ + `<InputError>` → `Index.vue`/`Show.vue` → `schema.dbml` + colonnes de l'INSERT de `donnees_test.sql` | `nullable` ou `default` sinon les lignes existantes cassent. Clé absente de `useForm` = jamais envoyée. Absent du `$fillable` = ignoré sans erreur |
| 2 | Écran de liste | `web.php` (route + `->name()`) → contrôleur `index()` (`->paginate(15)->withQueryString()`) → `Inertia::render('Dossier/Index', …)` → `Pages/Dossier/Index.vue` (`glass-table`, `<Pagination>`, ligne `table-empty`) → menu (#9) | Le nom passé à `render` = chemin sous `Pages/`, **sensible à la casse** |
| 3 | Filtre / recherche | contrôleur : `->when($x, fn ($q) => …)` + renvoyer `'filters' => …` → `Index.vue` : clé dans `useListFilters(route, {…})` + champ dans `.filter-bar` | Instruction : modifier `filteredQuery()` → l'export CSV suit tout seul. Choix multiple = tableau : `$request->collect('x')` ; case à cocher : `$request->boolean('x')` |
| 4 | Tri (**absent du projet**) | contrôleur : `$tri = match ($request->input('tri')) {'date' => 'created_at', 'site' => 'site_id', default => 'created_at'}` → `->orderBy($tri, 'desc')` → `'tri'` dans `filters` + `useListFilters` → `<select v-model="filters.tri">` | Jamais `orderBy($request->input(...))` direct (liste blanche obligatoire) |
| 5 | Règle de validation | `app/Http/Requests/DemandeRequest.php` `rules()` + `messages()` (FR) ; admin : `valider()` du contrôleur ; miroir front `Demandes/Create.vue` `erreursEtape` | Le message s'affiche via `form.errors.champ`. Date : `after_or_equal:date_debut` |
| 6 | Relation entre entités | migration `foreignId('x_id')->constrained('t_x')->cascadeOnDelete()` → enfant `belongsTo`, parent `hasMany` → contrôleur `->with('x:id,nom')` | `constrained()` avec le nom **préfixé `t_`**. N-N : table pivot `t_a_b` + `belongsToMany(X::class, 't_a_b')` |
| 7 | Calcul / règle métier | analyse : `app/Support/AnalyseDemande.php` **et** `resources/js/utils/analyse.js` (verdict) ; stats : `Stats*.php` ; délais : `DelaiDecision.php` ; seuils = constantes (`JOURS_RETARD=7`, `OBJECTIF_JOURS=15`) | Règles écrites **deux fois** (PHP + JS). Relancer `php artisan donnees:test` pour réanalyser ; `AnalyseDemandeTest` |
| 8 | Rôle ou permission | `AppServiceProvider::boot` `Gate::define()` → `web.php` `middleware('can:ma-gate')` → règle fine : méthode dans `DemandePolicy` + `Gate::authorize('x', $demande)` → menu (`user.role`) | Nouveau rôle = migration de l'enum `role` + `DashboardController` (`match`) + `ROLE_LABELS` |
| 9 | Entrée de menu | `AuthenticatedLayout.vue` → `navGroups` : `{ label, route: 'admin.x.index', match: ['admin.x.*'], icon: 'stack' }` | L'icône doit exister dans `Components/Icon.vue` (sinon vide) |
| 10 | Export CSV | `web.php` : route `…/export` **avant** `…/{demande}` → méthode `export()` (`streamDownload`, BOM, `;`) → lien `<a :href="route(...)">` | `<a>` et non `<Link>` (Inertia attend du JSON). Colonne ajoutée = en-tête **et** ligne dans le même ordre |
| 11 | Export PDF | gabarit `resources/views/pdf/x.blade.php` → `Pdf::loadView('pdf.x', $donnees)->stream('x.pdf')` → route GET dans le groupe `auth` → `<a>` | CSS simple (DomPDF ignore flex/grid). Droits via policy |
| 12 | Upload de fichier | validation `'file\|mimes:pdf,jpg\|max:20480'` → `$file->store('demandes/'.$id)` (disque privé) → front `form.post(url, { forceFormData: true })` | Modification avec fichier : **POST + `_method: 'put'`** (PHP ne lit pas un PUT multipart) |
| 13 | Format / libellé | dates : `formatDate()` (`utils/statut.js`) ; badge : `statutBadgeClass(code)` ; libellé statut = `t_statuts.libelle` ; référence `demande.reference` | Ne pas écrire « site » dans l'interface |
| 14 | Indicateur de tableau de bord | `app/Support/Stats{Admin,Validateur,…}.php` `donnees()` → `Pages/Dashboard/Partials/Espace{Role}.vue` (props) | Partir de `(clone $this->base)` : sans `clone`, les filtres s'empilent |
| 15 | Nouveau statut / transition | migration (INSERT `t_statuts`) → `app/Support/DemandeStatutWorkflow.php` → `utils/statut.js` `BADGES` → tests | `isTerminal()` verrouille la décision |

---

## 3. ⚑ Chaîne de référence — CRUD « Périodes sensibles »

### 3.1 Route (`routes/web.php`, groupe admin)
```php
Route::middleware(['auth', 'can:is-admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::resource('<<entites-tiret>>', <<Entite>>Controller::class)->except(['show']);
});
```

### 3.2 Contrôleur (`app/Http/Controllers/Admin/<<Entite>>Controller.php`)
```php
public function index(Request $request) {
    $siteIds = $request->collect('site_id')->filter(fn ($v) => is_scalar($v) && $v !== '')->map(fn ($v) => (string) $v)->values()->all();
    $items = <<Entite>>::with('site:id,nom')
        ->when($siteIds, fn ($q) => $q->whereIn('site_id', $siteIds))
        ->orderBy('date_debut')->paginate(15)->withQueryString();
    return Inertia::render('Admin/<<Entites>>/Index', [
        '<<entites>>' => $items,
        'sites' => Site::orderBy('nom')->get(['id', 'nom']),
        'filters' => ['site_id' => $siteIds],
    ]);
}
public function create() { return Inertia::render('Admin/<<Entites>>/Create', ['sites' => Site::all(['id', 'nom'])]); }
public function store(Request $request) {
    <<Entite>>::create($this->valider($request));
    return redirect()->route('admin.<<entites-tiret>>.index')->with('message', 'Période ajoutée avec succès.');
}
public function update(Request $request, <<Entite>> $<<entite_snake>>) {          // nom = paramètre de la route resource
    $<<entite_snake>>->update($this->valider($request));
    return redirect()->route('admin.<<entites-tiret>>.index')->with('message', 'Période modifiée avec succès.');
}
private function valider(Request $request): array {
    return $request->validate([
        'site_id' => 'required|exists:t_sites,id',
        'date_debut' => 'required|date',
        'date_fin' => 'required|date|after_or_equal:date_debut',
        'description' => 'required|string|max:255',
        'niveau_restriction' => 'required|in:bloquant,avertissement',
    ]);
}
```

### 3.3 Modèle (`app/Models/<<Entite>>.php`)
```php
class <<Entite>> extends Model {
    protected $table = 't_<<entites_snake>>';
    protected $fillable = ['site_id', 'date_debut', 'date_fin', 'description', 'niveau_restriction'];
    protected $casts = ['date_debut' => 'date', 'date_fin' => 'date'];
    public function site() { return $this->belongsTo(Site::class); }
}
```
Migration : `$table->id(); $table->foreignId('site_id')->constrained('t_sites')->cascadeOnDelete(); $table->date('date_debut'); $table->enum('niveau_restriction', ['bloquant','avertissement']); $table->timestamps();`

### 3.4 Formulaire (`Pages/Admin/<<Entites>>/Create.vue`)
```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
const props = defineProps({ sites: Array });
const form = useForm({ site_id: '', date_debut: '', date_fin: '', description: '', niveau_restriction: 'avertissement' });
const submit = () => form.post(route('admin.<<entites-tiret>>.store'));
// Edit.vue : useForm({ ...props.<<entite>> }) puis form.put(route('admin.<<entites-tiret>>.update', props.<<entite>>.id))
</script>
<template>
  <form @submit.prevent="submit" class="gf-body">
    <label class="gf-label">Date de début *</label>
    <input type="date" class="gf-input" v-model="form.date_debut" required />
    <InputError class="gf-error" :message="form.errors.date_debut" />
    <button type="submit" :disabled="form.processing" class="btn-accent">Enregistrer</button>
  </form>
</template>
```

### 3.5 Vue liste (`Pages/Admin/<<Entites>>/Index.vue`)
```vue
const props = defineProps({ <<entites>>: Object, sites: Array, filters: Object });
const { filters, reset, isActive } = useListFilters('admin.<<entites-tiret>>.index',
    { site_id: props.filters.site_id ?? [] }, { textFields: [] });
const form = useForm({});
const del = (id) => { if (confirm('Supprimer ?')) form.delete(route('admin.<<entites-tiret>>.destroy', id)); };
---
<tr v-for="p in <<entites>>.data" :key="p.id">
  <td>{{ p.site.nom }}</td>
  <td>{{ formatDate(p.date_debut) }}</td>
  <td><Link :href="route('admin.<<entites-tiret>>.edit', p.id)" class="btn-sm-edit">Modifier</Link></td>
</tr>
<tr v-if="<<entites>>.data.length === 0"><td colspan="5" class="table-empty">Aucun résultat.</td></tr>
...
<Pagination :paginator="<<entites>>" label="périodes" />
```

| Dans le patron | Remplacer par (ex. PeriodeSensible) |
|---|---|
| `<<Entite>>` (classe) / `<<Entites>>` (dossier Pages) | `PeriodeSensible` / `PeriodeSensibles` |
| `<<entites-tiret>>` (URL + nom de route) | `periode-sensibles` |
| `t_<<entites_snake>>` (table) | `t_periode_sensibles` |
| `$<<entite_snake>>` (paramètre de route resource) | `$periode_sensible` |
| `<<entites>>` (prop Vue) | `periodes` |

---

## 4. ⚑ Snippets

| Besoin | Fragment |
|---|---|
| Relation 1-N | `public function demandes() { return $this->hasMany(Demande::class); }` / `belongsTo(Site::class)` |
| Relation N-N | `return $this->belongsToMany(Site::class, 't_site_user');` · `$user->sites()->sync($ids);` |
| Requête avec jointure | `->join('t_statuts', 't_statuts.id', '=', 't_demandes.statut_id')->selectRaw('t_statuts.code as code, COUNT(*) as total')->groupBy('t_statuts.code')->pluck('total', 'code')` |
| Filtre par relation | `->whereHas('statut', fn ($q) => $q->whereIn('code', ['soumise', 'en_analyse']))` |
| Filtre conditionnel | `->when($du = $request->date('du'), fn ($q) => $q->where('date_fin', '>=', $du->toDateString()))` |
| Comptage par relation | `->withCount(['signalements as ouverts' => fn ($q) => $q->whereNull('traite_le')])` |
| Regroupement par mois | `->whereYear('created_at', $annee)->get()->groupBy(fn ($d) => $d->created_at->month)` |
| Pagination | `->paginate(15)->withQueryString()` → `<Pagination :paginator="demandes" />` |
| Validation | `'site_id' => 'required\|exists:t_sites,id'`, `'equipe_nombre' => 'required\|integer\|min:1'` |
| Flash succès / erreur | `->with('message', '…')` / `back()->withErrors(['statut_id' => '…'])` → `page.props.flash.message` |
| Upload | `'chemin' => $file->store('demandes/' . $demande->id)` |
| Date PHP / JS | `$d->date_fin?->format('d/m/Y')` · `formatDate(d.date_debut)` (`@/utils/statut.js`) |
| Nombre / %  | `(int) round($part / $total * 100)` · JS `n.toLocaleString('fr-FR')` |
| Select alimenté par la base | `<option v-for="s in sites" :key="s.id" :value="s.id">{{ s.nom }}</option>` |
| Redirection | `return redirect()->route('admin.sites.index')->with('message', 'Enregistré.');` |
| Vérifier un rôle | PHP `Gate::allows('is-admin')` / `Auth::user()->role === 'admin'` · Vue `page.props.auth.user.role` |
| Délai en jours | `DelaiDecision::joursEntre($d->date_soumission, today())` · médiane : `$c->median('jours')` |
| Graphique (Chart.js) | `const { Chart, BarController, BarElement, CategoryScale, LinearScale, Tooltip } = await import('chart.js'); Chart.register(...); new Chart(canvas.getContext('2d'), { type: 'bar', data: { labels, datasets: [{ data }] } })` |

---

## 5. Commandes et erreurs connues

### 5.1 Commandes (PowerShell, dans `3_Application/`)

| Faire | Commande |
|---|---|
| Lancer le serveur (PHP + Vite + file mails) | `composer dev` → http://localhost:8000 |
| Installer les dépendances | `composer install` puis `npm install` |
| Créer une migration / un contrôleur / un modèle | `php artisan make:migration ajouter_x_demandes` · `make:controller Admin/XController --resource` · `make:model X` |
| Exécuter les migrations | `php artisan migrate` (état : `php artisan migrate:status`) |
| Annuler la dernière migration | `php artisan migrate:rollback` |
| Base + données de test | `php artisan donnees:test --force` (92 demandes sur 18 mois, 16 comptes) |
| Voir une table | `php artisan db:table t_demandes` |
| Voir les routes | `php artisan route:list --path=demandes` |
| Vider le cache | `php artisan optimize:clear` |
| Compiler le front | `npm run build` |
| Lancer les tests | `php artisan test` · un fichier : `php artisan test tests\Feature\DashboardTest.php` · `--filter=nom` |
| Journal d'erreurs | `Get-Content storage\logs\laravel.log -Tail 60` |

**Identifiants de test :** `admin@fanamby.org` · `validateur@fanamby.org` · `hery@fanamby.org` · `alice@exemple.com` / mot de passe **`password`**

### 5.2 ⚑ Erreurs déjà rencontrées

| Message d'erreur (extrait) | Cause réelle | Correctif |
|---|---|---|
| Page blanche, Vite arrêté | fichier `public/hot` laissé par `npm run dev` | `Remove-Item public\hot` ou relancer `composer dev` |
| `Table 'projet_stage.demandes' doesn't exist` | table sans préfixe `t_` (oubli de `$table` ou `constrained('sites')`) | `protected $table = 't_x'` ; `constrained('t_x')` |
| Champ non enregistré, **aucune erreur** | absent du `$fillable` (Laravel l'ignore en silence) | l'ajouter au modèle |
| `Unknown column` après ajout d'un champ | migration non lancée | `php artisan migrate` |
| `donnees:test` s'arrête sur une instruction | nouvelle colonne NOT NULL ou `;` manquant en fin de ligne | `nullable()` ou valeur dans l'INSERT ; finir chaque instruction par `;` |
| 403 sur une page | gate/policy refuse (rôle, site non assigné, brouillon) | vérifier `can:` dans `web.php` et `DemandePolicy` |
| 404 sur `/validateur/demandes/export` | route `{demande}` déclarée avant `export` | déclarer `export` avant `{demande}` |
| Fichiers ignorés en modification | PUT multipart non lu par PHP | `form.post(url, { forceFormData: true })` + `_method: 'put'` |
| `Ziggy error: route 'x' is not in the route list` | route sans `->name()` ou cache | nommer la route ; `php artisan optimize:clear` ; relancer Vite |
| `mysql … < fichier.sql` refusé | PowerShell ne gère pas `<` | `mysql.exe -u root projet_stage -e "source fichier.sql"` |
| Accents cassés dans la sauvegarde | `mysqldump > fichier` | `--default-character-set=utf8mb4 --result-file=…` |
| Statistique fausse, filtres cumulés | requête de base réutilisée sans `clone` | `(clone $this->base)->…` |
| Verdict différent front / back | règle changée dans `AnalyseDemande.php` seulement | répercuter dans `utils/analyse.js` |
| Excel affiche `Ã©` dans le CSV | pas de BOM UTF-8 | `fwrite($out, "\xEF\xBB\xBF")` + séparateur `;` |
