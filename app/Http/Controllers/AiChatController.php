<?php

namespace App\Http\Controllers;

use App\Services\AiChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiChatController extends Controller
{

     public function __construct(
        protected AiChatService $aiChatService
    ) {}
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request)
    {
        //
         $validated = $request->validate([
            'message' => 'required|string|max:2000',
        ]);

        $reply = $this->aiChatService->getReply($validated['message']);
        return response()->json(['reply' => $reply]);
    }
}
