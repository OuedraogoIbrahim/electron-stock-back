<?php

return [
    // Durée de l'essai automatique créé avec chaque nouvelle entreprise.
    'essai_jours' => (int) env('LICENCE_ESSAI_JOURS', 14),

    // Délai maximal hors-ligne entre deux vérifications obligatoires (48 h).
    'verification_max_heures' => (int) env('LICENCE_VERIFICATION_MAX_HEURES', 48),

    // Seuil d'affichage de la bannière d'avertissement avant expiration.
    'avertissement_jours' => (int) env('LICENCE_AVERTISSEMENT_JOURS', 7),

    // Tolérance en cas de recul de l'horloge locale (minutes).
    'tolerance_recul_minutes' => 5,

    /*
    |--------------------------------------------------------------------------
    | Clés Ed25519 de signature des jetons de licence
    |--------------------------------------------------------------------------
    | La clé privée reste exclusivement côté serveur : le client Electron
    | embarque uniquement la clé publique pour vérifier hors-ligne que le jeton
    | provient bien du serveur et n'a pas été modifié.
    */
    'private_key' => env('LICENCE_PRIVATE_KEY'),
    'public_key' => env('LICENCE_PUBLIC_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Compte super administrateur initial (créé uniquement par seeder)
    |--------------------------------------------------------------------------
    | Aucune route API ni interface ne permet de créer un superadmin.
    | Utilisez : php artisan db:seed --class=SuperAdminSeeder
    */
    'superadmin' => [
        'nom' => env('SUPERADMIN_NOM', 'Super Administrateur'),
        'email' => env('SUPERADMIN_EMAIL', 'superadmin@odisha.local'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
