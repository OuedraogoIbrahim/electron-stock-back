<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Devis {{ $devis->numero }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,400;9..144,500;9..144,600&family=IBM+Plex+Mono:wght@400;500&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<style>
  :root{
    --paper:#F5F6F1;
    --paper-alt:#EEEFE8;
    --ink:#1E2A32;
    --ink-soft:#5A6672;
    --rule:#D9DBD1;
    --petrol:#25596B;
    --petrol-dim:#e4edef;
    --brass:#B4903F;
    --brass-soft:#EFE3C6;
  }

  *{ box-sizing:border-box; }

  html,body{
    margin:0;
    padding:0;
    background:#DEE1D8;
    color:var(--ink);
    font-family:'Inter', sans-serif;
    -webkit-font-smoothing:antialiased;
  }

  body{
    min-height:100vh;
    display:flex;
    align-items:flex-start;
    justify-content:center;
    padding:40px 16px 64px;
  }

  .sheet{
    width:720px;
    margin:0 auto;
    background:var(--paper);
    position:relative;
    padding:48px 40px 0;
  }

  /* registration marks — clin d'oeil papeterie/impression */
  .reg{
    position:absolute;
    width:14px;
    height:14px;
    pointer-events:none;
  }
  .reg::before, .reg::after{
    content:"";
    position:absolute;
    background:var(--ink-soft);
    opacity:.35;
  }
  .reg::before{ width:14px; height:1px; top:6px; left:0; }
  .reg::after{ width:1px; height:14px; left:6px; top:0; }
  .reg.tl{ top:16px; left:16px; }
  .reg.tr{ top:16px; right:16px; }
  .reg.bl{ bottom:16px; left:16px; }
  .reg.br{ bottom:16px; right:16px; }

  /* ---------- header ---------- */
  /* dompdf ne supporte pas flex de façon fiable : mise en page en table */
  .header-table{
    width:100%;
    border-collapse:collapse;
    padding-bottom:32px;
    border-bottom:1px solid var(--rule);
  }
  .header-table td{ vertical-align:top; padding:0; }
  .header-table td.meta-cell{ text-align:right; vertical-align:top; }

  .brand-mark{
    width:44px;
    height:44px;
    line-height:41px;
    text-align:center;
    border:1.5px solid var(--ink);
    border-radius:50%;
    font-family:'Fraunces', serif;
    font-size:18px;
    font-weight:600;
    margin-bottom:18px;
    text-transform:uppercase;
  }

  .brand h1{
    font-family:'Fraunces', serif;
    font-weight:500;
    font-size:26px;
    letter-spacing:-0.01em;
    margin:0 0 6px;
  }

  .brand p{
    margin:0;
    font-size:13px;
    line-height:1.6;
    color:var(--ink-soft);
  }

  .meta{
    text-align:right;
    font-family:'IBM Plex Mono', monospace;
  }

  .meta .eyebrow{
    font-size:11px;
    letter-spacing:.14em;
    text-transform:uppercase;
    color:var(--petrol);
    margin-bottom:10px;
  }

  .meta .num{
    font-size:22px;
    font-weight:500;
    margin-bottom:14px;
  }

  .meta-list{
    margin:0 0 0 auto;
    font-size:12px;
    color:var(--ink-soft);
    border-collapse:collapse;
  }
  .meta-list td{ padding:2px 0 2px 12px; }
  .meta-list td.k{ text-align:left; }
  .meta-list td.v{ text-align:right; color:var(--ink); }

  /* ---------- parties ---------- */
  /* dompdf ne supporte pas grid : mise en page en table */
  .parties{
    width:100%;
    border-collapse:collapse;
    padding:28px 0 32px;
  }
  .parties td{ width:50%; vertical-align:top; padding:0 14px 0 0; }
  .parties td:last-child{ padding:0 0 0 14px; }

  .parties .label{
    font-size:11px;
    letter-spacing:.12em;
    text-transform:uppercase;
    color:var(--ink-soft);
    margin-bottom:10px;
  }

  .parties strong{
    display:block;
    font-family:'Fraunces', serif;
    font-size:16px;
    font-weight:500;
    margin-bottom:4px;
  }

  .parties span{
    display:block;
    font-size:13px;
    color:var(--ink-soft);
    line-height:1.6;
  }

  /* ---------- validity banner ---------- */
  .validity-banner{
    background:var(--petrol-dim);
    border-left:4px solid var(--petrol);
    padding:16px 20px;
    margin:0 0 28px 0;
  }
  .validity-banner .label{
    font-size:11px;
    letter-spacing:.12em;
    text-transform:uppercase;
    color:var(--petrol);
    margin-bottom:6px;
    font-weight:600;
  }
  .validity-banner .value{
    font-size:14px;
    color:var(--ink);
  }

  /* ---------- table ---------- */
  table{
    width:100%;
    border-collapse:collapse;
    font-size:13.5px;
  }

  thead th{
    text-align:left;
    font-size:11px;
    letter-spacing:.1em;
    text-transform:uppercase;
    color:var(--ink-soft);
    font-weight:500;
    padding:0 0 12px;
    border-bottom:1px solid var(--ink);
  }

  thead th.num, tbody td.num{ text-align:right; font-family:'IBM Plex Mono', monospace; }

  tbody td{
    padding:16px 0;
    border-bottom:1px solid var(--rule);
    vertical-align:top;
  }

  tbody td.desc strong{
    display:block;
    font-weight:500;
    margin-bottom:3px;
  }
  tbody td.desc span{
    font-size:12.5px;
    color:var(--ink-soft);
  }

  tbody td.num{ white-space:nowrap; }

  /* ---------- totals ---------- */
  /* dompdf ne supporte pas flex : table pleine largeur avec la
     colonne des totaux poussée à droite via une cellule vide */
  .totals-row{
    width:100%;
    border-collapse:collapse;
    padding:28px 0 8px;
  }
  .totals-row td.spacer{ width:auto; }
  .totals-row td.totals-cell{ width:280px; vertical-align:top; }

  .totals{
    width:100%;
    border-collapse:collapse;
    font-family:'IBM Plex Mono', monospace;
    font-size:13.5px;
  }

  .totals td{
    padding:7px 0;
    color:var(--ink-soft);
  }

  .totals .line.due{
    margin-top:8px;
    padding-top:16px;
    border-top:1.5px solid var(--ink);
    color:var(--ink);
    font-size:16px;
    font-weight:500;
  }

  .totals .line.due td:last-child{ color:var(--petrol); }

  /* ---------- signature : tampon ---------- */
  /* dompdf ne supporte pas flex : table à deux cellules */
  .stamp-zone{
    width:100%;
    border-collapse:collapse;
    padding:36px 0 40px;
  }
  .stamp-zone td{ vertical-align:bottom; }
  .stamp-zone td.stamp-cell{ width:140px; text-align:right; }

  .note{
    max-width:340px;
    font-size:12.5px;
    line-height:1.7;
    color:var(--ink-soft);
  }
  .note .label{
    font-size:11px;
    letter-spacing:.12em;
    text-transform:uppercase;
    color:var(--ink-soft);
    margin-bottom:8px;
    display:block;
  }

  /* Centrage vertical via padding fixe plutôt que flex/table-cell :
     plus prévisible sous dompdf. Le rotate() reste un risque, si le
     PDF ne le rend pas correctement, il suffit de retirer transform. */
  .stamp{
    width:120px;
    height:120px;
    padding-top:38px;
    border-radius:50%;
    border:2px dashed var(--brass);
    text-align:center;
    transform:rotate(-9deg);
    position:relative;
  }
  .stamp::before{
    content:"";
    position:absolute;
    top:10px; right:10px; bottom:10px; left:10px;
    border:1px solid var(--brass);
    border-radius:50%;
    opacity:.5;
  }
  .stamp .inner{
    text-align:center;
    font-family:'Fraunces', serif;
    color:var(--brass);
  }
  .stamp .inner .amt{
    font-size:18px;
    font-weight:600;
    line-height:1.1;
  }
  .stamp .inner .lbl{
    font-family:'IBM Plex Mono', monospace;
    font-size:9px;
    letter-spacing:.14em;
    text-transform:uppercase;
    margin-top:4px;
    opacity:.85;
  }

  /* ---------- bandeau paiement ---------- */
  /* IMPORTANT : ce margin négatif doit toujours être égal au padding
     horizontal de .sheet, sinon le bandeau se désaligne du bord. */
  /* dompdf ne supporte pas flex : table à 3 colonnes égales.
     Pas de calc() ici : les marges négatives suffisent à faire
     déborder l'élément jusqu'aux bords, le modèle de boîte standard
     calcule la largeur automatiquement (contrairement à flex/grid,
     ça, dompdf le gère très bien). */
  .pay-strip{
    margin:0 -40px;
    background:var(--ink);
    color:var(--paper);
    padding:26px 40px;
    border-collapse:collapse;
  }
  .pay-strip td{ width:33.33%; vertical-align:top; padding:0 12px 0 0; }
  .pay-strip td:last-child{ padding-right:0; }

  .pay-strip .col .label{
    font-size:10.5px;
    letter-spacing:.12em;
    text-transform:uppercase;
    color:#9FB0B8;
    margin-bottom:6px;
  }
  .pay-strip .col .value{
    font-family:'IBM Plex Mono', monospace;
    font-size:13px;
    letter-spacing:.02em;
  }

  @media print{
    body{ background:var(--paper); padding:0; }
    .sheet{ box-shadow:none; max-width:100%; }
  }
</style>
</head>
<body>

  <div class="sheet">
    <span class="reg tl"></span><span class="reg tr"></span><span class="reg bl"></span><span class="reg br"></span>

    <table class="header-table">
      <tr>
        <td class="brand">
          <div class="brand-mark">
            @if($entreprise && $entreprise->logo)
              <img src="{{ public_path('storage/' . $entreprise->logo) }}" alt="Logo" style="width:100%; height:100%; border-radius:50%; object-fit:cover;">
            @else
              {{ substr($entreprise->nom ?? 'E', 0, 2) }}
            @endif
          </div>
          <h1>{{ $entreprise->nom ?? 'Entreprise' }}</h1>
          <p>{{ $entreprise->adresse ?? '' }}<br>
          {{ $entreprise->telephone ?? '' }} </p>
          <p>{{ $entreprise->email ?? '' }}</p>
          @if($entreprise->ifu || $entreprise->rccm)
          <p style="font-size: 11px; margin-top: 8px;">
            @if($entreprise->ifu)IFU: {{ $entreprise->ifu }}@endif
            @if($entreprise->ifu && $entreprise->rccm) — @endif
            @if($entreprise->rccm)RCCM: {{ $entreprise->rccm }}@endif
          </p>
          @endif
        </td>
        <td class="meta meta-cell">
          <div class="eyebrow">Devis</div>
          <div class="num">N° {{ $devis->numero }}</div>
          <table class="meta-list">
            <tr>
              <td class="k">Date d'émission</td><td class="v">{{ $formatDate($devis->date_emission) }}</td>
            </tr>
            <tr>
              <td class="k">Validité</td><td class="v">{{ $formatDate($devis->date_validite) }}</td>
            </tr>
          </table>
        </td>
      </tr>
    </table>

    <table class="parties">
      <tr>
        <td>
          <div class="label">Émis par</div>
          <strong>{{ $entreprise->nom ?? 'Entreprise' }}</strong>
          <span>{{ $entreprise->adresse ?? '' }}<br>
          {{ $entreprise->telephone ?? '' }}<br>
          {{ $entreprise->email ?? '' }}</span>
        </td>
        <td>
          <div class="label">Destiné à</div>
          @if($devis->client)
          <strong>{{ $devis->client->nom }}</strong>
          <span>{{ $devis->client->telephone ?? '' }}<br>
          {{ $devis->client->email ?? '' }}<br>
          {{ $devis->client->adresse ?? '' }}</span>
          @else
          <strong>Client comptant</strong>
          <span>Paiement sur place</span>
          @endif
        </td>
      </tr>
    </table>

    <!-- <div class="validity-banner">
      <div class="label">Ce devis est valable jusqu'au {{ $formatDate($devis->date_validite) }}</div>
      <div class="value">Après cette date, les prix et conditions pourront être révisés.</div>
    </div> -->

    <table>
      <thead>
        <tr>
          <th style="width:50%">Désignation</th>
          <th style="width:12%">Quantité</th>
          <th class="num" style="width:19%">Prix unitaire</th>
          <th class="num" style="width:19%">Montant</th>
        </tr>
      </thead>
      <tbody>
        @foreach($devis->lignes as $ligne)
        <tr>
          <td class="desc"><strong>{{ $ligne->designation }}</strong></td>
          <td>{{ $ligne->quantite }}</td>
          <td class="num">{{ $formatMontant($ligne->prix_unitaire) }}</td>
          <td class="num">{{ $formatMontant($ligne->total_ligne) }}</td>
        </tr>
        @endforeach
      </tbody>
    </table>

    <table class="totals-row">
      <tr>
        <td class="spacer">&nbsp;</td>
        <td class="totals-cell">
          <table class="totals">
            <tr><td class="k">Sous-total</td><td class="v">{{ $formatMontant($devis->sous_total) }}</td></tr>
            @if($devis->remise_globale_valeur)
            <tr><td class="k">Remise</td><td class="v">-{{ $formatMontant($devis->remise_globale_valeur) }}</td></tr>
            @endif
            <tr><td class="k">TVA</td><td class="v">{{ $formatMontant($devis->tva) }}</td></tr>
            <tr class="due"><td class="k">Total TTC</td><td class="v">{{ $formatMontant($devis->total_ttc) }}</td></tr>
          </table>
        </td>
      </tr>
    </table>

    <table class="stamp-zone">
      <tr>
        <td class="note-cell">
          <div class="note">
            <span class="label">Modalités de paiement</span>
            {{ $devis->conditions_paiement ?? 'Paiement à réception de facture' }}
            @if($entreprise && ($entreprise->iban || $entreprise->mobile_money || $entreprise->nom_banque))
            <br><br>
            @if($entreprise->mobile_money)
            <strong>Mobile Money :</strong> {{ $entreprise->mobile_money }}<br>
            @endif
            @if($entreprise->nom_banque)
            <strong>Banque :</strong> {{ $entreprise->nom_banque }}<br>
            @endif
            @if($entreprise->iban)
            <strong>IBAN :</strong> {{ $entreprise->iban }}<br>
            @endif
            @if($entreprise->rib)
            <strong>RIB :</strong> {{ $entreprise->rib }}
            @endif
            @endif
          </div>
        </td>
        <td class="stamp-cell">
          <div class="stamp">
            <div class="inner">
              <div class="amt">{{ $formatMontant($devis->total_ttc) }}</div>
              <div class="lbl">Estimé</div>
            </div>
          </div>
        </td>
      </tr>
    </table>

  </div>

</body>
</html>
