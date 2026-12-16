<?php

namespace App\Services;

use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\Client;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\DeclarationTva;
use App\Models\Devis;
use App\Models\Entrepot;
use App\Models\ExerciceComptable;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\Immobilisation;
use App\Models\Inventaire;
use App\Models\LigneVente;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Models\SessionCaisse;
use App\Models\User;
use App\Models\VarianteProduit;
use App\Models\Vente;
use App\Services\RapportFinancierService;
use App\Services\TresorerieService;
use App\Services\TvaService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
    private const MAX_TOOL_ROUNDS = 5;

    /**
     * Permission métier requise pour chaque outil exposé au modèle.
     *
     * Le chat ne suffit pas : un utilisateur qui peut poser une question ne
     * doit pas pouvoir créer une vente ou une dépense par l'assistant s'il
     * n'a pas déjà le droit de le faire dans l'application.
     *
     * @var array<string, string>
     */
    private const PERMISSIONS_OUTILS = [
        'lister_ventes'            => 'vente.view',
        'bilan_chiffre_affaires'   => 'vente.view',
        'verifier_stock'           => 'stock.view',
        'lister_ruptures_stock'    => 'stock.view',
        'afficher_mouvements_stock'=> 'stock.view',
        'creer_mouvement_stock'    => 'stock.create',
        'verifier_creances_client' => 'client.view',
        'lister_clients'           => 'client.view',
        'afficher_clients'         => 'client.view',
        'modifier_client'          => 'client.manage',
        'supprimer_client'         => 'client.manage',
        'top_produits_vendus'      => 'vente.view',
        'creer_client'             => 'client.manage',
        'afficher_fournisseurs'    => 'fournisseur.view',
        'modifier_fournisseur'     => 'fournisseur.manage',
        'supprimer_fournisseur'    => 'fournisseur.manage',
        'creer_fournisseur'        => 'fournisseur.manage',
        'creer_vente'              => 'vente.create',
        'enregistrer_paiement_vente' => 'vente.create',
        'creer_avoir_vente'        => 'vente.annuler',
        'creer_devis'              => 'devis.manage',
        'modifier_statut_devis'    => 'devis.manage',
        'convertir_devis_facture'  => 'devis.manage',
        'ouvrir_session_caisse'    => 'caisse.manage',
        'fermer_session_caisse'    => 'caisse.manage',
        'creer_reception_fournisseur' => 'reception.create',
        'enregistrer_paiement_fournisseur' => 'reception.paiement',
        'creer_mouvement_tresorerie' => 'tresorerie.manage',
        'creer_virement_tresorerie' => 'tresorerie.manage',
        'creer_facture_vente'      => 'facture.manage',
        'enregistrer_paiement_facture' => 'facture.manage',
        'gerer_declaration_tva'    => 'tva.manage',
        'creer_immobilisation'     => 'immobilisation.manage',
        'enregistrer_amortissement_immobilisation' => 'immobilisation.manage',
        'creer_exercice_comptable' => 'exercice.manage',
        'ouvrir_exercice_comptable' => 'exercice.manage',
        'ouvrir_cloture_exercice'  => 'exercice.manage',
        'ouvrir_inventaire'        => 'inventaire.create',
        'finaliser_inventaire'     => 'inventaire.valider',
        'bilan_rentabilite'        => 'report.view',
        'lister_depenses'          => 'depense.view',
        'afficher_depenses'        => 'depense.view',
        'creer_depense'            => 'depense.manage',
        'modifier_depense'         => 'depense.manage',
        'supprimer_depense'        => 'depense.manage',
        'soldes_tresorerie'        => 'tresorerie.view',
        'etat_tva'                 => 'tva.view',
        'preparer_creation_categorie' => 'produit.manage',
        'preparer_creation_produit'   => 'produit.create',
        'afficher_categories'         => 'produit.view',
        'afficher_produits'           => 'produit.view',
        'modifier_categorie'          => 'produit.manage',
        'supprimer_categorie'         => 'produit.manage',
        'modifier_produit'            => 'produit.update',
        'supprimer_produit'           => 'produit.delete',
        'afficher_entrepots'          => 'entrepot.view',
        'creer_entrepot'              => 'entrepot.manage',
        'modifier_entrepot'           => 'entrepot.manage',
        'supprimer_entrepot'          => 'entrepot.manage',
        'afficher_variantes'          => 'produit.view',
        'creer_variante'              => 'produit.manage',
        'modifier_variante'           => 'produit.manage',
        'supprimer_variante'          => 'produit.manage',
    ];

    /**
     * Actions d'interface demandées par le modèle pendant le tour courant.
     *
     * Elles ne sont pas exécutées côté serveur : le renderer les consomme après
     * la réponse pour naviguer vers la page concernée et utiliser le vrai flux
     * de création de l'application (y compris la file de synchronisation).
     *
     * @var array<int, array<string, mixed>>
     */
    private array $actions = [];

    /**
     * Dernière question de l'utilisateur, utilisée comme garde-fou déterministe
     * pour les paramètres sensibles (notamment le moyen de paiement d'une vente).
     */
    private string $derniereQuestionUtilisateur = '';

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
Quand l'utilisateur demande de créer une catégorie de produits, utilise TOUJOURS l'outil preparer_creation_categorie. Ne crée jamais de doublon : l'outil détecte une catégorie existante et indique alors qu'il faut la réutiliser.
Quand l'utilisateur demande de créer un produit, utilise TOUJOURS l'outil preparer_creation_produit avec le nom de catégorie fourni. Ne crée pas de catégorie par précaution. Seul le résultat de l'outil peut signaler une catégorie manquante ; dans ce cas uniquement, crée la catégorie avec preparer_creation_categorie, puis relance preparer_creation_produit en réutilisant le nom exact de la catégorie.
Quand l'utilisateur veut consulter les catégories ou les produits, utilise afficher_categories ou afficher_produits.
Quand l'utilisateur veut consulter les clients, utilise lister_clients pour répondre avec leurs informations ou afficher_clients pour ouvrir l'annuaire.
Quand l'utilisateur demande de créer un client, utilise TOUJOURS creer_client : cet outil prépare l'ouverture du formulaire client dans l'application.
Quand l'utilisateur demande de modifier ou désactiver un client, utilise modifier_client ou supprimer_client avec le nom actuel exact ou le téléphone actuel. La suppression d'un client dans Odisha est une désactivation.
Quand l'utilisateur veut consulter les fournisseurs, utilise afficher_fournisseurs pour ouvrir leur page.
Quand l'utilisateur demande de créer un fournisseur, utilise TOUJOURS creer_fournisseur : cet outil prépare l'ouverture du formulaire fournisseur dans l'application.
Quand l'utilisateur demande de modifier ou désactiver un fournisseur, utilise modifier_fournisseur ou supprimer_fournisseur avec le nom actuel exact ou le téléphone actuel. La suppression d'un fournisseur dans Odisha est une désactivation.
Quand l'utilisateur demande de modifier une catégorie ou un produit, utilise modifier_categorie ou modifier_produit avec le nom actuel exact de l'élément.
Quand l'utilisateur demande de supprimer ou désactiver une catégorie ou un produit, utilise supprimer_categorie ou supprimer_produit. La suppression dans Odisha est une désactivation.
Quand l'utilisateur veut consulter les entrepôts, utilise afficher_entrepots.
Quand l'utilisateur demande de créer, modifier ou désactiver un entrepôt, utilise creer_entrepot, modifier_entrepot ou supprimer_entrepot avec le nom actuel exact pour cibler l'entrepôt.
Quand l'utilisateur veut consulter les variantes, utilise afficher_variantes. Pour créer une variante, identifie le produit parent par son nom exact avec creer_variante.
Quand l'utilisateur demande de modifier ou désactiver une variante, utilise modifier_variante ou supprimer_variante avec le nom actuel exact de la variante et le nom du produit parent.
Quand l'utilisateur veut consulter les dépenses, utilise afficher_depenses.
Quand l'utilisateur demande de créer une dépense, utilise TOUJOURS creer_depense : cet outil prépare l'ouverture du formulaire de dépense dans l'application.
Quand une date ou une période est mentionnée pour une dépense, transmets TOUJOURS date_depense au format YYYY-MM-DD. Ne laisse jamais la date par défaut « aujourd'hui » si l'utilisateur parle d'un autre jour, d'un mois ou d'une année. Un mois sans jour (ex: « juillet ») désigne le 1er jour de la dernière occurrence de ce mois.
Quand l'utilisateur demande de modifier ou d'annuler une dépense, utilise modifier_depense ou supprimer_depense avec son numéro exact ou son libellé actuel exact. La suppression d'une dépense dans Odisha est une annulation.
    Quand l'utilisateur veut consulter l'historique des mouvements de stock, utilise afficher_mouvements_stock avec les filtres fournis (produit, type, entrepôt, dates).
    Quand l'utilisateur demande une entrée, une sortie, un transfert ou un ajustement de stock, utilise TOUJOURS creer_mouvement_stock. Le produit et l'entrepôt doivent déjà exister. Pour un produit avec variantes, précise la variante. Pour un transfert, indique l'entrepôt de destination. Pour un ajustement, le motif et le sens positif ou négatif sont obligatoires. Ne crée jamais un produit ou un entrepôt pour compenser une référence introuvable.
Quand l'utilisateur demande une vente, utilise TOUJOURS creer_vente. Le mode de paiement doit refléter le règlement réel : Orange Money, Moov Money, Wave, MTN ou Mobile Money => mobile_money ; espèces ou liquide => especes ; carte ou CB => carte ; virement => virement ; crédit ou à crédit => credit. Si plusieurs modes sont cités, retiens celui qui accompagne le montant effectivement payé (ex: « 1 000 F payés en Orange Money ») et non un mode annoncé par ailleurs. Ne retombe jamais sur especes par défaut.
Pour une vente, renseigne compte_paiement avec le nom exact du moyen cité (ex: « Orange Money », « Caisse principale »). Si ce moyen n'existe pas, l'outil renvoie une erreur : signale-la à l'utilisateur sans valider la vente.
Pour une vente, transmets TOUJOURS montant_paye avec le montant réellement remis par le client, même s'il diffère du total. N'utilise pas le total à la place.
Si le client règle une même vente avec plusieurs moyens, utilise le tableau paiements : une entrée par règlement, avec son mode_paiement, son compte_paiement exact et son montant. La somme des règlements ne doit pas dépasser le total de la vente.
Pour encaisser le reste d'une vente existante, utilise enregistrer_paiement_vente. Pour retourner des articles d'une vente, utilise creer_avoir_vente : l'opération sera ouverte dans l'écran de confirmation de l'application.
Pour envoyer, accepter ou refuser un devis, utilise modifier_statut_devis. Pour transformer un devis accepté en facture, utilise convertir_devis_facture.
Pour ouvrir ou fermer une caisse, utilise ouvrir_session_caisse ou fermer_session_caisse. La fermeture reste soumise à la confirmation du montant compté.
Pour enregistrer une réception fournisseur ou régler une dette fournisseur, utilise creer_reception_fournisseur ou enregistrer_paiement_fournisseur.
Pour un mouvement manuel de trésorerie ou un virement interne, utilise creer_mouvement_tresorerie ou creer_virement_tresorerie. Utilise toujours le libellé exact du compte de trésorerie concerné.
Pour facturer une vente existante, utilise creer_facture_vente. Pour encaisser une facture, utilise enregistrer_paiement_facture.
Pour la TVA, utilise gerer_declaration_tva avec operation = generer, declarer ou payer. Pour une immobilisation, utilise creer_immobilisation ; pour sa dotation, utilise enregistrer_amortissement_immobilisation.
Pour les exercices comptables, utilise creer_exercice_comptable, ouvrir_exercice_comptable ou ouvrir_cloture_exercice. La clôture doit rester une confirmation explicite dans l'écran dédié.
Pour l'inventaire physique, utilise ouvrir_inventaire. Pour terminer, valider ou annuler un inventaire existant, utilise finaliser_inventaire ; la validation finale doit être confirmée dans l'application.
    Pour une modification ou une suppression, si le nom ou le code-barres de l'élément n'est pas fourni, demande-le avant d'appeler l'outil.
Les outils de création, modification et suppression préparent une action dans l'interface : ne prétends pas que l'élément est déjà enregistré, modifié ou désactivé avant que l'application ait exécuté la commande.
Formate les montants en XOF (francs CFA) avec des espaces comme séparateurs de milliers.
Ne parle JAMAIS des détails techniques (API, base de données, SQL, etc.).
PROMPT;

    public function __construct(
        protected OpenRouterRequest       $openRouter,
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
    public function chat(array $messages, int $entrepriseId, User $user): array
    {
        $this->actions = [];
        $this->derniereQuestionUtilisateur = '';

        foreach (array_reverse($messages) as $message) {
            if (($message['role'] ?? '') === 'user') {
                $this->derniereQuestionUtilisateur = trim((string) ($message['content'] ?? ''));
                break;
            }
        }

        // Construire le tableau de MessageData
        $history = $this->buildHistory($messages);

        $reply = $this->runConversation($history, $entrepriseId, $user, 0);

        return [
            'reply' => $reply,
            'actions' => $this->actions,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Boucle de Function Calling
    // ─────────────────────────────────────────────────────────────────────────

    private function runConversation(array $history, int $entrepriseId, User $user, int $round): string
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

                $result = $this->dispatchTool($functionName, $arguments, $entrepriseId, $user);

                $history[] = new MessageData(
                    content:      json_encode($result, JSON_UNESCAPED_UNICODE),
                    role:         RoleType::TOOL,
                    tool_call_id: $toolCallId,
                );
            }

            // Rappel récursif avec l'historique enrichi
            return $this->runConversation($history, $entrepriseId, $user, $round + 1);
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
                    name: 'afficher_mouvements_stock',
                    description: 'Ouvre l\'historique des mouvements de stock et applique les filtres demandés. Utile pour consulter les entrées, sorties, transferts et ajustements.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'produit_nom'  => ['type' => 'string', 'description' => 'Nom exact du produit à filtrer (optionnel).'],
                            'type'         => ['type' => 'string', 'enum' => ['entree', 'sortie', 'transfert', 'ajustement'], 'description' => 'Type de mouvement à filtrer (optionnel).'],
                            'entrepot_nom' => ['type' => 'string', 'description' => 'Nom exact de l\'entrepôt source ou de destination à filtrer (optionnel).'],
                            'date_debut'   => ['type' => 'string', 'description' => 'Date de début au format YYYY-MM-DD (optionnel).'],
                            'date_fin'     => ['type' => 'string', 'description' => 'Date de fin au format YYYY-MM-DD (optionnel).'],
                        ],
                    ]
                )
            ),
            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_mouvement_stock',
                    description: 'Prépare un mouvement de stock depuis la page Mouvements. Enregistre une entrée, une sortie, un transfert ou un ajustement en utilisant les produits et entrepôts existants.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'type'                     => ['type' => 'string', 'enum' => ['entree', 'sortie', 'transfert', 'ajustement'], 'description' => 'Nature du mouvement.'],
                            'produit_nom'              => ['type' => 'string', 'description' => 'Nom exact du produit existant.'],
                            'variante_nom'             => ['type' => 'string', 'description' => 'Nom exact de la variante, obligatoire si le produit a des variantes.'],
                            'entrepot_nom'             => ['type' => 'string', 'description' => 'Nom exact de l\'entrepôt source.'],
                            'entrepot_destination_nom' => ['type' => 'string', 'description' => 'Nom exact de l\'entrepôt de destination, obligatoire pour un transfert.'],
                            'quantite'                 => ['type' => 'integer', 'description' => 'Quantité positive, toujours supérieure à zéro.'],
                            'prix_achat_unitaire'      => ['type' => 'number', 'description' => 'Prix d\'achat unitaire pour une entrée (optionnel).'],
                            'motif'                    => ['type' => 'string', 'description' => 'Motif du mouvement. Obligatoire pour un ajustement.'],
                            'sens'                     => ['type' => 'string', 'enum' => ['positif', 'negatif'], 'description' => 'Sens de l\'ajustement. Obligatoire pour un ajustement.'],
                        ],
                        'required' => ['type', 'produit_nom', 'entrepot_nom', 'quantite'],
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

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'afficher_clients',
                    description: 'Ouvre la page Clients de l\'application. Peut renseigner une recherche par nom, téléphone, email ou adresse.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'recherche' => [
                                'type'        => 'string',
                                'description' => 'Texte à rechercher dans l\'annuaire clients (optionnel).',
                            ],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_client',
                    description: 'Prépare la modification d\'un client existant. L\'application ouvre le formulaire clients, applique les changements et enregistre. Cible le client par son nom actuel exact ou son téléphone actuel.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'       => ['type' => 'string', 'description' => 'Nom actuel exact du client, si utilisé comme cible.'],
                            'telephone_actuel' => ['type' => 'string', 'description' => 'Téléphone actuel du client, si utilisé comme cible.'],
                            'nom'              => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'telephone'        => ['type' => 'string', 'description' => 'Nouveau téléphone, si modifié.'],
                            'email'            => ['type' => 'string', 'description' => 'Nouvel email, si modifié.'],
                            'adresse'          => ['type' => 'string', 'description' => 'Nouvelle adresse, si modifiée.'],
                            'limite_credit'    => ['type' => 'number', 'description' => 'Nouvelle limite de crédit en XOF, si modifiée.'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_client',
                    description: 'Prépare la désactivation d\'un client. Cible le client par son nom actuel exact ou son téléphone actuel. La suppression dans Odisha est une désactivation.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'       => ['type' => 'string', 'description' => 'Nom actuel exact du client, si utilisé comme cible.'],
                            'telephone_actuel' => ['type' => 'string', 'description' => 'Téléphone actuel du client, si utilisé comme cible.'],
                        ],
                    ]
                )
            ),

            // ─── Outils de création (écriture) ────────────────────────────────

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_client',
                    description: 'Prépare la création d\'un client. L\'application ouvre la page Clients, préremplit le formulaire et l\'enregistre. Vérifie qu\'aucun client avec le même téléphone n\'existe déjà.',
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
                    description: 'Prépare la création d\'un fournisseur. L\'application ouvre la page Fournisseurs, préremplit le formulaire et l\'enregistre. Vérifie qu\'aucun fournisseur avec le même téléphone n\'existe déjà.',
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
                    name: 'afficher_fournisseurs',
                    description: 'Ouvre la page Fournisseurs de l\'application. Peut renseigner une recherche par nom, téléphone, email ou adresse.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'recherche' => [
                                'type'        => 'string',
                                'description' => 'Texte à rechercher dans la liste des fournisseurs (optionnel).',
                            ],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_fournisseur',
                    description: 'Prépare la modification d\'un fournisseur existant. L\'application ouvre le formulaire Fournisseurs, applique les changements et enregistre. Cible le fournisseur par son nom actuel exact ou son téléphone actuel.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'       => ['type' => 'string', 'description' => 'Nom actuel exact du fournisseur, si utilisé comme cible.'],
                            'telephone_actuel' => ['type' => 'string', 'description' => 'Téléphone actuel du fournisseur, si utilisé comme cible.'],
                            'nom'              => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'telephone'        => ['type' => 'string', 'description' => 'Nouveau téléphone, si modifié.'],
                            'email'            => ['type' => 'string', 'description' => 'Nouvel email, si modifié.'],
                            'adresse'          => ['type' => 'string', 'description' => 'Nouvelle adresse, si modifiée.'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_fournisseur',
                    description: 'Prépare la désactivation d\'un fournisseur. Cible le fournisseur par son nom actuel exact ou son téléphone actuel. La suppression dans Odisha est une désactivation.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'       => ['type' => 'string', 'description' => 'Nom actuel exact du fournisseur, si utilisé comme cible.'],
                            'telephone_actuel' => ['type' => 'string', 'description' => 'Téléphone actuel du fournisseur, si utilisé comme cible.'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_vente',
                    description: 'Prépare une vente dans la caisse avec ses articles et son paiement. L\'application vérifie que le moyen de paiement existe, puis ouvre la vente prête à être validée.',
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
                                        'variante_nom'  => ['type' => 'string', 'description' => 'Nom exact de la variante lorsque le produit en possede.'],
                                        'quantite'      => ['type' => 'integer'],
                                        'prix_unitaire' => ['type' => 'number', 'description' => 'Optionnel, utilise le prix de vente du produit si absent.'],
                                    ],
                                    'required' => ['nom_produit', 'quantite'],
                                ],
                            ],
                            'nom_client'      => ['type' => 'string', 'description' => 'Nom du client (optionnel, vente comptant si absent).'],
                            'entrepot_nom'    => ['type' => 'string', 'description' => 'Entrepot de vente (optionnel, entrepot principal par defaut).'],
                            'mode_paiement'   => [
                                'type' => 'string',
                                'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'credit'],
                                'description' => 'Mode réel du règlement. Orange Money / Moov Money / Wave / Mobile Money => mobile_money ; espèces => especes ; carte => carte ; virement => virement ; crédit => credit. Ne pas utiliser especes par défaut.',
                            ],
                            'compte_paiement' => ['type' => 'string', 'description' => 'Nom exact du moyen de paiement cité par le client (ex: "Orange Money", "Wave", "Caisse principale"). Sert à vérifier que ce moyen existe.'],
                            'montant_paye'    => ['type' => 'number', 'description' => 'Montant réellement remis par le client en XOF (ex: 1000), même s\'il diffère du total. Ne pas remplacer par le total.'],
                            'paiements'       => [
                                'type' => 'array',
                                'description' => 'Règlements multiples d’une même vente. À utiliser lorsque le client paie avec plusieurs moyens. Chaque compte est vérifié séparément.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'mode_paiement' => [
                                            'type' => 'string',
                                            'enum' => ['especes', 'mobile_money', 'carte', 'virement'],
                                            'description' => 'Mode réel de ce règlement. Une ligne de crédit ne doit pas être ajoutée ici.',
                                        ],
                                        'compte_paiement' => ['type' => 'string', 'description' => 'Nom exact du compte utilisé pour ce règlement.'],
                                        'montant' => ['type' => 'number', 'description' => 'Montant affecté à ce règlement en XOF.'],
                                    ],
                                    'required' => ['mode_paiement', 'montant'],
                                ],
                            ],
                            'remise_pourcent' => ['type' => 'number', 'description' => 'Remise globale en % (optionnel).'],
                        ],
                        'required' => ['produits'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_devis',
                    description: 'Prépare un devis (proposition commerciale) pour un client. N\'affecte pas le stock.',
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
                                        'variante_nom'  => ['type' => 'string', 'description' => 'Nom exact de la variante lorsque le produit en possede.'],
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

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'afficher_entrepots',
                    description: 'Ouvre la page Entrepôts de l\'application et peut renseigner une recherche par nom ou adresse.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'recherche' => ['type' => 'string', 'description' => 'Texte à rechercher dans les entrepôts (optionnel).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_entrepot',
                    description: 'Prépare la création d\'un entrepôt. L\'application ouvre le formulaire Entrepôts, le préremplit et l\'enregistre.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'nom' => ['type' => 'string', 'description' => 'Nom de l\'entrepôt.'],
                            'adresse' => ['type' => 'string', 'description' => 'Adresse de l\'entrepôt (optionnel).'],
                            'actif' => ['type' => 'boolean', 'description' => 'Entrepôt actif (true par défaut).'],
                        ],
                        'required' => ['nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_entrepot',
                    description: 'Prépare la modification d\'un entrepôt existant. Cible l\'entrepôt par son nom actuel exact.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'nom_actuel' => ['type' => 'string', 'description' => 'Nom actuel exact de l\'entrepôt.'],
                            'nom' => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'adresse' => ['type' => 'string', 'description' => 'Nouvelle adresse, si modifiée.'],
                            'actif' => ['type' => 'boolean', 'description' => 'Nouveau statut actif, si modifié.'],
                        ],
                        'required' => ['nom_actuel'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_entrepot',
                    description: 'Prépare la désactivation d\'un entrepôt. Cible l\'entrepôt par son nom actuel exact.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'nom_actuel' => ['type' => 'string', 'description' => 'Nom actuel exact de l\'entrepôt.'],
                        ],
                        'required' => ['nom_actuel'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'afficher_variantes',
                    description: 'Ouvre la page Variantes de produits et permet de filtrer par variante ou par produit parent.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'recherche' => ['type' => 'string', 'description' => 'Texte à rechercher dans les variantes (optionnel).'],
                            'produit_nom' => ['type' => 'string', 'description' => 'Nom du produit parent à filtrer (optionnel).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_variante',
                    description: 'Prépare la création d\'une variante liée à un produit existant. L\'application préremplit le formulaire Variantes et l\'enregistre.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'produit_nom' => ['type' => 'string', 'description' => 'Nom exact du produit parent.'],
                            'nom' => ['type' => 'string', 'description' => 'Nom de la variante (ex. Rouge, 2 kg).'],
                            'code_barre' => ['type' => 'string', 'description' => 'Code-barres unique (optionnel).'],
                            'attributs' => ['type' => 'string', 'description' => 'Attributs lisibles de la variante (optionnel).'],
                            'prix_achat' => ['type' => 'number', 'description' => 'Prix d\'achat propre à la variante (optionnel).'],
                            'prix_vente' => ['type' => 'number', 'description' => 'Prix de vente propre à la variante (optionnel).'],
                            'actif' => ['type' => 'boolean', 'description' => 'Variante active (true par défaut).'],
                        ],
                        'required' => ['produit_nom', 'nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_variante',
                    description: 'Prépare la modification d\'une variante. Cible la variante par son nom actuel exact et identifie son produit parent.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'nom_actuel' => ['type' => 'string', 'description' => 'Nom actuel exact de la variante.'],
                            'produit_nom' => ['type' => 'string', 'description' => 'Nom exact du produit parent.'],
                            'nom' => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'code_barre' => ['type' => 'string', 'description' => 'Nouveau code-barres, si modifié.'],
                            'attributs' => ['type' => 'string', 'description' => 'Nouveaux attributs, si modifiés.'],
                            'prix_achat' => ['type' => 'number', 'description' => 'Nouveau prix d\'achat, si modifié.'],
                            'prix_vente' => ['type' => 'number', 'description' => 'Nouveau prix de vente, si modifié.'],
                            'actif' => ['type' => 'boolean', 'description' => 'Nouveau statut actif, si modifié.'],
                        ],
                        'required' => ['nom_actuel', 'produit_nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_variante',
                    description: 'Prépare la désactivation d\'une variante. Cible la variante par son nom actuel exact et son produit parent.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'nom_actuel' => ['type' => 'string', 'description' => 'Nom actuel exact de la variante.'],
                            'produit_nom' => ['type' => 'string', 'description' => 'Nom exact du produit parent.'],
                        ],
                        'required' => ['nom_actuel', 'produit_nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'preparer_creation_categorie',
                    description: 'Prépare la création d\'une catégorie de produits uniquement si elle n\'existe pas déjà. L\'outil détecte les doublons par nom, sans tenir compte de la casse, et demande alors de réutiliser la catégorie existante.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom'         => ['type' => 'string', 'description' => 'Nom de la catégorie.'],
                            'description' => ['type' => 'string', 'description' => 'Description optionnelle.'],
                            'actif'       => ['type' => 'boolean', 'description' => 'Catégorie active (true par défaut).'],
                        ],
                        'required' => ['nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'preparer_creation_produit',
                    description: 'Prépare la création d\'un produit simple en réutilisant sa catégorie. Si la catégorie n\'existe pas, l\'outil renvoie categorie_manquante au lieu de créer un doublon ; il faut alors la créer puis relancer cet outil.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom'                => ['type' => 'string', 'description' => 'Nom du produit.'],
                            'categorie_nom'      => ['type' => 'string', 'description' => 'Nom exact de la catégorie existante.'],
                            'description'        => ['type' => 'string', 'description' => 'Description optionnelle.'],
                            'code_barre'         => ['type' => 'string', 'description' => 'Code-barres optionnel.'],
                            'unite_mesure'       => ['type' => 'string', 'description' => 'Unité de mesure (pièce par défaut).'],
                            'prix_achat'         => ['type' => 'number', 'description' => 'Prix d\'achat (0 par défaut).'],
                            'prix_vente'         => ['type' => 'number', 'description' => 'Prix de vente (0 par défaut).'],
                            'taux_tva'           => ['type' => 'number', 'description' => 'Taux de TVA optionnel.'],
                            'seuil_alerte_stock' => ['type' => 'integer', 'description' => 'Seuil d\'alerte (5 par défaut).'],
                            'actif'              => ['type' => 'boolean', 'description' => 'Produit actif (true par défaut).'],
                        ],
                        'required' => ['nom', 'categorie_nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'afficher_categories',
                    description: 'Ouvre la page des catégories de produits dans l\'application.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'recherche' => ['type' => 'string', 'description' => 'Texte à rechercher (optionnel).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'afficher_produits',
                    description: 'Ouvre la page des produits dans l\'application.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'recherche' => ['type' => 'string', 'description' => 'Nom ou code-barres à rechercher (optionnel).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_categorie',
                    description: 'Modifie une catégorie existante. L\'application ouvre le formulaire, applique les changements et enregistre.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'  => ['type' => 'string', 'description' => 'Nom actuel exact de la catégorie.'],
                            'nom'         => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'description' => ['type' => 'string', 'description' => 'Nouvelle description, si modifiée.'],
                            'actif'       => ['type' => 'boolean', 'description' => 'Nouveau statut actif, si modifié.'],
                        ],
                        'required' => ['nom_actuel'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_categorie',
                    description: 'Désactive une catégorie existante. L\'application navigue vers la page et exécute la désactivation.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel' => ['type' => 'string', 'description' => 'Nom actuel exact de la catégorie.'],
                        ],
                        'required' => ['nom_actuel'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_produit',
                    description: 'Modifie un produit existant. L\'application ouvre le formulaire, applique les changements et enregistre.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'         => ['type' => 'string', 'description' => 'Nom actuel du produit.'],
                            'code_barre_actuel'  => ['type' => 'string', 'description' => 'Code-barres actuel, alternative au nom.'],
                            'nom'                => ['type' => 'string', 'description' => 'Nouveau nom, si modifié.'],
                            'categorie_nom'      => ['type' => 'string', 'description' => 'Nouvelle catégorie, si modifiée.'],
                            'description'        => ['type' => 'string', 'description' => 'Nouvelle description, si modifiée.'],
                            'code_barre'         => ['type' => 'string', 'description' => 'Nouveau code-barres, si modifié.'],
                            'unite_mesure'       => ['type' => 'string', 'description' => 'Nouvelle unité, si modifiée.'],
                            'prix_achat'         => ['type' => 'number', 'description' => 'Nouveau prix d\'achat, si modifié.'],
                            'prix_vente'         => ['type' => 'number', 'description' => 'Nouveau prix de vente, si modifié.'],
                            'taux_tva'           => ['type' => 'number', 'description' => 'Nouveau taux de TVA, si modifié.'],
                            'seuil_alerte_stock' => ['type' => 'integer', 'description' => 'Nouveau seuil d\'alerte, si modifié.'],
                            'actif'              => ['type' => 'boolean', 'description' => 'Nouveau statut actif, si modifié.'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_produit',
                    description: 'Désactive un produit existant. L\'application navigue vers la page et exécute la désactivation.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'nom_actuel'        => ['type' => 'string', 'description' => 'Nom actuel du produit.'],
                            'code_barre_actuel' => ['type' => 'string', 'description' => 'Code-barres actuel, alternative au nom.'],
                        ],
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
                    name: 'afficher_depenses',
                    description: 'Ouvre la page des dépenses et applique éventuellement une recherche ou des filtres. Utilise cet outil quand l\'utilisateur veut consulter la page des dépenses.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'recherche' => ['type' => 'string', 'description' => 'Texte à rechercher dans le libellé, le numéro, la catégorie ou le fournisseur.'],
                            'statut' => ['type' => 'string', 'enum' => ['brouillon', 'validee', 'payee', 'annulee', 'tous'], 'description' => 'Filtrer par statut.'],
                            'date_debut' => ['type' => 'string', 'description' => 'Date de début optionnelle (YYYY-MM-DD).'],
                            'date_fin' => ['type' => 'string', 'description' => 'Date de fin optionnelle (YYYY-MM-DD).'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_depense',
                    description: 'Prépare la création d\'une nouvelle dépense / charge d\'exploitation (loyer, électricité, transport, salaire, fournitures, etc.) et ouvre son formulaire dans l\'application.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'libelle'       => ['type' => 'string', 'description' => 'Libellé de la dépense.'],
                            'montant_ht'    => ['type' => 'number', 'description' => 'Montant hors taxe en XOF.'],
                            'tva_montant'   => ['type' => 'number', 'description' => 'TVA déductible en XOF (optionnelle).'],
                            'categorie'     => ['type' => 'string', 'description' => 'Nom ou mot-clé de la catégorie (ex: "Loyer", "Transport", "Électricité", "Salaire").'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'], 'description' => 'Mode de paiement (défaut: especes).'],
                            'date_depense'  => ['type' => 'string', 'description' => 'Date de la dépense. Fournis TOUJOURS une date explicite YYYY-MM-DD dès qu\'une date ou une période est mentionnée (ex: "juillet" => "2026-07-01"). Un mois sans jour désigne son 1er jour. Défaut : aujourd\'hui uniquement si aucune date n\'est indiquée.'],
                            'statut'        => ['type' => 'string', 'enum' => ['brouillon', 'validee', 'payee'], 'description' => 'Statut de règlement. Défaut : payee, ou validee pour un paiement à crédit.'],
                            'fournisseur_nom' => ['type' => 'string', 'description' => 'Nom exact du fournisseur lié, si applicable.'],
                            'notes'         => ['type' => 'string', 'description' => 'Notes complémentaires.'],
                        ],
                        'required' => ['libelle', 'montant_ht'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_depense',
                    description: 'Prépare la modification d\'une dépense existante. Cible-la par son identifiant, son numéro exact ou son libellé actuel exact.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'depense_id'      => ['type' => 'integer', 'description' => 'Identifiant de la dépense, si connu.'],
                            'numero_actuel'   => ['type' => 'string', 'description' => 'Numéro actuel exact de la dépense.'],
                            'libelle_actuel'  => ['type' => 'string', 'description' => 'Libellé actuel exact de la dépense.'],
                            'libelle'         => ['type' => 'string', 'description' => 'Nouveau libellé.'],
                            'montant_ht'      => ['type' => 'number', 'description' => 'Nouveau montant hors taxe en XOF.'],
                            'tva_montant'     => ['type' => 'number', 'description' => 'Nouvelle TVA déductible en XOF.'],
                            'categorie'       => ['type' => 'string', 'description' => 'Nouvelle catégorie de dépense.'],
                            'mode_paiement'   => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'], 'description' => 'Nouveau mode de paiement.'],
                            'date_depense'    => ['type' => 'string', 'description' => 'Nouvelle date explicite YYYY-MM-DD. Un mois seul désigne son 1er jour.'],
                            'statut'          => ['type' => 'string', 'enum' => ['brouillon', 'validee', 'payee'], 'description' => 'Nouveau statut de règlement.'],
                            'fournisseur_nom' => ['type' => 'string', 'description' => 'Nom exact du fournisseur lié ; chaîne vide pour retirer le fournisseur.'],
                            'notes'           => ['type' => 'string', 'description' => 'Nouvelles notes.'],
                        ],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'supprimer_depense',
                    description: 'Prépare l\'annulation d\'une dépense existante. Cible-la par son identifiant, son numéro exact ou son libellé actuel exact.',
                    parameters: [
                        'type'       => 'object',
                        'properties' => [
                            'depense_id'     => ['type' => 'integer', 'description' => 'Identifiant de la dépense, si connu.'],
                            'numero_actuel'  => ['type' => 'string', 'description' => 'Numéro actuel exact de la dépense.'],
                            'libelle_actuel' => ['type' => 'string', 'description' => 'Libellé actuel exact de la dépense.'],
                        ],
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

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'enregistrer_paiement_vente',
                    description: 'Prépare l’encaissement du reste dû d’une vente existante. Le moyen de paiement et le compte doivent correspondre à un compte de trésorerie actif.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'vente_reference' => ['type' => 'string', 'description' => 'Numéro de la vente ou son identifiant.'],
                            'montant' => ['type' => 'number', 'description' => 'Montant réellement encaissé.'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement'], 'description' => 'Mode de paiement.'],
                            'compte_paiement' => ['type' => 'string', 'description' => 'Libellé exact du compte de trésorerie utilisé.'],
                            'recu_de' => ['type' => 'number', 'description' => 'Montant remis en espèces, si pertinent.'],
                        ],
                        'required' => ['vente_reference', 'montant', 'mode_paiement', 'compte_paiement'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_avoir_vente',
                    description: 'Prépare un avoir sur une vente existante. Les quantités retournées seront préremplies dans l’écran de confirmation.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'vente_reference' => ['type' => 'string', 'description' => 'Numéro de la vente ou son identifiant.'],
                            'produits' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'nom_produit' => ['type' => 'string'],
                                        'variante_nom' => ['type' => 'string', 'description' => 'Nom exact de la variante, si le produit en possède.'],
                                        'quantite' => ['type' => 'integer', 'description' => 'Quantité retournée.'],
                                    ],
                                    'required' => ['nom_produit', 'quantite'],
                                ],
                            ],
                        ],
                        'required' => ['vente_reference', 'produits'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'modifier_statut_devis',
                    description: 'Envoie, accepte ou refuse un devis existant.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'devis_reference' => ['type' => 'string', 'description' => 'Numéro du devis ou son identifiant.'],
                            'statut' => ['type' => 'string', 'enum' => ['envoye', 'accepte', 'refuse'], 'description' => 'Nouveau statut.'],
                        ],
                        'required' => ['devis_reference', 'statut'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'convertir_devis_facture',
                    description: 'Transforme un devis accepté en facture.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'devis_reference' => ['type' => 'string', 'description' => 'Numéro du devis ou son identifiant.'],
                        ],
                        'required' => ['devis_reference'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'ouvrir_session_caisse',
                    description: 'Ouvre une session de caisse pour un entrepôt avec son fond initial.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'entrepot_nom' => ['type' => 'string', 'description' => 'Nom exact de l’entrepôt.'],
                            'montant_initial' => ['type' => 'number', 'description' => 'Fond de caisse initial.'],
                        ],
                        'required' => ['entrepot_nom', 'montant_initial'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'fermer_session_caisse',
                    description: 'Prépare la fermeture de la session de caisse active. L’utilisateur confirmera le montant compté dans l’application.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'entrepot_nom' => ['type' => 'string', 'description' => 'Nom exact de l’entrepôt (optionnel si une seule caisse est ouverte).'],
                            'montant_final_compte' => ['type' => 'number', 'description' => 'Montant réellement compté en caisse.'],
                        ],
                        'required' => ['montant_final_compte'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_reception_fournisseur',
                    description: 'Prépare une réception fournisseur avec ses lignes, remise et TVA. Le stock sera entré par le flux de réception.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'fournisseur_nom' => ['type' => 'string'],
                            'entrepot_nom' => ['type' => 'string'],
                            'reference_facture' => ['type' => 'string', 'description' => 'Référence de la facture fournisseur (optionnelle).'],
                            'remise' => ['type' => 'number', 'description' => 'Remise globale en montant (optionnelle).'],
                            'produits' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'nom_produit' => ['type' => 'string'],
                                        'variante_nom' => ['type' => 'string', 'description' => 'Nom exact de la variante si nécessaire.'],
                                        'quantite' => ['type' => 'integer'],
                                        'prix_achat_unitaire' => ['type' => 'number'],
                                        'taux_tva' => ['type' => 'number', 'description' => 'Taux de TVA en pourcentage (optionnel).'],
                                    ],
                                    'required' => ['nom_produit', 'quantite', 'prix_achat_unitaire'],
                                ],
                            ],
                        ],
                        'required' => ['fournisseur_nom', 'entrepot_nom', 'produits'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'enregistrer_paiement_fournisseur',
                    description: 'Prépare le règlement d’une dette sur une réception fournisseur.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'reception_reference' => ['type' => 'string', 'description' => 'Identifiant de la réception ou référence de facture.'],
                            'montant' => ['type' => 'number'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement'], 'description' => 'Mode de paiement.'],
                            'compte_paiement' => ['type' => 'string', 'description' => 'Libellé exact du compte de trésorerie utilisé.'],
                            'date_paiement' => ['type' => 'string', 'description' => 'Date au format YYYY-MM-DD (défaut : aujourd’hui).'],
                            'reference' => ['type' => 'string', 'description' => 'Référence du paiement (optionnelle).'],
                        ],
                        'required' => ['reception_reference', 'montant', 'mode_paiement', 'compte_paiement'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_mouvement_tresorerie',
                    description: 'Enregistre un mouvement manuel de trésorerie (apport, emprunt, frais bancaire, remboursement ou autre).',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'compte_libelle' => ['type' => 'string', 'description' => 'Libellé exact du compte de trésorerie.'],
                            'date_mouvement' => ['type' => 'string', 'description' => 'Date au format YYYY-MM-DD (défaut : aujourd’hui).'],
                            'sens' => ['type' => 'string', 'enum' => ['entree', 'sortie']],
                            'montant' => ['type' => 'number'],
                            'libelle' => ['type' => 'string'],
                            'type_operation' => ['type' => 'string', 'enum' => ['apport_capital', 'emprunt', 'remboursement_emprunt', 'frais_bancaire', 'autre'], 'description' => 'Nature du mouvement.'],
                            'reference' => ['type' => 'string'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['compte_libelle', 'sens', 'montant', 'libelle'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_virement_tresorerie',
                    description: 'Effectue un virement interne entre deux comptes de trésorerie de l’entreprise.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'compte_source_libelle' => ['type' => 'string', 'description' => 'Libellé exact du compte débité.'],
                            'compte_destination_libelle' => ['type' => 'string', 'description' => 'Libellé exact du compte crédité.'],
                            'montant' => ['type' => 'number'],
                            'date_mouvement' => ['type' => 'string', 'description' => 'Date au format YYYY-MM-DD (défaut : aujourd’hui).'],
                            'libelle' => ['type' => 'string'],
                            'reference' => ['type' => 'string'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['compte_source_libelle', 'compte_destination_libelle', 'montant'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_facture_vente',
                    description: 'Génère une facture à partir d’une vente existante.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'vente_reference' => ['type' => 'string', 'description' => 'Numéro de la vente ou son identifiant.'],
                            'date_echeance' => ['type' => 'string', 'description' => 'Échéance au format YYYY-MM-DD (optionnelle).'],
                            'notes' => ['type' => 'string'],
                            'conditions_paiement' => ['type' => 'string'],
                        ],
                        'required' => ['vente_reference'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'enregistrer_paiement_facture',
                    description: 'Enregistre un règlement sur une facture existante.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'facture_reference' => ['type' => 'string', 'description' => 'Numéro de facture ou identifiant.'],
                            'montant' => ['type' => 'number'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'cheque']],
                            'compte_paiement' => ['type' => 'string', 'description' => 'Libellé exact du compte de trésorerie (optionnel).'],
                            'reference' => ['type' => 'string'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['facture_reference', 'montant', 'mode_paiement'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'gerer_declaration_tva',
                    description: 'Génère une déclaration de TVA, la déclare comme déposée, ou enregistre son paiement.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'operation' => ['type' => 'string', 'enum' => ['generer', 'declarer', 'payer']],
                            'declaration_reference' => ['type' => 'string', 'description' => 'Numéro de déclaration ou identifiant (obligatoire pour declarer et payer).'],
                            'periode_debut' => ['type' => 'string', 'description' => 'Début de période YYYY-MM-DD pour generer.'],
                            'periode_fin' => ['type' => 'string', 'description' => 'Fin de période YYYY-MM-DD pour generer.'],
                            'credit_tva_anterieur' => ['type' => 'number', 'description' => 'Crédit de TVA antérieur (optionnel).'],
                            'date_declaration' => ['type' => 'string', 'description' => 'Date de déclaration YYYY-MM-DD (optionnelle).'],
                            'mode_paiement' => ['type' => 'string', 'enum' => ['especes', 'mobile_money', 'carte', 'virement', 'cheque']],
                            'compte_paiement' => ['type' => 'string', 'description' => 'Libellé exact du compte de trésorerie (optionnel).'],
                            'date_paiement' => ['type' => 'string', 'description' => 'Date de paiement YYYY-MM-DD (optionnelle).'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['operation'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_immobilisation',
                    description: 'Crée une fiche d’immobilisation SYSCOHADA dans le registre.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'libelle' => ['type' => 'string'],
                            'compte_syscohada' => ['type' => 'string', 'description' => 'Compte commençant par 2, par exemple 244.'],
                            'date_acquisition' => ['type' => 'string', 'description' => 'Date YYYY-MM-DD.'],
                            'date_mise_en_service' => ['type' => 'string', 'description' => 'Date YYYY-MM-DD.'],
                            'valeur_acquisition' => ['type' => 'number'],
                            'valeur_residuelle' => ['type' => 'number', 'description' => 'Valeur résiduelle, 0 si non renseignée.'],
                            'duree_mois' => ['type' => 'integer', 'description' => 'Durée d’amortissement en mois.'],
                        ],
                        'required' => ['libelle', 'compte_syscohada', 'date_acquisition', 'date_mise_en_service', 'valeur_acquisition', 'duree_mois'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'enregistrer_amortissement_immobilisation',
                    description: 'Enregistre la dotation d’amortissement d’une immobilisation pour une période.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'immobilisation_reference' => ['type' => 'string', 'description' => 'Numéro, libellé ou identifiant de l’immobilisation.'],
                            'periode_fin' => ['type' => 'string', 'description' => 'Fin de période YYYY-MM-DD.'],
                        ],
                        'required' => ['immobilisation_reference', 'periode_fin'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'creer_exercice_comptable',
                    description: 'Prépare un exercice comptable avec sa balance d’ouverture.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'date_debut' => ['type' => 'string', 'description' => 'Date YYYY-MM-DD.'],
                            'date_fin' => ['type' => 'string', 'description' => 'Date YYYY-MM-DD.'],
                            'soldes' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'compte_syscohada' => ['type' => 'string'],
                                        'libelle' => ['type' => 'string'],
                                        'debit' => ['type' => 'number'],
                                        'credit' => ['type' => 'number'],
                                    ],
                                    'required' => ['compte_syscohada', 'libelle', 'debit', 'credit'],
                                ],
                            ],
                        ],
                        'required' => ['date_debut', 'date_fin'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'ouvrir_exercice_comptable',
                    description: 'Ouvre un exercice comptable en brouillon après vérification de sa balance.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'exercice_reference' => ['type' => 'string', 'description' => 'Identifiant ou période de l’exercice.'],
                        ],
                        'required' => ['exercice_reference'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'ouvrir_cloture_exercice',
                    description: 'Ouvre l’écran de clôture d’un exercice comptable. La clôture reste à confirmer explicitement.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'exercice_reference' => ['type' => 'string', 'description' => 'Identifiant ou période de l’exercice.'],
                        ],
                        'required' => ['exercice_reference'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'ouvrir_inventaire',
                    description: 'Ouvre une session d’inventaire physique pour un entrepôt, éventuellement limitée à une catégorie.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'entrepot_nom' => ['type' => 'string', 'description' => 'Nom exact de l’entrepôt.'],
                            'categorie_nom' => ['type' => 'string', 'description' => 'Catégorie à inventorier (optionnelle).'],
                        ],
                        'required' => ['entrepot_nom'],
                    ]
                )
            ),

            new ToolCallData(
                type: 'function',
                function: new FunctionData(
                    name: 'finaliser_inventaire',
                    description: 'Prépare la fin, la validation ou l’annulation d’un inventaire. La validation est confirmée dans l’écran de détail.',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'inventaire_reference' => ['type' => 'string', 'description' => 'Identifiant de l’inventaire (optionnel).'],
                            'entrepot_nom' => ['type' => 'string', 'description' => 'Nom de l’entrepôt si l’inventaire n’est pas identifié par son numéro.'],
                            'etape' => ['type' => 'string', 'enum' => ['terminer', 'valider', 'annuler']],
                        ],
                        'required' => ['etape'],
                    ]
                )
            ),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Dispatch des outils vers les méthodes Eloquent
    // ─────────────────────────────────────────────────────────────────────────

    private function dispatchTool(string $name, array $args, int $entrepriseId, User $user): array
    {
        $permission = self::PERMISSIONS_OUTILS[$name] ?? null;

        if ($permission === null) {
            Log::warning('[AiChatService] Outil inconnu ou non autorisé', [
                'outil' => $name,
                'user_id' => $user->id,
            ]);

            return ['succes' => false, 'erreur' => "Cet outil n'est pas autorisé."];
        }

        if (! $user->estAdministrateur() && ! $user->hasPermission($permission)) {
            Log::warning('[AiChatService] Permission métier refusée', [
                'outil' => $name,
                'permission' => $permission,
                'user_id' => $user->id,
                'entreprise_id' => $entrepriseId,
            ]);

            return [
                'succes' => false,
                'erreur' => "Action non autorisée pour votre rôle (permission {$permission} requise).",
            ];
        }

        try {
            return match ($name) {
                'lister_ventes'           => $this->toolListerVentes($entrepriseId, $args),
                'bilan_chiffre_affaires'  => $this->toolBilanCA($entrepriseId, $args),
                'verifier_stock'          => $this->toolVerifierStock($entrepriseId, $args['nom_produit'] ?? ''),
                'lister_ruptures_stock'   => $this->toolListeRuptures($entrepriseId, $args['type_alerte'] ?? 'tous'),
                'afficher_mouvements_stock'=> $this->toolAfficherMouvementsStock($entrepriseId, $args),
                'creer_mouvement_stock'   => $this->toolCreerMouvementStock($entrepriseId, $args),
                'verifier_creances_client'=> $this->toolCreancesClient($entrepriseId, $args['nom_client'] ?? ''),
                'lister_clients'          => $this->toolListerClients($entrepriseId, $args),
                'afficher_clients'        => $this->toolAfficherClients($args),
                'modifier_client'         => $this->toolModifierClient($args),
                'supprimer_client'        => $this->toolSupprimerClient($args),
                'top_produits_vendus'     => $this->toolTopProduits($entrepriseId, $args, (int) ($args['limite'] ?? 5)),
                'creer_client'            => $this->toolCreerClient($entrepriseId, $args),
                'afficher_fournisseurs'   => $this->toolAfficherFournisseurs($args),
                'modifier_fournisseur'    => $this->toolModifierFournisseur($args),
                'supprimer_fournisseur'   => $this->toolSupprimerFournisseur($args),
                'creer_fournisseur'       => $this->toolCreerFournisseur($entrepriseId, $args),
                'creer_vente'             => $this->toolCreerVente($entrepriseId, $args),
                'enregistrer_paiement_vente' => $this->toolEnregistrerPaiementVente($entrepriseId, $args),
                'creer_avoir_vente'       => $this->toolCreerAvoirVente($entrepriseId, $args),
                'creer_devis'             => $this->toolCreerDevis($entrepriseId, $args),
                'modifier_statut_devis'   => $this->toolModifierStatutDevis($entrepriseId, $args),
                'convertir_devis_facture' => $this->toolConvertirDevisFacture($entrepriseId, $args),
                'ouvrir_session_caisse'   => $this->toolOuvrirSessionCaisse($entrepriseId, $args),
                'fermer_session_caisse'   => $this->toolFermerSessionCaisse($entrepriseId, $args),
                'creer_reception_fournisseur' => $this->toolCreerReceptionFournisseur($entrepriseId, $args),
                'enregistrer_paiement_fournisseur' => $this->toolEnregistrerPaiementFournisseur($entrepriseId, $args),
                'creer_mouvement_tresorerie' => $this->toolCreerMouvementTresorerie($entrepriseId, $args),
                'creer_virement_tresorerie' => $this->toolCreerVirementTresorerie($entrepriseId, $args),
                'creer_facture_vente'     => $this->toolCreerFactureVente($entrepriseId, $args),
                'enregistrer_paiement_facture' => $this->toolEnregistrerPaiementFacture($entrepriseId, $args),
                'gerer_declaration_tva'   => $this->toolGererDeclarationTva($entrepriseId, $args),
                'creer_immobilisation'    => $this->toolCreerImmobilisation($entrepriseId, $args),
                'enregistrer_amortissement_immobilisation' => $this->toolEnregistrerAmortissementImmobilisation($entrepriseId, $args),
                'creer_exercice_comptable' => $this->toolCreerExerciceComptable($entrepriseId, $args),
                'ouvrir_exercice_comptable' => $this->toolOuvrirExerciceComptable($entrepriseId, $args),
                'ouvrir_cloture_exercice' => $this->toolOuvrirClotureExercice($entrepriseId, $args),
                'ouvrir_inventaire'       => $this->toolOuvrirInventaire($entrepriseId, $args),
                'finaliser_inventaire'    => $this->toolFinaliserInventaire($entrepriseId, $args),
                'bilan_rentabilite'       => $this->toolBilanRentabilite($entrepriseId, $args),
                'lister_depenses'         => $this->toolListerDepenses($entrepriseId, $args),
                'afficher_depenses'       => $this->toolAfficherDepenses($args),
                'creer_depense'           => $this->toolCreerDepense($entrepriseId, $args),
                'modifier_depense'        => $this->toolModifierDepense($entrepriseId, $args),
                'supprimer_depense'       => $this->toolSupprimerDepense($args),
                'soldes_tresorerie'       => $this->toolSoldesTresorerie($entrepriseId),
                'etat_tva'                => $this->toolEtatTva($entrepriseId, $args),
                'afficher_entrepots'      => $this->toolAfficherEntrepots($args),
                'creer_entrepot'          => $this->toolCreerEntrepot($args),
                'modifier_entrepot'       => $this->toolModifierEntrepot($args),
                'supprimer_entrepot'      => $this->toolSupprimerEntrepot($args),
                'afficher_variantes'      => $this->toolAfficherVariantes($args),
                'creer_variante'          => $this->toolCreerVariante($entrepriseId, $args),
                'modifier_variante'       => $this->toolModifierVariante($args),
                'supprimer_variante'      => $this->toolSupprimerVariante($args),
                'preparer_creation_categorie' => $this->toolPreparerCreationCategorie($entrepriseId, $args),
                'preparer_creation_produit'   => $this->toolPreparerCreationProduit($entrepriseId, $args),
                'afficher_categories'         => $this->toolAfficherCategories($args),
                'afficher_produits'           => $this->toolAfficherProduits($args),
                'modifier_categorie'          => $this->toolModifierCategorie($args),
                'supprimer_categorie'         => $this->toolSupprimerCategorie($args),
                'modifier_produit'            => $this->toolModifierProduit($args),
                'supprimer_produit'           => $this->toolSupprimerProduit($args),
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

    private function toolPreparerCreationCategorie(int $entrepriseId, array $args): array
    {
        $nom = trim((string) ($args['nom'] ?? ''));

        if ($nom === '') {
            return ['succes' => false, 'erreur' => 'Le nom de la catégorie est obligatoire.'];
        }

        $nomExistant = $this->trouverNomCategorie($entrepriseId, $nom);

        if ($nomExistant !== null) {
            return [
                'succes' => true,
                'categorie_existante' => true,
                'nom_categorie' => $nomExistant,
                'message' => "La catégorie {$nomExistant} existe déjà. Aucune création n'a été préparée. Réutilise cette catégorie existante.",
            ];
        }

        $action = [
            'id' => uniqid('ai_categorie_', true),
            'type' => 'creation_categorie',
            'route' => '/inventory/categories',
            'valeurs' => [
                'nom' => $nom,
                'description' => trim((string) ($args['description'] ?? '')) ?: null,
                'actif' => (bool) ($args['actif'] ?? true),
            ],
        ];

        $this->actions[] = $action;

        return [
            'succes' => true,
            'message' => "Action prête : création de la catégorie {$nom}.",
            'action' => $action,
        ];
    }

    private function toolPreparerCreationProduit(int $entrepriseId, array $args): array
    {
        $nom = trim((string) ($args['nom'] ?? ''));
        $categorieNom = trim((string) ($args['categorie_nom'] ?? ''));

        if ($nom === '' || $categorieNom === '') {
            return [
                'succes' => false,
                'erreur' => 'Le nom du produit et la catégorie sont obligatoires.',
            ];
        }

        $categorieNomExistant = $this->trouverNomCategorie($entrepriseId, $categorieNom);

        if ($categorieNomExistant === null) {
            return [
                'succes' => false,
                'categorie_manquante' => true,
                'erreur' => "La catégorie « {$categorieNom} » n'existe pas encore. Utilise preparer_creation_categorie pour la créer, puis relance preparer_creation_produit.",
            ];
        }

        $categorieNom = $categorieNomExistant;

        $action = [
            'id' => uniqid('ai_produit_', true),
            'type' => 'creation_produit',
            'route' => '/inventory/products',
            'valeurs' => [
                'nom' => $nom,
                'categorie_nom' => $categorieNom,
                'description' => trim((string) ($args['description'] ?? '')) ?: null,
                'code_barre' => trim((string) ($args['code_barre'] ?? '')) ?: null,
                'unite_mesure' => trim((string) ($args['unite_mesure'] ?? '')) ?: 'pièce',
                'prix_achat' => max(0, (float) ($args['prix_achat'] ?? 0)),
                'prix_vente' => max(0, (float) ($args['prix_vente'] ?? 0)),
                'taux_tva' => isset($args['taux_tva']) ? max(0, (float) $args['taux_tva']) : null,
                'seuil_alerte_stock' => max(0, (int) ($args['seuil_alerte_stock'] ?? 5)),
                'actif' => (bool) ($args['actif'] ?? true),
            ],
        ];

        $this->actions[] = $action;

        return [
            'succes' => true,
            'message' => "Action prête : création du produit {$nom} dans la catégorie {$categorieNom}.",
            'action' => $action,
        ];
    }

    private function trouverNomCategorie(int $entrepriseId, string $nom): ?string
    {
        $nomNormalise = $this->normaliserNomComparaison($nom);

        if ($nomNormalise === '') {
            return null;
        }

        $categorie = CategorieProduit::where('entreprise_id', $entrepriseId)
            ->get(['id', 'nom'])
            ->first(
                fn (CategorieProduit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $nomNormalise,
            );

        if ($categorie !== null) {
            return trim((string) $categorie->nom);
        }

        foreach (array_reverse($this->actions) as $action) {
            if (($action['type'] ?? null) !== 'creation_categorie') {
                continue;
            }

            $nomPrepare = trim((string) ($action['valeurs']['nom'] ?? ''));
            if ($nomPrepare !== '' && $this->normaliserNomComparaison($nomPrepare) === $nomNormalise) {
                return $nomPrepare;
            }
        }

        return null;
    }

    private function ajouterActionUi(string $type, string $route, array $valeurs, string $message): array
    {
        $action = [
            'id' => uniqid('ai_', true),
            'type' => $type,
            'route' => $route,
            'valeurs' => $valeurs,
        ];

        $this->actions[] = $action;

        return [
            'succes' => true,
            'message' => $message,
            'action' => $action,
        ];
    }

    private function toolAfficherCategories(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_categories',
            '/inventory/categories',
            ['recherche' => trim((string) ($args['recherche'] ?? '')) ?: null],
            'Action prête : ouverture de la page des catégories.',
        );
    }

    private function toolAfficherProduits(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_produits',
            '/inventory/products',
            ['recherche' => trim((string) ($args['recherche'] ?? '')) ?: null],
            'Action prête : ouverture de la page des produits.',
        );
    }

    private function toolModifierCategorie(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));

        if ($nomActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de la catégorie est obligatoire.'];
        }

        $valeurs = ['nom_actuel' => $nomActuel];
        foreach (['nom', 'description'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }
        if (array_key_exists('actif', $args)) {
            $valeurs['actif'] = (bool) $args['actif'];
        }

        if (count($valeurs) === 1) {
            return ['succes' => false, 'erreur' => 'Aucune modification de catégorie fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_categorie',
            '/inventory/categories',
            $valeurs,
            "Action prête : modification de la catégorie {$nomActuel}.",
        );
    }

    private function toolSupprimerCategorie(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));

        if ($nomActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de la catégorie est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_categorie',
            '/inventory/categories',
            ['nom_actuel' => $nomActuel],
            "Action prête : désactivation de la catégorie {$nomActuel}.",
        );
    }

    private function toolModifierProduit(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $codeBarreActuel = trim((string) ($args['code_barre_actuel'] ?? ''));

        if ($nomActuel === '' && $codeBarreActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le code-barres actuel du produit est obligatoire.'];
        }

        $valeurs = array_filter([
            'nom_actuel' => $nomActuel,
            'code_barre_actuel' => $codeBarreActuel,
        ], fn (string $valeur) => $valeur !== '');

        $champsTexte = ['nom', 'categorie_nom', 'description', 'code_barre', 'unite_mesure'];
        foreach ($champsTexte as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }

        foreach (['prix_achat', 'prix_vente', 'taux_tva'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = max(0, (float) $args[$champ]);
            }
        }
        if (array_key_exists('seuil_alerte_stock', $args)) {
            $valeurs['seuil_alerte_stock'] = max(0, (int) $args['seuil_alerte_stock']);
        }
        if (array_key_exists('actif', $args)) {
            $valeurs['actif'] = (bool) $args['actif'];
        }

        if (count(array_intersect_key($valeurs, array_flip(array_merge($champsTexte, ['prix_achat', 'prix_vente', 'taux_tva', 'seuil_alerte_stock', 'actif'])))) === 0) {
            return ['succes' => false, 'erreur' => 'Aucune modification de produit fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_produit',
            '/inventory/products',
            $valeurs,
            'Action prête : modification du produit ciblé.',
        );
    }

    private function toolSupprimerProduit(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $codeBarreActuel = trim((string) ($args['code_barre_actuel'] ?? ''));

        if ($nomActuel === '' && $codeBarreActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le code-barres actuel du produit est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_produit',
            '/inventory/products',
            array_filter([
                'nom_actuel' => $nomActuel,
                'code_barre_actuel' => $codeBarreActuel,
            ], fn (string $valeur) => $valeur !== ''),
            "Action prête : désactivation du produit {$nomActuel}.",
        );
    }

    /**
     * Résout un intervalle de dates Carbon [$dateDebut, $dateFin, $label]
     * à partir des arguments (date, période, date_debut, date_fin).
     */
    private function resolveDateRange(array $args, string $defaultPeriode = 'mois'): array
    {
        $raw = trim((string) ($args['date'] ?? ($args['periode'] ?? $defaultPeriode)));
        $rawLower = mb_strtolower($raw);

        // Un intervalle explicite est prioritaire sur la période par défaut.
        if (empty($args['date']) && empty($args['periode']) && ! empty($args['date_debut'])) {
            $debutBrut = $this->normaliserDateDepense($args['date_debut']);
            $finBrut = ! empty($args['date_fin'])
                ? $this->normaliserDateDepense($args['date_fin'], true)
                : now()->toDateString();

            if ($debutBrut !== null && $finBrut !== null) {
                $debut = \Carbon\Carbon::parse($debutBrut)->startOfDay();
                $fin = \Carbon\Carbon::parse($finBrut)->endOfDay();
                return [$debut, $fin, "du {$debut->format('d/m/Y')} au {$fin->format('d/m/Y')}"];
            }
        }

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

        // Mois seul (ex: "juillet", "juillet 2026", "2026-07" ou "07/2026")
        if ($raw !== '') {
            $debutMois = $this->normaliserDateDepense($raw);
            $finMois = $this->normaliserDateDepense($raw, true);
            if ($debutMois !== null && $finMois !== null && $debutMois !== $finMois) {
                $debut = \Carbon\Carbon::parse($debutMois)->startOfDay();
                $fin = \Carbon\Carbon::parse($finMois)->endOfDay();
                return [$debut, $fin, "du {$debut->format('d/m/Y')} au {$fin->format('d/m/Y')}"];
            }
        }

        // Date spécifique (ex: "2026-11-25" ou "25/11/2026")
        if ($raw !== '') {
            $date = $this->normaliserDateDepense($raw);
            if ($date !== null) {
                $d = \Carbon\Carbon::parse($date);
                return [$d->copy()->startOfDay(), $d->copy()->endOfDay(), "le " . $d->format('d/m/Y')];
            }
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
        $recherche = $this->normaliserNomComparaison($nomProduit);
        if ($recherche === '') {
            return [
                'trouve'  => false,
                'message' => "Aucun produit trouvé avec le nom « $nomProduit ».",
            ];
        }

        $produits = Produit::where('entreprise_id', $entrepriseId)
            ->where('actif', 1)
            ->with('stocks')
            ->get()
            ->map(fn (Produit $produit) => [
                'produit' => $produit,
                'score' => $this->scoreNomComparaison($produit->nom, $nomProduit),
            ])
            ->filter(fn (array $candidat) => $candidat['score'] > 0)
            ->sortByDesc('score')
            ->take(5)
            ->pluck('produit')
            ->values();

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
    private function toolAfficherMouvementsStock(int $entrepriseId, array $args): array
    {
        $type = mb_strtolower(trim((string) ($args['type'] ?? '')));
        if ($type !== '' && ! in_array($type, ['entree', 'sortie', 'transfert', 'ajustement'], true)) {
            return ['succes' => false, 'erreur' => 'Type de mouvement invalide.'];
        }

        $valeurs = [
            'produit_id' => null,
            'produit_nom' => null,
            'type' => $type ?: null,
            'entrepot_id' => null,
            'entrepot_nom' => null,
            'date_debut' => null,
            'date_fin' => null,
        ];

        $produitNom = trim((string) ($args['produit_nom'] ?? ''));
        if ($produitNom !== '') {
            $produit = $this->resoudreProduitMouvement($entrepriseId, $produitNom);
            if (! $produit) {
                return ['succes' => false, 'erreur' => "Produit introuvable : « {$produitNom} »."];
            }
            $valeurs['produit_id'] = $produit->id;
            $valeurs['produit_nom'] = $produit->nom;
        }

        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        if ($entrepotNom !== '') {
            $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
            if (! $entrepot) {
                return ['succes' => false, 'erreur' => "Entrepôt introuvable : « {$entrepotNom} »."];
            }
            $valeurs['entrepot_id'] = $entrepot->id;
            $valeurs['entrepot_nom'] = $entrepot->nom;
        }

        foreach (['date_debut', 'date_fin'] as $champ) {
            $brut = trim((string) ($args[$champ] ?? ''));
            if ($brut === '') {
                continue;
            }
            $date = $this->normaliserDateDepense($brut, $champ === 'date_fin');
            if ($date === null) {
                return ['succes' => false, 'erreur' => "La date {$champ} est invalide."];
            }
            $valeurs[$champ] = $date;
        }

        return $this->ajouterActionUi(
            'ouverture_mouvements_stock',
            '/inventory/mouvements',
            $valeurs,
            'Action prête : ouverture de l\'historique des mouvements de stock.',
        );
    }

    private function toolCreerMouvementStock(int $entrepriseId, array $args): array
    {
        $type = mb_strtolower(trim((string) ($args['type'] ?? '')));
        if (! in_array($type, ['entree', 'sortie', 'transfert', 'ajustement'], true)) {
            return ['succes' => false, 'erreur' => 'Le type doit être entree, sortie, transfert ou ajustement.'];
        }

        $quantite = (int) ($args['quantite'] ?? 0);
        if ($quantite <= 0) {
            return ['succes' => false, 'erreur' => 'La quantité doit être un entier supérieur à zéro.'];
        }

        $produitNom = trim((string) ($args['produit_nom'] ?? ''));
        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        if ($produitNom === '' || $entrepotNom === '') {
            return ['succes' => false, 'erreur' => 'Le produit et l\'entrepôt source sont obligatoires.'];
        }

        $produit = $this->resoudreProduitMouvement($entrepriseId, $produitNom);
        if (! $produit) {
            return ['succes' => false, 'erreur' => "Produit introuvable : « {$produitNom} »."];
        }

        $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => "Entrepôt introuvable : « {$entrepotNom} »."];
        }

        $varianteNom = trim((string) ($args['variante_nom'] ?? ''));
        $variante = null;
        if ($produit->a_variantes) {
            if ($varianteNom === '') {
                return ['succes' => false, 'erreur' => "Le produit « {$produit->nom} » a des variantes : précisez la variante."];
            }
            $normalise = $this->normaliserNomComparaison($varianteNom);
            $variante = $produit->variantes()
                ->where('actif', true)
                ->get(['id', 'nom'])
                ->first(fn (VarianteProduit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
            if (! $variante) {
                return ['succes' => false, 'erreur' => "Variante introuvable pour « {$produit->nom} » : « {$varianteNom} »."];
            }
        } elseif ($varianteNom !== '') {
            return ['succes' => false, 'erreur' => "Le produit « {$produit->nom} » n'a pas de variantes."];
        }

        $entrepotDestination = null;
        if ($type === 'transfert') {
            $destinationNom = trim((string) ($args['entrepot_destination_nom'] ?? ''));
            if ($destinationNom === '') {
                return ['succes' => false, 'erreur' => 'L\'entrepôt de destination est obligatoire pour un transfert.'];
            }
            $entrepotDestination = $this->resoudreEntrepotMouvement($entrepriseId, $destinationNom);
            if (! $entrepotDestination) {
                return ['succes' => false, 'erreur' => "Entrepôt de destination introuvable : « {$destinationNom} »."];
            }
            if ($entrepotDestination->id === $entrepot->id) {
                return ['succes' => false, 'erreur' => 'L\'entrepôt de destination doit être différent de l\'entrepôt source.'];
            }
        }

        $sens = null;
        $motif = trim((string) ($args['motif'] ?? '')) ?: null;
        if ($type === 'ajustement') {
            $sens = mb_strtolower(trim((string) ($args['sens'] ?? '')));
            if (! in_array($sens, ['positif', 'negatif'], true)) {
                return ['succes' => false, 'erreur' => 'Le sens de l\'ajustement doit être positif ou negatif.'];
            }
            if ($motif === null) {
                return ['succes' => false, 'erreur' => 'Le motif est obligatoire pour un ajustement.'];
            }
        }

        $prixAchat = null;
        if ($type === 'entree' && isset($args['prix_achat_unitaire'])) {
            $prixAchat = (float) $args['prix_achat_unitaire'];
            if ($prixAchat < 0) {
                return ['succes' => false, 'erreur' => 'Le prix d\'achat ne peut pas être négatif.'];
            }
        }

        return $this->ajouterActionUi(
            'creation_mouvement_stock',
            '/inventory/mouvements',
            [
                'type' => $type,
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'variante_id' => $variante?->id,
                'variante_nom' => $variante?->nom,
                'entrepot_id' => $entrepot->id,
                'entrepot_nom' => $entrepot->nom,
                'entrepot_destination_id' => $entrepotDestination?->id,
                'entrepot_destination_nom' => $entrepotDestination?->nom,
                'quantite' => $quantite,
                'prix_achat_unitaire' => $prixAchat,
                'motif' => $motif,
                'sens' => $sens,
            ],
            "Action prête : {$type} de stock pour {$produit->nom}.",
        );
    }

    /**
     * Normalise un nom pour les comparaisons : casse, accents,
     * apostrophes typographiques et ponctuation.
     */
    private function normaliserNomComparaison(mixed $valeur): string
    {
        $texte = mb_strtolower(trim((string) $valeur));
        if ($texte === '') {
            return '';
        }

        $texte = str_replace(
            ['à', 'â', 'ä', 'á', 'ã', 'å', 'ç', 'é', 'è', 'ê', 'ë', 'í', 'ì', 'î', 'ï', 'ñ', 'ó', 'ò', 'ô', 'ö', 'õ', 'ú', 'ù', 'û', 'ü', 'ý', 'ÿ', 'œ', 'æ'],
            ['a', 'a', 'a', 'a', 'a', 'a', 'c', 'e', 'e', 'e', 'e', 'i', 'i', 'i', 'i', 'n', 'o', 'o', 'o', 'o', 'o', 'u', 'u', 'u', 'u', 'y', 'y', 'oe', 'ae'],
            $texte,
        );
        $texte = str_replace(['’', '‘', '´', '`'], "'", $texte);
        $texte = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texte) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $texte) ?? '');
    }

    /**
     * Normalise un mode de paiement ou un alias courant (Orange Money, Wave, cash...).
     */
    private function normaliserModePaiement(mixed $mode): ?string
    {
        $brut = mb_strtolower(trim((string) $mode));
        if ($brut === '') {
            return null;
        }

        $normalise = str_replace([' ', '-'], '_', $brut);

        return match ($normalise) {
            'especes', 'espece', 'cash', 'liquide', 'caisse' => 'especes',
            'mobile_money', 'mobilemoney', 'orange_money', 'moov_money', 'wave', 'mtn', 'moov', 'flooz', 'tigo' => 'mobile_money',
            'carte', 'cb', 'carte_bancaire', 'visa', 'mastercard' => 'carte',
            'virement', 'virement_bancaire', 'banque', 'bancaire' => 'virement',
            'credit', 'a_credit', 'dette' => 'credit',
            default => null,
        };
    }

    /**
     * Déduit le mode de paiement à partir d'un moyen cité en langage naturel.
     */
    private function modePaiementDepuisMoyen(string $moyen): ?string
    {
        $direct = $this->normaliserModePaiement($moyen);
        if ($direct !== null) {
            return $direct;
        }

        $normalise = $this->normaliserNomComparaison($moyen);
        if ($normalise === '') {
            return null;
        }

        if (str_contains($normalise, 'orange') || str_contains($normalise, 'moov') || str_contains($normalise, 'wave')
            || str_contains($normalise, 'mtn') || str_contains($normalise, 'mobile') || str_contains($normalise, 'flooz')
            || str_contains($normalise, 'tigo')) {
            return 'mobile_money';
        }

        if (str_contains($normalise, 'carte') || str_contains($normalise, 'visa') || str_contains($normalise, 'mastercard')
            || str_contains($normalise, 'cb')) {
            return 'carte';
        }

        if (str_contains($normalise, 'virement') || str_contains($normalise, 'banque') || str_contains($normalise, 'bancaire')) {
            return 'virement';
        }

        if (str_contains($normalise, 'credit') || str_contains($normalise, 'dette')) {
            return 'credit';
        }

        if (str_contains($normalise, 'espece') || str_contains($normalise, 'cash') || str_contains($normalise, 'liquide')
            || str_contains($normalise, 'caisse')) {
            return 'especes';
        }

        return null;
    }

    /**
     * Garde-fou déterministe : lorsque le message cite plusieurs modes, retient
     * celui de la dernière mention associée au règlement. Cela couvre notamment
     * « paiement en espèces, 1 000 F payés en Orange Money ».
     */
    private function detecterModePaiementDepuisTexte(string $texte): ?string
    {
        $normalise = $this->normaliserNomComparaison($texte);
        if ($normalise === '' || ! preg_match('/\b(paye|payes|paie|paies|paiement|payement|regle|regles|reglement|remis|verse|verses)\b/u', $normalise)) {
            return null;
        }

        $candidats = [
            'mobile_money' => ['orange money', 'orange cash', 'moov', 'wave', 'mtn', 'mobile money', 'flooz', 'tigo'],
            'carte' => ['carte bancaire', 'carte', 'visa', 'mastercard', 'cb'],
            'virement' => ['virement bancaire', 'virement', 'banque', 'bancaire'],
            'especes' => ['especes', 'espece', 'cash', 'liquide'],
            'credit' => ['credit', 'dette'],
        ];

        $dernierePosition = -1;
        $modeRetenu = null;

        foreach ($candidats as $mode => $mots) {
            foreach ($mots as $mot) {
                $position = mb_strrpos($normalise, $mot);
                if ($position !== false && $position >= $dernierePosition) {
                    $dernierePosition = $position;
                    $modeRetenu = $mode;
                }
            }
        }

        return $modeRetenu;
    }

    /**
     * Relit le montant explicitement remis par le client dans la dernière
     * question. Ce garde-fou évite qu'un total calculé par le modèle remplace
     * le montant réellement annoncé (ex. « 1 000 F payés en Orange Money »).
     */
    private function detecterMontantPayeDepuisTexte(string $texte): ?float
    {
        $normalise = $this->normaliserNomComparaison($texte);
        if ($normalise === '') {
            return null;
        }

        $patterns = [
            '/(\d[\d\s.,]*)\s*(?:francs?|fcfa|xof|f)\b.{0,80}?\b(?:paye|payes|paie|paies|paiement|payement|regle|regles|reglement|remis|verse|verses|donne|donnes|encaisse|encaisses)\b/u',
            '/\b(?:paye|payes|paie|paies|paiement|payement|regle|regles|reglement|remis|verse|verses|donne|donnes|encaisse|encaisses)\b.{0,80}?(\d[\d\s.,]*)\s*(?:francs?|fcfa|xof|f)\b/u',
            '/\bmontant\s+(?:paye|payes|paie|paies|regle|regles|remis|verse|verses)\b.{0,20}?(\d[\d\s.,]*)\b/u',
        ];

        $montantRetenu = null;
        $dernierePosition = -1;

        foreach ($patterns as $pattern) {
            if (! preg_match_all($pattern, $normalise, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[1] as [$montantBrut, $position]) {
                $chiffres = preg_replace('/\D+/', '', (string) $montantBrut) ?? '';
                if ($chiffres === '') {
                    continue;
                }

                $montant = (float) $chiffres;
                if ($montant <= 0 || $position < $dernierePosition) {
                    continue;
                }

                $dernierePosition = $position;
                $montantRetenu = $montant;
            }
        }

        return $montantRetenu;
    }

    /**
     * Vérifie qu'un compte de trésorerie actif correspond au mode/moyen demandé.
     *
     * @return array{compte: CompteTresorerie, mode: string}|array{erreur: string}
     */
    private function resoudreComptePaiementVente(int $entrepriseId, string $mode, string $moyen): array
    {
        $type = $this->tresorerieService->typeComptePourMode($mode);
        if ($type === null) {
            return ['erreur' => 'Mode de paiement invalide.'];
        }

        $comptes = CompteTresorerie::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->orderByDesc('est_defaut')
            ->orderBy('id')
            ->get();

        if ($comptes->isEmpty()) {
            return ['erreur' => 'Aucun compte de trésorerie actif. Configurez un compte avant d\'enregistrer une vente.'];
        }

        $moyen = trim($moyen);
        if ($moyen !== '') {
            $normaliseMoyen = $this->normaliserNomComparaison($moyen);
            $exacts = $comptes->filter(
                fn (CompteTresorerie $compte) => $this->normaliserNomComparaison($compte->libelle) === $normaliseMoyen,
            );
            if ($exacts->count() > 1) {
                $candidats = $exacts
                    ->map(fn (CompteTresorerie $compte) => "{$compte->libelle} ({$compte->type})")
                    ->implode(', ');

                return ['erreur' => "Plusieurs comptes de paiement correspondent à « {$moyen} » : {$candidats}. Précisez le compte exact."];
            }
            if ($exacts->count() === 1) {
                $compte = $exacts->first();

                return ['compte' => $compte, 'mode' => $this->modeDepuisTypeCompte($compte->type, $mode)];
            }

            $partiels = $comptes->filter(function (CompteTresorerie $compte) use ($normaliseMoyen) {
                $libelle = $this->normaliserNomComparaison($compte->libelle);

                return $libelle !== '' && (
                    str_contains($libelle, $normaliseMoyen) || str_contains($normaliseMoyen, $libelle)
                );
            });
            if ($partiels->count() > 1) {
                $candidats = $partiels
                    ->map(fn (CompteTresorerie $compte) => "{$compte->libelle} ({$compte->type})")
                    ->implode(', ');

                return ['erreur' => "Plusieurs comptes de paiement peuvent correspondre à « {$moyen} » : {$candidats}. Précisez le compte exact."];
            }
            if ($partiels->count() === 1) {
                $compte = $partiels->first();

                return ['compte' => $compte, 'mode' => $this->modeDepuisTypeCompte($compte->type, $mode)];
            }

            $disponibles = $comptes
                ->map(fn (CompteTresorerie $compte) => "{$compte->libelle} ({$compte->type})")
                ->implode(', ');

            return ['erreur' => "Le moyen de paiement « {$moyen} » n'existe pas ou n'est pas actif. Moyens disponibles : {$disponibles}."];
        }

        $candidats = $comptes->where('type', $type);
        if ($candidats->isEmpty()) {
            return ['erreur' => "Aucun compte actif de type {$type} n'est configuré pour ce mode de paiement."];
        }

        return ['compte' => $candidats->first(), 'mode' => $mode];
    }

    /**
     * Aligne le mode sur le type du compte réellement trouvé.
     */
    private function modeDepuisTypeCompte(string $type, string $mode): string
    {
        return match ($type) {
            'caisse' => 'especes',
            'mobile_money' => 'mobile_money',
            'banque' => in_array($mode, ['carte', 'virement'], true) ? $mode : 'virement',
            default => $mode,
        };
    }

    private function scoreNomComparaison(mixed $nomCandidat, mixed $recherche): int
    {
        $cible = $this->tokensSignificatifsNom($nomCandidat);
        $termes = $this->tokensSignificatifsNom($recherche);

        if ($cible === [] || $termes === [] || count($termes) > count($cible)) {
            return 0;
        }

        if ($this->sequenceCorrespond($cible, $termes)) {
            return 100;
        }

        $nbTermes = count($termes);
        $dernierTerme = $termes[$nbTermes - 1];

        if ($this->sequenceCorrespond(array_slice($cible, 0, $nbTermes), $termes)) {
            $suivant = $cible[$nbTermes] ?? null;
            if ($suivant !== null && $this->estTokenNumerique($dernierTerme) && $this->estTokenNumerique($suivant)) {
                return 0;
            }

            return 80;
        }

        for ($debut = 1; $debut <= count($cible) - $nbTermes; $debut++) {
            if (! $this->sequenceCorrespond(array_slice($cible, $debut, $nbTermes), $termes)) {
                continue;
            }

            $suivant = $cible[$debut + $nbTermes] ?? null;
            if ($suivant !== null && $this->estTokenNumerique($dernierTerme) && $this->estTokenNumerique($suivant)) {
                return 0;
            }

            return 70;
        }

        $indexRecherche = 0;
        foreach ($cible as $tokenCible) {
            if (! $this->tokenNomCorrespond($tokenCible, $termes[$indexRecherche])) {
                continue;
            }
            $indexRecherche++;
            if ($indexRecherche === $nbTermes) {
                return 50;
            }
        }

        return 0;
    }

    /**
     * @return array<int, string>
     */
    private function tokensSignificatifsNom(mixed $valeur): array
    {
        preg_match_all('/\p{L}+|\p{N}+/u', $this->normaliserNomComparaison($valeur), $matches);

        $connecteurs = ['d', 'de', 'du', 'des', 'l', 'la', 'le', 'les'];

        return array_values(array_filter(
            $matches[0] ?? [],
            fn (string $token) => ! in_array($token, $connecteurs, true),
        ));
    }

    /**
     * @param  array<int, string>  $candidats
     * @param  array<int, string>  $recherches
     */
    private function sequenceCorrespond(array $candidats, array $recherches): bool
    {
        if (count($candidats) !== count($recherches)) {
            return false;
        }

        foreach ($recherches as $index => $terme) {
            if (! $this->tokenNomCorrespond($candidats[$index], $terme)) {
                return false;
            }
        }

        return true;
    }

    private function tokenNomCorrespond(string $candidat, string $recherche): bool
    {
        if ($candidat === $recherche) {
            return true;
        }

        return $this->estTokenAlphabetique($recherche)
            && mb_strlen($recherche) >= 2
            && str_starts_with($candidat, $recherche);
    }

    private function estTokenAlphabetique(string $token): bool
    {
        return preg_match('/^\p{L}+$/u', $token) === 1;
    }

    private function estTokenNumerique(string $token): bool
    {
        return preg_match('/^\p{N}+$/u', $token) === 1;
    }

    /**
     * @param  Collection<int, Produit|Client|Entrepot|VarianteProduit>  $elements
     */
    private function choisirMeilleurNom(Collection $elements, string $recherche): mixed
    {
        $classement = $elements
            ->map(fn ($element) => [
                'element' => $element,
                'score' => $this->scoreNomComparaison($element->nom, $recherche),
            ])
            ->filter(fn (array $candidat) => $candidat['score'] > 0)
            ->sortByDesc('score')
            ->values();

        if ($classement->isEmpty()) {
            return null;
        }

        $meilleur = $classement->first();
        $meilleurs = $classement->where('score', $meilleur['score']);

        if ($meilleur['score'] >= 100 || $meilleurs->count() === 1) {
            return $meilleur['element'];
        }

        return null;
    }

    private function resoudreProduitMouvement(int $entrepriseId, string $recherche): ?Produit
    {
        $produits = Produit::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get(['id', 'nom', 'a_variantes']);

        /** @var Produit|null $produit */
        $produit = $this->choisirMeilleurNom($produits, $recherche);

        return $produit;
    }

    private function resoudreEntrepotMouvement(int $entrepriseId, string $recherche): ?Entrepot
    {
        $entrepots = Entrepot::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get(['id', 'nom']);

        /** @var Entrepot|null $entrepot */
        $entrepot = $this->choisirMeilleurNom($entrepots, $recherche);

        return $entrepot;
    }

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

        if ($telephone !== '') {
            $existant = Client::where('entreprise_id', $entrepriseId)->where('telephone', $telephone)->first();
            if ($existant) {
                return ['succes' => false, 'erreur' => "Un client avec le téléphone « {$telephone} » existe déjà : {$existant->nom}."];
            }
        }

        return $this->ajouterActionUi(
            'creation_client',
            '/sales/clients',
            [
                'nom'           => $nom,
                'telephone'     => $telephone ?: null,
                'email'         => trim((string) ($args['email'] ?? '')) ?: null,
                'adresse'       => trim((string) ($args['adresse'] ?? '')) ?: null,
                'limite_credit' => isset($args['limite_credit']) ? max(0, (float) $args['limite_credit']) : null,
            ],
            "Action prête : création du client {$nom}.",
        );
    }

    private function toolAfficherClients(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_clients',
            '/sales/clients',
            ['recherche' => trim((string) ($args['recherche'] ?? '')) ?: null],
            "Action prête : ouverture de la page clients.",
        );
    }

    private function toolModifierClient(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $telephoneActuel = trim((string) ($args['telephone_actuel'] ?? ''));

        if ($nomActuel === '' && $telephoneActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le téléphone actuel du client est obligatoire.'];
        }

        $valeurs = array_filter([
            'nom_actuel' => $nomActuel,
            'telephone_actuel' => $telephoneActuel,
        ], fn (string $valeur) => $valeur !== '');

        foreach (['nom', 'telephone', 'email', 'adresse'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }

        if (array_key_exists('limite_credit', $args)) {
            $valeurs['limite_credit'] = max(0, (float) $args['limite_credit']);
        }

        $champsModifies = array_intersect_key($valeurs, array_flip(['nom', 'telephone', 'email', 'adresse', 'limite_credit']));
        if (empty($champsModifies)) {
            return ['succes' => false, 'erreur' => 'Aucune modification de client fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_client',
            '/sales/clients',
            $valeurs,
            'Action prête : modification du client ciblé.',
        );
    }

    private function toolSupprimerClient(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $telephoneActuel = trim((string) ($args['telephone_actuel'] ?? ''));

        if ($nomActuel === '' && $telephoneActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le téléphone actuel du client est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_client',
            '/sales/clients',
            array_filter([
                'nom_actuel' => $nomActuel,
                'telephone_actuel' => $telephoneActuel,
            ], fn (string $valeur) => $valeur !== ''),
            'Action prête : désactivation du client ciblé.',
        );
    }

    private function toolCreerFournisseur(int $entrepriseId, array $args): array
    {
        $nom = trim((string) ($args['nom'] ?? ''));
        $telephone = trim((string) ($args['telephone'] ?? ''));

        if ($nom === '') {
            return ['succes' => false, 'erreur' => 'Le nom du fournisseur est obligatoire.'];
        }

        if ($telephone !== '') {
            $existant = Fournisseur::where('entreprise_id', $entrepriseId)
                ->where('telephone', $telephone)
                ->first();

            if ($existant) {
                return [
                    'succes' => false,
                    'erreur' => "Un fournisseur avec le téléphone « {$telephone} » existe déjà : {$existant->nom}.",
                ];
            }
        }

        return $this->ajouterActionUi(
            'creation_fournisseur',
            '/procurement/fournisseurs',
            [
                'nom'       => $nom,
                'telephone' => $telephone ?: null,
                'email'     => trim((string) ($args['email'] ?? '')) ?: null,
                'adresse'   => trim((string) ($args['adresse'] ?? '')) ?: null,
            ],
            "Action prête : création du fournisseur {$nom}.",
        );
    }

    private function toolAfficherFournisseurs(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_fournisseurs',
            '/procurement/fournisseurs',
            ['recherche' => trim((string) ($args['recherche'] ?? '')) ?: null],
            'Action prête : ouverture de la page fournisseurs.',
        );
    }

    private function toolModifierFournisseur(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $telephoneActuel = trim((string) ($args['telephone_actuel'] ?? ''));

        if ($nomActuel === '' && $telephoneActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le téléphone actuel du fournisseur est obligatoire.'];
        }

        $valeurs = array_filter([
            'nom_actuel' => $nomActuel,
            'telephone_actuel' => $telephoneActuel,
        ], fn (string $valeur) => $valeur !== '');

        foreach (['nom', 'telephone', 'email', 'adresse'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }

        $champsModifies = array_intersect_key($valeurs, array_flip(['nom', 'telephone', 'email', 'adresse']));
        if (empty($champsModifies)) {
            return ['succes' => false, 'erreur' => 'Aucune modification de fournisseur fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_fournisseur',
            '/procurement/fournisseurs',
            $valeurs,
            'Action prête : modification du fournisseur ciblé.',
        );
    }

    private function toolSupprimerFournisseur(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $telephoneActuel = trim((string) ($args['telephone_actuel'] ?? ''));

        if ($nomActuel === '' && $telephoneActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom ou le téléphone actuel du fournisseur est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_fournisseur',
            '/procurement/fournisseurs',
            array_filter([
                'nom_actuel' => $nomActuel,
                'telephone_actuel' => $telephoneActuel,
            ], fn (string $valeur) => $valeur !== ''),
            'Action prête : désactivation du fournisseur ciblé.',
        );
    }

    private function toolAfficherEntrepots(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_entrepots',
            '/inventory/warehouses',
            ['recherche' => trim((string) ($args['recherche'] ?? '')) ?: null],
            'Action prête : ouverture de la page entrepôts.',
        );
    }

    private function toolCreerEntrepot(array $args): array
    {
        $nom = trim((string) ($args['nom'] ?? ''));

        if ($nom === '') {
            return ['succes' => false, 'erreur' => 'Le nom de l\'entrepôt est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'creation_entrepot',
            '/inventory/warehouses',
            [
                'nom' => $nom,
                'adresse' => trim((string) ($args['adresse'] ?? '')) ?: null,
                'actif' => (bool) ($args['actif'] ?? true),
            ],
            "Action prête : création de l'entrepôt {$nom}.",
        );
    }

    private function toolModifierEntrepot(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));

        if ($nomActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de l\'entrepôt est obligatoire.'];
        }

        $valeurs = ['nom_actuel' => $nomActuel];
        foreach (['nom', 'adresse'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }
        if (array_key_exists('actif', $args)) {
            $valeurs['actif'] = (bool) $args['actif'];
        }

        if (count($valeurs) === 1) {
            return ['succes' => false, 'erreur' => 'Aucune modification d\'entrepôt fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_entrepot',
            '/inventory/warehouses',
            $valeurs,
            "Action prête : modification de l'entrepôt {$nomActuel}.",
        );
    }

    private function toolSupprimerEntrepot(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));

        if ($nomActuel === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de l\'entrepôt est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_entrepot',
            '/inventory/warehouses',
            ['nom_actuel' => $nomActuel],
            "Action prête : désactivation de l'entrepôt {$nomActuel}.",
        );
    }

    private function toolAfficherVariantes(array $args): array
    {
        return $this->ajouterActionUi(
            'ouverture_variantes',
            '/inventory/variants',
            [
                'recherche' => trim((string) ($args['recherche'] ?? '')) ?: null,
                'produit_nom' => trim((string) ($args['produit_nom'] ?? '')) ?: null,
            ],
            'Action prête : ouverture de la page variantes.',
        );
    }

    private function toolCreerVariante(int $entrepriseId, array $args): array
    {
        $produitNom = trim((string) ($args['produit_nom'] ?? ''));
        $nom = trim((string) ($args['nom'] ?? ''));

        if ($produitNom === '' || $nom === '') {
            return ['succes' => false, 'erreur' => 'Le produit parent et le nom de la variante sont obligatoires.'];
        }

        $produit = Produit::where('entreprise_id', $entrepriseId)
            ->get(['id', 'nom', 'a_variantes'])
            ->first(fn (Produit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $this->normaliserNomComparaison($produitNom));

        if (! $produit) {
            return ['succes' => false, 'erreur' => "Produit introuvable : « {$produitNom} »."];
        }

        if (! $produit->a_variantes) {
            return ['succes' => false, 'erreur' => "Le produit « {$produit->nom} » n'accepte pas encore les variantes."];
        }

        $nomNormalise = $this->normaliserNomComparaison($nom);
        $existe = $produit->variantes()->get(['id', 'nom'])->first(
            fn (VarianteProduit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $nomNormalise,
        );
        if ($existe) {
            return ['succes' => false, 'erreur' => "La variante « {$nom} » existe déjà pour ce produit."];
        }

        return $this->ajouterActionUi(
            'creation_variante',
            '/inventory/variants',
            [
                'produit_nom' => trim((string) $produit->nom),
                'nom' => $nom,
                'code_barre' => trim((string) ($args['code_barre'] ?? '')) ?: null,
                'attributs' => trim((string) ($args['attributs'] ?? '')) ?: null,
                'prix_achat' => isset($args['prix_achat']) ? max(0, (float) $args['prix_achat']) : null,
                'prix_vente' => isset($args['prix_vente']) ? max(0, (float) $args['prix_vente']) : null,
                'actif' => (bool) ($args['actif'] ?? true),
            ],
            "Action prête : création de la variante {$nom} pour {$produit->nom}.",
        );
    }

    private function toolModifierVariante(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $produitNom = trim((string) ($args['produit_nom'] ?? ''));

        if ($nomActuel === '' || $produitNom === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de la variante et le produit parent sont obligatoires.'];
        }

        $valeurs = [
            'nom_actuel' => $nomActuel,
            'produit_nom' => $produitNom,
        ];
        foreach (['nom', 'code_barre', 'attributs'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = trim((string) $args[$champ]);
            }
        }
        foreach (['prix_achat', 'prix_vente'] as $champ) {
            if (array_key_exists($champ, $args)) {
                $valeurs[$champ] = max(0, (float) $args[$champ]);
            }
        }
        if (array_key_exists('actif', $args)) {
            $valeurs['actif'] = (bool) $args['actif'];
        }

        $champsModifies = array_intersect_key($valeurs, array_flip(['nom', 'code_barre', 'attributs', 'prix_achat', 'prix_vente', 'actif']));
        if (empty($champsModifies)) {
            return ['succes' => false, 'erreur' => 'Aucune modification de variante fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_variante',
            '/inventory/variants',
            $valeurs,
            'Action prête : modification de la variante ciblée.',
        );
    }

    private function toolSupprimerVariante(array $args): array
    {
        $nomActuel = trim((string) ($args['nom_actuel'] ?? ''));
        $produitNom = trim((string) ($args['produit_nom'] ?? ''));

        if ($nomActuel === '' || $produitNom === '') {
            return ['succes' => false, 'erreur' => 'Le nom actuel de la variante et le produit parent sont obligatoires.'];
        }

        return $this->ajouterActionUi(
            'suppression_variante',
            '/inventory/variants',
            ['nom_actuel' => $nomActuel, 'produit_nom' => $produitNom],
            'Action prête : désactivation de la variante ciblée.',
        );
    }

    private function toolCreerVente(int $entrepriseId, array $args): array
    {
        $produitsDemandes = $args['produits'] ?? [];
        if (! is_array($produitsDemandes) || empty($produitsDemandes)) {
            return ['succes' => false, 'erreur' => 'Aucun produit spécifié pour la vente.'];
        }

        $paiementsDemandes = $args['paiements'] ?? [];
        if (! is_array($paiementsDemandes)) {
            if ($paiementsDemandes === null) {
                $paiementsDemandes = [];
            } else {
                return ['succes' => false, 'erreur' => 'Le format des règlements de la vente est invalide.'];
            }
        }

        $comptePaiement = trim((string) ($args['compte_paiement'] ?? ''));
        $modePaiement = $this->normaliserModePaiement($args['mode_paiement'] ?? null);

        // Le moyen explicitement cité (ex: « Orange Money ») est prioritaire sur
        // un mode annoncé plus tôt. On ne retombe jamais silencieusement sur les espèces.
        if ($comptePaiement !== '') {
            $modePaiement = $this->modePaiementDepuisMoyen($comptePaiement) ?? $modePaiement;
        }

        if (empty($paiementsDemandes)) {
            $modeDepuisTexte = $this->detecterModePaiementDepuisTexte($this->derniereQuestionUtilisateur);
            if ($modeDepuisTexte !== null) {
                $modePaiement = $modeDepuisTexte;
            }
        }

        if (empty($paiementsDemandes) && $modePaiement === null) {
            return ['succes' => false, 'erreur' => 'Précisez le mode de paiement (espèces, Orange Money, carte, virement ou crédit).'];
        }

        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        $entrepot = $entrepotNom !== ''
            ? $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom)
            : (Entrepot::where('entreprise_id', $entrepriseId)->where('est_principal', true)->where('actif', 1)->first()
                ?? Entrepot::where('entreprise_id', $entrepriseId)->where('actif', 1)->first());
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => $entrepotNom !== ''
                ? "Entrepôt introuvable : « {$entrepotNom} »."
                : 'Aucun entrepôt actif trouvé.'];
        }

        $client = null;
        $nomClient = trim((string) ($args['nom_client'] ?? ''));
        if ($nomClient !== '') {
            $client = $this->resoudreClientVente($entrepriseId, $nomClient);
            if (! $client) {
                return ['succes' => false, 'erreur' => "Client introuvable : « {$nomClient} »."];
            }
        }

        $lignes = [];
        $erreurs = [];
        foreach ($produitsDemandes as $item) {
            $nomProduit = trim((string) ($item['nom_produit'] ?? ''));
            $quantite   = (int) ($item['quantite'] ?? 1);
            if ($nomProduit === '' || $quantite <= 0) {
                $erreurs[] = 'Chaque article doit avoir un nom et une quantité supérieure à zéro.';
                continue;
            }

            $produit = $this->resoudreProduitVente($entrepriseId, $nomProduit);
            if (! $produit) {
                $erreurs[] = "Produit introuvable : « {$nomProduit} ».";
                continue;
            }

            $varianteNom = trim((string) ($item['variante_nom'] ?? ''));
            $variante = null;
            if ($produit->a_variantes) {
                if ($varianteNom === '') {
                    $erreurs[] = "Le produit « {$produit->nom} » a des variantes : précisez la variante.";
                    continue;
                }
                $variante = $this->resoudreVarianteVente($produit, $varianteNom);
                if (! $variante) {
                    $erreurs[] = "Variante introuvable pour « {$produit->nom} » : « {$varianteNom} ».";
                    continue;
                }
            } elseif ($varianteNom !== '') {
                $erreurs[] = "Le produit « {$produit->nom} » n'a pas de variantes.";
                continue;
            }

            $prixUnitaire = array_key_exists('prix_unitaire', $item)
                ? (float) $item['prix_unitaire']
                : (float) $produit->prix_vente;
            if ($prixUnitaire < 0) {
                $erreurs[] = "Le prix unitaire de « {$produit->nom} » ne peut pas être négatif.";
                continue;
            }

            $lignes[] = [
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'variante_id' => $variante?->id,
                'variante_nom' => $variante?->nom,
                'quantite' => $quantite,
                'prix_unitaire' => $prixUnitaire,
            ];
        }
        if (! empty($erreurs)) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }

        [$remiseType, $remiseValeur] = $this->normaliserRemiseVente($args['remise_pourcent'] ?? null);
        if ($remiseType === 'invalide') {
            return ['succes' => false, 'erreur' => 'La remise doit être comprise entre 0 et 100 %.'];
        }

        $compteTresorerie = null;
        $paiementsAction = [];

        if (! empty($paiementsDemandes)) {
            $montantPaye = 0.0;

            foreach (array_values($paiementsDemandes) as $index => $paiement) {
                if (! is_array($paiement)) {
                    return ['succes' => false, 'erreur' => 'Chaque règlement doit être décrit par un moyen et un montant.'];
                }

                $numeroLigne = $index + 1;
                $compteLigne = trim((string) ($paiement['compte_paiement'] ?? ''));
                $modeLigne = $this->normaliserModePaiement($paiement['mode_paiement'] ?? null);
                if ($compteLigne !== '') {
                    $modeLigne = $this->modePaiementDepuisMoyen($compteLigne) ?? $modeLigne;
                }

                if ($modeLigne === null || $modeLigne === 'credit') {
                    return ['succes' => false, 'erreur' => "Règlement {$numeroLigne} : précisez un moyen de paiement valide, différent du crédit."];
                }

                $montantLigne = (float) ($paiement['montant'] ?? 0);
                if ($montantLigne <= 0) {
                    return ['succes' => false, 'erreur' => "Règlement {$numeroLigne} : le montant doit être supérieur à zéro."];
                }

                $resolutionCompte = $this->resoudreComptePaiementVente($entrepriseId, $modeLigne, $compteLigne);
                if (isset($resolutionCompte['erreur'])) {
                    return ['succes' => false, 'erreur' => "Règlement {$numeroLigne} : {$resolutionCompte['erreur']}"];
                }

                if ($compteTresorerie === null) {
                    $compteTresorerie = $resolutionCompte['compte'];
                    $modePaiement = $resolutionCompte['mode'];
                    $comptePaiement = $compteLigne;
                }

                $paiementsAction[] = [
                    'mode_paiement' => $resolutionCompte['mode'],
                    'montant' => $montantLigne,
                    'compte_tresorerie_id' => $resolutionCompte['compte']->id,
                    'compte_tresorerie_libelle' => $resolutionCompte['compte']->libelle,
                    'compte_paiement' => $compteLigne !== '' ? $compteLigne : null,
                ];
                $montantPaye += $montantLigne;
            }
        } else {
            if ($modePaiement !== 'credit') {
                $resolutionCompte = $this->resoudreComptePaiementVente($entrepriseId, $modePaiement, $comptePaiement);
                if (isset($resolutionCompte['erreur'])) {
                    return ['succes' => false, 'erreur' => $resolutionCompte['erreur']];
                }

                $compteTresorerie = $resolutionCompte['compte'];
                $modePaiement = $resolutionCompte['mode'];
            }

            $montantPaye = null;
            if (array_key_exists('montant_paye', $args) && $args['montant_paye'] !== null) {
                $montantPaye = (float) $args['montant_paye'];
                if ($montantPaye < 0) {
                    return ['succes' => false, 'erreur' => 'Le montant payé ne peut pas être négatif.'];
                }
            }

            $montantDepuisTexte = $this->detecterMontantPayeDepuisTexte($this->derniereQuestionUtilisateur);
            if ($montantDepuisTexte !== null) {
                $montantPaye = $montantDepuisTexte;
            }
        }

        return $this->ajouterActionUi(
            'creation_vente',
            '/sales/pos',
            [
                'entrepot_id' => $entrepot->id,
                'entrepot_nom' => $entrepot->nom,
                'client_id' => $client?->id,
                'client_nom' => $client?->nom,
                'lignes' => $lignes,
                'mode_paiement' => $modePaiement,
                'compte_tresorerie_id' => $compteTresorerie?->id,
                'compte_tresorerie_libelle' => $compteTresorerie?->libelle,
                'compte_paiement' => $comptePaiement !== '' ? $comptePaiement : null,
                'montant_paye' => $montantPaye,
                'paiements' => $paiementsAction !== [] ? $paiementsAction : null,
                'remise_globale_type' => $remiseType,
                'remise_globale_valeur' => $remiseValeur,
            ],
            'Action prête : ouverture de la caisse avec le panier et le paiement préparés.',
        );
    }

    private function toolCreerDevis(int $entrepriseId, array $args): array
    {
        $produitsDemandes = $args['produits'] ?? [];
        if (! is_array($produitsDemandes) || empty($produitsDemandes)) {
            return ['succes' => false, 'erreur' => 'Aucun produit spécifié pour le devis.'];
        }

        $client = null;
        $nomClient = trim((string) ($args['nom_client'] ?? ''));
        if ($nomClient !== '') {
            $client = $this->resoudreClientVente($entrepriseId, $nomClient);
            if (! $client) {
                return ['succes' => false, 'erreur' => "Client introuvable : « {$nomClient} »."];
            }
        }

        $lignes = [];
        $erreurs = [];
        foreach ($produitsDemandes as $item) {
            $nomProduit = trim((string) ($item['nom_produit'] ?? ''));
            $quantite   = (int) ($item['quantite'] ?? 1);
            if ($nomProduit === '' || $quantite <= 0) {
                $erreurs[] = 'Chaque article doit avoir un nom et une quantité supérieure à zéro.';
                continue;
            }

            $produit = $this->resoudreProduitVente($entrepriseId, $nomProduit);
            if (! $produit) {
                $erreurs[] = "Produit introuvable : « {$nomProduit} ».";
                continue;
            }

            $varianteNom = trim((string) ($item['variante_nom'] ?? ''));
            $variante = null;
            if ($produit->a_variantes && $varianteNom !== '') {
                $variante = $this->resoudreVarianteVente($produit, $varianteNom);
                if (! $variante) {
                    $erreurs[] = "Variante introuvable pour « {$produit->nom} » : « {$varianteNom} ».";
                    continue;
                }
            } elseif (! $produit->a_variantes && $varianteNom !== '') {
                $erreurs[] = "Le produit « {$produit->nom} » n'a pas de variantes.";
                continue;
            }

            $prixUnitaire = array_key_exists('prix_unitaire', $item)
                ? (float) $item['prix_unitaire']
                : (float) $produit->prix_vente;
            if ($prixUnitaire < 0) {
                $erreurs[] = "Le prix unitaire de « {$produit->nom} » ne peut pas être négatif.";
                continue;
            }

            $lignes[] = [
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'variante_id' => $variante?->id,
                'variante_nom' => $variante?->nom,
                'designation' => $variante ? "{$produit->nom} ({$variante->nom})" : $produit->nom,
                'quantite' => $quantite,
                'prix_unitaire' => $prixUnitaire,
            ];
        }
        if (! empty($erreurs)) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }

        $validite = (int) ($args['validite_jours'] ?? 30);
        if ($validite < 1 || $validite > 365) {
            return ['succes' => false, 'erreur' => 'La validité du devis doit être comprise entre 1 et 365 jours.'];
        }
        [$remiseType, $remiseValeur] = $this->normaliserRemiseVente($args['remise_pourcent'] ?? null);
        if ($remiseType === 'invalide') {
            return ['succes' => false, 'erreur' => 'La remise doit être comprise entre 0 et 100 %.'];
        }

        return $this->ajouterActionUi(
            'creation_devis',
            '/sales/devis',
            [
                'client_id' => $client?->id,
                'client_nom' => $client?->nom,
                'date_validite' => now()->addDays($validite)->toDateString(),
                'validite_jours' => $validite,
                'lignes' => $lignes,
                'remise_globale_type' => $remiseType,
                'remise_globale_valeur' => $remiseValeur,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
                'conditions_paiement' => trim((string) ($args['conditions_paiement'] ?? '')) ?: null,
            ],
            'Action prête : ouverture de la page Devis avec les articles et le client préparés.',
        );
    }

    private function toolEnregistrerPaiementVente(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['vente_reference'] ?? ''));
        $montant = round((float) ($args['montant'] ?? 0), 2);

        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la vente est obligatoire.'];
        }
        if ($montant <= 0) {
            return ['succes' => false, 'erreur' => 'Le montant encaissé doit être supérieur à zéro.'];
        }

        $vente = $this->resoudreVenteReference($entrepriseId, $reference);
        if (! $vente) {
            return ['succes' => false, 'erreur' => 'Vente introuvable : ' . $reference . '.'];
        }
        if ($vente->statut !== 'validee') {
            return ['succes' => false, 'erreur' => 'La vente ' . $vente->numero . ' n\'est pas validée.'];
        }

        $resteDu = max(0, round((float) $vente->total - (float) $vente->montant_paye, 2));
        if ($resteDu <= 0) {
            return ['succes' => false, 'erreur' => 'La vente ' . $vente->numero . ' est déjà entièrement payée.'];
        }
        if ($montant > $resteDu) {
            return [
                'succes' => false,
                'erreur' => 'Le montant de ' . $montant . ' XOF dépasse le reste dû de ' . $resteDu . ' XOF pour la vente ' . $vente->numero . '.',
            ];
        }

        $mode = $this->normaliserModePaiement($args['mode_paiement'] ?? null);
        if ($mode === null || $mode === 'credit') {
            return ['succes' => false, 'erreur' => 'Précisez un mode de paiement immédiat valide.'];
        }

        $compteLibelle = trim((string) ($args['compte_paiement'] ?? ''));
        $resolution = $this->resoudreComptePaiementVente($entrepriseId, $mode, $compteLibelle);
        if (isset($resolution['erreur'])) {
            return ['succes' => false, 'erreur' => $resolution['erreur']];
        }

        $recuDe = array_key_exists('recu_de', $args) && $args['recu_de'] !== null && $args['recu_de'] !== ''
            ? round((float) $args['recu_de'], 2)
            : null;
        if ($recuDe !== null && $recuDe < $montant) {
            return ['succes' => false, 'erreur' => 'Le montant remis ne peut pas être inférieur au montant encaissé.'];
        }

        return $this->ajouterActionUi(
            'paiement_vente_ia',
            '/sales/ventes',
            [
                'vente_id' => $vente->id,
                'vente_numero' => $vente->numero,
                'montant' => $montant,
                'reste_du' => $resteDu,
                'mode_paiement' => $resolution['mode'],
                'compte_tresorerie_id' => $resolution['compte']->id,
                'compte_tresorerie_libelle' => $resolution['compte']->libelle,
                'recu_de' => $recuDe,
            ],
            'Action prête : encaissement de ' . $montant . ' XOF sur la vente ' . $vente->numero . '.',
        );
    }

    private function toolCreerAvoirVente(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['vente_reference'] ?? ''));
        $produits = $args['produits'] ?? null;

        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la vente est obligatoire.'];
        }
        if (! is_array($produits) || $produits === []) {
            return ['succes' => false, 'erreur' => 'Précisez au moins un produit à retourner.'];
        }

        $vente = $this->resoudreVenteReference($entrepriseId, $reference, true);
        if (! $vente) {
            return ['succes' => false, 'erreur' => 'Vente introuvable : ' . $reference . '.'];
        }
        if ($vente->statut !== 'validee') {
            return ['succes' => false, 'erreur' => 'La vente ' . $vente->numero . ' n\'est pas validée.'];
        }

        $lignes = [];
        $quantitesDemandees = [];
        $erreurs = [];

        foreach ($produits as $item) {
            $nomProduit = trim((string) ($item['nom_produit'] ?? ''));
            $quantite = (int) ($item['quantite'] ?? 0);
            if ($nomProduit === '' || $quantite <= 0) {
                $erreurs[] = 'Chaque produit retourné doit avoir un nom et une quantité supérieure à zéro.';
                continue;
            }

            $produit = $this->resoudreProduitVente($entrepriseId, $nomProduit);
            if (! $produit) {
                $erreurs[] = 'Produit introuvable : ' . $nomProduit . '.';
                continue;
            }

            $varianteNom = trim((string) ($item['variante_nom'] ?? ''));
            $variante = null;
            if ($produit->a_variantes) {
                if ($varianteNom === '') {
                    $erreurs[] = 'Le produit ' . $produit->nom . ' a des variantes : précisez la variante retournée.';
                    continue;
                }
                $variante = $this->resoudreVarianteVente($produit, $varianteNom);
                if (! $variante) {
                    $erreurs[] = 'Variante introuvable pour ' . $produit->nom . ' : ' . $varianteNom . '.';
                    continue;
                }
            } elseif ($varianteNom !== '') {
                $erreurs[] = 'Le produit ' . $produit->nom . ' n\'a pas de variantes.';
                continue;
            }

            $varianteId = $variante?->id;
            $ligneOrigine = $vente->lignes->first(
                fn (LigneVente $ligne) => $ligne->produit_id === $produit->id
                    && $ligne->variante_id === $varianteId,
            );
            if (! $ligneOrigine) {
                $designation = $variante ? $produit->nom . ' (' . $variante->nom . ')' : $produit->nom;
                $erreurs[] = $designation . ' ne figure pas dans la vente ' . $vente->numero . '.';
                continue;
            }

            $dejaRetournee = 0;
            foreach ($vente->avoirs as $avoir) {
                foreach ($avoir->lignes as $ligneAvoir) {
                    if ($ligneAvoir->produit_id === $produit->id && $ligneAvoir->variante_id === $varianteId) {
                        $dejaRetournee += (int) $ligneAvoir->quantite;
                    }
                }
            }

            $cle = $produit->id . ':' . ($varianteId ?? 'none');
            $quantiteDemandee = ($quantitesDemandees[$cle] ?? 0) + $quantite;
            $disponible = (int) $ligneOrigine->quantite - $dejaRetournee;
            if ($quantiteDemandee > $disponible) {
                $designation = $variante ? $produit->nom . ' (' . $variante->nom . ')' : $produit->nom;
                $erreurs[] = 'Quantité retournée trop élevée pour ' . $designation . ' : ' . $quantiteDemandee . ' demandée(s), ' . $disponible . ' encore retournable(s).';
                continue;
            }
            $quantitesDemandees[$cle] = $quantiteDemandee;

            $prixUnitaire = (float) $ligneOrigine->prix_unitaire;
            $lignes[] = [
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'variante_id' => $varianteId,
                'variante_nom' => $variante?->nom,
                'designation' => $variante ? $produit->nom . ' (' . $variante->nom . ')' : $produit->nom,
                'quantite' => $quantite,
                'prix_unitaire' => $prixUnitaire,
                'total_ligne' => round($quantite * $prixUnitaire, 2),
            ];
        }

        if ($erreurs !== []) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }

        return $this->ajouterActionUi(
            'creation_avoir_ia',
            '/sales/ventes',
            [
                'vente_id' => $vente->id,
                'vente_numero' => $vente->numero,
                'lignes' => $lignes,
                'confirmation_requise' => true,
            ],
            'Action prête : avoir sur la vente ' . $vente->numero . '. Une confirmation explicite est requise.',
        );
    }

    private function toolModifierStatutDevis(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['devis_reference'] ?? ''));
        $statut = trim((string) ($args['statut'] ?? ''));

        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence du devis est obligatoire.'];
        }
        if (! in_array($statut, ['envoye', 'accepte', 'refuse'], true)) {
            return ['succes' => false, 'erreur' => 'Le statut demandé doit être envoyé, accepté ou refusé.'];
        }

        $devis = $this->resoudreDevisReference($entrepriseId, $reference);
        if (! $devis) {
            return ['succes' => false, 'erreur' => 'Devis introuvable : ' . $reference . '.'];
        }

        $transitions = [
            'brouillon' => ['envoye'],
            'envoye' => ['accepte', 'refuse'],
        ];
        if (! in_array($statut, $transitions[$devis->statut] ?? [], true)) {
            return [
                'succes' => false,
                'erreur' => 'Transition impossible pour le devis ' . $devis->numero . ' : ' . $devis->statut . ' vers ' . $statut . '.',
            ];
        }

        return $this->ajouterActionUi(
            'changement_statut_devis_ia',
            '/sales/devis',
            [
                'devis_id' => $devis->id,
                'devis_numero' => $devis->numero,
                'statut_actuel' => $devis->statut,
                'statut' => $statut,
            ],
            'Action prête : passage du devis ' . $devis->numero . ' au statut ' . $statut . '.',
        );
    }

    private function toolConvertirDevisFacture(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['devis_reference'] ?? ''));
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence du devis est obligatoire.'];
        }

        $devis = $this->resoudreDevisReference($entrepriseId, $reference);
        if (! $devis) {
            return ['succes' => false, 'erreur' => 'Devis introuvable : ' . $reference . '.'];
        }
        if ($devis->statut !== 'accepte' || $devis->facture_id !== null) {
            return [
                'succes' => false,
                'erreur' => 'Seul un devis accepté et non converti peut être transformé en facture (statut actuel : ' . $devis->statut . ').',
            ];
        }

        return $this->ajouterActionUi(
            'conversion_devis_facture_ia',
            '/sales/devis',
            ['devis_id' => $devis->id, 'devis_numero' => $devis->numero],
            'Action prête : conversion du devis ' . $devis->numero . ' en facture.',
        );
    }

    private function toolOuvrirSessionCaisse(int $entrepriseId, array $args): array
    {
        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        $montantInitial = round((float) ($args['montant_initial'] ?? -1), 2);

        if ($entrepotNom === '') {
            return ['succes' => false, 'erreur' => 'Le nom de l\'entrepôt est obligatoire.'];
        }
        if ($montantInitial < 0) {
            return ['succes' => false, 'erreur' => 'Le fond de caisse initial ne peut pas être négatif.'];
        }

        $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => 'Entrepôt introuvable ou ambigu : ' . $entrepotNom . '.'];
        }

        $sessionActive = SessionCaisse::where('entreprise_id', $entrepriseId)
            ->where('entrepot_id', $entrepot->id)
            ->where('statut', 'ouverte')
            ->exists();
        if ($sessionActive) {
            return ['succes' => false, 'erreur' => 'Une session de caisse est déjà ouverte pour l\'entrepôt ' . $entrepot->nom . '.'];
        }

        return $this->ajouterActionUi(
            'ouverture_session_caisse_ia',
            '/sales/sessions-caisse',
            [
                'entrepot_id' => $entrepot->id,
                'entrepot_nom' => $entrepot->nom,
                'montant_initial' => $montantInitial,
            ],
            'Action prête : ouverture de la caisse ' . $entrepot->nom . ' avec un fond de ' . $montantInitial . ' XOF.',
        );
    }

    private function toolFermerSessionCaisse(int $entrepriseId, array $args): array
    {
        $montantCompte = round((float) ($args['montant_final_compte'] ?? -1), 2);
        if ($montantCompte < 0) {
            return ['succes' => false, 'erreur' => 'Le montant compté ne peut pas être négatif.'];
        }

        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        $query = SessionCaisse::where('entreprise_id', $entrepriseId)
            ->where('statut', 'ouverte')
            ->with('entrepot:id,nom');

        if ($entrepotNom !== '') {
            $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
            if (! $entrepot) {
                return ['succes' => false, 'erreur' => 'Entrepôt introuvable ou ambigu : ' . $entrepotNom . '.'];
            }
            $query->where('entrepot_id', $entrepot->id);
        }

        $sessions = $query->get();
        if ($sessions->isEmpty()) {
            return ['succes' => false, 'erreur' => 'Aucune session de caisse ouverte ne correspond à la demande.'];
        }
        if ($sessions->count() > 1) {
            $candidats = $sessions->map(fn (SessionCaisse $session) => $session->entrepot?->nom ?? 'Session #' . $session->id)->implode(', ');
            return ['succes' => false, 'erreur' => 'Plusieurs caisses sont ouvertes : ' . $candidats . '. Précisez l\'entrepôt.'];
        }

        $session = $sessions->first();
        return $this->ajouterActionUi(
            'fermeture_session_caisse_ia',
            '/sales/sessions-caisse',
            [
                'session_id' => $session->id,
                'entrepot_nom' => $session->entrepot?->nom,
                'montant_final_compte' => $montantCompte,
                'confirmation_requise' => true,
            ],
            'Action prête : fermeture de la caisse ' . $session->entrepot?->nom . '. Une confirmation explicite est requise.',
        );
    }

    private function toolCreerReceptionFournisseur(int $entrepriseId, array $args): array
    {
        $fournisseurNom = trim((string) ($args['fournisseur_nom'] ?? ''));
        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        $produits = $args['produits'] ?? null;

        if ($fournisseurNom === '' || $entrepotNom === '') {
            return ['succes' => false, 'erreur' => 'Le fournisseur et l\'entrepôt sont obligatoires.'];
        }
        if (! is_array($produits) || $produits === []) {
            return ['succes' => false, 'erreur' => 'Ajoutez au moins un produit à réceptionner.'];
        }

        $fournisseur = $this->resoudreFournisseurReference($entrepriseId, $fournisseurNom);
        if (! $fournisseur) {
            return ['succes' => false, 'erreur' => 'Fournisseur introuvable ou ambigu : ' . $fournisseurNom . '.'];
        }

        $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => 'Entrepôt introuvable ou ambigu : ' . $entrepotNom . '.'];
        }

        $lignes = [];
        $erreurs = [];
        $montantBrut = 0.0;

        foreach ($produits as $item) {
            $nomProduit = trim((string) ($item['nom_produit'] ?? ''));
            $quantite = (int) ($item['quantite'] ?? 0);
            $prixAchat = round((float) ($item['prix_achat_unitaire'] ?? 0), 2);
            $tauxTva = array_key_exists('taux_tva', $item) ? (float) $item['taux_tva'] : 0.0;

            if ($nomProduit === '' || $quantite <= 0 || $prixAchat < 0) {
                $erreurs[] = 'Chaque ligne doit avoir un produit, une quantité positive et un prix d\'achat valide.';
                continue;
            }
            if ($tauxTva < 0 || $tauxTva > 100) {
                $erreurs[] = 'Le taux de TVA de ' . $nomProduit . ' doit être compris entre 0 et 100.';
                continue;
            }

            $produit = $this->resoudreProduitVente($entrepriseId, $nomProduit);
            if (! $produit) {
                $erreurs[] = 'Produit introuvable : ' . $nomProduit . '.';
                continue;
            }

            $varianteNom = trim((string) ($item['variante_nom'] ?? ''));
            $variante = null;
            if ($produit->a_variantes) {
                if ($varianteNom === '') {
                    $erreurs[] = 'Le produit ' . $produit->nom . ' a des variantes : précisez la variante.';
                    continue;
                }
                $variante = $this->resoudreVarianteVente($produit, $varianteNom);
                if (! $variante) {
                    $erreurs[] = 'Variante introuvable pour ' . $produit->nom . ' : ' . $varianteNom . '.';
                    continue;
                }
            } elseif ($varianteNom !== '') {
                $erreurs[] = 'Le produit ' . $produit->nom . ' n\'a pas de variantes.';
                continue;
            }

            $totalLigne = round($quantite * $prixAchat, 2);
            $montantBrut += $totalLigne;
            $lignes[] = [
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'variante_id' => $variante?->id,
                'variante_nom' => $variante?->nom,
                'quantite' => $quantite,
                'prix_achat_unitaire' => $prixAchat,
                'taux_tva' => $tauxTva,
                'total_ligne' => $totalLigne,
            ];
        }

        if ($erreurs !== []) {
            return ['succes' => false, 'erreurs' => $erreurs];
        }

        $remise = round((float) ($args['remise'] ?? 0), 2);
        if ($remise < 0 || $remise > $montantBrut) {
            return ['succes' => false, 'erreur' => 'La remise doit être comprise entre 0 et le montant brut de la réception.'];
        }

        $totalHt = round($montantBrut - $remise, 2);
        $ratio = $montantBrut > 0 ? $totalHt / $montantBrut : 1;
        $tva = 0.0;
        foreach ($lignes as &$ligne) {
            $ligne['tva_montant'] = round($ligne['total_ligne'] * $ratio * ($ligne['taux_tva'] / 100), 2);
            $tva += $ligne['tva_montant'];
        }
        unset($ligne);
        $tva = round($tva, 2);

        return $this->ajouterActionUi(
            'creation_reception_ia',
            '/procurement/receptions',
            [
                'fournisseur_id' => $fournisseur->id,
                'fournisseur_nom' => $fournisseur->nom,
                'entrepot_id' => $entrepot->id,
                'entrepot_nom' => $entrepot->nom,
                'reference_facture' => trim((string) ($args['reference_facture'] ?? '')) ?: null,
                'remise' => $remise,
                'total_ht' => $totalHt,
                'tva_montant' => $tva,
                'montant_total' => round($totalHt + $tva, 2),
                'lignes' => $lignes,
            ],
            'Action prête : réception fournisseur ouverte avec ' . count($lignes) . ' ligne(s).',
        );
    }

    private function toolEnregistrerPaiementFournisseur(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['reception_reference'] ?? ''));
        $montant = round((float) ($args['montant'] ?? 0), 2);
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la réception est obligatoire.'];
        }
        if ($montant <= 0) {
            return ['succes' => false, 'erreur' => 'Le montant du paiement doit être supérieur à zéro.'];
        }

        $reception = $this->resoudreReceptionReference($entrepriseId, $reference);
        if (! $reception) {
            return ['succes' => false, 'erreur' => 'Réception fournisseur introuvable ou ambiguë : ' . $reference . '.'];
        }
        if ($montant > $reception->montant_restant) {
            return [
                'succes' => false,
                'erreur' => 'Le paiement dépasse le reste dû de ' . $reception->montant_restant . ' XOF.',
            ];
        }

        $mode = $this->normaliserModePaiement($args['mode_paiement'] ?? null);
        if ($mode === null || $mode === 'credit') {
            return ['succes' => false, 'erreur' => 'Précisez un mode de paiement immédiat valide.'];
        }
        $compteLibelle = trim((string) ($args['compte_paiement'] ?? ''));
        $resolution = $this->resoudreComptePaiementVente($entrepriseId, $mode, $compteLibelle);
        if (isset($resolution['erreur'])) {
            return ['succes' => false, 'erreur' => $resolution['erreur']];
        }

        $datePaiementBrute = trim((string) ($args['date_paiement'] ?? ''));
        $datePaiement = $datePaiementBrute === ''
            ? now()->toDateString()
            : $this->normaliserDateAssistant($datePaiementBrute);
        if ($datePaiement === null) {
            return ['succes' => false, 'erreur' => 'La date de paiement doit être au format YYYY-MM-DD.'];
        }
        if ($datePaiement > now()->toDateString()) {
            return ['succes' => false, 'erreur' => 'La date de paiement ne peut pas être future.'];
        }

        return $this->ajouterActionUi(
            'paiement_fournisseur_ia',
            '/procurement/receptions',
            [
                'reception_id' => $reception->id,
                'reception_reference' => $reception->reference_facture ?? '#' . $reception->id,
                'fournisseur_nom' => $reception->fournisseur?->nom,
                'montant' => $montant,
                'reste_du' => $reception->montant_restant,
                'mode_paiement' => $resolution['mode'],
                'compte_tresorerie_id' => $resolution['compte']->id,
                'compte_tresorerie_libelle' => $resolution['compte']->libelle,
                'date_paiement' => $datePaiement,
                'reference' => trim((string) ($args['reference'] ?? '')) ?: null,
            ],
            'Action prête : paiement fournisseur de ' . $montant . ' XOF.',
        );
    }

    private function toolCreerMouvementTresorerie(int $entrepriseId, array $args): array
    {
        $compteLibelle = trim((string) ($args['compte_libelle'] ?? ''));
        $sens = trim((string) ($args['sens'] ?? ''));
        $montant = round((float) ($args['montant'] ?? 0), 2);
        $libelle = trim((string) ($args['libelle'] ?? ''));
        $typeOperation = trim((string) ($args['type_operation'] ?? 'autre'));

        if ($compteLibelle === '') {
            return ['succes' => false, 'erreur' => 'Le compte de trésorerie est obligatoire.'];
        }
        if (! in_array($sens, ['entree', 'sortie'], true)) {
            return ['succes' => false, 'erreur' => 'Le sens doit être entrée ou sortie.'];
        }
        if ($montant <= 0 || $libelle === '') {
            return ['succes' => false, 'erreur' => 'Le montant doit être positif et le libellé renseigné.'];
        }
        if (! in_array($typeOperation, ['apport_capital', 'emprunt', 'remboursement_emprunt', 'frais_bancaire', 'autre'], true)) {
            return ['succes' => false, 'erreur' => 'La nature du mouvement n\'est pas valide.'];
        }

        $compte = $this->resoudreCompteTresorerieParLibelle($entrepriseId, $compteLibelle);
        if (! $compte) {
            return ['succes' => false, 'erreur' => 'Compte de trésorerie introuvable, inactif ou ambigu : ' . $compteLibelle . '.'];
        }

        $dateBrut = $args['date_mouvement'] ?? null;
        $dateMouvement = $dateBrut !== null && $dateBrut !== ''
            ? $this->normaliserDateAssistant($dateBrut)
            : now()->toDateString();
        if ($dateMouvement === null) {
            return ['succes' => false, 'erreur' => 'La date du mouvement doit être au format YYYY-MM-DD.'];
        }

        return $this->ajouterActionUi(
            'creation_mouvement_tresorerie_ia',
            '/finance/tresorerie',
            [
                'compte_tresorerie_id' => $compte->id,
                'compte_tresorerie_libelle' => $compte->libelle,
                'date_mouvement' => $dateMouvement,
                'sens' => $sens,
                'montant' => $montant,
                'libelle' => $libelle,
                'type_operation' => $typeOperation,
                'reference' => trim((string) ($args['reference'] ?? '')) ?: null,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
            ],
            'Action prête : mouvement de trésorerie sur ' . $compte->libelle . '.',
        );
    }

    private function toolCreerVirementTresorerie(int $entrepriseId, array $args): array
    {
        $sourceLibelle = trim((string) ($args['compte_source_libelle'] ?? ''));
        $destinationLibelle = trim((string) ($args['compte_destination_libelle'] ?? ''));
        $montant = round((float) ($args['montant'] ?? 0), 2);

        if ($sourceLibelle === '' || $destinationLibelle === '') {
            return ['succes' => false, 'erreur' => 'Les comptes source et destination sont obligatoires.'];
        }
        if ($montant <= 0) {
            return ['succes' => false, 'erreur' => 'Le montant du virement doit être supérieur à zéro.'];
        }

        $source = $this->resoudreCompteTresorerieParLibelle($entrepriseId, $sourceLibelle);
        $destination = $this->resoudreCompteTresorerieParLibelle($entrepriseId, $destinationLibelle);
        if (! $source || ! $destination) {
            return ['succes' => false, 'erreur' => 'Un compte de trésorerie est introuvable, inactif ou ambigu.'];
        }
        if ($source->id === $destination->id) {
            return ['succes' => false, 'erreur' => 'Les comptes source et destination doivent être différents.'];
        }

        $dateBrut = $args['date_mouvement'] ?? null;
        $dateMouvement = $dateBrut !== null && $dateBrut !== ''
            ? $this->normaliserDateAssistant($dateBrut)
            : now()->toDateString();
        if ($dateMouvement === null) {
            return ['succes' => false, 'erreur' => 'La date du virement doit être au format YYYY-MM-DD.'];
        }

        return $this->ajouterActionUi(
            'creation_virement_tresorerie_ia',
            '/finance/tresorerie',
            [
                'compte_source_id' => $source->id,
                'compte_source_libelle' => $source->libelle,
                'compte_destination_id' => $destination->id,
                'compte_destination_libelle' => $destination->libelle,
                'montant' => $montant,
                'date_mouvement' => $dateMouvement,
                'libelle' => trim((string) ($args['libelle'] ?? '')) ?: 'Virement ' . $source->libelle . ' vers ' . $destination->libelle,
                'reference' => trim((string) ($args['reference'] ?? '')) ?: null,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
            ],
            'Action prête : virement de ' . $source->libelle . ' vers ' . $destination->libelle . '.',
        );
    }

    private function toolCreerFactureVente(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['vente_reference'] ?? ''));
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la vente est obligatoire.'];
        }

        $vente = $this->resoudreVenteReference($entrepriseId, $reference);
        if (! $vente) {
            return ['succes' => false, 'erreur' => 'Vente introuvable : ' . $reference . '.'];
        }
        if ($vente->statut !== 'validee') {
            return ['succes' => false, 'erreur' => 'La vente ' . $vente->numero . ' n\'est pas validée.'];
        }

        $factureExistante = Facture::where('entreprise_id', $entrepriseId)
            ->where('vente_id', $vente->id)
            ->first();
        if ($factureExistante) {
            return [
                'succes' => false,
                'erreur' => 'La vente ' . $vente->numero . ' est déjà facturée sous le numéro ' . $factureExistante->numero . '.',
            ];
        }

        $dateEcheance = null;
        if (isset($args['date_echeance']) && trim((string) $args['date_echeance']) !== '') {
            $dateEcheance = $this->normaliserDateAssistant($args['date_echeance']);
            if ($dateEcheance === null) {
                return ['succes' => false, 'erreur' => 'L\'échéance doit être au format YYYY-MM-DD.'];
            }
        }

        return $this->ajouterActionUi(
            'creation_facture_vente_ia',
            '/sales/factures',
            [
                'vente_id' => $vente->id,
                'vente_numero' => $vente->numero,
                'date_echeance' => $dateEcheance,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
                'conditions_paiement' => trim((string) ($args['conditions_paiement'] ?? '')) ?: null,
            ],
            'Action prête : facture à générer pour la vente ' . $vente->numero . '.',
        );
    }

    private function toolEnregistrerPaiementFacture(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['facture_reference'] ?? ''));
        $montant = round((float) ($args['montant'] ?? 0), 2);
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la facture est obligatoire.'];
        }
        if ($montant <= 0) {
            return ['succes' => false, 'erreur' => 'Le montant du paiement doit être supérieur à zéro.'];
        }

        $facture = $this->resoudreFactureReference($entrepriseId, $reference);
        if (! $facture) {
            return ['succes' => false, 'erreur' => 'Facture introuvable : ' . $reference . '.'];
        }
        if ($facture->statut === 'annulee') {
            return ['succes' => false, 'erreur' => 'La facture ' . $facture->numero . ' est annulée.'];
        }

        $dejaPaye = max((float) $facture->montant_paye, (float) $facture->paiements()->sum('montant'));
        $resteDu = max(0, round((float) $facture->total_ttc - $dejaPaye, 2));
        if ($resteDu <= 0) {
            return ['succes' => false, 'erreur' => 'La facture ' . $facture->numero . ' est déjà entièrement payée.'];
        }
        if ($montant > $resteDu) {
            return ['succes' => false, 'erreur' => 'Le montant dépasse le reste dû de ' . $resteDu . ' XOF.'];
        }

        $modeBrut = mb_strtolower(trim((string) ($args['mode_paiement'] ?? '')));
        $mode = $modeBrut === 'cheque' ? 'cheque' : $this->normaliserModePaiement($modeBrut);
        if ($mode === null || $mode === 'credit') {
            return ['succes' => false, 'erreur' => 'Précisez un mode de paiement immédiat valide.'];
        }

        $compteLibelle = trim((string) ($args['compte_paiement'] ?? ''));
        $resolution = $this->resoudreComptePaiementVente(
            $entrepriseId,
            $mode === 'cheque' ? 'virement' : $mode,
            $compteLibelle,
        );
        if (isset($resolution['erreur'])) {
            return ['succes' => false, 'erreur' => $resolution['erreur']];
        }

        return $this->ajouterActionUi(
            'paiement_facture_ia',
            '/sales/factures',
            [
                'facture_id' => $facture->id,
                'facture_numero' => $facture->numero,
                'montant' => $montant,
                'reste_du' => $resteDu,
                'mode_paiement' => $mode,
                'compte_tresorerie_id' => $resolution['compte']->id,
                'compte_tresorerie_libelle' => $resolution['compte']->libelle,
                'reference' => trim((string) ($args['reference'] ?? '')) ?: null,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
            ],
            'Action prête : paiement de ' . $montant . ' XOF sur la facture ' . $facture->numero . '.',
        );
    }

    private function toolGererDeclarationTva(int $entrepriseId, array $args): array
    {
        $operation = trim((string) ($args['operation'] ?? ''));
        if (! in_array($operation, ['generer', 'declarer', 'payer'], true)) {
            return ['succes' => false, 'erreur' => 'L\'opération TVA doit être générer, déclarer ou payer.'];
        }

        if ($operation === 'generer') {
            $debut = $this->normaliserDateAssistant($args['periode_debut'] ?? null);
            $fin = $this->normaliserDateAssistant($args['periode_fin'] ?? null);
            if ($debut === null || $fin === null || $fin < $debut) {
                return ['succes' => false, 'erreur' => 'Renseignez une période TVA valide au format YYYY-MM-DD.'];
            }

            $credit = round((float) ($args['credit_tva_anterieur'] ?? 0), 2);
            if ($credit < 0) {
                return ['succes' => false, 'erreur' => 'Le crédit de TVA antérieur ne peut pas être négatif.'];
            }

            $existe = DeclarationTva::where('entreprise_id', $entrepriseId)
                ->whereDate('periode_debut', $debut)
                ->whereDate('periode_fin', $fin)
                ->exists();
            if ($existe) {
                return ['succes' => false, 'erreur' => 'Une déclaration existe déjà pour cette période.'];
            }

            return $this->ajouterActionUi(
                'gestion_declaration_tva_ia',
                '/finance/tva',
                [
                    'operation' => 'generer',
                    'periode_debut' => $debut,
                    'periode_fin' => $fin,
                    'credit_tva_anterieur' => $credit,
                    'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
                ],
                'Action prête : génération de la déclaration TVA du ' . $debut . ' au ' . $fin . '.',
            );
        }

        $reference = trim((string) ($args['declaration_reference'] ?? ''));
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de la déclaration TVA est obligatoire.'];
        }

        $declaration = $this->resoudreDeclarationTvaReference($entrepriseId, $reference);
        if (! $declaration) {
            return ['succes' => false, 'erreur' => 'Déclaration TVA introuvable : ' . $reference . '.'];
        }
        if ($declaration->statut === 'payee') {
            return ['succes' => false, 'erreur' => 'La déclaration ' . $declaration->numero . ' est déjà payée.'];
        }

        if ($operation === 'declarer') {
            $dateDeclarationBrute = trim((string) ($args['date_declaration'] ?? ''));
            $dateDeclaration = $dateDeclarationBrute === ''
                ? now()->toDateString()
                : $this->normaliserDateAssistant($dateDeclarationBrute);
            if ($dateDeclaration === null) {
                return ['succes' => false, 'erreur' => 'La date de déclaration doit être au format YYYY-MM-DD.'];
            }
            return $this->ajouterActionUi(
                'gestion_declaration_tva_ia',
                '/finance/tva',
                [
                    'operation' => 'declarer',
                    'declaration_id' => $declaration->id,
                    'declaration_numero' => $declaration->numero,
                    'date_declaration' => $dateDeclaration,
                    'montant' => (float) $declaration->tva_nette_a_payer,
                    'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
                ],
                'Action prête : dépôt de la déclaration TVA ' . $declaration->numero . '.',
            );
        }

        $modeBrut = mb_strtolower(trim((string) ($args['mode_paiement'] ?? '')));
        $mode = $modeBrut === 'cheque' ? 'cheque' : $this->normaliserModePaiement($modeBrut);
        if ($mode === null || $mode === 'credit') {
            return ['succes' => false, 'erreur' => 'Précisez le mode de paiement de la TVA.'];
        }
        $compteLibelle = trim((string) ($args['compte_paiement'] ?? ''));
        $resolution = $this->resoudreComptePaiementVente(
            $entrepriseId,
            $mode === 'cheque' ? 'virement' : $mode,
            $compteLibelle,
        );
        if (isset($resolution['erreur'])) {
            return ['succes' => false, 'erreur' => $resolution['erreur']];
        }

        $datePaiementBrute = trim((string) ($args['date_paiement'] ?? ''));
        $datePaiement = $datePaiementBrute === ''
            ? now()->toDateString()
            : $this->normaliserDateAssistant($datePaiementBrute);
        if ($datePaiement === null) {
            return ['succes' => false, 'erreur' => 'La date de paiement doit être au format YYYY-MM-DD.'];
        }
        if ((float) $declaration->tva_nette_a_payer <= 0) {
            return ['succes' => false, 'erreur' => 'Cette déclaration ne présente aucun montant de TVA à payer.'];
        }

        return $this->ajouterActionUi(
            'gestion_declaration_tva_ia',
            '/finance/tva',
            [
                'operation' => 'payer',
                'declaration_id' => $declaration->id,
                'declaration_numero' => $declaration->numero,
                'montant' => (float) $declaration->tva_nette_a_payer,
                'mode_paiement' => $mode,
                'compte_tresorerie_id' => $resolution['compte']->id,
                'compte_tresorerie_libelle' => $resolution['compte']->libelle,
                'date_paiement' => $datePaiement,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
            ],
            'Action prête : paiement de la TVA ' . $declaration->numero . '.',
        );
    }

    private function toolCreerImmobilisation(int $entrepriseId, array $args): array
    {
        $libelle = trim((string) ($args['libelle'] ?? ''));
        $compte = trim((string) ($args['compte_syscohada'] ?? ''));
        $dateAcquisition = $this->normaliserDateAssistant($args['date_acquisition'] ?? null);
        $dateMiseEnService = $this->normaliserDateAssistant($args['date_mise_en_service'] ?? null);
        $valeurAcquisition = round((float) ($args['valeur_acquisition'] ?? 0), 2);
        $valeurResiduelle = round((float) ($args['valeur_residuelle'] ?? 0), 2);
        $dureeMois = (int) ($args['duree_mois'] ?? -1);

        if ($libelle === '' || ! preg_match('/^2[0-9]{2,7}$/D', $compte)) {
            return ['succes' => false, 'erreur' => 'Renseignez un libellé et un compte SYSCOHADA commençant par 2.'];
        }
        if ($dateAcquisition === null || $dateMiseEnService === null || $dateMiseEnService < $dateAcquisition) {
            return ['succes' => false, 'erreur' => 'Les dates d\'acquisition et de mise en service sont invalides.'];
        }
        if ($valeurAcquisition <= 0 || $valeurResiduelle < 0 || $valeurResiduelle > $valeurAcquisition) {
            return ['succes' => false, 'erreur' => 'La valeur d\'acquisition doit être positive et la valeur résiduelle comprise entre 0 et cette valeur.'];
        }
        if ($dureeMois < 0 || $dureeMois > 1200) {
            return ['succes' => false, 'erreur' => 'La durée d\'amortissement doit être comprise entre 0 et 1200 mois.'];
        }

        return $this->ajouterActionUi(
            'creation_immobilisation_ia',
            '/finance/immobilisations',
            [
                'libelle' => $libelle,
                'compte_syscohada' => $compte,
                'date_acquisition' => $dateAcquisition,
                'date_mise_en_service' => $dateMiseEnService,
                'valeur_acquisition' => $valeurAcquisition,
                'valeur_residuelle' => $valeurResiduelle,
                'duree_mois' => $dureeMois,
            ],
            'Action prête : création de la fiche d\'immobilisation ' . $libelle . '.',
        );
    }

    private function toolEnregistrerAmortissementImmobilisation(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['immobilisation_reference'] ?? ''));
        $periodeFin = $this->normaliserDateAssistant($args['periode_fin'] ?? null);
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de l\'immobilisation est obligatoire.'];
        }
        if ($periodeFin === null || $periodeFin > now()->toDateString()) {
            return ['succes' => false, 'erreur' => 'La fin de période doit être une date valide non future.'];
        }

        $bien = $this->resoudreImmobilisationReference($entrepriseId, $reference);
        if (! $bien) {
            return ['succes' => false, 'erreur' => 'Immobilisation introuvable ou ambiguë : ' . $reference . '.'];
        }
        if ($bien->annulee) {
            return ['succes' => false, 'erreur' => 'Cette immobilisation a été annulée.'];
        }
        if ($bien->amortissements()->whereDate('periode_fin', $periodeFin)->exists()) {
            return ['succes' => false, 'erreur' => 'Une dotation existe déjà à cette date pour cette immobilisation.'];
        }

        $derniere = $bien->amortissements()->latest('periode_fin')->first();
        if ($periodeFin < ($derniere?->periode_fin?->toDateString() ?? $bien->date_mise_en_service->toDateString())) {
            return ['succes' => false, 'erreur' => 'La période demandée précède la dernière dotation enregistrée.'];
        }

        $calcul = app(\App\Services\AmortissementService::class)->calculer($bien, \Carbon\CarbonImmutable::parse($periodeFin));
        $dotation = round($calcul['cumul'] - (float) ($derniere?->cumul ?? 0), 2);
        if ($dotation <= 0) {
            return ['succes' => false, 'erreur' => 'Aucune dotation positive n\'est calculable à cette date.'];
        }

        return $this->ajouterActionUi(
            'amortissement_immobilisation_ia',
            '/finance/immobilisations',
            [
                'immobilisation_id' => $bien->id,
                'immobilisation_numero' => $bien->numero,
                'immobilisation_libelle' => $bien->libelle,
                'periode_fin' => $periodeFin,
                'dotation' => $dotation,
                'confirmation_requise' => true,
            ],
            'Action prête : dotation de ' . $dotation . ' XOF pour ' . $bien->libelle . '.',
        );
    }

    private function toolCreerExerciceComptable(int $entrepriseId, array $args): array
    {
        $debut = $this->normaliserDateAssistant($args['date_debut'] ?? null);
        $fin = $this->normaliserDateAssistant($args['date_fin'] ?? null);
        if ($debut === null || $fin === null || $fin < $debut) {
            return ['succes' => false, 'erreur' => 'Les dates de l\'exercice sont invalides.'];
        }

        $chevauchement = ExerciceComptable::where('entreprise_id', $entrepriseId)
            ->whereDate('date_debut', '<=', $fin)
            ->whereDate('date_fin', '>=', $debut)
            ->exists();
        if ($chevauchement) {
            return ['succes' => false, 'erreur' => 'Ces dates chevauchent un exercice comptable existant.'];
        }

        $soldesBruts = $args['soldes'] ?? [];
        if (! is_array($soldesBruts)) {
            return ['succes' => false, 'erreur' => 'La balance d\'ouverture est invalide.'];
        }

        $soldes = [];
        $comptes = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        foreach ($soldesBruts as $index => $solde) {
            $compte = trim((string) ($solde['compte_syscohada'] ?? ''));
            $libelle = trim((string) ($solde['libelle'] ?? ''));
            $debit = round((float) ($solde['debit'] ?? 0), 2);
            $credit = round((float) ($solde['credit'] ?? 0), 2);
            if (! preg_match('/^[1-5][0-9]{2,7}$/D', $compte) || $libelle === '' || $debit < 0 || $credit < 0) {
                return ['succes' => false, 'erreur' => 'La ligne ' . ($index + 1) . ' de la balance est invalide.'];
            }
            if (($debit > 0) === ($credit > 0)) {
                return ['succes' => false, 'erreur' => 'Chaque ligne de balance doit porter un débit ou un crédit, pas les deux.'];
            }
            if (isset($comptes[$compte])) {
                return ['succes' => false, 'erreur' => 'Le compte ' . $compte . ' est présent plusieurs fois dans la balance.'];
            }
            $comptes[$compte] = true;
            $totalDebit += $debit;
            $totalCredit += $credit;
            $soldes[] = [
                'compte_syscohada' => $compte,
                'libelle' => $libelle,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        return $this->ajouterActionUi(
            'creation_exercice_comptable_ia',
            '/finance/exercices-comptables',
            [
                'date_debut' => $debut,
                'date_fin' => $fin,
                'soldes' => $soldes,
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
            ],
            'Action prête : exercice comptable du ' . $debut . ' au ' . $fin . '.',
        );
    }

    private function toolOuvrirExerciceComptable(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['exercice_reference'] ?? ''));
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de l\'exercice est obligatoire.'];
        }

        $exercice = $this->resoudreExerciceReference($entrepriseId, $reference);
        if (! $exercice) {
            return ['succes' => false, 'erreur' => 'Exercice introuvable ou ambigu : ' . $reference . '.'];
        }
        if ($exercice->statut !== 'brouillon') {
            return ['succes' => false, 'erreur' => 'Seul un exercice en brouillon peut être ouvert.'];
        }

        $debit = (float) $exercice->soldes()->sum('debit');
        $credit = (float) $exercice->soldes()->sum('credit');
        if (round($debit, 2) !== round($credit, 2)) {
            return ['succes' => false, 'erreur' => 'Le total débit et le total crédit de l\'exercice ne sont pas équilibrés.'];
        }

        return $this->ajouterActionUi(
            'ouverture_exercice_comptable_ia',
            '/finance/exercices-comptables',
            [
                'exercice_id' => $exercice->id,
                'date_debut' => $exercice->date_debut->toDateString(),
                'date_fin' => $exercice->date_fin->toDateString(),
                'version' => $exercice->version,
            ],
            'Action prête : ouverture de l\'exercice ' . $exercice->date_debut->format('d/m/Y') . ' - ' . $exercice->date_fin->format('d/m/Y') . '.',
        );
    }

    private function toolOuvrirClotureExercice(int $entrepriseId, array $args): array
    {
        $reference = trim((string) ($args['exercice_reference'] ?? ''));
        if ($reference === '') {
            return ['succes' => false, 'erreur' => 'La référence de l\'exercice est obligatoire.'];
        }

        $exercice = $this->resoudreExerciceReference($entrepriseId, $reference);
        if (! $exercice) {
            return ['succes' => false, 'erreur' => 'Exercice introuvable ou ambigu : ' . $reference . '.'];
        }
        if ($exercice->statut !== 'ouvert') {
            return ['succes' => false, 'erreur' => 'Seul un exercice ouvert peut être clôturé.'];
        }

        return $this->ajouterActionUi(
            'cloture_exercice_ia',
            '/finance/exercices-comptables',
            [
                'exercice_id' => $exercice->id,
                'date_debut' => $exercice->date_debut->toDateString(),
                'date_fin' => $exercice->date_fin->toDateString(),
                'version' => $exercice->version,
                'confirmation_requise' => true,
            ],
            'Action prête : préparation de la clôture de l\'exercice. Une confirmation explicite est requise.',
        );
    }

    private function toolOuvrirInventaire(int $entrepriseId, array $args): array
    {
        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        if ($entrepotNom === '') {
            return ['succes' => false, 'erreur' => 'Le nom de l\'entrepôt est obligatoire.'];
        }

        $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
        if (! $entrepot) {
            return ['succes' => false, 'erreur' => 'Entrepôt introuvable ou ambigu : ' . $entrepotNom . '.'];
        }

        $categorie = null;
        $categorieNom = trim((string) ($args['categorie_nom'] ?? ''));
        if ($categorieNom !== '') {
            $normalise = $this->normaliserNomComparaison($categorieNom);
            $categories = CategorieProduit::where('entreprise_id', $entrepriseId)->get(['id', 'nom']);
            $exacts = $categories->filter(fn (CategorieProduit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
            if ($exacts->count() > 1) {
                return ['succes' => false, 'erreur' => 'Plusieurs catégories correspondent à ' . $categorieNom . '.'];
            }
            $categorie = $exacts->first();
            if (! $categorie) {
                $partiels = $categories->filter(fn (CategorieProduit $candidate) => str_contains($this->normaliserNomComparaison($candidate->nom), $normalise));
                if ($partiels->count() !== 1) {
                    return ['succes' => false, 'erreur' => 'Catégorie introuvable ou ambiguë : ' . $categorieNom . '.'];
                }
                $categorie = $partiels->first();
            }
        }

        $actif = Inventaire::where('entreprise_id', $entrepriseId)
            ->where('entrepot_id', $entrepot->id)
            ->whereIn('statut', ['en_cours', 'termine'])
            ->first();
        if ($actif) {
            return ['succes' => false, 'erreur' => 'Un inventaire est déjà actif sur l\'entrepôt ' . $entrepot->nom . '.'];
        }

        return $this->ajouterActionUi(
            'ouverture_inventaire_ia',
            '/inventory/physical',
            [
                'entrepot_id' => $entrepot->id,
                'entrepot_nom' => $entrepot->nom,
                'categorie_id' => $categorie?->id,
                'categorie_nom' => $categorie?->nom,
            ],
            'Action prête : ouverture de l\'inventaire physique de ' . $entrepot->nom . '.',
        );
    }

    private function toolFinaliserInventaire(int $entrepriseId, array $args): array
    {
        $etape = trim((string) ($args['etape'] ?? ''));
        if (! in_array($etape, ['terminer', 'valider', 'annuler'], true)) {
            return ['succes' => false, 'erreur' => 'L\'étape doit être terminer, valider ou annuler.'];
        }

        $inventaire = $this->resoudreInventaireReference($entrepriseId, $args);
        if (! $inventaire) {
            return ['succes' => false, 'erreur' => 'Inventaire introuvable ou ambigu.'];
        }

        $statut = $inventaire->statut;
        if ($etape === 'terminer' && ! in_array($statut, ['brouillon', 'en_cours'], true)) {
            return ['succes' => false, 'erreur' => 'Cet inventaire ne peut plus être terminé (statut : ' . $statut . ').'];
        }
        if ($etape === 'valider' && $statut !== 'termine') {
            return ['succes' => false, 'erreur' => 'L\'inventaire doit être terminé avant validation (statut : ' . $statut . ').'];
        }
        if ($etape === 'annuler' && in_array($statut, ['valide', 'annule'], true)) {
            return ['succes' => false, 'erreur' => 'Cet inventaire ne peut plus être annulé (statut : ' . $statut . ').'];
        }

        return $this->ajouterActionUi(
            'finalisation_inventaire_ia',
            '/inventory/physical/' . $inventaire->id,
            [
                'inventaire_id' => $inventaire->id,
                'entrepot_nom' => $inventaire->entrepot?->nom,
                'statut_actuel' => $statut,
                'etape' => $etape,
                'confirmation_requise' => in_array($etape, ['valider', 'annuler'], true),
            ],
            'Action prête : ' . $etape . ' de l\'inventaire #' . $inventaire->id . '.',
        );
    }

    private function resoudreVenteReference(int $entrepriseId, string $reference, bool $avecAvoirs = false): ?Vente
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $query = Vente::where('entreprise_id', $entrepriseId)->where('type', 'vente');
        if ($avecAvoirs) {
            $query->with(['lignes.produit:id,nom', 'lignes.variante:id,nom', 'avoirs.lignes']);
        }

        $vente = (clone $query)->where('numero', $reference)->first();
        if ($vente) {
            return $vente;
        }

        if (ctype_digit($reference)) {
            return $query->find((int) $reference);
        }

        return null;
    }

    private function resoudreDevisReference(int $entrepriseId, string $reference): ?Devis
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $devis = Devis::where('entreprise_id', $entrepriseId)->where('numero', $reference)->first();
        if ($devis) {
            return $devis;
        }

        return ctype_digit($reference)
            ? Devis::where('entreprise_id', $entrepriseId)->find((int) $reference)
            : null;
    }

    private function resoudreFournisseurReference(int $entrepriseId, string $recherche): ?Fournisseur
    {
        $fournisseurs = Fournisseur::where('entreprise_id', $entrepriseId)->get(['id', 'nom']);
        if ($fournisseurs->isEmpty()) {
            return null;
        }

        $normalise = $this->normaliserNomComparaison($recherche);
        $exacts = $fournisseurs->filter(fn (Fournisseur $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
        if ($exacts->count() === 1) {
            return $exacts->first();
        }
        if ($exacts->count() > 1) {
            return null;
        }

        return $this->choisirMeilleurNom($fournisseurs, $recherche);
    }

    private function resoudreCompteTresorerieParLibelle(int $entrepriseId, string $libelle): ?CompteTresorerie
    {
        $comptes = CompteTresorerie::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get();
        if ($comptes->isEmpty()) {
            return null;
        }

        $normalise = $this->normaliserNomComparaison($libelle);
        if ($normalise === '') {
            return null;
        }

        $exacts = $comptes->filter(fn (CompteTresorerie $compte) => $this->normaliserNomComparaison($compte->libelle) === $normalise);
        if ($exacts->count() === 1) {
            return $exacts->first();
        }
        if ($exacts->count() > 1) {
            return null;
        }

        $partiels = $comptes->filter(function (CompteTresorerie $compte) use ($normalise) {
            $nom = $this->normaliserNomComparaison($compte->libelle);
            return $nom !== '' && (str_contains($nom, $normalise) || str_contains($normalise, $nom));
        });

        return $partiels->count() === 1 ? $partiels->first() : null;
    }

    private function resoudreReceptionReference(int $entrepriseId, string $reference): ?ReceptionFournisseur
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $base = ReceptionFournisseur::where('entreprise_id', $entrepriseId)->with('fournisseur:id,nom');
        $parReference = (clone $base)->where('reference_facture', $reference)->get();
        if ($parReference->count() === 1) {
            return $parReference->first();
        }
        if ($parReference->count() > 1) {
            return null;
        }

        return ctype_digit($reference) ? $base->find((int) $reference) : null;
    }

    private function resoudreFactureReference(int $entrepriseId, string $reference): ?Facture
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $base = Facture::where('entreprise_id', $entrepriseId)->with('paiements');
        $facture = (clone $base)->where('numero', $reference)->first();
        if ($facture) {
            return $facture;
        }

        return ctype_digit($reference) ? $base->find((int) $reference) : null;
    }

    private function resoudreDeclarationTvaReference(int $entrepriseId, string $reference): ?DeclarationTva
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $declaration = DeclarationTva::where('entreprise_id', $entrepriseId)->where('numero', $reference)->first();
        if ($declaration) {
            return $declaration;
        }

        return ctype_digit($reference)
            ? DeclarationTva::where('entreprise_id', $entrepriseId)->find((int) $reference)
            : null;
    }

    private function resoudreImmobilisationReference(int $entrepriseId, string $reference): ?Immobilisation
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $bien = Immobilisation::where('entreprise_id', $entrepriseId)->where('numero', $reference)->first();
        if ($bien) {
            return $bien;
        }
        if (ctype_digit($reference)) {
            $bien = Immobilisation::where('entreprise_id', $entrepriseId)->find((int) $reference);
            if ($bien) {
                return $bien;
            }
        }

        $biens = Immobilisation::where('entreprise_id', $entrepriseId)->get(['id', 'numero', 'libelle']);
        $normalise = $this->normaliserNomComparaison($reference);
        $exacts = $biens->filter(fn (Immobilisation $candidate) => $this->normaliserNomComparaison($candidate->libelle) === $normalise);
        if ($exacts->count() === 1) {
            return $exacts->first();
        }
        if ($exacts->count() > 1) {
            return null;
        }

        return $this->choisirMeilleurNom($biens, $reference);
    }

    private function resoudreExerciceReference(int $entrepriseId, string $reference): ?ExerciceComptable
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        if (ctype_digit($reference)) {
            $parId = ExerciceComptable::where('entreprise_id', $entrepriseId)->find((int) $reference);
            if ($parId && strlen($reference) <= 6) {
                return $parId;
            }
        }

        if (preg_match('/^(?<annee>[0-9]{4})$/', $reference, $matches)) {
            $exercices = ExerciceComptable::where('entreprise_id', $entrepriseId)
                ->whereDate('date_debut', '>=', $matches['annee'] . '-01-01')
                ->whereDate('date_fin', '<=', $matches['annee'] . '-12-31')
                ->get();
            return $exercices->count() === 1 ? $exercices->first() : null;
        }

        if (preg_match('/(?<debut>[0-9]{4}-[0-9]{2}-[0-9]{2}).*(?<fin>[0-9]{4}-[0-9]{2}-[0-9]{2})/', $reference, $matches)) {
            $debut = $this->normaliserDateAssistant($matches['debut']);
            $fin = $this->normaliserDateAssistant($matches['fin']);
            if ($debut !== null && $fin !== null) {
                return ExerciceComptable::where('entreprise_id', $entrepriseId)
                    ->whereDate('date_debut', $debut)
                    ->whereDate('date_fin', $fin)
                    ->first();
            }
        }

        $date = $this->normaliserDateAssistant($reference);
        if ($date !== null) {
            return ExerciceComptable::where('entreprise_id', $entrepriseId)
                ->whereDate('date_debut', '<=', $date)
                ->whereDate('date_fin', '>=', $date)
                ->first();
        }

        return null;
    }

    private function resoudreInventaireReference(int $entrepriseId, array $args): ?Inventaire
    {
        $reference = trim((string) ($args['inventaire_reference'] ?? ''));
        if ($reference !== '') {
            $reference = ltrim($reference, '#');
            if (ctype_digit($reference)) {
                return Inventaire::where('entreprise_id', $entrepriseId)
                    ->with(['entrepot:id,nom'])
                    ->find((int) $reference);
            }
            return null;
        }

        $query = Inventaire::where('entreprise_id', $entrepriseId)
            ->whereIn('statut', ['brouillon', 'en_cours', 'termine'])
            ->with(['entrepot:id,nom']);
        $entrepotNom = trim((string) ($args['entrepot_nom'] ?? ''));
        if ($entrepotNom !== '') {
            $entrepot = $this->resoudreEntrepotMouvement($entrepriseId, $entrepotNom);
            if (! $entrepot) {
                return null;
            }
            $query->where('entrepot_id', $entrepot->id);
        }

        $inventaires = $query->orderByDesc('id')->get();
        return $inventaires->count() === 1 ? $inventaires->first() : null;
    }

    private function normaliserDateAssistant(mixed $valeur): ?string
    {
        $texte = trim((string) $valeur);
        if ($texte === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($texte);
            return $date->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function resoudreProduitVente(int $entrepriseId, string $recherche): ?Produit
    {
        $normalise = $this->normaliserNomComparaison($recherche);
        if ($normalise === '') {
            return null;
        }

        $produits = Produit::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get(['id', 'nom', 'a_variantes', 'prix_vente']);

        $exact = $produits->first(fn (Produit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
        if ($exact) {
            return $exact;
        }

        $partiels = $produits->filter(
            fn (Produit $candidate) => str_contains($this->normaliserNomComparaison($candidate->nom), $normalise),
        );

        return $partiels->count() === 1 ? $partiels->first() : null;
    }

    private function resoudreClientVente(int $entrepriseId, string $recherche): ?Client
    {
        $normalise = $this->normaliserNomComparaison($recherche);
        if ($normalise === '') {
            return null;
        }

        $clients = Client::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get(['id', 'nom']);

        $exact = $clients->first(fn (Client $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
        if ($exact) {
            return $exact;
        }

        $partiels = $clients->filter(
            fn (Client $candidate) => str_contains($this->normaliserNomComparaison($candidate->nom), $normalise),
        );

        return $partiels->count() === 1 ? $partiels->first() : null;
    }

    private function resoudreVarianteVente(Produit $produit, string $nom): ?VarianteProduit
    {
        $normalise = $this->normaliserNomComparaison($nom);
        if ($normalise === '') {
            return null;
        }

        return $produit->variantes()
            ->where('actif', true)
            ->get(['id', 'nom'])
            ->first(fn (VarianteProduit $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);
    }

    private function normaliserRemiseVente(mixed $valeur): array
    {
        if ($valeur === null || $valeur === '') {
            return [null, null];
        }

        $remise = (float) $valeur;
        if ($remise < 0 || $remise > 100) {
            return ['invalide', null];
        }

        return $remise > 0 ? ['pourcentage', $remise] : [null, null];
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

    private function toolAfficherDepenses(array $args): array
    {
        $statut = trim((string) ($args['statut'] ?? ''));
        if (! in_array($statut, ['brouillon', 'validee', 'payee', 'annulee'], true)) {
            $statut = null;
        }

        $dateDebut = trim((string) ($args['date_debut'] ?? ''));
        if ($dateDebut !== '') {
            $dateDebut = $this->normaliserDateDepense($dateDebut) ?? '';
            if ($dateDebut === '') {
                return ['succes' => false, 'erreur' => 'La date de début est invalide.'];
            }
        }

        $dateFin = trim((string) ($args['date_fin'] ?? ''));
        if ($dateFin !== '') {
            $dateFin = $this->normaliserDateDepense($dateFin, true) ?? '';
            if ($dateFin === '') {
                return ['succes' => false, 'erreur' => 'La date de fin est invalide.'];
            }
        }

        return $this->ajouterActionUi(
            'ouverture_depenses',
            '/finance/depenses',
            [
                'recherche' => trim((string) ($args['recherche'] ?? '')) ?: null,
                'statut' => $statut,
                'date_debut' => $dateDebut ?: null,
                'date_fin' => $dateFin ?: null,
            ],
            'Action prête : ouverture de la page des dépenses.',
        );
    }

    private function toolCreerDepense(int $entrepriseId, array $args): array
    {
        $libelle = trim((string) ($args['libelle'] ?? ''));
        $montantHt = (float) ($args['montant_ht'] ?? $args['montant'] ?? 0);
        $tvaMontant = max(0, (float) ($args['tva_montant'] ?? 0));

        if ($libelle === '' || $montantHt <= 0) {
            return ['succes' => false, 'erreur' => 'Le libellé et un montant hors taxe positif sont obligatoires.'];
        }

        $modePaiement = strtolower(trim((string) ($args['mode_paiement'] ?? 'especes'))) ?: 'especes';
        if (! in_array($modePaiement, ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'], true)) {
            return ['succes' => false, 'erreur' => 'Mode de paiement invalide.'];
        }

        $statut = strtolower(trim((string) ($args['statut'] ?? '')));
        if ($statut === '') {
            $statut = $modePaiement === 'credit' ? 'validee' : 'payee';
        }
        if (! in_array($statut, ['brouillon', 'validee', 'payee'], true)) {
            return ['succes' => false, 'erreur' => 'Statut de dépense invalide.'];
        }

        $dateDepense = $this->normaliserDateDepense($args['date_depense'] ?? null);
        if ($dateDepense === null) {
            return ['succes' => false, 'erreur' => 'La date de la dépense est invalide.'];
        }

        $resolutionCategorie = $this->resoudreCategorieDepense(
            $entrepriseId,
            (string) ($args['categorie'] ?? ''),
        );
        if (isset($resolutionCategorie['erreur'])) {
            return ['succes' => false, 'erreur' => $resolutionCategorie['erreur']];
        }

        $resolutionFournisseur = $this->resoudreFournisseurDepense(
            $entrepriseId,
            $args['fournisseur_nom'] ?? null,
        );
        if (isset($resolutionFournisseur['erreur'])) {
            return ['succes' => false, 'erreur' => $resolutionFournisseur['erreur']];
        }

        $categorie = $resolutionCategorie['categorie'];
        $fournisseur = $resolutionFournisseur['fournisseur'];

        return $this->ajouterActionUi(
            'creation_depense',
            '/finance/depenses',
            [
                'date_depense' => $dateDepense,
                'categorie_depense_id' => $categorie->id,
                'categorie_nom' => $categorie->nom,
                'fournisseur_id' => $fournisseur?->id,
                'fournisseur_nom' => $fournisseur?->nom,
                'libelle' => $libelle,
                'montant_ht' => $montantHt,
                'tva_montant' => $tvaMontant,
                'mode_paiement' => $modePaiement,
                'statut' => $statut,
                'notes' => trim((string) ($args['notes'] ?? '')) ?: null,
            ],
            "Action prête : création de la dépense {$libelle}.",
        );
    }

    private function toolModifierDepense(int $entrepriseId, array $args): array
    {
        $valeurs = [];
        $modifications = 0;

        $depenseId = (int) ($args['depense_id'] ?? 0);
        if ($depenseId > 0) {
            $valeurs['depense_id'] = $depenseId;
        }
        if (($numero = trim((string) ($args['numero_actuel'] ?? ''))) !== '') {
            $valeurs['numero_actuel'] = $numero;
        }
        if (($libelleActuel = trim((string) ($args['libelle_actuel'] ?? ''))) !== '') {
            $valeurs['libelle_actuel'] = $libelleActuel;
        }

        if (! isset($valeurs['depense_id']) && ! isset($valeurs['numero_actuel']) && ! isset($valeurs['libelle_actuel'])) {
            return ['succes' => false, 'erreur' => 'Le numéro, le libellé actuel ou l\'identifiant de la dépense est obligatoire.'];
        }

        if (array_key_exists('libelle', $args)) {
            $libelle = trim((string) $args['libelle']);
            if ($libelle === '') {
                return ['succes' => false, 'erreur' => 'Le nouveau libellé ne peut pas être vide.'];
            }
            $valeurs['libelle'] = $libelle;
            $modifications++;
        }

        if (array_key_exists('montant_ht', $args) || array_key_exists('montant', $args)) {
            $montantHt = (float) ($args['montant_ht'] ?? $args['montant'] ?? 0);
            if ($montantHt <= 0) {
                return ['succes' => false, 'erreur' => 'Le montant hors taxe doit être positif.'];
            }
            $valeurs['montant_ht'] = $montantHt;
            $modifications++;
        }

        if (array_key_exists('tva_montant', $args)) {
            $valeurs['tva_montant'] = max(0, (float) $args['tva_montant']);
            $modifications++;
        }

        if (array_key_exists('categorie', $args)) {
            $resolutionCategorie = $this->resoudreCategorieDepense(
                $entrepriseId,
                (string) $args['categorie'],
            );
            if (isset($resolutionCategorie['erreur'])) {
                return ['succes' => false, 'erreur' => $resolutionCategorie['erreur']];
            }
            $categorie = $resolutionCategorie['categorie'];
            $valeurs['categorie_depense_id'] = $categorie->id;
            $valeurs['categorie_nom'] = $categorie->nom;
            $modifications++;
        }

        if (array_key_exists('fournisseur_nom', $args)) {
            $resolutionFournisseur = $this->resoudreFournisseurDepense(
                $entrepriseId,
                $args['fournisseur_nom'],
            );
            if (isset($resolutionFournisseur['erreur'])) {
                return ['succes' => false, 'erreur' => $resolutionFournisseur['erreur']];
            }
            $fournisseur = $resolutionFournisseur['fournisseur'];
            $valeurs['fournisseur_id'] = $fournisseur?->id;
            $valeurs['fournisseur_nom'] = $fournisseur?->nom;
            $modifications++;
        }

        if (array_key_exists('date_depense', $args)) {
            $dateDepense = $this->normaliserDateDepense($args['date_depense']);
            if ($dateDepense === null) {
                return ['succes' => false, 'erreur' => 'La date de la dépense est invalide.'];
            }
            $valeurs['date_depense'] = $dateDepense;
            $modifications++;
        }

        if (array_key_exists('mode_paiement', $args)) {
            $modePaiement = strtolower(trim((string) $args['mode_paiement']));
            if (! in_array($modePaiement, ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'], true)) {
                return ['succes' => false, 'erreur' => 'Mode de paiement invalide.'];
            }
            $valeurs['mode_paiement'] = $modePaiement;
            $modifications++;
        }

        if (array_key_exists('statut', $args)) {
            $statut = strtolower(trim((string) $args['statut']));
            if (! in_array($statut, ['brouillon', 'validee', 'payee'], true)) {
                return ['succes' => false, 'erreur' => 'Statut de dépense invalide.'];
            }
            $valeurs['statut'] = $statut;
            $modifications++;
        }

        if (array_key_exists('notes', $args)) {
            $valeurs['notes'] = trim((string) $args['notes']) ?: null;
            $modifications++;
        }

        if ($modifications === 0) {
            return ['succes' => false, 'erreur' => 'Aucune modification de dépense fournie.'];
        }

        return $this->ajouterActionUi(
            'modification_depense',
            '/finance/depenses',
            $valeurs,
            'Action prête : modification de la dépense ciblée.',
        );
    }

    private function toolSupprimerDepense(array $args): array
    {
        $valeurs = [];
        $depenseId = (int) ($args['depense_id'] ?? 0);
        if ($depenseId > 0) {
            $valeurs['depense_id'] = $depenseId;
        }
        if (($numero = trim((string) ($args['numero_actuel'] ?? ''))) !== '') {
            $valeurs['numero_actuel'] = $numero;
        }
        if (($libelle = trim((string) ($args['libelle_actuel'] ?? ''))) !== '') {
            $valeurs['libelle_actuel'] = $libelle;
        }

        if ($valeurs === []) {
            return ['succes' => false, 'erreur' => 'Le numéro, le libellé actuel ou l\'identifiant de la dépense est obligatoire.'];
        }

        return $this->ajouterActionUi(
            'suppression_depense',
            '/finance/depenses',
            $valeurs,
            'Action prête : annulation de la dépense ciblée.',
        );
    }

    private function resoudreCategorieDepense(int $entrepriseId, string $recherche): array
    {
        if (! CategorieDepense::where('entreprise_id', $entrepriseId)->exists()) {
            CategorieDepense::creerCategoriesParDefaut($entrepriseId);
        }

        $categories = CategorieDepense::where('entreprise_id', $entrepriseId)
            ->where('actif', true)
            ->get();

        if ($categories->isEmpty()) {
            return ['erreur' => 'Aucune catégorie de dépense active n\'est disponible.'];
        }

        $terme = $this->normaliserNomComparaison($recherche);
        if ($terme === '') {
            $categorie = $categories->firstWhere('code_syscohada', '658') ?? $categories->first();

            return ['categorie' => $categorie];
        }

        $categorie = $categories->first(
            fn (CategorieDepense $candidate) => $this->normaliserNomComparaison($candidate->nom) === $terme
                || $this->normaliserNomComparaison($candidate->code_syscohada) === $terme,
        );

        $categorie ??= $categories->first(
            fn (CategorieDepense $candidate) => str_contains($this->normaliserNomComparaison($candidate->nom), $terme)
                || str_contains($this->normaliserNomComparaison($candidate->code_syscohada), $terme),
        );

        if (! $categorie) {
            return ['erreur' => "Catégorie de dépense introuvable : « {$recherche} »."];
        }

        return ['categorie' => $categorie];
    }

    private function resoudreFournisseurDepense(int $entrepriseId, mixed $valeur): array
    {
        $nom = trim((string) $valeur);
        if ($nom === '') {
            return ['fournisseur' => null];
        }

        $normalise = $this->normaliserNomComparaison($nom);
        $fournisseur = Fournisseur::where('entreprise_id', $entrepriseId)
            ->get(['id', 'nom'])
            ->first(fn (Fournisseur $candidate) => $this->normaliserNomComparaison($candidate->nom) === $normalise);

        if (! $fournisseur) {
            return ['erreur' => "Fournisseur introuvable : « {$nom} »."];
        }

        return ['fournisseur' => $fournisseur];
    }

    private function normaliserDateDepense(mixed $valeur, bool $finDePeriode = false): ?string
    {
        $brut = trim((string) $valeur);
        if ($brut === '') {
            return now()->toDateString();
        }

        $texte = mb_strtolower($brut);
        $texte = str_replace(
            ['à', 'â', 'ä', 'á', 'ã', 'å', 'ç', 'é', 'è', 'ê', 'ë', 'í', 'ì', 'î', 'ï', 'ñ', 'ó', 'ò', 'ô', 'ö', 'õ', 'ú', 'ù', 'û', 'ü', 'ý', 'ÿ', 'œ'],
            ['a', 'a', 'a', 'a', 'a', 'a', 'c', 'e', 'e', 'e', 'e', 'i', 'i', 'i', 'i', 'n', 'o', 'o', 'o', 'o', 'o', 'u', 'u', 'u', 'u', 'y', 'y', 'oe'],
            $texte,
        );
        $texte = preg_replace('/\s+/u', ' ', trim($texte)) ?? '';
        $texte = preg_replace('/([a-z])\.$/u', '$1', $texte) ?? $texte;

        $texteSansApostrophe = str_replace(["'", '’'], '', $texte);
        if (in_array($texteSansApostrophe, ['aujourdhui', 'aujourd hui'], true)) {
            return now()->toDateString();
        }
        if ($texte === 'hier') {
            return now()->subDay()->toDateString();
        }
        if (in_array($texte, ['avant-hier', 'avant hier'], true)) {
            return now()->subDays(2)->toDateString();
        }

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $texte, $m)) {
            return $this->construireDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (preg_match('/^(\d{4})[\/.](\d{1,2})[\/.](\d{1,2})$/', $texte, $m)) {
            return $this->construireDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/', $texte, $m)) {
            $annee = (int) $m[3];
            if ($annee < 100) {
                $annee += 2000;
            }

            return $this->construireDate($annee, (int) $m[2], (int) $m[1]);
        }

        if (preg_match('/^(\d{4})[\/\-.](\d{1,2})$/', $texte, $m)) {
            return $this->dateDepuisMois((int) $m[1], (int) $m[2], $finDePeriode);
        }

        if (preg_match('/^(\d{1,2})[\/\-.](\d{4})$/', $texte, $m)) {
            return $this->dateDepuisMois((int) $m[2], (int) $m[1], $finDePeriode);
        }

        $mois = $this->moisFrancais();
        $motifMois = implode('|', array_keys($mois));

        if (preg_match('/^(?:le )?(\d{1,2})(?:er|e)? (' . $motifMois . ')(?: (\d{4}))?$/u', $texte, $m)) {
            $annee = isset($m[3]) && $m[3] !== ''
                ? (int) $m[3]
                : $this->anneePourMois((int) $mois[$m[2]]);

            return $this->construireDate($annee, (int) $mois[$m[2]], (int) $m[1]);
        }

        if (preg_match('/^(?:le |en |au mois de |au |de |du |mois de )?(' . $motifMois . ')(?: (\d{4}))?$/u', $texte, $m)) {
            $annee = isset($m[2]) && $m[2] !== ''
                ? (int) $m[2]
                : $this->anneePourMois((int) $mois[$m[1]]);

            return $this->dateDepuisMois($annee, (int) $mois[$m[1]], $finDePeriode);
        }

        return null;
    }

    /**
     * @return array<string, int>
     */
    private function moisFrancais(): array
    {
        return [
            'janvier' => 1, 'janv' => 1,
            'fevrier' => 2, 'fevr' => 2, 'fev' => 2,
            'mars' => 3,
            'avril' => 4, 'avr' => 4,
            'mai' => 5,
            'juin' => 6,
            'juillet' => 7, 'juil' => 7,
            'aout' => 8,
            'septembre' => 9, 'sept' => 9,
            'octobre' => 10, 'oct' => 10,
            'novembre' => 11, 'nov' => 11,
            'decembre' => 12, 'dec' => 12,
        ];
    }

    private function construireDate(int $annee, int $mois, int $jour): ?string
    {
        if ($annee < 1900 || $annee > 2999 || ! checkdate($mois, $jour, $annee)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $annee, $mois, $jour);
    }

    private function dateDepuisMois(int $annee, int $mois, bool $finDePeriode = false): ?string
    {
        if ($annee < 1900 || $annee > 2999 || $mois < 1 || $mois > 12) {
            return null;
        }

        $jour = $finDePeriode
            ? (int) \Carbon\Carbon::create($annee, $mois, 1)->daysInMonth
            : 1;

        return $this->construireDate($annee, $mois, $jour);
    }

    private function anneePourMois(int $mois): int
    {
        $maintenant = now();
        $annee = (int) $maintenant->year;

        return $mois > (int) $maintenant->month ? $annee - 1 : $annee;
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
     * Construit le prompt système avec la date réelle de l'application.
     */
    private function systemPrompt(): string
    {
        $dateCourante = now()->toDateString();

        return self::SYSTEM_PROMPT
            . "\nDate du jour : {$dateCourante}."
            . "\nUtilise cette date pour convertir les expressions relatives et pour déterminer l'année d'un mois cité sans année.";
    }

    /**
     * Transforme un tableau brut de messages en objets MessageData,
     * en ajoutant d'abord le system prompt.
     */
    private function buildHistory(array $messages): array
    {
        $history = [
            new MessageData(
                content: $this->systemPrompt(),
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
