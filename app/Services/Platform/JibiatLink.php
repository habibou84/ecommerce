<?php

namespace App\Services\Platform;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Liaison avec Jibiat (livraison) : les deux secrets partagés (cartes Membre Premium, connexion directe) et les
 * adresses de Jibiat. Le super administrateur les règle dans la console ; sans valeur dans la console, celle du fichier
 * .env du serveur sert. Les secrets de la console sont gardés chiffrés avec la clé du serveur (APP_KEY) et ne sont
 * jamais renvoyés au navigateur : seulement leur empreinte, à comparer avec celle affichée par la console de Jibiat.
 */
class JibiatLink
{
    public const SECRETS = ['premium_secret', 'connect_secret'];

    public const ADDRESSES = ['domains', 'directory_url'];

    /** Longueur minimale d'un secret saisi dans la console */
    public const SECRET_MIN = 32;

    private const GROUP = 'jibiat_link';

    /** Valeur du serveur (.env) de chaque réglage */
    private const CONFIG = [
        'premium_secret' => 'services.jibiat.premium_secret',
        'connect_secret' => 'services.jibiat.connect_secret',
        'domains' => 'platform.delivery_app_domains',
        'directory_url' => 'platform.delivery_app_directory_url',
    ];

    /** @var array<string, string|null>|null réglages de la console, lus une fois par requête */
    private ?array $stored = null;

    public function premiumSecret(): ?string
    {
        return $this->secret('premium_secret');
    }

    public function connectSecret(): ?string
    {
        return $this->secret('connect_secret');
    }

    /**
     * Domaines des entreprises de livraison que les boutiques peuvent interroger (sous-domaines compris).
     *
     * @return list<string>
     */
    public function domains(): array
    {
        $stored = $this->stored('domains');

        return $stored !== null ? self::hosts($stored) : array_values((array) config(self::CONFIG['domains'], []));
    }

    /** Annuaire des entreprises de livraison de Jibiat */
    public function directoryUrl(): string
    {
        return rtrim($this->stored('directory_url') ?? (string) config(self::CONFIG['directory_url']), '/');
    }

    /**
     * @return list<string>
     */
    public static function hosts(string $list): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $h) => strtolower(trim($h)), explode(',', $list)))));
    }

    /**
     * Enregistre les valeurs données (les autres ne changent pas). Les secrets sont chiffrés.
     *
     * @param  array<string, string|null>  $values
     * @return list<string> réglages changés
     */
    public function save(array $values): array
    {
        $changed = [];
        foreach ($values as $field => $value) {
            if (blank($value) || ! isset(self::CONFIG[$field])) {
                continue;
            }
            $value = trim((string) $value);
            PlatformSetting::put(self::GROUP.'.'.$field, match (true) {
                in_array($field, self::SECRETS, true) => Crypt::encryptString($value),
                $field === 'domains' => implode(',', self::hosts($value)),
                default => rtrim($value, '/'),
            });
            $changed[] = $field;
        }
        $this->stored = null;

        return $changed;
    }

    /** Retire la valeur de la console : celle du serveur (.env) sert de nouveau */
    public function reset(string $field): void
    {
        PlatformSetting::where('key', self::GROUP.'.'.$field)->delete();
        $this->stored = null;
    }

    /**
     * Ce que la console voit : jamais un secret, seulement s'il est réglé, d'où il vient et son empreinte.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = [];
        foreach (self::SECRETS as $field) {
            $secret = $this->secret($field);
            $state[$field] = [
                'ready' => $secret !== null,
                'source' => $secret === null ? null : $this->source($field),
                'fingerprint' => $secret !== null ? self::fingerprint($secret) : null,
                'unreadable' => $this->stored($field) !== null && $this->decrypt($field) === null,
            ];
        }
        $state['domains'] = [
            'value' => implode(', ', $this->domains()), 'source' => $this->source('domains'),
            'server' => implode(', ', (array) config(self::CONFIG['domains'], [])),
        ];
        $state['directory_url'] = [
            'value' => $this->directoryUrl(), 'source' => $this->source('directory_url'),
            'server' => rtrim((string) config(self::CONFIG['directory_url']), '/'),
        ];

        return $state;
    }

    /** Empreinte d'un secret : la même des deux côtés quand les deux applications ont le même secret */
    public static function fingerprint(string $secret): string
    {
        return strtoupper(implode('-', str_split(substr(hash('sha256', $secret), 0, 8), 4)));
    }

    private function secret(string $field): ?string
    {
        $secret = $this->decrypt($field) ?? config(self::CONFIG[$field]);

        return filled($secret) ? (string) $secret : null;
    }

    private function decrypt(string $field): ?string
    {
        $stored = $this->stored($field);
        if ($stored === null) {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return null; // clé du serveur changée : à saisir de nouveau
        }
    }

    private function source(string $field): string
    {
        $console = in_array($field, self::SECRETS, true) ? $this->decrypt($field) : $this->stored($field);

        return $console !== null ? 'console' : 'env';
    }

    private function stored(string $field): ?string
    {
        $this->stored ??= PlatformSetting::group(self::GROUP);
        $value = $this->stored[$field] ?? null;

        return filled($value) ? (string) $value : null;
    }
}
