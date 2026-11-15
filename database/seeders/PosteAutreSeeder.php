<?php

namespace Database\Seeders;

use App\Models\Poste;
use Illuminate\Database\Seeder;

class PosteAutreSeeder extends Seeder
{
    public function run(): void
    {
        Poste::updateOrCreate(
            ['slug' => 'autre'],
            ['nom' => 'Autre', 'role' => 'demandeur']
        );
    }
}