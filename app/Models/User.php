<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable, HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'telephone_whatsapp',
        'poste_id',
        'poste_autre',
        'entreprise_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    // Ajoutés automatiquement dans le JSON renvoyé à React
    protected $appends = ['role', 'poste_libelle'];

    // Les gestionnaires de l'entreprise ; à défaut tous, car leur tableau de bord couvre les deux entreprises
    public static function gestionnairesAPrevenir(int $entrepriseId, int $sauf)
    {
        $tous = static::whereHas('poste', fn($q) => $q->where('role', 'gestionnaire'))
            ->where('id', '!=', $sauf)
            ->get();

        $deLEntreprise = $tous->where('entreprise_id', $entrepriseId);

        return $deLEntreprise->isNotEmpty() ? $deLEntreprise : $tous;
    }

    public function poste()
    {
        return $this->belongsTo(Poste::class);
    }

    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function demandes()
    {
        return $this->hasMany(Demande::class);
    }

    // Le rôle vient TOUJOURS du poste, jamais du texte saisi
    public function getRoleAttribute()
    {
        return $this->poste?->role;
    }

    // Libellé à afficher : la précision saisie si le poste est « Autre »
    public function getPosteLibelleAttribute(): ?string
    {
        if (! $this->poste) {
            return null;
        }

        return $this->poste->estAutre()
            ? ($this->poste_autre ?: 'Autre')
            : $this->poste->nom;
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\ReinitialisationMotDePasseNotification($token));
    }
}
