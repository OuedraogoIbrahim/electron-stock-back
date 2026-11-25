{{-- resources/views/ai/chat.blade.php --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chat IA — OpenRouter</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: system-ui, -apple-system, sans-serif;
            background: #f4f5f7;
            margin: 0;
            padding: 2rem;
            display: flex;
            justify-content: center;
        }
        .container {
            width: 100%;
            max-width: 640px;
            background: #fff;
            border-radius: 12px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
        }
        h1 { font-size: 1.25rem; margin-top: 0; }
        textarea {
            width: 100%;
            min-height: 100px;
            padding: 0.75rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-family: inherit;
            font-size: 0.95rem;
            resize: vertical;
        }
        button {
            margin-top: 0.75rem;
            padding: 0.6rem 1.2rem;
            background: #4f46e5;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 0.95rem;
            cursor: pointer;
        }
        button:disabled { background: #a5b4fc; cursor: not-allowed; }
        .response {
            margin-top: 1.25rem;
            padding: 1rem;
            background: #f9fafb;
            border-left: 4px solid #4f46e5;
            border-radius: 6px;
            white-space: pre-wrap;
            line-height: 1.5;
        }
        .error { border-left-color: #dc2626; color: #b91c1c; }
    </style>
</head>
<body>
    <div class="container">
        <h1>Poser une question à l'IA</h1>

        <form method="POST" action="{{ route('ai.chat') }}">
            @csrf

            <textarea
                name="message"
                placeholder="Écrivez votre question ici..."
                required
                maxlength="2000"
            >{{ old('message') }}</textarea>

            @error('message')
                <p class="error">{{ $message }}</p>
            @enderror

            <button type="submit">Envoyer</button>
        </form>

        @if (isset($reply))
            <div class="response">{{ $reply }}</div>
        @endif
    </div>
</body>
</html>