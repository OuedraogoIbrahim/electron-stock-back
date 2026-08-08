<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Facture — Atelier Lumen</title>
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
    padding:48px 20px 80px;
  }

  .sheet{
    width:100%;
    max-width:840px;
    background:var(--paper);
    position:relative;
    box-shadow:0 30px 60px -20px rgba(30,42,50,0.35), 0 2px 8px rgba(30,42,50,0.08);
    padding:56px 56px 0;
  }

  /* registration marks — subtle nod to print/document stationery */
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
  header{
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    padding-bottom:36px;
    border-bottom:1px solid var(--rule);
  }

  .brand-mark{
    width:44px;
    height:44px;
    border:1.5px solid var(--ink);
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    font-family:'Fraunces', serif;
    font-size:18px;
    font-weight:600;
    margin-bottom:18px;
  }

  .brand h1{
    font-family:'Fraunces', serif;
    font-weight:500;
    font-size:28px;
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

  .meta dl{
    margin:0;
    font-size:12px;
    color:var(--ink-soft);
    display:grid;
    grid-template-columns:auto auto;
    gap:4px 12px;
    justify-content:end;
  }
  .meta dt{ text-align:left; }
  .meta dd{ margin:0; text-align:right; color:var(--ink); }

  /* ---------- parties ---------- */
  .parties{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:32px;
    padding:32px 0 36px;
  }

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

  /* ---------- table ---------- */
  table{
    width:100%;
    border-collapse:collapse;
    font-size:14px;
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
  .totals-row{
    display:flex;
    justify-content:flex-end;
    padding:28px 0 8px;
  }

  .totals{
    width:280px;
    font-family:'IBM Plex Mono', monospace;
    font-size:13.5px;
  }

  .totals .line{
    display:flex;
    justify-content:space-between;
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

  .totals .line.due span:last-child{ color:var(--petrol); }

  /* ---------- signature: stamp ---------- */
  .stamp-zone{
    display:flex;
    justify-content:space-between;
    align-items:flex-end;
    padding:40px 0 44px;
  }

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

  .stamp{
    width:126px;
    height:126px;
    border-radius:50%;
    border:2px dashed var(--brass);
    display:flex;
    align-items:center;
    justify-content:center;
    transform:rotate(-9deg);
    flex-shrink:0;
    position:relative;
  }
  .stamp::before{
    content:"";
    position:absolute;
    inset:10px;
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
    font-size:19px;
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

  /* ---------- footer / payment ---------- */
  .pay-strip{
    margin:0 -56px;
    background:var(--ink);
    color:var(--paper);
    padding:26px 56px;
    display:flex;
    justify-content:space-between;
    gap:24px;
    flex-wrap:wrap;
  }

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

  /* perforated tear line */
  .perf{
    position:relative;
    height:0;
    margin:0 -56px;
    border-top:1.5px dashed #B8BBAE;
  }
  .perf::before, .perf::after{
    content:"";
    position:absolute;
    top:-9px;
    width:18px;
    height:18px;
    border-radius:50%;
    background:#DEE1D8;
  }
  .perf::before{ left:-9px; }
  .perf::after{ right:-9px; }

  .stub{
    padding:20px 56px 40px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    font-family:'IBM Plex Mono', monospace;
    font-size:11.5px;
    color:var(--ink-soft);
  }
  .stub b{ color:var(--ink); font-weight:500; }

  .print-btn{
    display:block;
    margin:28px auto 0;
    padding:12px 26px;
    background:var(--petrol);
    color:var(--paper);
    border:none;
    border-radius:2px;
    font-family:'IBM Plex Mono', monospace;
    font-size:12px;
    letter-spacing:.06em;
    text-transform:uppercase;
    cursor:pointer;
    transition:background .15s ease;
  }
  .print-btn:hover{ background:#1c4653; }
  .print-btn:focus-visible{ outline:2px solid var(--brass); outline-offset:3px; }

  @media (max-width:640px){
    .sheet{ padding:36px 22px 0; }
    header{ flex-direction:column; gap:20px; }
    .meta{ text-align:left; }
    .meta dl{ justify-content:start; }
    .parties{ grid-template-columns:1fr; gap:22px; }
    .pay-strip{ margin:0 -22px; padding:22px; flex-direction:column; gap:16px; }
    .perf, .stub{ margin:0 -22px; }
    .stub{ padding:18px 22px 32px; flex-direction:column; align-items:flex-start; gap:6px; }
    .stamp-zone{ flex-direction:column; align-items:flex-start; gap:24px; }
    thead th:nth-child(2), tbody td:nth-child(2){ display:none; }
  }

  @media print{
    body{ background:var(--paper); padding:0; }
    .sheet{ box-shadow:none; max-width:100%; }
    .print-btn{ display:none; }
  }

  @media (prefers-reduced-motion: reduce){
    *{ transition:none !important; }
  }
</style>
</head>
<body>

  <div class="sheet">
    <span class="reg tl"></span><span class="reg tr"></span><span class="reg bl"></span><span class="reg br"></span>

    <header>
      <div class="brand">
        <div class="brand-mark">AL</div>
        <h1>Atelier Lumen</h1>
        <p>Studio de design graphique &amp; identité<br>
        12 rue des Tanneurs, 75011 Paris<br>
        contact@atelier-lumen.fr — SIRET 892 441 307 00021</p>
      </div>
      <div class="meta">
        <div class="eyebrow">Facture</div>
        <div class="num">N° 2026-0143</div>
        <dl>
          <dt>Date d'émission</dt><dd>04 août 2026</dd>
          <dt>Échéance</dt><dd>03 septembre 2026</dd>
          <dt>Conditions</dt><dd>30 jours net</dd>
        </dl>
      </div>
    </header>

    <section class="parties">
      <div>
        <div class="label">Émise par</div>
        <strong>Atelier Lumen SASU</strong>
        <span>12 rue des Tanneurs<br>75011 Paris, France<br>TVA FR40 892441307</span>
      </div>
      <div>
        <div class="label">Facturée à</div>
        <strong>Maison Verdier</strong>
        <span>Aïcha Verdier — Direction artistique<br>48 avenue Foch, 33000 Bordeaux<br>a.verdier@maisonverdier.com</span>
      </div>
    </section>

    <table>
      <thead>
        <tr>
          <th style="width:52%">Prestation</th>
          <th>Quantité</th>
          <th class="num">Prix unitaire</th>
          <th class="num">Montant</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td class="desc"><strong>Identité visuelle</strong><span>Logotype, palette, typographie, déclinaisons</span></td>
          <td>1</td>
          <td class="num">2 400,00 €</td>
          <td class="num">2 400,00 €</td>
        </tr>
        <tr>
          <td class="desc"><strong>Charte graphique</strong><span>Document de 24 pages, formats print &amp; web</span></td>
          <td>1</td>
          <td class="num">980,00 €</td>
          <td class="num">980,00 €</td>
        </tr>
        <tr>
          <td class="desc"><strong>Direction artistique — site web</strong><span>Maquettes desktop et mobile, 6 gabarits</span></td>
          <td>6</td>
          <td class="num">310,00 €</td>
          <td class="num">1 860,00 €</td>
        </tr>
        <tr>
          <td class="desc"><strong>Révisions</strong><span>Deux allers-retours inclus, au-delà du forfait</span></td>
          <td>3</td>
          <td class="num">90,00 €</td>
          <td class="num">270,00 €</td>
        </tr>
      </tbody>
    </table>

    <div class="totals-row">
      <div class="totals">
        <div class="line"><span>Sous-total</span><span>5 510,00 €</span></div>
        <div class="line"><span>TVA (20 %)</span><span>1 102,00 €</span></div>
        <div class="line"><span>Remise fidélité</span><span>−150,00 €</span></div>
        <div class="line due"><span>Total dû</span><span>6 462,00 €</span></div>
      </div>
    </div>

    <div class="stamp-zone">
      <div class="note">
        <span class="label">Note</span>
        Merci pour votre confiance renouvelée sur ce projet. Le règlement peut être effectué par virement à l'IBAN ci-dessous, en mentionnant le numéro de facture.
      </div>
      <div class="stamp">
        <div class="inner">
          <div class="amt">6 462 €</div>
          <div class="lbl">À régler</div>
        </div>
      </div>
    </div>

    <div class="pay-strip">
      <div class="col">
        <div class="label">IBAN</div>
        <div class="value">FR76 3000 4028 3700 0123 4567 890</div>
      </div>
      <div class="col">
        <div class="label">BIC</div>
        <div class="value">BNPAFRPPXXX</div>
      </div>
      <div class="col">
        <div class="label">Référence</div>
        <div class="value">FACT-2026-0143</div>
      </div>
    </div>

    <div class="perf"></div>
    <div class="stub">
      <span>Souche à conserver — <b>Atelier Lumen</b></span>
      <span>Facture N° 2026-0143 · 6 462,00 € · Échéance 03/09/2026</span>
    </div>
  </div>

  <button class="print-btn" onclick="window.print()">Imprimer / Exporter en PDF</button>

</body>
</html>
