<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * MustVerifyEmail : un lien de confirmation est envoyé à l'inscription (et après un changement d'adresse) ;
 * tant qu'il n'est pas ouvert, le middleware « verified » renvoie vers la page « Vérifiez votre adresse ».
 */
#[Fillable(['name', 'email', 'password', 'role', 'organisation', 'fonction', 'adresse', 'telephone', 'piece_identite'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $table = 't_users';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function sites()
    {
        return $this->belongsToMany(Site::class, 't_site_user');
    }

    public function demandes()
    {
        return $this->hasMany(Demande::class);
    }

    public function historiqueStatuts()
    {
        return $this->hasMany(HistoriqueStatut::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    // AJOUT RAPIDE : nouvelle colonne de t_users, à ajouter dans #[Fillable([...])] au-dessus de la classe.
    // Nouveau test de rôle, utilisable partout avec $user->estObservateur() :
    // public function estObservateur(): bool
    // {
    //     return $this->role === 'observateur';
    // }
}
