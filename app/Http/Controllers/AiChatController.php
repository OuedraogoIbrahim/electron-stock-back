<?php

namespace App\Http\Controllers;

use App\Services\AiChatService;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AiChatController extends Controller
{
    public function __construct(
        protected AiChatService $aiChatService,
        protected PlanService $plans,
    ) {}

    /**
     * Traite une requête de chat IA avec gestion intelligente de la longueur et budget de tokens.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'messages'           => 'required|array|min:1',
            'messages.*.role'    => 'required|string|in:user,assistant',
            'messages.*.content' => 'required|string',
        ], [
            'messages.required' => 'Aucun message fourni.',
            'messages.min'      => 'Veuillez saisir au moins un message.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Format de message invalide. Vous pouvez cliquer sur « Repartir à zéro » pour réinitialiser la conversation.',
                'details' => $validator->errors()->first(),
            ], 422);
        }

        /** @var \App\Models\User $user */
        $user         = $request->user();
        $entrepriseId = $user?->entreprise_id;

        if (! $entrepriseId) {
            return response()->json(['error' => 'Entreprise non identifiée. Veuillez vous reconnecter.'], 403);
        }

        $quotaAtteint = $this->plans->consommerMessageIa((int) $entrepriseId);
        if ($quotaAtteint) {
            return response()->json($quotaAtteint, 403);
        }

        try {
            // Système intelligent de compression de l'historique :
            // 1. On ne conserve que les 12 messages les plus récents (environ 6 allers-retours)
            $messages = array_slice($request->input('messages'), -12);

            // 2. Budget de caractères : si les messages intermédiaires sont trop volumineux, on les compresse
            $total = count($messages);
            foreach ($messages as $idx => &$msg) {
                // Ne jamais tronquer la toute dernière question posée par l'utilisateur
                if ($idx < $total - 1 && mb_strlen($msg['content']) > 1200) {
                    $msg['content'] = mb_substr($msg['content'], 0, 1200) . '... [synthétisé pour la mémoire]';
                }
            }
            unset($msg);

            $result = $this->aiChatService->chat($messages, $entrepriseId, $user);

            return response()->json([
                'reply' => $result['reply'],
                'actions' => $result['actions'],
            ]);
        } catch (\Throwable $e) {
            Log::error('[AiChatController] ' . $e->getMessage(), [
                'entreprise_id' => $entrepriseId,
                'user_id'       => $user->id,
            ]);

            return response()->json([
                'error' => "Le service d'intelligence artificielle est temporairement indisponible ou surchargé. Veuillez réessayer dans quelques instants ou cliquer sur « Repartir à zéro ».",
            ], 500);
        }
    }
}
