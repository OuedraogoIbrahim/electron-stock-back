<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $titreDocument }}</title>
    <style>
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; color: #1e293b; }
        h1 { margin: 0 0 4px; font-size: 20px; }
        h2 { margin: 16px 0 8px; font-size: 14px; page-break-after: avoid; }
        p { margin: 3px 0; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        th, td { padding: 4px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        th { background: #f1f5f9; }
        tr { page-break-inside: avoid; }
        .total { background: #f1f5f9; font-weight: bold; }
        .montant { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    <h1>{{ $entreprise->nom }} — {{ $titreDocument }}</h1>
    @if ($identifiants)
        <p>{{ $identifiants }}</p>
    @endif
    <p>{{ $periode }} · {{ $statut }} · Montants en {{ $devise }}</p>
    @if ($comparatif)
        <p>{{ $comparatif }}</p>
    @endif
    @foreach ($sections as [$titre, $colonnes, $lignes, $totaux])
        <h2>{{ $titre }}</h2>
        <table>
            <thead>
                <tr>
                    @foreach ($colonnes as $colonne)
                        <th>{{ $colonne }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($lignes as $index => $ligne)
                    <tr class="{{ ($totaux[$index] ?? false) ? 'total' : '' }}">
                        @foreach ($ligne as $valeur)
                            @if (is_int($valeur) || is_float($valeur))
                                <td class="montant">{{ number_format($valeur, 2, ',', ' ') }}</td>
                            @else
                                <td>{{ $valeur }}</td>
                            @endif
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($colonnes) }}">Aucun mouvement.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach
</body>
</html>
