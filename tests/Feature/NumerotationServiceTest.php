<?php

namespace Tests\Feature;

use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\User;
use App\Services\NumerotationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NumerotationServiceTest extends TestCase
{
    use RefreshDatabase;

    private NumerotationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(NumerotationService::class);
    }

    public function test_generates_sequential_numbers_for_ventes(): void
    {
        $entreprise = Entreprise::create([
            'nom' => 'Entreprise Test',
            'telephone' => '0102030405',
            'actif' => true,
        ]);

        $year = date('Y');

        $num1 = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'vente'));
        $num2 = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'vente'));
        $num3 = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'vente'));

        $this->assertEquals("VTE-{$year}-000001", $num1);
        $this->assertEquals("VTE-{$year}-000002", $num2);
        $this->assertEquals("VTE-{$year}-000003", $num3);
    }

    public function test_sequences_are_isolated_per_entreprise(): void
    {
        $ent1 = Entreprise::create(['nom' => 'Entreprise A', 'actif' => true]);
        $ent2 = Entreprise::create(['nom' => 'Entreprise B', 'actif' => true]);

        $year = date('Y');

        $numA1 = DB::transaction(fn () => $this->service->suivant($ent1->id, 'vente'));
        $numB1 = DB::transaction(fn () => $this->service->suivant($ent2->id, 'vente'));
        $numA2 = DB::transaction(fn () => $this->service->suivant($ent1->id, 'vente'));

        $this->assertEquals("VTE-{$year}-000001", $numA1);
        $this->assertEquals("VTE-{$year}-000001", $numB1);
        $this->assertEquals("VTE-{$year}-000002", $numA2);
    }

    public function test_generates_correct_formats_for_different_document_types(): void
    {
        $entreprise = Entreprise::create(['nom' => 'Entreprise Test', 'actif' => true]);

        $year = date('Y');
        $yearMonth = date('Ym');

        $numVente = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'vente'));
        $numFacture = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'facture'));
        $numDevis = DB::transaction(fn () => $this->service->suivant($entreprise->id, 'devis'));

        $this->assertStringStartsWith("VTE-{$year}-", $numVente);
        $this->assertStringStartsWith("FAC-{$yearMonth}-", $numFacture);
        $this->assertStringStartsWith("DEV-{$yearMonth}-", $numDevis);
    }
}
