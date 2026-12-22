<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Plans d'abonnement
    |--------------------------------------------------------------------------
    | Pro : 3 entrepôts / 3 utilisateurs actifs, avec la trésorerie, sans
    | comptabilité, inventaire physique ni IA. Business : illimité et accès complet.
    | Essai : fonctionnalités Business avec les limites du plan Pro.
    */
    'defaut' => 'pro',

    'aliases' => [
        'standard' => 'pro',
        'premium' => 'business',
        'entreprise' => 'business',
        'enterprise' => 'business',
    ],

    'libelles' => [
        'essai' => 'Essai',
        'pro' => 'Pro',
        'business' => 'Business',
    ],

    'prix' => [
        'pro' => [
            '1_mois' => 10000,
            '6_mois' => 55000,
            '12_mois' => 95000,
        ],
        'business' => [
            '1_mois' => 25000,
            '6_mois' => 120000,
            '12_mois' => 200000,
        ],
    ],

    'fonctionnalites' => [
        'tresorerie',
        'comptabilite',
        'inventaire_physique',
        'ia',
    ],

    'plans' => [
        'essai' => [
            'libelle' => 'Essai',
            'fonctionnalites' => [
                'tresorerie' => true,
                'comptabilite' => true,
                'inventaire_physique' => true,
                'ia' => true,
            ],
            'limites' => [
                'entrepots' => 3,
                'utilisateurs' => 3,
                'messages_ia_mois' => 300,
            ],
        ],
        'pro' => [
            'libelle' => 'Pro',
            'fonctionnalites' => [
                'tresorerie' => true,
                'comptabilite' => false,
                'inventaire_physique' => false,
                'ia' => false,
            ],
            'limites' => [
                'entrepots' => 3,
                'utilisateurs' => 3,
                'messages_ia_mois' => 0,
            ],
        ],
        'business' => [
            'libelle' => 'Business',
            'fonctionnalites' => [
                'tresorerie' => true,
                'comptabilite' => true,
                'inventaire_physique' => true,
                'ia' => true,
            ],
            'limites' => [
                'entrepots' => null,
                'utilisateurs' => null,
                'messages_ia_mois' => 300,
            ],
        ],
    ],
];
