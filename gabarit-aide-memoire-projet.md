# Aide-mémoire de projet — Gabarit

> **Mode d'emploi (à supprimer dans votre version finale)**
>
> Ce document n'est pas une présentation de votre projet. C'est un **outil de travail**
> conçu pour une seule situation : vous avez 45 minutes, une modification à faire,
> pas d'IA, et vous devez savoir *où aller* et *quoi écrire* immédiatement.
>
> Règles de rédaction :
> - Tout le code vient de **votre** projet. Pas de la documentation officielle.
> - Aucun paragraphe rédigé de plus de 3 lignes. Tableaux, listes, schémas.
> - Si une information ne vous a jamais fait hésiter, elle n'a rien à faire ici.
> - Format cible : **4 pages A4 maximum** (2 feuilles recto-verso).
> - Les blocs marqués ⚑ sont ceux qui font gagner le plus de temps. Soignez-les.
>
> Méthode de construction : faites 3 modifications à blanc sur votre projet,
> chronométrées, sans IA. Notez **chaque hésitation** (fichier ouvert « pour vérifier »,
> syntaxe cherchée, erreur commise). Ce document est exactement cette liste,
> résolue et rangée.

**Projet :** _______________________  
**Stack :** _______________________   
**Date :** ________

---

## 1. Carte de flux et de données

### 1.1 Trajet d'une requête

> Remplacez les libellés génériques par les **noms réels** de vos dossiers et fichiers.
> Un schéma ASCII, une capture, ou un dessin à la main scanné : peu importe, mais un seul.

```
[Navigateur]
     │  URL : ______________________
     ▼
[Routeur]            fichier : ______________________
     ▼
[Contrôleur]         dossier : ______________________
     ▼
[Service / logique]  dossier : ______________________   (si applicable)
     ▼
[Modèle / accès BDD] dossier : ______________________
     ▼
[Base de données]    table(s) : ______________________
     │
     ▼
[Vue / réponse]      dossier : ______________________
```

**Où sont les fichiers que je touche 90 % du temps :**

| Rôle | Chemin |
|---|---|
| Routes | |
| Contrôleurs | |
| Modèles | |
| Vues / composants | |
| Migrations | |
| Configuration | |
| Fichiers statiques (CSS/JS) | |

### 1.2 Schéma de données

> Entités, clés primaires, clés étrangères, cardinalités. Compact. Pas de dictionnaire
> de données complet : juste de quoi ne pas se tromper de sens de relation.

```
______________________________________________________
______________________________________________________
______________________________________________________
```

**Champs à ne pas oublier :** (timestamps, soft delete, statut, champ obligatoire non évident…)

---

## 2. ⚑ Index inversé — « Je veux… donc je touche… »

> **Le cœur du document.** Une ligne par *type* de modification que l'énoncé pourrait
> demander. Visez 10 à 15 lignes. L'ordre des fichiers compte : écrivez-le dans l'ordre
> où vous devez réellement les modifier.

| # | Je veux… | Fichiers à toucher, **dans l'ordre** | Piège / à ne pas oublier |
|---|---|---|---|
| 1 | Ajouter un champ à une entité | | |
| 2 | Ajouter un écran de liste | | |
| 3 | Ajouter un filtre / une recherche | | |
| 4 | Ajouter un tri | | |
| 5 | Ajouter une règle de validation | | |
| 6 | Ajouter une relation entre deux entités | | |
| 7 | Modifier un calcul / une règle métier | | |
| 8 | Ajouter un rôle ou une permission | | |
| 9 | Ajouter une entrée de menu | | |
| 10 | Ajouter un export (CSV / PDF) | | |
| 11 | Ajouter un upload de fichier | | |
| 12 | Modifier l'affichage d'une donnée (format, libellé) | | |
| 13 | | | |
| 14 | | | |
| 15 | | | |

> **Exemple de niveau de détail attendu** (à supprimer) :
>
> | 1 | Ajouter un champ à une entité | `database/migrations/xxx_add_...php` → `app/Models/Produit.php` (`$fillable`) → `ProduitController@store` et `@update` (validation) → `resources/views/produits/form.blade.php` → `resources/views/produits/index.blade.php` | Relancer la migration ; prévoir une valeur par défaut sinon les lignes existantes plantent à l'affichage |

---

## 3. ⚑ Chaîne de référence — une fonctionnalité complète

> Recopiez **une** fonctionnalité CRUD entière de votre projet, avec le vrai code.
> C'est votre patron : pour toute nouvelle entité, vous transposez.
> Notez `<<ENTITE>>` / `<<entite>>` aux endroits à remplacer.

**Fonctionnalité choisie :** ______________________

### 3.1 Route

```
```

### 3.2 Contrôleur (méthodes liste + création)

```
```

### 3.3 Modèle

```
```

### 3.4 Formulaire + validation

```
```

### 3.5 Vue liste (boucle + cas « aucun résultat »)

```
```

**Substitutions à faire pour une nouvelle entité :**

| Dans le patron | Remplacer par |
|---|---|
| `<<Entite>>` (classe) | |
| `<<entites>>` (table, route, dossier de vues) | |
| `<<entite>>` (variable, paramètre) | |

---

## 4. ⚑ Snippets — ce qu'on ne réécrit jamais de mémoire

> 10 à 15 fragments courts, tirés de votre code. Un titre + le fragment. Pas d'explication.

| Besoin | Fragment |
|---|---|
| Déclarer une relation 1-N | |
| Déclarer une relation N-N | |
| Requête avec jointure | |
| Requête avec filtre conditionnel | |
| Pagination | |
| Règles de validation courantes | |
| Message d'erreur / succès (flash) | |
| Upload de fichier | |
| Formatage d'une date | |
| Formatage d'un montant | |
| Boucle d'affichage + cas vide | |
| Champ `select` alimenté par la base | |
| Redirection après enregistrement | |
| Vérification d'un rôle | |
| | |

---

## 5. Commandes et erreurs connues

### 5.1 Commandes

| Faire | Commande |
|---|---|
| Lancer le serveur | |
| Installer les dépendances | |
| Créer une migration | |
| Exécuter les migrations | |
| Annuler la dernière migration | |
| Réinitialiser la base + données de test | |
| Vider le cache / recompiler | |
| Compiler les assets front | |
| Lancer les tests | |

**Identifiants de test :** ______________________ / ______________________

### 5.2 ⚑ Erreurs déjà rencontrées

> Alimentez ce tableau **pendant** le développement et pendant vos essais à blanc.
> C'est souvent le bloc le plus rentable du document.

| Message d'erreur (extrait) | Cause réelle | Correctif |
|---|---|---|
| | | |
| | | |
| | | |
| | | |
| | | |
| | | |
| | | |
| | | |

---


