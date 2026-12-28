<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DemandeController;
use App\Http\Controllers\RapportController;
use App\Http\Controllers\EmpruntController;
use App\Http\Controllers\CaisseController;
use App\Http\Controllers\Preuve_depenseController;
use App\Http\Controllers\EntrepriseController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PosteController;
use App\Http\Controllers\JournalController;

// Routes publiques (pas besoin d'être connecté)

Route::post('/login', [AuthController::class, 'login']);
Route::get('/postes', [PosteController::class, 'index']);
Route::post('/mot-de-passe/oublie', [AuthController::class, 'motDePasseOublie']);
Route::post('/mot-de-passe/reinitialiser', [AuthController::class, 'reinitialiserMotDePasse']);

// Routes protégées (utilisateur connecté requis)
Route::middleware('auth:sanctum')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // La secrétaire (gestionnaire) peut aussi faire ses propres demandes
    Route::middleware('role:demandeur,gestionnaire')->group(function () {
        Route::post('/demandes', [DemandeController::class, 'store']);
        Route::get('/demandes/mes-demandes', [DemandeController::class, 'mesDemandes']);
        Route::post('/demandes/{demande}/preuve', [DemandeController::class, 'soumettrePreuve']);
    });

    Route::middleware('role:gestionnaire')->group(function () {
        Route::get('/demandes/en-attente', [DemandeController::class, 'enAttente']);
        Route::post('/demandes/{demande}/accepter', [DemandeController::class, 'accepter']);
        Route::post('/demandes/{demande}/valider-sans-preuve', [DemandeController::class, 'validerSansPreuve']);
        Route::post('/demandes/{demande}/rejeter', [DemandeController::class, 'rejeter']);

        Route::get('/preuves/en-attente', [Preuve_depenseController::class, 'enAttente']);
        Route::post('/preuves/{preuve}/valider', [Preuve_depenseController::class, 'valider']);
        Route::post('/preuves/{preuve}/rejeter', [Preuve_depenseController::class, 'rejeter']);
    });

    // Accès contrôlé dans le contrôleur : gestionnaire, superviseur ou auteur de la demande
    Route::get('/preuves/{preuve}/fichier', [Preuve_depenseController::class, 'fichier']);

    Route::middleware('role:superviseur,gestionnaire')->group(function () {
        Route::get('/demandes/historique', [DemandeController::class, 'historique']);
        Route::get('/journal', [JournalController::class, 'index']);

        Route::get('/emprunts', [EmpruntController::class, 'index']);
        Route::post('/emprunts', [EmpruntController::class, 'store']);
        Route::post('/emprunts/{emprunt}/rembourser', [EmpruntController::class, 'rembourser']);
        Route::post('/caisses/{caisse}/approvisionner', [CaisseController::class, 'approvisionner']);

        Route::get('/caisses', [CaisseController::class, 'index']);
        Route::get('/caisses/{caisse}', [CaisseController::class, 'show']);

        Route::get('/rapports', [RapportController::class, 'index']);
        Route::get('/rapports/tableau-de-bord', [RapportController::class, 'tableauDeBord']);
        Route::get('/rapports/export/pdf', [RapportController::class, 'exporterPdf']);
        Route::get('/rapports/export/excel', [RapportController::class, 'exporterExcel']);
        Route::get('/rapports/mouvements', [RapportController::class, 'mouvements']);

        Route::post('/entreprises', [EntrepriseController::class, 'store']);
        Route::post('/caisses', [CaisseController::class, 'store']);
        Route::get('/entreprises', [EntrepriseController::class, 'index']);
        Route::get('/entreprises/{entrepriseId}/caisses', [CaisseController::class, 'parEntreprise']);

        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users', [UserController::class, 'index']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
    });
});
