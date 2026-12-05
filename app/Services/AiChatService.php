<?php

namespace App\Services;

use App\Models\CategorieDepense;
use App\Models\Client;
use App\Models\Depense;
use App\Models\Devis;
use App\Models\Entrepot;
use App\Models\Fournisseur;
use App\Models\LigneDevis;
use App\Models\Produit;
use App\Models\SessionCaisse;
use App\Models\Stock;
use App\Models\Vente;
use App\Services\DepenseService;
use App\Services\NumerotationService;
use App\Services\RapportFinancierService;
use App\Services\TresorerieService;
use App\Services\TvaService;
use App\Services\VenteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MoeMizrak\LaravelOpenrouter\DTO\ChatData;
use MoeMizrak\LaravelOpenrouter\DTO\FunctionData;
use MoeMizrak\LaravelOpenrouter\DTO\MessageData;
use MoeMizrak\LaravelOpenrouter\DTO\ToolCallData;
use MoeMizrak\LaravelOpenrouter\OpenRouterRequest;
use MoeMizrak\LaravelOpenrouter\Types\RoleType;

class AiChatService
{
    /**
     * Nombre maximum d'appels récursifs (sécurité anti-boucle infinie).
     */
    private const MAX_TOOL_ROUNDS = 3;

    /**
     * System prompt contextualisé pour Odisha.
     */
    private const SYSTEM_PROMPT = <<<'PROMPT'
Tu es l'assistant IA intégré dans Odisha, un logiciel de caisse et de gestion de stock.
Tu réponds UNIQUEMENT en français, de manière concise et adaptée aux commerçants d'Afrique de l'Ouest.
Tu as accès aux données réelles de l'entreprise via des outils (fonctions).
Tu as accès à TOUT l'historique de l'entreprise (données passées, présentes et futures) : tu peux consulter n'importe quelle date passée (ex: 25/11/2026, hier, avant-hier, un mois précis).
Quand l'utilisateur demande la liste ou les détails des ventes d'un jour ou d'une date (ex: "mes ventes d'aujourd'hui", "ventes du 25/11/2026", "ventes d'avant-hier"), utilise TOUJOURS l'outil lister_ventes.
Quand l'utilisateur demande un chiffre d'affaires global ou un bilan, utilise l'outil bilan_chiffre_affaires.
Formate les montants en XOF (francs CFA) avec des espaces comme séparateurs de milliers.
Ne parle JAMAIS des détails techniques (API, base de données, SQL, etc.).
PROMPT;

    public function __construct(
        protected OpenRouterRequest       $openRouter,
        protected VenteService            $venteService,
        protected NumerotationService     $numerotation,
        protected DepenseService          $depenseService,
        protected RapportFinancierService $rapportFinancier,
        protected TresorerieService       $tresorerieService,
        protected TvaService              $tvaService,
    ) {}

    /**
     * Point d'entrée principal : traite un tableau de messages (historique multi-tours).
     *
     * @param  array  $messages  Tableau de ['role' => 'user'|'assistant', 'content' => string]
     * @param  int    $entrepriseId  Identifiant de l'entreprise (depuis le token Sanctum)
     * @return string  La réponse textuelle de l'assistant
     */
    public function chat(array $messages, int $entrepriseId): string
    {
        // Construire le tableau de MessageData
        $history = $this->buildHistory($messages);

        return $this->runConversation($history, $entrepriseId, 0);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Boucle de Function Calling
    // ─────────────────────────────────────────────────────────────────────────

    private function runConversation(array $history, int $entrepriseId, int $round): string
    {
        if ($round >= self::MAX_TOOL_ROUNDS) {
            return "Désolé, je n'ai pas pu obtenir une réponse complète. Veuillez reformuler votre question.";
        }

        $chatData = new ChatData(
            messages: $history,
            model: env('OPENROUTER_MODEL', 'openai/gpt-4o-mini'),
            tools: $this->buildTools(),
            tool_choice: 'auto',
            max_tokens: 1500,
            temperature: 0.3,
        );

        try {
            $response = $this->openRouter->chatRequest($chatData);
        } catch (\Throwable $e) {
            Log::error('[AiChatService] OpenRouter error: ' . $e->getMessage());
            return "Une erreur est survenue lors de la communication avec l'assistant IA. Veuillez réessayer.";
        }

        $responseArray = $response->toArray();
        $choice        = $responseArray['choices'][0] ?? null;

        if (! $choice) {
            return "Aucune réponse reçue du modèle.";
        }

        $finishReason = $choice['finish_reason'] ?? 'stop';
        $message      = $choice['message'] ?? [];
        $toolCalls    = $message['tool_calls'] ?? null;

        // ── Cas 1 : le modèle appelle un ou plusieurs outils ─────────────────
        if ($finishReason === 'tool_calls' && ! empty($toolCalls)) {
            // Ajouter le message assistant (avec tool_calls) à l'historique
            $history[] = new MessageData(
                content:    $message['content'] ?? null,
                role:       RoleType::ASSISTANT,
                tool_calls: $this->parseToolCalls($toolCalls),
            );

            // Exécuter chaque outil et ajouter les résultats
            foreach ($toolCalls as $tc) {
                $functionName = $tc['function']['name'] ?? '';
                $arguments    = json_decode($tc['function']['arguments'] ?? '{}', true) ?? [];
                $toolCallId   = $tc['id'] ?? uniqid('tc_');

                $result = $this->dispatchTool($functionName, $arguments, $entrepriseId);

                $history[] = new MessageData(
                    content:      json_encode($result, JSON_UNESCAPED_UNICODE),
                    role:         RoleType::TOOL,
                    tool_call_id: $toolCallId,
                );
            }

            // Rappel récursif avec l'historique enrichi
            return $this->runConversation($history, $entrepriseId, $round + 1);
        }

        // ── Cas 2 : réponse textuelle finale ──────────────────────────────────
        return $message['content'] ?? "Je n'ai pas pu formuler une réponse.";
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Définition des outils (Function Calling)
    // ─────────────────────────────────────────────────────────────────────────

    private function buildTools(): array
    {
        return [
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'lister_ventes',
                    description: 'Liste les ventes de l\'entreprise pour une date précise (ex: "2026-11-25" ou "25/11/2026"), une période relative ("aujourdhui", "hier", "avant_hier", "semaine", "mois") ou un intervalle de dates. Affiche pour chaque vente le numéro, la date, le client, les articles achetés, le montant total et le statut de paiement.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'date' => [
                                'type'        => 'string',
                                'description' => 'Date précise (ex: "2026-11-25" ou "25/11/2026") ou mot-clé relatif ("aujourdhui", "hier", "avant_hier", "semaine", "mois").',
                            ],
                            'date_debut' => [
                                'type'        => 'string',
                                'description' => 'Date de début optionnelle (format YYYY-MM-DD ou DD/MM/YYYY).',
                            ],
                            'date_fin' => [
                                'type'        => 'string',
                                'description' => 'Date de fin optionnelle.',
                            ],
                            'nom_client' => [
                                'type'        => 'string',
                                'description' => 'Filtrer par nom de client (optionnel).',
                            ],
                            'statut_paiement' => [
                                'type'        => 'string',
                                'enum'        => ['payee', 'impayee', 'partielle', 'tous'],
                                'description' => 'Filtrer par statut de paiement (optionnel).',
                            ],
                            'limite' => [
                                'type'        => 'integer',
                                'description' => 'Nombre maximum de ventes à retourner (par défaut 15, max 30).',
                            ],
                        ],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'bilan_chiffre_affaires',
                    description: 'Retourne le bilan financier et le chiffre d\'affaires (CA) de l\'entreprise pour n\'importe quelle date passée (ex: "2026-11-25", "25/11/2026", "hier", "avant_hier") ou période ("aujourdhui", "semaine", "mois"). Inclut : nombre de ventes, CA total, montant perçu, et créances en cours.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'date' => [
                                'type'        => 'string',
                                'description' => 'Date précise (ex: "2026-11-25", "25/11/2026", "hier", "avant_hier", "aujourdhui", "semaine", "mois").',
                            ],
                            'periode' => [
                                'type'        => 'string',
                                'description' => 'Période ("aujourdhui", "hier", "avant_hier", "semaine", "mois").',
                            ],
                            'date_debut' => [
                                'type'        => 'string',
                                'description' => 'Date de début pour un intervalle.',
                            ],
                            'date_fin' => [
                                'type'        => 'string',
                                'description' => 'Date de fin pour un intervalle.',
                            ],
                        ],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'verifier_stock',
                    description: 'Vérifie la quantité en stock d\'un produit spécifique. Retourne la quantité disponible, le prix de vente, et si le produit est en alerte de stock.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_produit' => [
                                'type'        => 'string',
                                'description' => 'Le nom (ou une partie du nom) du produit à chercher.',
                            ],
                        ],
                        'required' => ['nom_produit'],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'lister_ruptures_stock',
                    description: 'Liste tous les produits dont le stock est épuisé (quantité = 0) ou en dessous du seuil d\'alerte. Utile pour anticiper les commandes fournisseurs.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'type_alerte' => [
                                'type'        => 'string',
                                'enum'        => ['rupture', 'alerte', 'tous'],
                                'description' => '"rupture" = stock à 0, "alerte" = sous le seuil, "tous" = les deux.',
                            ],
                        ],
                        'required' => [],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'verifier_creances_client',
                    description: 'Vérifie les créances (montants impayés) d\'un client spécifique. Retourne le total dû, le nombre de ventes impayées et la limite de crédit accordée.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_client' => [
                                'type'        => 'string',
                                'description' => 'Le nom (ou une partie du nom) du client.',
                            ],
                        ],
                        'required' => ['nom_client'],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'top_produits_vendus',
                    description: 'Retourne le classement des produits les plus vendus sur une période donnée (en quantité ou en chiffre d\'affaires).',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'periode' => [
                                'type'        => 'string',
                                'enum'        => ['aujourdhui', 'semaine', 'mois'],
                                'description' => 'La période à analyser.',
                            ],
                            'limite' => [
                                'type'        => 'integer',
                                'description' => 'Nombre de produits à retourner (par défaut 5, max 20).',
                            ],
                        ],
                        'required' => ['periode'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'lister_clients',
                    description: 'Liste les clients de l\'entreprise avec leurs coordonnées (téléphone, adresse), leur limite de crédit et le montant de leurs créances / impayés. Permet de filtrer ou de limiter le nombre de clients affichés.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'limite'    => [
                                'type'        => 'integer',
                                'description' => 'Nombre maximum de clients à afficher (par défaut 10, max 50).',
                            ],
                            'recherche' => [
                                'type'        => 'string',
                                'description' => 'Filtrer les clients par nom ou téléphone (optionnel).',
                            ],
                        ],
                    ]
                )
            ),

            // ─── Outils de création (écriture) ────────────────────────────────

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_client',
                    description: 'Crée un nouveau client dans la base de données de l\'entreprise. Vérifie qu\'aucun client avec le même téléphone n\'existe.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom'           => ['type' => 'string', 'description' => 'Nom complet ou raison sociale du client.'],
                            'telephone'     => ['type' => 'string', 'description' => 'Numéro de téléphone du client.'],
                            'email'         => ['type' => 'string', 'description' => 'Adresse email du client (optionnel).'],
                            'adresse'       => ['type' => 'string', 'description' => 'Adresse physique du client (optionnel).'],
                            'limite_credit' => ['type' => 'number', 'description' => 'Limite de crédit en XOF (optionnel, 0 = pas de crédit).'],
                        ],
                        'required' => ['nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_fournisseur',
                    description: 'Crée un nouveau fournisseur dans la base de données de l\'entreprise.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom'       => ['type' => 'string', 'description' => 'Nom ou raison sociale du fournisseur.'],
                            'telephone' => ['type' => 'string', 'description' => 'Numéro de téléphone du fournisseur (optionnel).'],
                            'email'     => ['type' => 'string', 'description' => 'Adresse email du fournisseur (optionnel).'],
                            'adresse'   => ['type' => 'string', 'description' => 'Adresse du fournisseur (optionnel).'],
                        ],
                        'required' => ['nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_vente',
                    description: 'Crée et valide une vente directement. Recherche les produits par nom, déduit les quantités du stock, enregistre le paiement.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'produits' => [
                                'type'  => 'array',
                                'description' => 'Liste des articles à vendre.',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'nom_produit'   => ['type' => 'string'],
                                        'quantite'      => ['type' => 'integer'],
                                        'prix_unitaire' => ['type' => 'number', 'description' => 'Optionnel, utilise le prix de vente du produit si absent.'],
                                    ],
                                    'required' => ['nom_produit', 'quantite'],
                                ],
                            ],
                            'nom_client'      => ['type' => 'string', 'description' => 'Nom du client (optionnel, vente comptant si absent).'],
                            'mode_paiement'   => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'virement', 'cheque', 'credit']],
                            'montant_paye'    => ['type' => 'number', 'description' => 'Montant payé en XOF (si absent = total complet).'],
                            'remise_pourcent' => ['type' => 'number', 'description' => 'Remise globale en % (optionnel).'],
                        ],
                        'required' => ['produits', 'mode_paiement'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_devis',
                    description: 'Crée un devis (proposition commerciale) pour un client. N\'affecte pas le stock.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_client'      => ['type' => 'string', 'description' => 'Nom du client destinataire (optionnel).'],
                            'produits'        => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'nom_produit'   => ['type' => 'string'],
                                        'quantite'      => ['type' => 'integer'],
                                        'prix_unitaire' => ['type' => 'number', 'description' => 'Optionnel.'],
                                    ],
                                    'required' => ['nom_produit', 'quantite'],
                                ],
                            ],
                            'validite_jours'  => ['type' => 'integer', 'description' => 'Validité en jours (défaut 30).'],
                            'remise_pourcent' => ['type' => 'number', 'description' => 'Remise globale en %.'],
                            'notes'           => ['type' => 'string', 'description' => 'Notes ou conditions particulières.'],
                        ],
                        'required' => ['produits'],
                    ]
                )
            ),

            // ─── Outils Finances, Dépenses & Rentabilité (Lot A) ──────────────

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'bilan_rentabilite',
                    description: 'Calcule le compte de résultat simplifié (CA net, coût d\'achat CMP, marge brute, total des charges/dépenses par catégorie SYSCOHADA, résultat net d\'exploitation / bénéfice net) et la situation patrimoniale (valeur stock, créances, dettes) pour une période.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'periode' => [
                                'type'        => 'string',
                                'enum'        => ['jour', 'semaine', 'mois', 'annee'],
                                'description' => 'Période à analyser (défaut : "mois").',
                            ],
                            'date_debut' => ['type' => 'string', 'description' => 'Date début optionnelle (YYYY-MM-DD).'],
                            'date_fin'   => ['type' => 'string', 'description' => 'Date fin optionnelle (YYYY-MM-DD).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'lister_depenses',
                    description: 'Liste les dépenses et charges d\'exploitation de l\'entreprise sur une date ou période donnée.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'date'   => ['type' => 'string', 'description' => 'Date ou période ("aujourdhui", "hier", "semaine", "mois", ou YYYY-MM-DD).'],
                            'limite' => ['type' => 'integer', 'description' => 'Nombre max à afficher (défaut 15).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_depense',
                    description: 'Enregistre une nouvelle dépense / charge d\'exploitation (loyer, électricité, transport, salaire, fournitures, etc.).',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'libelle'       => ['type' => 'string', 'description' => 'Libellé de la dépense.'],
                            'montant'       => ['type' => 'number', 'description' => 'Montant total en XOF.'],
                            'categorie'     => ['type' => 'string', 'description' => 'Nom ou mot-clé de la catégorie (ex: "Loyer", "Transport", "Électricité", "Salaire").'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'], 'description' => 'Mode de paiement (défaut: especes).'],
                            'date_depense'  => ['type' => 'string', 'description' => 'Date (YYYY-MM-DD, défaut aujourd\'hui).'],
                        ],
                        'required' => ['libelle', 'montant'],
                    ]
                )
            ),

            // ─── Outils Trésorerie & TVA (Lot B) ──────────────────────────────

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'soldes_tresorerie',
                    description: 'Retourne les soldes en temps réel des comptes de trésorerie (Caisse, Banque, Mobile Money) et le solde global disponible.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => (object) [],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'etat_tva',
                    description: 'Calcule l\'état de TVA SYSCOHADA sur une période (TVA collectée 443, TVA déductible achats & dépenses 445, TVA nette à payer 444 ou crédit à reporter).',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'periode'    => [
                                'type'        => 'string',
                                'enum'        => ['jour', 'semaine', 'mois', 'annee'],
                                'description' => 'Période à calculer (défaut : "mois").',
                            ],
                            'date_debut' => ['type' => 'string', 'description' => 'Date début optionnelle (YYYY-MM-DD).'],
                            'date_fin'   => ['type' => 'string', 'description' => 'Date fin optionnelle (YYYY-MM-DD).'],
                        ],
                    ]
                )
            ),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Dispatch des outils vers les méthodes Eloquent
    // ─────────────────────────────────────────────────────────────────────────

    private function dispatchTool(string $name, array $args, int $entrepriseId): array
    {
        try {
            return match ($name) {
                'lister_ventes'           => $this->toolListerVentes($entrepriseId, $args),
                'bilan_chiffre_affaires'  => $this->toolBilanCA($entrepriseId, $args),
                'verifier_stock'          => $this->toolVerifierStock($entrepriseId, $args['nom_produit'] ?? ''),
                'lister_ruptures_stock'   => $this->toolListeRuptures($entrepriseId, $args['type_alerte'] ?? 'tous'),
                'verifier_creances_client'=> $this->toolCreancesClient($entrepriseId, $args['nom_client'] ?? ''),
                'lister_clients'          => $this->toolListerClients($entrepriseId, $args),
                'top_produits_vendus'     => $this->toolTopProduits($entrepriseId, $args, (int) ($args['limite'] ?? 5)),
                'creer_client'            => $this->toolCreerClient($entrepriseId, $args),
                'creer_fournisseur'       => $this->toolCreerFournisseur($entrepriseId, $args),
                'creer_vente'             => $this->toolCreerVente($entrepriseId, $args),
                'creer_devis'             => $this->toolCreerDevis($entrepriseId, $args),
                'bilan_rentabilite'       => $this->toolBilanRentabilite($entrepriseId, $args),
                'lister_depenses'         => $this->toolListerDepenses($entrepriseId, $args),
                'creer_depense'           => $this->toolCreerDepense($entrepriseId, $args),
                'soldes_tresorerie'       => $this->toolSoldesTresorerie($entrepriseId),
                'etat_tva'                => $this->toolEtatTva($entrepriseId, $args),
                default                   => ['erreur' => "Outil inconnu : $name"],
            };
        } catch (\Throwable $e) {
            Log::error("[AiChatService] Tool [$name] error: " . $e->getMessage());
            return ['erreur' => "Impossible d'exécuter l'outil $name : " . $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Implémentations des outils
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Résout un intervalle de dates Carbon [$dateDebut, $dateFin, $label]
     * à partir des arguments (date, période, date_debut, date_fin).
     */
    private function resolveDateRange(array $args, string $defaultPeriode = 'mois'): array
    {
        $raw = trim((string) ($args['date'] ?? ($args['periode'] ?? $defaultPeriode)));
        $rawLower = mb_strtolower($raw);

        // Mots-clés temporels relatifs
        if ($rawLower === 'aujourdhui' || $rawLower === "aujourd'hui") {
            return [now()->startOfDay(), now()->endOfDay(), "aujourd'hui (" . now()->format('d/m/Y') . ")"];
        }
        if ($rawLower === 'hier') {
            $hier = now()->subDay();
            return [$hier->copy()->startOfDay(), $hier->copy()->endOfDay(), "hier (" . $hier->format('d/m/Y') . ")"];
        }
        if ($rawLower === 'avant_hier' || $rawLower === 'avant-hier' || $rawLower === 'avant hier') {
            $avant = now()->subDays(2);
            return [$avant->copy()->startOfDay(), $avant->copy()->endOfDay(), "avant-hier (" . $avant->format('d/m/Y') . ")"];
        }
        if ($rawLower === 'semaine' || $rawLower === 'cette semaine') {
            return [now()->startOfWeek(), now()->endOfWeek(), "cette semaine"];
        }
        if ($rawLower === 'mois' || $rawLower === 'ce mois') {
            return [now()->startOfMonth(), now()->endOfMonth(), "ce mois (" . now()->translatedFormat('F Y') . ")"];
        }

        // Intervalle date_debut et date_fin
        if (! empty($args['date_debut'])) {
            try {
                $debut = \Carbon\Carbon::parse(str_replace('/', '-', $args['date_debut']))->startOfDay();
                $fin   = ! empty($args['date_fin'])
                    ? \Carbon\Carbon::parse(str_replace('/', '-', $args['date_fin']))->endOfDay()
                    : now()->endOfDay();
                return [$debut, $fin, "du {$debut->format('d/m/Y')} au {$fin->format('d/m/Y')}"];
            } catch (\Throwable $e) {}
        }

        // Date spécifique (ex: "2026-11-25" ou "25/11/2026")
        if (! empty($raw)) {
            try {
                $cleanDate = str_replace('/', '-', $raw);
                $d = \Carbon\Carbon::parse($cleanDate);
                return [$d->copy()->startOfDay(), $d->copy()->endOfDay(), "le " . $d->format('d/m/Y')];
            } catch (\Throwable $e) {}
        }

        return [now()->startOfMonth(), now()->endOfMonth(), "ce mois"];
    }

    /**
     * Liste détaillée des ventes pour n'importe quelle date ou période.
     */
    private function toolListerVentes(int $entrepriseId, array $args): array
    {
        [$dateDebut, $dateFin, $label] = $this->resolveDateRange($args, 'aujourdhui');

        $limite = min(max((int) ($args['limite'] ?? 15), 1), 30);

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$dateDebut, $dateFin]);

        // Filtrer par client
        if (! empty($args['nom_client'])) {
            $nomClient = trim($args['nom_client']);
            $query->whereHas('client', function ($q) use ($nomClient) {
                $q->where('nom', 'like', '%' . $nomClient . '%');
            });
        }

        // Filtrer par statut de paiement
        if (! empty($args['statut_paiement']) && $args['statut_paiement'] !== 'tous') {
            $query->where('statut_paiement', $args['statut_paiement']);
        }

        $totalVentes = (clone $query)->count();
        $caTotal     = (float) (clone $query)->sum('total');
        $montantPaye = (float) (clone $query)->sum('montant_paye');

        $ventes = $query->with(['client', 'lignes.produit'])
            ->orderBy('created_at', 'desc')
            ->limit($limite)
            ->get();

        $liste = $ventes->map(function (Vente $v) {
            $articles = $v->lignes->map(function ($ligne) {
                $nom = $ligne->produit->nom ?? 'Article';
                return "{$ligne->quantite}x {$nom}";
            })->join(', ');

            return [
                'numero'          => $v->numero,
                'heure'           => $v->created_at ? $v->created_at->format('H:i') : '',
                'date'            => $v->created_at ? $v->created_at->format('d/m/Y') : '',
                'client'          => $v->client->nom ?? 'Client comptant',
                'articles'        => $articles ?: 'Aucun détail',
                'total_xof'       => (float) $v->total,
                'montant_paye'    => (float) $v->montant_paye,
                'reste_du'        => max(0, (float)$v->total - (float)$v->montant_paye),
                'statut_paiement' => $v->statut_paiement,
            ];
        })->toArray();

        return [
            'periode'           => $label,
            'total_ventes'      => $totalVentes,
            'ca_total_xof'      => $caTotal,
            'montant_percu_xof' => $montantPaye,
            'creances_xof'      => max(0, $caTotal - $montantPaye),
            'nb_affiches'       => count($liste),
            'ventes'            => $liste,
            'message'           => $totalVentes > 0
                ? "{$totalVentes} vente(s) trouvée(s) {$label} pour un total de " . number_format($caTotal, 0, ',', ' ') . " XOF."
                : "Aucune vente enregistrée {$label}.",
        ];
    }

    /**
     * Bilan du chiffre d'affaires sur une date précise, période ou intervalle.
     */
    private function toolBilanCA(int $entrepriseId, array $args): array
    {
        [$dateDebut, $dateFin, $labelPeriode] = $this->resolveDateRange($args, 'mois');

        $ventes = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$dateDebut, $dateFin])
            ->selectRaw('
                COUNT(*) as nb_ventes,
                COALESCE(SUM(total), 0) as ca_total,
                COALESCE(SUM(montant_paye), 0) as montant_percu,
                COALESCE(SUM(CASE WHEN statut_paiement IN (\'impayee\',\'partielle\') THEN total - montant_paye ELSE 0 END), 0) as creances
            ')
            ->first();

        return [
            'periode'           => $labelPeriode,
            'nb_ventes'         => (int) ($ventes->nb_ventes ?? 0),
            'ca_total_xof'      => (float) ($ventes->ca_total ?? 0),
            'montant_percu_xof' => (float) ($ventes->montant_percu ?? 0),
            'creances_xof'      => (float) ($ventes->creances ?? 0),
        ];
    }

    /**
     * Vérifie le stock d'un produit par son nom (recherche partielle).
     */
    private function toolVerifierStock(int $entrepriseId, string $nomProduit): array
    {
        $produits = Produit::where('entreprise_id', $entrepriseId)
            ->where('nom', 'like', '%' . $nomProduit . '%')
            ->where('actif', 1)
            ->with('stocks')
            ->limit(5)
            ->get();

        if ($produits->isEmpty()) {
            return [
                'trouve'  => false,
                'message' => "Aucun produit trouvé avec le nom « $nomProduit ».",
            ];
        }

        $resultats = $produits->map(function (Produit $produit) {
            $qte   = $produit->stocks->sum('quantite');
            $seuil = $produit->seuil_alerte_stock ?? 5;
            return [
                'nom'           => $produit->nom,
                'code_barre'    => $produit->code_barre,
                'prix_vente_xof'=> (float) $produit->prix_vente,
                'quantite'      => (int) $qte,
                'seuil_alerte'  => (int) $seuil,
                'statut'        => $qte <= 0 ? 'rupture' : ($qte <= $seuil ? 'alerte' : 'ok'),
            ];
        })->toArray();

        return [
            'trouve'    => true,
            'produits'  => $resultats,
        ];
    }

    /**
     * Liste les produits en rupture ou en alerte de stock.
     */
    private function toolListeRuptures(int $entrepriseId, string $typeAlerte): array
    {
        $query = Produit::where('entreprise_id', $entrepriseId)
            ->where('actif', 1)
            ->withSum('stocks as quantite_totale', 'quantite');

        $produits = $query->get()->filter(function (Produit $p) use ($typeAlerte) {
            $qte   = (int) ($p->quantite_totale ?? 0);
            $seuil = (int) ($p->seuil_alerte_stock ?? 5);

            return match ($typeAlerte) {
                'rupture' => $qte <= 0,
                'alerte'  => $qte > 0 && $qte <= $seuil,
                default   => $qte <= $seuil, // 'tous'
            };
        });

        if ($produits->isEmpty()) {
            return [
                'nb_produits'  => 0,
                'message'      => "Aucun produit en " . ($typeAlerte === 'rupture' ? 'rupture' : 'alerte') . " de stock.",
                'produits'     => [],
            ];
        }

        return [
            'nb_produits' => $produits->count(),
            'produits'    => $produits->map(fn(Produit $p) => [
                'nom'           => $p->nom,
                'quantite'      => (int) ($p->quantite_totale ?? 0),
                'seuil_alerte'  => (int) ($p->seuil_alerte_stock ?? 5),
                'statut'        => ((int)($p->quantite_totale ?? 0)) <= 0 ? 'rupture' : 'alerte',
            ])->values()->toArray(),
        ];
    }

    /**
     * Vérifie les créances d'un client par son nom.
     */
    private function toolCreancesClient(int $entrepriseId, string $nomClient): array
    {
        $clients = Client::where('entreprise_id', $entrepriseId)
            ->where('nom', 'like', '%' . $nomClient . '%')
            ->where('actif', 1)
            ->limit(3)
            ->get();

        if ($clients->isEmpty()) {
            return [
                'trouve'  => false,
                'message' => "Aucun client trouvé avec le nom « $nomClient ».",
            ];
        }

        $resultats = $clients->map(function (Client $client) {
            $creanceData = $client->ventes()
                ->where('type', 'vente')
                ->where('statut', 'validee')
                ->whereIn('statut_paiement', ['impayee', 'partielle'])
                ->selectRaw('COUNT(*) as nb_ventes, COALESCE(SUM(total - montant_paye), 0) as creance_totale')
                ->first();

            return [
                'nom'               => $client->nom,
                'telephone'         => $client->telephone,
                'limite_credit_xof' => (float) ($client->limite_credit ?? 0),
                'creance_xof'       => (float) ($creanceData->creance_totale ?? 0),
                'nb_ventes_impayees'=> (int) ($creanceData->nb_ventes ?? 0),
            ];
        })->toArray();

        return [
            'trouve'  => true,
            'clients' => $resultats,
        ];
    }

    /**
     * Liste les clients avec leurs informations et créances actuelles.
     */
    private function toolListerClients(int $entrepriseId, array $args): array
    {
        $limite    = min(max((int) ($args['limite'] ?? 10), 1), 50);
        $recherche = trim($args['recherche'] ?? '');

        $query = Client::where('entreprise_id', $entrepriseId)->where('actif', 1);

        if ($recherche !== '') {
            $query->where(function ($q) use ($recherche) {
                $q->where('nom', 'like', '%' . $recherche . '%')
                  ->orWhere('telephone', 'like', '%' . $recherche . '%');
            });
        }

        $totalClients = $query->count();
        $clients = $query->orderBy('nom', 'asc')->limit($limite)->get();

        $liste = $clients->map(function (Client $c) {
            return [
                'id'            => $c->id,
                'nom'           => $c->nom,
                'telephone'     => $c->telephone ?? 'Non renseigné',
                'limite_credit' => (float) ($c->limite_credit ?? 0),
                'creance_due'   => (float) $c->creance_actuelle,
            ];
        })->toArray();

        return [
            'total_clients' => $totalClients,
            'nb_affiches'   => count($liste),
            'clients'       => $liste,
            'message'       => "Total de {$totalClients} client(s) dans la base. Affichage des {$limite} premier(s) :",
        ];
    }

    /**
     * Top produits vendus sur une période ou date précise.
     */
    private function toolTopProduits(int $entrepriseId, array $args, int $limite): array
    {
        $limite = min(max($limite, 1), 20);
        [$dateDebut, $dateFin, $labelPeriode] = $this->resolveDateRange($args, 'mois');

        $resultats = DB::table('lignes_vente as lv')
            ->join('ventes as v', 'v.id', '=', 'lv.vente_id')
            ->join('produits as p', 'p.id', '=', 'lv.produit_id')
            ->where('v.entreprise_id', $entrepriseId)
            ->where('v.type', 'vente')
            ->where('v.statut', 'validee')
            ->whereBetween('v.created_at', [$dateDebut, $dateFin])
            ->groupBy('lv.produit_id', 'p.nom')
            ->orderByDesc('quantite_vendue')
            ->limit($limite)
            ->select([
                'p.nom',
                DB::raw('SUM(lv.quantite) as quantite_vendue'),
                DB::raw('SUM(lv.total_ligne) as ca_xof'),
            ])
            ->get();

        return [
            'periode'  => $labelPeriode,
            'top'      => $resultats->map(fn($r) => [
                'nom'              => $r->nom,
                'quantite_vendue'  => (int) $r->quantite_vendue,
                'ca_xof'           => (float) $r->ca_xof,
            ])->toArray(),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Outils de création (écriture)
    // ─────────────────────────────────────────────────────────────────────────

    private function toolCreerClient(int $entrepriseId, array $args): array
    {
        $nom       = trim($args['nom'] ?? '');
        $telephone = trim($args['telephone'] ?? '');
        if (empty($nom)) {
            return ['succes' => false, 'erreur' => 'Le nom du client est obligatoire.'];
        }
        if ($telephone) {
            $existant = Client::where('entreprise_id', $entrepriseId)->where('telephone', $telephone)->first();
            if ($existant) {
                return ['succes' => false, 'erreur' => "Un client avec le téléphone « $telephone » existe déjà : {$existant->nom}."];
            }
        }
        $client = Client::create([
            'entreprise_id' => $entrepriseId,
            'nom'           => $nom,
            'telephone'     => $telephone ?: null,
            'email'         => trim($args['email'] ?? '') ?: null,
            'adresse'       => trim($args['adresse'] ?? '') ?: null,
            'limite_credit' => isset($args['limite_credit']) ? (float) $args['limite_credit'] : null,
            'actif'         => 1,
        ]);
        return [
            'succes'        => true,
            'message'       => "Client « {$client->nom} » créé avec succès (ID : {$client->id}).",
            'client_id'     => $client->id,
            'nom'           => $client->nom,
            'telephone'     => $client->telephone,
            'limite_credit' => (float) ($client->limite_credit ?? 0),
        ];
    }

    private function toolCreerFournisseur(int $entrepriseId, array $args): array
    {
        $nom = trim($args['nom'] ?? '');
        if (empty($nom)) {
            return ['succes' => false, 'erreur' => 'Le nom du fournisseur est obligatoire.'];
        }
        $fournisseur = Fournisseur::create([
            'entreprise_id' => $entrepriseId,
            'nom'           => $nom,
            'telephone'     => trim($args['telephone'] ?? '') ?: null,
            'email'         => trim($args['email'] ?? '') ?: null,
            'adresse'       => trim($args['adresse'] ?? '') ?: null,
            'actif'         => 1,
        ]);
        return [
            'succes'         => true,
            'message'        => "Fournisseur « {$fournisseur->nom} » créé avec succès (ID : {$fournisseur->id}).",
            'fournisseur_id' => $fournisseur->id,
            'nom'            => $fournisseur->nom,
        ];
    }

    private function toolCreerVente(int $entrepriseId, array $args): array
    {
        $produitsDemandes = $args['produits'] ?? [];
        $modePaiement     = $args['mode_paiement'] ?? 'especes';
        if (empty($produitsDemandes)) {
            return ['succes' => false, 'erreur' => 'Aucun produit spécifié pour la vente.'];
        }
        $entrepot = Entrepot::where('entreprise_id', $entrepriseId)->where('est_principal', true)->where('actif', 1)->first()
            ?? Entrepot::where('entreprise_id', $entrepriseId)->where('actif', 1)->first();
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => 'Aucun entrepôt actif trouvé.'];
        }
        $session = SessionCaisse::where('entreprise_id', $entrepriseId)
            ->where('entrepot_id', $entrepot->id)
            ->where('statut', 'ouverte')
            ->latest()->first();

        $lignes  = [];
        $erreurs = [];
        foreach ($produitsDemandes as $item) {
            $nomProduit = $item['nom_produit'] ?? '';
            $quantite   = (int) ($item['quantite'] ?? 1);
            $produit = Produit::where('entreprise_id', $entrepriseId)
                ->where('nom', 'like', '%' . $nomProduit . '%')->where('actif', 1)->first();
            if (! $produit) { $erreurs[] = "Produit introuvable : « $nomProduit »."; continue; }
            $stock = Stock::where('produit_id', $produit->id)->where('entrepot_id', $entrepot->id)->first();
            $qteDisponible = $stock ? (int) $stock->quantite : 0;
            if ($qteDisponible < $quantite) {
                $erreurs[] = "Stock insuffisant pour « {$produit->nom} » : {$qteDisponible} dispo, {$quantite} demandé(s).";
                continue;
            }
            $lignes[] = [
                'produit_id'    => $produit->id,
                'variante_id'   => null,
                'quantite'      => $quantite,
                'prix_unitaire' => isset($item['prix_unitaire']) ? (float) $item['prix_unitaire'] : (float) $produit->prix_vente,
            ];
        }
        if (! empty($erreurs)) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }
        $clientId = null;
        if (! empty($args['nom_client'])) {
            $client = Client::where('entreprise_id', $entrepriseId)
                ->where('nom', 'like', '%' . $args['nom_client'] . '%')->where('actif', 1)->first();
            if (! $client) {
                return ['succes' => false, 'erreur' => "Client introuvable : « {$args['nom_client']} ». Créez-le d'abord."];
            }
            $clientId = $client->id;
        }
        $sousTotal = collect($lignes)->sum(fn($l) => $l['prix_unitaire'] * $l['quantite']);
        $remiseType = null; $remiseVal = null;
        if (! empty($args['remise_pourcent'])) {
            $remiseType = 'pourcentage'; $remiseVal = (float) $args['remise_pourcent'];
        }
        $paiements = [];
        if ($modePaiement !== 'credit') {
            $total       = $remiseType === 'pourcentage' ? round($sousTotal * (1 - $remiseVal / 100), 2) : $sousTotal;
            $montantPaye = isset($args['montant_paye']) ? min((float) $args['montant_paye'], $total) : $total;
            $paiements[] = ['mode' => $modePaiement, 'montant' => $montantPaye];
        }
        $userId = \App\Models\User::where('entreprise_id', $entrepriseId)->value('id');
        $vente = $this->venteService->creer([
            'entreprise_id'        => $entrepriseId,
            'entrepot_id'          => $entrepot->id,
            'client_id'            => $clientId,
            'session_caisse_id'    => $session?->id,
            'lignes'               => $lignes,
            'paiements'            => $paiements,
            'remise_globale_type'  => $remiseType,
            'remise_globale_valeur'=> $remiseVal,
            'user_id'              => $userId,
        ]);
        return [
            'succes'          => true,
            'message'         => "Vente {$vente->numero} créée avec succès. Total : " . number_format((float)$vente->total, 0, ',', ' ') . " XOF. Statut paiement : {$vente->statut_paiement}.",
            'vente_id'        => $vente->id,
            'numero'          => $vente->numero,
            'total_xof'       => (float) $vente->total,
            'statut_paiement' => $vente->statut_paiement,
        ];
    }

    private function toolCreerDevis(int $entrepriseId, array $args): array
    {
        $produitsDemandes = $args['produits'] ?? [];
        if (empty($produitsDemandes)) {
            return ['succes' => false, 'erreur' => 'Aucun produit spécifié.'];
        }
        $clientId = null;
        if (! empty($args['nom_client'])) {
            $client = Client::where('entreprise_id', $entrepriseId)
                ->where('nom', 'like', '%' . $args['nom_client'] . '%')->where('actif', 1)->first();
            if ($client) { $clientId = $client->id; }
        }
        $lignesDevis = [];
        $sousTotal   = 0;
        $erreurs     = [];
        foreach ($produitsDemandes as $item) {
            $nomProduit = $item['nom_produit'] ?? '';
            $quantite   = (int) ($item['quantite'] ?? 1);
            $produit = Produit::where('entreprise_id', $entrepriseId)
                ->where('nom', 'like', '%' . $nomProduit . '%')->where('actif', 1)->first();
            if (! $produit) { $erreurs[] = "Produit introuvable : « $nomProduit »."; continue; }
            $prixUnit   = isset($item['prix_unitaire']) ? (float) $item['prix_unitaire'] : (float) $produit->prix_vente;
            $totalLigne = round($prixUnit * $quantite, 2);
            $sousTotal += $totalLigne;
            $lignesDevis[] = ['produit_id' => $produit->id, 'quantite' => $quantite, 'prix_unitaire' => $prixUnit, 'total_ligne' => $totalLigne, 'remise_type' => null, 'remise_valeur' => null];
        }
        if (! empty($erreurs)) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }
        $remiseType = null; $remiseVal  = 0; $totalHt = $sousTotal;
        if (! empty($args['remise_pourcent'])) {
            $remiseType = 'pourcentage'; $remiseVal = (float) $args['remise_pourcent'];
            $totalHt    = round($sousTotal * (1 - $remiseVal / 100), 2);
        }
        $validite  = (int) ($args['validite_jours'] ?? 30);
        $userId    = \App\Models\User::where('entreprise_id', $entrepriseId)->value('id');
        $numero    = $this->numerotation->suivant($entrepriseId, 'devis');
        $devis = Devis::create([
            'entreprise_id'        => $entrepriseId,
            'numero'               => $numero,
            'date_emission'        => now(),
            'date_validite'        => now()->addDays($validite),
            'statut'               => 'brouillon',
            'client_comptant'      => $clientId === null,
            'client_id'            => $clientId,
            'sous_total'           => $sousTotal,
            'remise_globale_type'  => $remiseType,
            'remise_globale_valeur'=> $remiseVal ?: null,
            'total_ht'             => $totalHt,
            'tva'                  => 0,
            'total_ttc'            => $totalHt,
            'notes'                => $args['notes'] ?? null,
            'user_id'              => $userId,
        ]);
        foreach ($lignesDevis as $ligne) {
            LigneDevis::create(array_merge($ligne, ['devis_id' => $devis->id]));
        }
        return [
            'succes'      => true,
            'message'     => "Devis {$devis->numero} créé avec succès. Total : " . number_format($totalHt, 0, ',', ' ') . " XOF. Valide jusqu'au " . now()->addDays($validite)->format('d/m/Y') . ".",
            'devis_id'    => $devis->id,
            'numero'      => $devis->numero,
            'total_xof'   => $totalHt,
            'nb_articles' => count($lignesDevis),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Outils Finances & Dépenses (Lot A)
    // ─────────────────────────────────────────────────────────────────────────

    private function toolBilanRentabilite(int $entrepriseId, array $args): array
    {
        [$debut, $fin, $label] = $this->rapportFinancier->resolveDates(
            $args['periode'] ?? 'mois',
            $args['date_debut'] ?? null,
            $args['date_fin'] ?? null
        );

        $resultat  = $this->rapportFinancier->compteResultat($entrepriseId, $debut, $fin);
        $situation = $this->rapportFinancier->situationPatrimoniale($entrepriseId);

        return [
            'periode'                    => $label,
            'ca_brut_xof'                => $resultat['ca_brut'],
            'avoirs_xof'                 => $resultat['avoirs'],
            'ca_net_xof'                 => $resultat['ca_net'],
            'cout_marchandises_xof'      => $resultat['cout_achats_marchandises_vendues'],
            'marge_brute_xof'            => $resultat['marge_brute'],
            'taux_marge_pct'             => $resultat['taux_marge_pct'],
            'charges_total_xof'          => $resultat['charges_total_ttc'],
            'charges_par_categorie'      => $resultat['charges_par_categorie'],
            'ecarts_caisse_xof'          => $resultat['ecarts_caisse'],
            'pertes_inventaire_xof'      => $resultat['pertes_inventaire'],
            'excedents_inventaire_xof'   => $resultat['excedents_inventaire'],
            'nb_ecarts_inventaire_sans_cout' => $resultat['nb_ecarts_inventaire_sans_cout'],
            'benefice_net_exploitation'  => $resultat['resultat_net_exploitation'],
            'taux_rentabilite_pct'       => $resultat['taux_rentabilite_pct'],
            'valeur_stock_cmp_xof'       => $situation['valeur_stock_cmp'],
            'creances_clients_xof'       => $situation['creances_clients_total'],
            'dettes_fournisseurs_xof'    => $situation['dettes_fournisseurs_total'],
        ];
    }

    private function toolListerDepenses(int $entrepriseId, array $args): array
    {
        [$debut, $fin, $label] = $this->resolveDateRange($args, 'mois');
        $limite = min(max((int) ($args['limite'] ?? 15), 1), 30);

        $query = Depense::where('entreprise_id', $entrepriseId)
            ->where('statut', '!=', 'annulee')
            ->whereBetween('date_depense', [$debut->toDateString(), $fin->toDateString()])
            ->with('categorie:id,nom,code_syscohada');

        $total     = (float) (clone $query)->sum('montant_ttc');
        $nbTotal   = (clone $query)->count();
        $depenses  = $query->orderByDesc('date_depense')->limit($limite)->get();

        return [
            'periode'     => $label,
            'nb_total'    => $nbTotal,
            'total_xof'   => $total,
            'depenses'    => $depenses->map(fn (Depense $d) => [
                'numero'         => $d->numero,
                'date'           => $d->date_depense?->format('d/m/Y'),
                'libelle'        => $d->libelle,
                'categorie'      => $d->categorie?->nom,
                'code_syscohada' => $d->categorie?->code_syscohada,
                'montant_xof'    => (float) $d->montant_ttc,
                'mode_paiement'  => $d->mode_paiement,
                'statut'         => $d->statut,
            ])->toArray(),
        ];
    }

    private function toolCreerDepense(int $entrepriseId, array $args): array
    {
        $libelle = trim($args['libelle'] ?? '');
        $montant = (float) ($args['montant'] ?? 0);

        if ($libelle === '' || $montant <= 0) {
            return ['succes' => false, 'erreur' => 'Le libellé et un montant positif sont obligatoires.'];
        }

        if (! CategorieDepense::where('entreprise_id', $entrepriseId)->exists()) {
            CategorieDepense::creerCategoriesParDefaut($entrepriseId);
        }

        $categorieKeyword = trim($args['categorie'] ?? '');
        $categorie        = null;

        if ($categorieKeyword !== '') {
            $categorie = CategorieDepense::where('entreprise_id', $entrepriseId)
                ->where('actif', true)
                ->where(function ($q) use ($categorieKeyword) {
                    $q->where('nom', 'like', "%{$categorieKeyword}%")
                      ->orWhere('code_syscohada', $categorieKeyword);
                })
                ->first();
        }

        if (! $categorie) {
            $categorie = CategorieDepense::where('entreprise_id', $entrepriseId)
                ->where('actif', true)
                ->where('code_syscohada', '658')
                ->first()
                ?? CategorieDepense::where('entreprise_id', $entrepriseId)->where('actif', true)->first();
        }

        $userId = \App\Models\User::where('entreprise_id', $entrepriseId)->value('id');

        $depense = $this->depenseService->creer([
            'entreprise_id'        => $entrepriseId,
            'date_depense'         => $args['date_depense'] ?? now()->toDateString(),
            'categorie_depense_id' => $categorie->id,
            'libelle'              => $libelle,
            'montant_ht'           => $montant,
            'tva_montant'          => 0,
            'montant_ttc'          => $montant,
            'mode_paiement'        => $args['mode_paiement'] ?? 'especes',
            'statut'               => 'payee',
            'user_id'              => $userId,
        ]);

        return [
            'succes'         => true,
            'message'        => "Dépense {$depense->numero} enregistrée ({$categorie->nom} — {$categorie->code_syscohada}) pour " . number_format($montant, 0, ',', ' ') . " XOF.",
            'depense_id'     => $depense->id,
            'numero'         => $depense->numero,
            'categorie'      => $categorie->nom,
            'code_syscohada' => $categorie->code_syscohada,
            'montant_xof'    => (float) $depense->montant_ttc,
        ];
    }

    private function toolSoldesTresorerie(int $entrepriseId): array
    {
        return $this->tresorerieService->soldesParEntreprise($entrepriseId);
    }

    private function toolEtatTva(int $entrepriseId, array $args): array
    {
        [$debut, $fin, $label] = $this->resolveDateRange($args, 'mois');

        return array_merge(
            ['periode_label' => $label],
            $this->tvaService->calculerPeriode($entrepriseId, $debut, $fin)
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Transforme un tableau brut de messages en objets MessageData,
     * en ajoutant d'abord le system prompt.
     */
    private function buildHistory(array $messages): array
    {
        $history = [
            new MessageData(
                content: self::SYSTEM_PROMPT,
                role: RoleType::SYSTEM,
            ),
        ];

        foreach ($messages as $msg) {
            $history[] = new MessageData(
                content: $msg['content'],
                role: $msg['role'] === 'assistant' ? RoleType::ASSISTANT : RoleType::USER,
            );
        }

        return $history;
    }

    /**
     * Convertit les tool_calls bruts (array) en objets ToolCallData.
     */
    private function parseToolCalls(array $rawToolCalls): array
    {
        return array_map(function (array $tc) {
            return new ToolCallData(
                id:       $tc['id'] ?? null,
                type:     $tc['type'] ?? 'function',
                function: new FunctionData(
                    name:      $tc['function']['name'] ?? '',
                    arguments: $tc['function']['arguments'] ?? '{}',
                ),
            );
        }, $rawToolCalls);
    }
}
