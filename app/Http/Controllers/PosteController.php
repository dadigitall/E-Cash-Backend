<?php

namespace App\Http\Controllers;

use App\Models\Poste;

class PosteController extends Controller
{
    public function index()
    {
        $postes = Poste::whereIn('role', ['demandeur', 'gestionnaire', 'superviseur'])
            ->orderByRaw("slug = ? asc", [Poste::SLUG_AUTRE]) // « Autre » toujours en dernier
            ->orderBy('nom')
            ->get(['id', 'nom', 'slug', 'role']);

        return response()->json($postes);
    }
}
