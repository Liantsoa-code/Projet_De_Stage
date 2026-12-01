# Mise en conformité de la base de données

Ce document suit toute la démarche de mise en conformité, depuis le début : ce qu'on a vérifié, ce qu'on a trouvé, ce qui a été corrigé et ce qui reste à faire.

La référence est le document de cours [Demarche_conception_bdd.docx](Demarche_conception_bdd.docx), qui définit cinq étapes : besoins, MCD, MLD, normalisation et MPD, plus la dénormalisation.

---

## 1. Vérification de départ : Base.pdf, schema.dbml et migrations

Le diagramme [Base.pdf](../Base.pdf), le fichier [schema.dbml](../3_Application/database/schema.dbml) et les migrations Laravel correspondaient :

- les 10 tables, toutes leurs colonnes et leurs types ;
- les 2 enums et les 14 relations.

Un seul écart a été relevé : `demandes.statut_id` était déclaré `RESTRICT` dans la migration, mais sans action dans le DBML. Il est corrigé.

## 2. Confrontation avec la démarche du cours

| Étape | Constat | Gravité |
|---|---|---|
| 1. Besoins | RG04 imposait au moins un validateur par site, alors que l'application en accepte zéro. RG09 disait l'historique complet, mais la soumission n'y était pas. Le dictionnaire était incomplet (`description_statut`) et contenait un nom faux (`regles_analyse`). | Moyenne |
| 2. MCD | Absent : il n'y avait aucun diagramme Merise avec ses cardinalités. | Forte |
| 3. MLD | Absent : il n'y avait aucun schéma relationnel rédigé. | Forte |
| 4. Normalisation | 2NF et 3NF respectées. **La 1NF était violée** : `documents_requis` et `regles_specifiques` étaient des listes rangées en JSON. Renommer une pièce faisait perdre les fichiers déjà déposés. | Forte |
| 5. MPD | Aucun CHECK. Supprimer un site ou un type effaçait ses demandes en cascade, et seul le code PHP l'empêchait. L'index de la cloche manquait. Le script `base_de_donnees.sql` était obsolète (syntaxe PostgreSQL, mauvais noms). | Moyenne |
| Dénormalisation | `statut_id` était présenté comme une copie de l'historique, mais cette copie n'était pas cohérente : les soumissions n'étaient pas historisées. | Moyenne |

---

## 3. Ce qui a été fait

### Base de données (3 migrations)

- [x] **Correction de la 1NF.** Les listes JSON deviennent les tables `documents_requis` et `regles_specifiques`. Chaque pièce jointe est reliée à sa pièce requise par `documents.document_requis_id`. Les données existantes sont reprises.
  - Migration : `2026_10_13_090000_normaliser_listes_type_demandes.php` (fondue depuis dans les migrations réécrites, voir section 6)
- [x] **Contraintes du MPD.**
  - CHECK `date_fin >= date_debut` sur `demandes` et `periode_sensibles`, et CHECK `equipe_nombre >= 1`.
  - `RESTRICT` sur la suppression d'un site ou d'un type encore utilisé.
  - Index `notifications (user_id, lu, date_envoi)`.
  - Migration : `2026_10_13_090100_contraintes_integrite_bdd.php` (fondue depuis dans les migrations réécrites, voir section 6)
- [x] **Historisation des soumissions déjà faites.** Désormais, `statut_id` est toujours le dernier statut de l'historique.
  - Migration : `2026_10_13_090200_historiser_soumissions.php` (fondue depuis dans les migrations réécrites, voir section 6)

### Application

- [x] La soumission crée une entrée dans l'historique (`DemandeController::historiser`).
- [x] Les pièces jointes sont reconnues par l'identifiant de la pièce requise, et non plus par son libellé. Renommer une pièce ne fait plus perdre les fichiers.
- [x] Dans l'écran admin des types, les pièces requises et les règles se saisissent ligne par ligne (composant `ListeEditable.vue`). Avant, c'était un texte séparé par des virgules, et les règles n'étaient même pas modifiables.
- [x] Le cahier des charges PDF lit les règles depuis la nouvelle table.
- [x] Les commentaires des suppressions de site et de type sont mis à jour (la base applique maintenant RESTRICT).
- [x] Seeder et jeu de test [donnees_test.sql](../3_Application/database/donnees_test.sql) adaptés : 9 pièces requises, 11 règles et l'historique des soumissions.

### Tests et vérifications

- [x] **86 tests au vert**, dont 10 nouveaux dans [ConceptionBddTest.php](../3_Application/tests/Feature/ConceptionBddTest.php). Ils couvrent l'historisation, le renommage et le retrait d'une pièce, la pièce en double, le cahier des charges, les CHECK et les RESTRICT.
- [x] **Migrations vérifiées sur une copie des données** :
  - les 45 pièces jointes sur 45 sont rattachées ;
  - les 20 soumissions sont historisées ;
  - le retour arrière (`migrate:rollback`) restaure l'état d'origine.
- [x] **Contrôle de l'invariant** : pour les 22 demandes, `statut_id` est égal au dernier statut historisé (0 écart).
- [x] Base de développement `projet_stage` migrée.
- [x] Front compilé (`npm run build`).

### Documentation de conception

- [x] [Etape1_Analyse_Besoins.md](../1_Gestion_Projet/Etape1_Analyse_Besoins.md) :
  - RG04, RG06, RG09 et RG10 corrigées ;
  - RG13 (dates, effectif) et RG14 (traces à conserver) ajoutées ;
  - dictionnaire complété.
- [x] [Conception_BDD.md](Conception_BDD.md) : la démarche complète en 7 sections (besoins, MCD, MLD, normalisation, MPD, dénormalisations, conformité).
- [x] [base_de_donnees.sql](base_de_donnees.sql) réécrit en MySQL. Il est vérifié **identique** à la base migrée : colonnes, types, clés, CHECK et index.
- [x] [schema.dbml](../3_Application/database/schema.dbml) mis à jour : nouvelles tables, RESTRICT, CHECK et index.

---

## 4. Ce qui reste à faire

### À faire vous-même

- [x] **Régénérer `Base.pdf`** (fait le 17/11, voir section 8) : collez [schema.dbml](../3_Application/database/schema.dbml) sur [dbdiagram.io](https://dbdiagram.io), puis réexportez le PDF. L'actuel ne contient pas `documents_requis`, `regles_specifiques` ni les RESTRICT.
- [ ] **Tester à l'écran** l'admin des types (`/admin/type-demandes`) : ajouter, renommer et retirer une pièce ou une règle. Puis le formulaire de demande avec ses pièces jointes.
- [ ] **Sur toute autre machine**, recréer la base : `php artisan db:wipe`, puis `php artisan migrate`, puis recharger le jeu de test (voir section 6 : `migrate:fresh` seul ne supprime pas les anciennes tables sans préfixe).
- [ ] **Commiter** les changements une fois vérifiés.
- [ ] *(Facultatif)* Lancer `php artisan boost:install`, demandé par le `CLAUDE.md` du projet. La commande est interactive.

### Restant en cours (à terminer)

- [x] **Diagramme MCD** : [MCD.svg](MCD.svg) et [MCD.png](MCD.png), générés par Mocodo à partir de [mcd.mcd](mcd.mcd). Depuis le 04/11/2026, il couvre les 18 tables métier : 17 entités et 24 associations, **sans aucun croisement** ni lien qui traverse une entité (voir section 7). Pour l'ajuster, collez **mcd.mcd** (pas schema.dbml) sur [mocodo.net](https://www.mocodo.net).
- [x] **Chevauchements du MCD** : réglés. Les cinq cardinalités qui se superposaient (sous UTILISATEUR et sous DEMANDE) sont décalées le long de leur lien ; le décalage est gardé dans [mcd_geo.json](mcd_geo.json).
- [x] **[STRUCTURE.md](../3_Application/STRUCTURE.md)** : soumission historisée, écran des types ligne par ligne, modèles `DocumentRequis` et `RegleSpecifique`, migrations 15 à 17, jeu de test, 86 tests avec `ConceptionBddTest`, composant `ListeEditable.vue`, lien vers `2_Conception/`.
- [x] **[regle.txt](../1_Gestion_Projet/regle.txt)** : la stack réelle (Vue 3, Inertia, Tailwind, Gates Laravel) et le modèle de données actuel, avec un renvoi vers `Conception_BDD.md`.

---

## 5. Commandes utiles

```bash
# Appliquer les migrations
php artisan migrate

# Recréer la base complète (tables t_) : vider, puis migrer
php artisan db:wipe
php artisan migrate

# Recharger le jeu de données de test
mysql -u root projet_stage < database/donnees_test.sql

# Lancer les tests (base projet_stage_test)
php artisan test

# Compiler le front
npm run build
```

---

## 6. Réécriture de la base et préfixe `t_` (19/10/2026)

Les 20 migrations accumulées (création, puis corrections successives) sont remplacées par un jeu propre : chaque migration crée directement **l'état final** d'une table, avec ses clés, ses CHECK, ses index et ses données de départ. Toutes les tables portent désormais le préfixe **`t_`**.

### Ce qui a été fait

- [x] **15 migrations** au lieu de 20 : 3 pour les tables techniques de Laravel, puis une par table métier (ou groupe de tables liées : `t_type_demandes` avec `t_documents_requis` et `t_regles_specifiques`).
- [x] **Préfixe `t_` sur les 23 tables** : les 15 tables métier et les 8 tables techniques (`t_sessions`, `t_cache`, `t_cache_locks`, `t_jobs`, `t_job_batches`, `t_failed_jobs`, `t_password_reset_tokens`, `t_migrations`), ces dernières déclarées dans `config/` (auth, cache, database, queue, session).
- [x] **Noms des index et contraintes** dérivés du nom de table : `t_demandes_user_id_foreign`, `chk_t_demandes_dates`, `t_notifications_user_lu_envoi_index`…
- [x] **Référentiel des statuts** : les 6 statuts sont insérés par la migration de `t_statuts` (avant, 2 par une migration et 4 par le seeder).
- [x] **Code** : chaque modèle déclare sa table (`protected $table = 't_…'`), la relation validateurs ↔ sites pointe vers `t_site_user`, et les jointures, colonnes qualifiées et règles de validation (`exists:t_sites,id`…) utilisent les nouveaux noms.
- [x] **Scripts** : [donnees_test.sql](../3_Application/database/donnees_test.sql) (qui vide aussi `t_documents_officiels` et `t_documents_reference`), `insert_sites.sql`, [base_de_donnees.sql](base_de_donnees.sql) réécrit (il décrit maintenant les 15 tables métier et insère les statuts), [schema.dbml](../3_Application/database/schema.dbml) (15 tables, 20 relations).

### Vérifications

- [x] **Schéma identique à l'ancien, au préfixe près** : comparaison automatique des 23 tables (colonnes, types, valeurs par défaut, clés, CHECK, index) entre la base d'avant et la base recréée — aucun écart.
- [x] **Script de conception exécuté** sur une base temporaire : ses 15 tables sont identiques à celles des migrations.
- [x] **125 tests au vert** sur la base de test recréée.
- [x] **Base de développement recréée** puis rechargée avec le jeu de test ; contrôle de l'invariant `statut_id` : 22 demandes, 0 écart.
- [x] **Essai réel** (serveur lancé) : connexion des trois rôles, pages principales, export CSV et PDF des modèles en 200, accès refusés en 403 là où il le faut, sessions enregistrées dans `t_sessions`.

### Point d'attention

`php artisan migrate:fresh` ne vide la base que s'il y trouve sa table de suivi, désormais `t_migrations`. Sur une base qui a encore les anciennes tables (sans préfixe), il crée les tables `t_` **à côté** des anciennes. Il faut donc lancer `php artisan db:wipe` avant `php artisan migrate`.

---

## 7. Évolutions de l'application (04/11/2026)

De nouvelles fonctionnalités ont changé la base : annulation d'une demande par le demandeur, arrivée sur le terrain distincte du début des activités, convention de collaboration, photos des aires protégées, rôle observateur et signalements. La conception a été remise en phase avec elles.

### Ce qui a changé dans la base (5 migrations)

| Migration | Changement | Règle |
|---|---|---|
| `2026_11_04_100000_ajouter_statut_retiree` | Statut `retiree` (« Retirée »), définitif | RG07, RG16 |
| `2026_11_04_110000_ajouter_date_arrivee_demandes` | `t_demandes.date_arrivee`, remplie avec `date_debut` pour les demandes existantes ; CHECK `date_arrivee <= date_debut` | RG17 |
| `2026_11_04_120000_ajouter_convention_collaboration` | Type `convention` ajouté au CHECK de `t_documents_officiels` ; modèle « Convention de collaboration » dans `t_modeles_reference` | RG18 |
| `2026_11_04_130000_ajouter_photos_sites` | `t_sites.lien_photos` et table `t_photos_site` (CASCADE avec le site) | RG19 |
| `2026_11_04_140000_ajouter_observateur_et_signalements` | Rôle `observateur` dans l'ENUM de `t_users.role` ; table `t_signalements` (CHECK sur la partie, SET NULL sur l'auteur et le traitant, index `demande_id, traite_le`) | RG01, RG20, RG21 |

### Ce qui a été mis à jour dans la conception

- [x] [Etape1_Analyse_Besoins.md](../1_Gestion_Projet/Etape1_Analyse_Besoins.md) : RG01 et RG07 complétées ; **RG15 à RG22** ajoutées (RG15 était déjà citée par le MCD sans être écrite) ; dictionnaire complété (capacité, lien des photos, règles permanentes, condition proposée, arrivée sur le terrain, photos, documents officiels, signalements, documents et modèles de référence, pièce réutilisable).
- [x] **MCD** ([mcd.mcd](mcd.mcd), [MCD.svg](MCD.svg), [MCD.png](MCD.png)) : 5 entités de plus (PHOTO_SITE, SIGNALEMENT, DOCUMENT_OFFICIEL, DOCUMENT_REFERENCE, MODELE_REFERENCE ; les trois dernières existaient en base sans figurer au MCD) et 7 associations (ILLUSTRER, ACCOMPAGNER, PRÉPARER, VISER, SIGNALER, TRAITER, DÉPOSER). Le placement automatique de Mocodo donnait 40 croisements et 26 liens à travers des entités : la disposition a été refaite à la main, en « échelle » entre UTILISATEUR et DEMANDE, puis vérifiée par un script qui compte les croisements dans le SVG (0 et 0).
- [x] [Conception_BDD.md](Conception_BDD.md) : entités, associations, choix de modélisation (SIGNALEMENT relié deux fois à UTILISATEUR, MODELE_REFERENCE isolée), MLD à 18 tables et 8 clés étrangères facultatives, normalisation des nouvelles tables (1NF de `t_documents_officiels.contenu`, 3NF, BCNF), correspondance dictionnaire → colonnes, types, contraintes, règles ON DELETE et index.
- [x] [base_de_donnees.sql](base_de_donnees.sql) : les 18 tables métier (avec `t_conditions_site`, oubliée depuis le 03/11, `t_photos_site` et `t_signalements`), les nouvelles colonnes et contraintes, et le statut `retiree`.
- [x] [schema.dbml](../3_Application/database/schema.dbml) : rôle observateur, `t_photos_site`, `t_signalements`, `date_arrivee`, `lien_photos` et leurs relations.
- [x] [regle.txt](../1_Gestion_Projet/regle.txt) : rôle observateur et modèle de données actuel.

### Vérifications

- [x] **Base de développement `projet_stage` migrée** : les 5 migrations sont passées, aucune n'est en attente.
- [x] **Script MPD identique à la base migrée** : exécuté sur une base temporaire puis comparé automatiquement (18 tables, 149 colonnes, 51 lignes d'index, 25 clés étrangères avec leurs règles, 10 CHECK) — **aucun écart** ; la base temporaire a ensuite été supprimée.
- [x] **Invariant `statut_id`** : 24 demandes, 0 écart avec le dernier statut historisé ; aucune demande datée sans arrivée sur le terrain.
- [x] **210 tests au vert**, dont les nouveaux tests de l'annulation, de l'arrivée sur le terrain, de la convention, des photos et de l'observateur.

### À faire vous-même

- [x] **Régénérer `Base.pdf`** à partir de [schema.dbml](../3_Application/database/schema.dbml) sur [dbdiagram.io](https://dbdiagram.io) (fait le 17/11, voir section 8).
- [x] **Mettre à jour le mémoire** : remplacer l'ancien MCD par [MCD.png](MCD.png) et reprendre les règles RG15 à RG22.

---

## 8. Dérogation et complément ciblé (16/11/2026, conception remise en phase le 17/11)

Deux migrations ont ajouté quatre colonnes, sans nouvelle table ni nouvelle clé étrangère.

| Migration | Changement | Règle |
|---|---|---|
| `2026_11_16_100000_ajouter_partie_complement_et_etape_notifications` | `t_demandes.clarification` (réponse à un point à clarifier) ; `t_historique_statuts.partie` (partie visée par un complément, CHECK sur 7 valeurs, vide pour les autres décisions) ; `t_notifications.etape` (étape du formulaire à ouvrir, CHECK sur 4 valeurs) | RG24 |
| `2026_11_16_110000_ajouter_derogation_demandes` | `t_demandes.derogation_motif` (justification d'une demande de dérogation sur une période bloquante) | RG23 |

### Ce qui a été mis à jour dans la conception

- [x] [Etape1_Analyse_Besoins.md](../1_Gestion_Projet/Etape1_Analyse_Besoins.md) : **RG23** (dérogation) et **RG24** (complément ciblé, étape d'une notification) ajoutées ; RG20 corrigée (le demandeur est prévenu d'un signalement, sans le nom de l'auteur) ; dictionnaire complété (clarification_demande, motif_derogation, partie_a_completer, etape_formulaire).
- [x] **MCD** ([mcd.mcd](mcd.mcd), [MCD.svg](MCD.svg), [MCD.png](MCD.png)) : les quatre attributs ajoutés à DEMANDE, HISTORIQUE_STATUT et NOTIFICATION. La disposition ([mcd_geo.json](mcd_geo.json)) est inchangée : toujours 17 entités, 24 associations, aucun croisement. Le PNG est rendu par Edge sans interface (`--headless --force-device-scale-factor=2`), pour garder les polices du SVG.
- [x] [Conception_BDD.md](Conception_BDD.md) : entités, MLD, 3NF des nouvelles colonnes, correspondance dictionnaire → colonnes, types et deux CHECK de plus.
- [x] [base_de_donnees.sql](base_de_donnees.sql) : les quatre colonnes et les deux CHECK.
- [x] [regle.txt](../1_Gestion_Projet/regle.txt) : modèle de données actuel.

### Vérifications

- [x] **Script MPD identique à la base migrée** : exécuté sur une base temporaire puis comparé automatiquement (18 tables, **153 colonnes**, 51 lignes d'index, 25 clés étrangères avec leurs règles, **12 CHECK**) — **aucun écart** ; la base temporaire a ensuite été supprimée.

### Diagramme physique et mémoire

- [x] **[schema.dbml](../3_Application/database/schema.dbml) corrigé** pour dbdiagram.io : deux apostrophes non échappées (« d'un », « l'impression ») coupaient les notes et bloquaient tout l'affichage.
- [x] **[Base.pdf](../Base.pdf) régénéré** sur dbdiagram.io : 18 tables métier avec les colonnes du 16/11.
- [x] **Mémoire** : la Figure 22 est le schéma physique ([schema_bdd.png](schema_bdd.png), découpé dans la première page de Base.pdf) ; le MCD passe en annexe 3 (« Modèles conceptuel et logique des données », Figure 40), et les renvois du texte suivent.
