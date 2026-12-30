<?php

namespace Tests\Feature;

use App\Models\Caisse;
use App\Models\Entreprise;
use App\Models\Poste;
use App\Models\User;
use Database\Seeders\PosteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ParcoursDemandeTest extends TestCase
{
    use RefreshDatabase;

    private Caisse $caisse;
    private User $secretaire;
    private User $employe;
    private User $collegue;
    private User $directeur;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(PosteSeeder::class);

        $entreprise = Entreprise::create(['nom' => 'GreenPay', 'slug' => 'green-pay']);
        $this->caisse = Caisse::create(['nom' => 'Caisse GreenPay', 'entreprise_id' => $entreprise->id, 'solde' => 100000]);

        $creer = fn(string $nom, string $poste) => User::factory()->create([
            'name' => $nom,
            'email' => strtolower($nom) . '@exemple.test',
            'poste_id' => Poste::where('slug', $poste)->value('id'),
            'entreprise_id' => $entreprise->id,
        ]);

        $this->secretaire = $creer('Secretaire', 'assistante-direction');
        $this->employe = $creer('Employe', 'commercial');
        $this->collegue = $creer('Collegue', 'technicien');
        $this->directeur = $creer('Directeur', 'directeur-général');
    }

    private function en(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    private function demandeAcceptee(User $auteur, int $montant = 5000): int
    {
        $id = $this->en($auteur)->postJson('/api/demandes', ['motif' => 'Achat', 'montant_estime' => $montant])
            ->assertCreated()->json('id');
        $this->en($this->secretaire)->postJson("/api/demandes/{$id}/accepter", ['caisse_id' => $this->caisse->id])->assertOk();

        return $id;
    }

    private function envoyer(User $auteur, int $demandeId, int $montant)
    {
        return $this->en($auteur)->post("/api/demandes/{$demandeId}/preuve", [
            'montant_reel' => $montant,
            'preuve' => UploadedFile::fake()->create('recu.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json']);
    }

    private function preuveEnAttente(): int
    {
        return $this->en($this->secretaire)->getJson('/api/preuves/en-attente')->json('0.id');
    }

    private function solde(): float
    {
        return (float) $this->caisse->fresh()->solde;
    }

    public function test_un_justificatif_refuse_peut_etre_renvoye_et_les_deux_restent_dans_l_historique(): void
    {
        $id = $this->demandeAcceptee($this->employe);
        $this->envoyer($this->employe, $id, 5000)->assertOk();
        $this->envoyer($this->employe, $id, 5000)->assertStatus(422); // déjà envoyé

        $premier = $this->preuveEnAttente();
        $this->en($this->secretaire)->postJson("/api/preuves/{$premier}/rejeter", ['commentaire' => 'Photo floue'])->assertOk();

        $this->en($this->employe)->getJson('/api/demandes/mes-demandes')
            ->assertJsonPath('data.0.statut', 'preuve_rejetee')
            ->assertJsonPath('data.0.preuve.commentaire', 'Photo floue');

        // Visible par le gestionnaire tant que le nouvel envoi n'est pas arrivé
        $this->en($this->secretaire)->getJson('/api/demandes/en-attente')->assertJsonPath('data.0.statut', 'preuve_rejetee');

        $this->envoyer($this->employe, $id, 4500)->assertOk();
        $second = $this->preuveEnAttente();
        $this->assertNotSame($premier, $second);
        $this->en($this->secretaire)->postJson("/api/preuves/{$second}/valider")->assertOk();

        $this->en($this->directeur)->getJson('/api/demandes/historique')
            ->assertJsonPath('data.0.statut', 'terminee')
            ->assertJsonCount(2, 'data.0.preuves')
            ->assertJsonPath('data.0.preuves.0.statut', 'rejete')
            ->assertJsonPath('data.0.preuves.0.commentaire', 'Photo floue')
            ->assertJsonPath('data.0.preuves.0.verifie_par.name', 'Secretaire')
            ->assertJsonPath('data.0.preuves.1.statut', 'valide')
            ->assertJsonPath('data.0.preuve.id', $second)
            ->assertJsonPath('data.0.depense.enregistre_par.name', 'Secretaire')
            ->assertJsonMissingPath('data.0.user.password');

        $this->assertSame(95500.0, $this->solde());

        foreach ([$premier, $second] as $preuve) {
            $this->en($this->employe)->getJson("/api/preuves/{$preuve}/fichier")->assertOk();
        }
    }

    public function test_les_fichiers_ne_sont_visibles_que_par_les_personnes_concernees(): void
    {
        $id = $this->demandeAcceptee($this->employe);
        $this->envoyer($this->employe, $id, 5000)->assertOk();
        $preuve = $this->preuveEnAttente();

        $this->en($this->employe)->getJson("/api/preuves/{$preuve}/fichier")->assertOk();
        $this->en($this->secretaire)->getJson("/api/preuves/{$preuve}/fichier")->assertOk();
        $this->en($this->directeur)->getJson("/api/preuves/{$preuve}/fichier")->assertOk();
        $this->en($this->collegue)->getJson("/api/preuves/{$preuve}/fichier")->assertForbidden();
    }

    public function test_la_secretaire_peut_faire_et_traiter_sa_propre_demande(): void
    {
        $id = $this->demandeAcceptee($this->secretaire, 3000);
        $this->envoyer($this->secretaire, $id, 3000)->assertOk();
        $preuve = $this->preuveEnAttente();
        $this->en($this->secretaire)->postJson("/api/preuves/{$preuve}/valider")->assertOk();

        $this->en($this->secretaire)->getJson('/api/demandes/mes-demandes')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.statut', 'terminee');
        $this->assertSame(97000.0, $this->solde());
    }

    public function test_la_secretaire_choisit_l_entreprise_et_sa_caisse_est_utilisee(): void
    {
        $da = Entreprise::create(['nom' => 'DA Digit All', 'slug' => 'da-digit-all']);
        $caisseDa = Caisse::create(['nom' => 'Caisse DA', 'entreprise_id' => $da->id, 'solde' => 50000]);
        $this->secretaire->update(['entreprise_id' => $da->id]);

        $id = $this->en($this->secretaire)->postJson('/api/demandes', [
            'motif' => 'Achat', 'montant_estime' => 4000, 'entreprise_id' => $this->caisse->entreprise_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/demandes/{$id}/accepter", ['caisse_id' => $caisseDa->id])->assertStatus(422);
        $this->postJson("/api/demandes/{$id}/accepter", ['caisse_id' => $this->caisse->id])->assertOk();

        $this->assertEquals(96000, $this->caisse->fresh()->solde);
        $this->assertEquals(50000, $caisseDa->fresh()->solde);
    }

    public function test_un_employe_reste_sur_sa_propre_entreprise(): void
    {
        $da = Entreprise::create(['nom' => 'DA Digit All', 'slug' => 'da-digit-all']);

        $this->en($this->employe)->postJson('/api/demandes', [
            'motif' => 'Achat', 'montant_estime' => 4000, 'entreprise_id' => $da->id,
        ])->assertCreated()->assertJsonPath('entreprise_id', $this->caisse->entreprise_id);
    }

    public function test_la_secretaire_a_une_demande_en_cours_par_entreprise(): void
    {
        $da = Entreprise::create(['nom' => 'DA Digit All', 'slug' => 'da-digit-all']);
        $demander = fn(int $entreprise) => $this->en($this->secretaire)->postJson('/api/demandes', [
            'motif' => 'Achat', 'montant_estime' => 1000, 'entreprise_id' => $entreprise,
        ]);

        $demander($this->caisse->entreprise_id)->assertCreated();
        $this->getJson('/api/demandes/mes-demandes')->assertJsonPath('peut_creer', true);
        $demander($this->caisse->entreprise_id)->assertStatus(422);

        $demander($da->id)->assertCreated();
        $demander($da->id)->assertStatus(422);
        $this->getJson('/api/demandes/mes-demandes')
            ->assertJsonPath('peut_creer', false)
            ->assertJsonPath('en_cours', 2);
    }

    public function test_un_employe_ne_peut_pas_ouvrir_une_seconde_demande_tant_que_la_premiere_n_est_pas_justifiee(): void
    {
        $id = $this->demandeAcceptee($this->employe);
        $this->envoyer($this->employe, $id, 5000)->assertOk();
        $this->en($this->secretaire)->postJson('/api/preuves/' . $this->preuveEnAttente() . '/rejeter')->assertOk();

        $this->en($this->employe)->postJson('/api/demandes', ['motif' => 'Autre', 'montant_estime' => 100])->assertStatus(422);
    }

    public function test_apres_un_refus_le_gestionnaire_peut_cloturer_sans_justificatif(): void
    {
        $id = $this->demandeAcceptee($this->employe);
        $this->envoyer($this->employe, $id, 5000)->assertOk();
        $this->en($this->secretaire)->postJson('/api/preuves/' . $this->preuveEnAttente() . '/rejeter')->assertOk();

        $this->en($this->secretaire)->postJson("/api/demandes/{$id}/valider-sans-preuve", ['commentaire_validation' => 'Reçu perdu'])->assertOk();

        $this->en($this->directeur)->getJson('/api/demandes/historique')
            ->assertJsonPath('data.0.statut', 'terminee')
            ->assertJsonPath('data.0.decide_par.name', 'Secretaire')
            ->assertJsonPath('data.0.commentaire_validation', 'Reçu perdu');
    }

    public function test_l_historique_se_filtre_et_le_journal_raconte_tout(): void
    {
        $refusee = $this->en($this->collegue)->postJson('/api/demandes', ['motif' => 'Perceuse', 'montant_estime' => 900])->json('id');
        $this->en($this->secretaire)->postJson("/api/demandes/{$refusee}/rejeter", ['commentaire_validation' => 'Hors budget'])->assertOk();
        $id = $this->demandeAcceptee($this->employe);
        $this->envoyer($this->employe, $id, 5000)->assertOk();
        $this->en($this->secretaire)->postJson("/api/caisses/{$this->caisse->id}/approvisionner", [
            'montant' => 1000, 'motif' => 'Appoint', 'source_type' => 'indirecte', 'mode_reglement' => 'espece', 'depose_par' => 'Comptable',
        ])->assertSuccessful();
        $this->en($this->directeur)->deleteJson("/api/users/{$this->collegue->id}")->assertOk();

        $this->en($this->directeur)->getJson('/api/demandes/historique?statut=rejetee')->assertJsonPath('total', 1);
        $this->en($this->directeur)->getJson('/api/demandes/historique?recherche=Coll')->assertJsonPath('total', 1);
        $this->en($this->directeur)->getJson('/api/demandes/historique?recherche=Achat')->assertJsonPath('total', 1);

        $types = collect($this->en($this->secretaire)->getJson('/api/journal')->assertOk()->json('data'))->pluck('type');
        foreach (['demande_creee', 'demande_refusee', 'demande_acceptee', 'justificatif_envoye', 'approvisionnement', 'caisse_creee', 'compte_cree', 'compte_retire'] as $type) {
            $this->assertContains($type, $types, "Événement absent du journal : {$type}");
        }

        $this->en($this->directeur)->getJson('/api/journal?categorie=comptes')->assertJsonPath('total', 5);
        $this->en($this->directeur)->getJson('/api/journal?recherche=hors budget')->assertJsonPath('total', 1);
        $this->en($this->employe)->getJson('/api/journal')->assertForbidden();
    }
}
