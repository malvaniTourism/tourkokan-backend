<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Traits\Hashidable;

class AppVersion extends Model
{
    use HasFactory, Hashidable, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'platform',
        'version_number',
        'release_date',
        'release_notes',
        'update_url',
        'meta_data'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [];

    /**
     * The platform a request comes from: `android`, `ios`, or null.
     *
     * The app says so in `X-Platform` from 3.0.0. Builds before it say
     * nothing, but their HTTP clients do: React Native on Android sends its
     * requests through OkHttp ("okhttp/4.x"), on iOS through NSURLSession
     * ("… CFNetwork/… Darwin/…").
     */
    public static function platformOf(\Illuminate\Http\Request $request): ?string
    {
        $said = strtolower((string) $request->header('X-Platform'));
        if (in_array($said, ['android', 'ios'], true)) {
            return $said;
        }

        $agent = strtolower((string) $request->userAgent());

        return match (true) {
            str_contains($agent, 'okhttp')                                      => 'android',
            str_contains($agent, 'cfnetwork') || str_contains($agent, 'darwin') => 'ios',
            default                                                             => null,
        };
    }

    /**
     * The newest version for a platform, so one store's release can be made
     * required without locking out the other store's users before their
     * update is out. With no row for the platform (or none known), the
     * newest of any, as before.
     */
    public static function latestFor(?string $platform): ?self
    {
        return ($platform ? static::where('platform', $platform)->latest()->first() : null)
            ?? static::latest()->first();
    }
}
