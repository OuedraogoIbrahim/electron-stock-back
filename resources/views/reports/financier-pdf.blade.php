<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Compte de Résultat — {{ $entreprise->nom }}</title>
<style>
  * { box-sizing: border-box; }
  body {
    font-family: DejaVu Sans, Arial, sans-serif;
    font-size: 11px;
    color: #1e293b;
    margin: 0;
    padding: 20px 28px;
  }
  .header {
    border-bottom: 2px solid #0f172a;
    padding-bottom: 12px;
    margin-bottom: 18px;
  }
  .header-title {
    font-size: 18px;
    font-weight: bold;
    color: #0f172a;
    margin: 0 0 4px 0;
  }
  .entreprise-meta {
    font-size: 10px;
    color: #475569;
  }
  .periode-box {
    background: #f1f5f9;
    border-left: 4px solid #2563eb;
    padding: 8px 12px;
    margin-bottom: 16px;
  }
  h2 {
    font-size: 13px;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: #0f172a;
    border-bottom: 1px solid #cbd5e1;
    padding-bottom: 4px;
    margin: 18px 0 8px 0;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 12px;
  }
  th, td {
    padding: 6px 8px;
    border-bottom: 1px solid #e2e8f0;
  }
  th {
    background: #0f172a;
    color: #ffffff;
    text-align: left;
    font-size: 10px;
  }
  .num { text-align: right; font-variant-numeric: tabular-nums; }
  .code { width: 95px; color: #64748b; font-size: 10px; }
  .subtotal td {
    background: #f8fafc;
    font-weight: bold;
    border-top: 1px solid #94a3b8;
  }
  .result-positive td {
    background: #ecfdf5;
    color: #065f46;
    font-weight: bold;
    font-size: 12px;
    border-top: 2px solid #059669;
    border-bottom: 2px solid #059669;
  }
  .result-negative td {
    background: #fef2f2;
    color: #991b1b;
    font-weight: bold;
    font-size: 12px;
    border-top: 2px solid #dc2626;
    border-bottom: 2px solid #dc2626;
  }
  .footer {
    margin-top: 26px;
    font-size: 9px;
    color: #64748b;
    text-align: center;
    border-top: 1px solid #e2e8f0;
    padding-top: 8px;
  }
</style>
</head>
<body>
  @php
    $fmt = fn($val) => number_format((float) $val, floor((float) $val) === (float) $val ? 0 : 2, ',', ' ') . ' ' . $devise;
    $chargesComptables = $resultat['tva_activee'] ? $resultat['charges_total_ht'] : $resultat['charges_total_ttc'];
  @endphp

  <div class="header">
    <p class="header-title">{{ $entreprise->nom }}</p>
    <div class="entreprise-meta">
      @if($entreprise->adresse) {{ $entreprise->adresse }} | @endif
      @if($entreprise->telephone) Tél : {{ $entreprise->telephone }} | @endif
      @if($entreprise->ifu) IFU : {{ $entreprise->ifu }} | @endif
      @if($entreprise->rccm) RCCM : {{ $entreprise->rccm }} | @endif
      @if($entreprise->regime_fiscal) Régime : {{ $entreprise->regime_fiscal }} @endif
    </div>
  </div>

  <div class="periode-box">
    <strong>État Financier Simplifié (Référentiel SYSCOHADA)</strong><br>
    Période : {{ $label }} ({{ $dateDebut }} au {{ $dateFin }}) — Généré le {{ $genereLe }}
  </div>

  <h2>1. Compte de Résultat d'Exploitation</h2>
  <table>
    <thead>
      <tr>
        <th class="code">Compte</th>
        <th>Rubrique</th>
        <th class="num">Montant</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td class="code">701</td>
        <td>Ventes de marchandises ({{ $resultat['nb_ventes'] }} ventes)</td>
        <td class="num">{{ $fmt($resultat['ca_brut']) }}</td>
      </tr>
      <tr>
        <td class="code">709</td>
        <td>Avoirs et retours clients (-)</td>
        <td class="num">- {{ $fmt($resultat['avoirs']) }}</td>
      </tr>
      <tr class="subtotal">
        <td class="code">70</td>
        <td>Chiffre d'affaires net</td>
        <td class="num">{{ $fmt($resultat['ca_net']) }}</td>
      </tr>
      <tr>
        <td class="code">601 / 603</td>
        <td>Coût d'achat des marchandises vendues (CMP) (-)</td>
        <td class="num">- {{ $fmt($resultat['cout_achats_marchandises_vendues']) }}</td>
      </tr>
      <tr class="subtotal">
        <td class="code">SIG</td>
        <td>Marge Commerciale Brute ({{ $resultat['taux_marge_pct'] }} %)</td>
        <td class="num">{{ $fmt($resultat['marge_brute']) }}</td>
      </tr>
      @forelse($resultat['charges_par_categorie'] as $cat)
      <tr>
        <td class="code">{{ $cat['code_syscohada'] }}</td>
        <td>Charge : {{ $cat['nom'] }} ({{ $cat['nombre'] }}) (-)</td>
        <td class="num">- {{ $fmt($resultat['tva_activee'] ? $cat['total_ht'] : $cat['total_ttc']) }}</td>
      </tr>
      @empty
      <tr>
        <td class="code">Classe 6</td>
        <td>Aucune charge d'exploitation enregistrée sur la période</td>
        <td class="num">0 {{ $devise }}</td>
      </tr>
      @endforelse
      <tr class="subtotal">
        <td class="code">60-66</td>
        <td>Total des charges d'exploitation (-)</td>
        <td class="num">- {{ $fmt($chargesComptables) }}</td>
      </tr>
      <tr>
        <td class="code">658 / 758</td>
        <td>Écarts de caisse constatés</td>
        <td class="num">{{ $fmt($resultat['ecarts_caisse']) }}</td>
      </tr>
      <tr>
        <td class="code"></td>
        <td>Pertes d’inventaire</td>
        <td class="num">{{ $fmt(-$resultat['pertes_inventaire']) }}</td>
      </tr>
      <tr>
        <td class="code"></td>
        <td>Excédents d’inventaire</td>
        <td class="num">{{ $fmt($resultat['excedents_inventaire']) }}</td>
      </tr>
      @if($resultat['nb_ecarts_inventaire_sans_cout'] > 0)
      <tr>
        <td colspan="3">Ajustements d’inventaire sans coût enregistré ({{ $resultat['nb_ecarts_inventaire_sans_cout'] }})</td>
      </tr>
      @endif
      <tr class="{{ $resultat['resultat_net_exploitation'] >= 0 ? 'result-positive' : 'result-negative' }}">
        <td class="code">131 / 139</td>
        <td>RÉSULTAT NET D'EXPLOITATION ({{ $resultat['taux_rentabilite_pct'] }} %)</td>
        <td class="num">{{ $fmt($resultat['resultat_net_exploitation']) }}</td>
      </tr>
    </tbody>
  </table>

  <h2>2. Trésorerie Constatée & Situation Patrimoniale</h2>
  <table>
    <thead>
      <tr>
        <th class="code">Poste</th>
        <th>Indicateur</th>
        <th class="num">Montant</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td class="code">Flux +</td>
        <td>Encaissements ventes sur la période (Recouvrement : {{ $resultat['taux_recouvrement'] }} %)</td>
        <td class="num">{{ $fmt($resultat['cash_flow']['entrees_constatees']) }}</td>
      </tr>
      <tr>
        <td class="code">Flux -</td>
        <td>Décaissements (achats fournisseurs + charges payées)</td>
        <td class="num">- {{ $fmt($resultat['cash_flow']['sorties_constatees']) }}</td>
      </tr>
      <tr class="subtotal">
        <td class="code">Solde flux</td>
        <td>Cash-flow net constaté sur la période</td>
        <td class="num">{{ $fmt($resultat['cash_flow']['net_constate']) }}</td>
      </tr>
      <tr>
        <td class="code">31</td>
        <td>Valeur actuelle du stock (Actif circulant au CMP)</td>
        <td class="num">{{ $fmt($situation['valeur_stock_cmp']) }}</td>
      </tr>
      <tr>
        <td class="code">411</td>
        <td>Créances clients totales restant dues (Actif)</td>
        <td class="num">{{ $fmt($situation['creances_clients_total']) }}</td>
      </tr>
      <tr>
        <td class="code">401 / 408</td>
        <td>Dettes fournisseurs + charges à crédit impayées (Passif)</td>
        <td class="num">{{ $fmt($situation['dettes_fournisseurs_total'] + $situation['dettes_charges_credit']) }}</td>
      </tr>
    </tbody>
  </table>

  <div class="footer">
    Document généré automatiquement par Odisha — États de gestion simplifiés (Lot A).
  </div>
</body>
</html>
