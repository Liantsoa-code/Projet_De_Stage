<?php

return [

    'tableau_de_bord_complet' => true,

    // Mon espace
    'mes_demandes' => true,
    'nouvelle_demande' => true,
    'profil' => true,

    // Instruction (validateur et admin)
    'dossiers_a_valider' => true, // « Toutes les demandes » pour l'admin
    'references' => true,

    // Administration
    'aires_protegees' => true,
    'periodes_sensibles' => true,
    'types_demandes' => true,
    'utilisateurs' => true,

    // AJOUT RAPIDE : nouvelle page masquable. Ajouter sa clé ici, ses routes dans
    // App\Http\Middleware\PagesVisibles::ROUTES et 'page' => 'cle' sur son lien du menu (AuthenticatedLayout.vue).
    // 'statistiques' => true,

];
