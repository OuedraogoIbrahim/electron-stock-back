<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Ticket {{ $vente->numero }}</title>
<style>
  * { box-sizing: border-box; }
  
  body {
    margin: 0;
    padding: 10px;
    font-family: 'Courier New', monospace;
    font-size: 12px;
    color: #000;
    background: #fff;
  }
  
  .ticket {
    width: 180px;
    margin: 0 auto;
    padding: 10px;
    text-align: center;
  }
  
  .header {
    text-align: center;
    margin-bottom: 15px;
    border-bottom: 1px dashed #000;
    padding-bottom: 15px;
  }
  
  .logo-container {
    width: 50px;
    height: 50px;
    margin: 0 auto 10px;
    border-radius: 50%;
    overflow: hidden;
    border: 1px solid #000;
  }
  
  .logo-container img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
  
  .logo-fallback {
    width: 50px;
    height: 50px;
    margin: 0 auto 10px;
    border-radius: 50%;
    border: 1px solid #000;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    font-weight: bold;
  }
  
  .header h1 {
    font-size: 14px;
    margin: 0 0 5px;
    font-weight: bold;
  }
  
  .header p {
    margin: 2px 0;
    font-size: 10px;
  }
  
  .legal-info {
    margin-top: 8px;
    font-size: 9px;
  }
  
  .legal-info p {
    margin: 1px 0;
  }
  
  .meta {
    margin-bottom: 15px;
    font-size: 10px;
    text-align: left;
  }
  
  .meta-row {
    display: flex;
    justify-content: space-between;
    margin: 3px 0;
  }
  
  .items {
    margin-bottom: 15px;
    border-bottom: 1px dashed #000;
    padding-bottom: 15px;
    text-align: left;
  }
  
  .item {
    margin: 5px 0;
  }
  
  .item-name {
    font-weight: bold;
    margin-bottom: 2px;
  }
  
  .item-details {
    display: flex;
    justify-content: space-between;
    font-size: 10px;
  }
  
  .totals {
    margin-bottom: 15px;
    text-align: left;
  }
  
  .total-row {
    display: flex;
    justify-content: space-between;
    margin: 3px 0;
  }
  
  .total-row.grand-total {
    font-weight: bold;
    font-size: 13px;
    border-top: 1px solid #000;
    padding-top: 8px;
    margin-top: 8px;
  }
  
  .payments {
    margin-bottom: 15px;
    border-bottom: 1px dashed #000;
    padding-bottom: 15px;
    text-align: left;
  }
  
  .payments-header {
    font-weight: bold;
    margin-bottom: 8px;
    text-align: center;
  }
  
  .payment {
    display: flex;
    justify-content: space-between;
    margin: 3px 0;
    font-size: 10px;
  }
  
  .footer {
    text-align: center;
    font-size: 10px;
    margin-top: 15px;
  }
  
  .payment-info {
    margin-top: 10px;
    font-size: 9px;
  }
  
  .payment-info p {
    margin: 1px 0;
  }
  
  .cut-line {
    border-top: 1px dashed #000;
    margin: 15px 0;
  }
</style>
</head>
<body>

  <div class="ticket">
    <div class="header">
      @if($entreprise && $entreprise->logo)
        <div class="logo-container">
          <img src="{{ public_path('storage/' . $entreprise->logo) }}" alt="Logo">
        </div>
      @else
        <div class="logo-fallback">
          {{ substr($entreprise->nom ?? 'E', 0, 2) }}
        </div>
      @endif
      
      <h1>{{ $entreprise->nom ?? 'Entreprise' }}</h1>
      @if($entreprise->telephone)
      <p>{{ $entreprise->telephone }}</p>
      @endif
      @if($entreprise->adresse)
      <p>{{ $entreprise->adresse }}</p>
      @endif
      
      <!-- @if($entreprise->ifu || $entreprise->rccm)
      <div class="legal-info">
        @if($entreprise->ifu)
        <p>IFU: {{ $entreprise->ifu }}</p>
        @endif
        @if($entreprise->rccm)
        <p>RCCM: {{ $entreprise->rccm }}</p>
        @endif
      </div>
      @endif -->
    </div>
    
    <div class="meta">
      <div class="meta-row">
        <span>Ticket N°:</span>
        <span>{{ $vente->numero }}</span>
      </div>
      <div class="meta-row">
        <span>Date:</span>
        <span>{{ $formatDate($vente->created_at) }}</span>
      </div>
      @if($vente->client)
      <div class="meta-row">
        <span>Client:</span>
        <span>{{ $vente->client->nom }}</span>
      </div>
      @endif
      <!-- @if($vente->entrepot)
      <div class="meta-row">
        <span>Entrepôt:</span>
        <span>{{ $vente->entrepot->nom }}</span>
      </div>
      @endif -->
    </div>
    
    <div class="items">
      @foreach($vente->lignes as $ligne)
      <div class="item">
        <div class="item-name">{{ $ligne->produit->nom }}</div>
        @if($ligne->variante)
        <div class="item-name" style="font-weight: normal; font-size: 10px;">{{ $ligne->variante->nom }}</div>
        @endif
        <div class="item-details">
          <span>{{ $ligne->quantite }} x {{ $formatMontant($ligne->prix_unitaire) }}</span>
          <span>{{ $formatMontant($ligne->total_ligne) }}</span>
        </div>
      </div>
      @endforeach
    </div>
    
    <div class="totals">
      <div class="total-row">
        <span>Sous-total:</span>
        <span>{{ $formatMontant($vente->total) }}</span>
      </div>
      @if($vente->remise_globale_valeur)
      <div class="total-row">
        <span>Remise:</span>
        <span>-{{ $formatMontant($vente->remise_globale_valeur) }}</span>
      </div>
      @endif
      <div class="total-row grand-total">
        <span>Total TTC:</span>
        <span>{{ $formatMontant($vente->total) }}</span>
      </div>
      <div class="total-row">
        <span>Payé:</span>
        <span>{{ $formatMontant($vente->montant_paye) }}</span>
      </div>
      <div class="total-row">
        <span>Reste:</span>
        <span>{{ $formatMontant(max(0, $vente->total - $vente->montant_paye)) }}</span>
      </div>
    </div>
    
    <!-- @if($vente->paiements && count($vente->paiements) > 0)
    <div class="payments">
      <div class="payments-header">Paiements:</div>
      @foreach($vente->paiements as $paiement)
      <div class="payment">
        <span>{{ ucfirst($paiement->mode_paiement) }}</span>
        <span>{{ $formatMontant($paiement->montant) }}</span>
      </div>
      @endforeach
    </div>
    @endif -->
    
    <div class="footer">
      <p>Merci de votre visite!</p>
      <p>{{ $formatDate(now()) }}</p>
      
      <!-- @if($entreprise->mobile_money || $entreprise->nom_banque || $entreprise->iban)
      <div class="payment-info">
        @if($entreprise->mobile_money)
        <p>Mobile Money: {{ $entreprise->mobile_money }}</p>
        @endif
        @if($entreprise->nom_banque)
        <p>Banque: {{ $entreprise->nom_banque }}</p>
        @endif
        @if($entreprise->iban)
        <p>IBAN: {{ $entreprise->iban }}</p>
        @endif
        @if($entreprise->rib)
        <p>RIB: {{ $entreprise->rib }}</p>
        @endif
      </div>
      @endif -->
    </div>
    
    <div class="cut-line"></div>
  </div>

</body>
</html>