<?php

namespace App\Services\Billing;

use App\Models\PlatformSetting;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Téléphone des paiements de la plateforme : celui où Wave Business reçoit les abonnements, avec l'application
 * Passerelle (la même que celle de Jibiat). Il transmet les notifications de paiement, donne de ses nouvelles et
 * sonne quand un paiement déclaré payé attend une décision.
 *
 * Trois protections, comme dans Jibiat :
 * - le code de liaison créé dans la console (haché ici, montré une seule fois) ;
 * - la clé du téléphone : créée dans Android Keystore à la liaison, elle signe chaque envoi (heure et contenu). La
 *   première clé reçue avec le code est retenue, ensuite seul ce téléphone est écouté : un code de liaison recopié
 *   ailleurs ne sert à rien ;
 * - le code de validation choisi sur le téléphone, demandé avant chaque « Reçu » ou « Non reçu » donné dessus.
 */
class PaymentPhone
{
    /** Écart toléré entre l'heure du téléphone et celle du serveur (secondes) */
    public const WINDOW = 300;

    /** Codes faux d'affilée avant le blocage, et durée du blocage (secondes) */
    public const PIN_ATTEMPTS = 5;

    public const PIN_LOCK = 900;

    /** Sans nouvelles depuis ce délai : le téléphone est considéré comme muet (minutes) */
    public const SILENT_MINUTES = 10;

    /** Batterie faible, téléphone débranché (%) */
    public const LOW_BATTERY = 20;

    /** Problème toujours là : rappel (minutes) ; muet depuis plus longtemps : plus de rappel (heures) */
    private const REMIND_MINUTES = 60;

    private const GIVE_UP_HOURS = 24;

    private const LIMITER = 'payment-phone-pin';

    /** @var array<string, string|null>|null */
    private ?array $saved = null;

    public function __construct(private readonly PaymentAlerts $alerts) {}

    // ───────────── Liaison ─────────────

    /** Nouveau code de liaison (l'ancien téléphone n'est plus écouté) : montré une seule fois */
    public function link(): string
    {
        $token = Str::random(48);
        $this->forget();
        $this->put('token', hash('sha256', $token));

        return Tenancy::apiUrl('/webhooks/wave-notifications').'#'.$token;
    }

    public function unlink(): void
    {
        $this->forget();
    }

    public function linked(): bool
    {
        return $this->value('token') !== null;
    }

    public function checkToken(?string $token): bool
    {
        $hash = $this->value('token');

        return $hash !== null && filled($token) && hash_equals($hash, hash('sha256', (string) $token));
    }

    // ───────────── Signature des envois ─────────────

    /**
     * Vérifie que l'envoi est signé par le téléphone relié. null : accepté ; sinon la réponse de refus.
     */
    public function check(Request $request): ?JsonResponse
    {
        $key = (string) $request->header('X-Passerelle-Key');
        $signature = (string) $request->header('X-Passerelle-Signature');
        $time = (string) $request->header('X-Passerelle-Time');

        if ($key === '' || $signature === '') {
            return $this->refuse(401, 'Installez la dernière application Passerelle, puis reliez de nouveau le téléphone depuis la console.');
        }
        if (! ctype_digit($time) || abs(now()->getTimestamp() - (int) $time) > self::WINDOW) {
            // L'application règle son heure sur celle du serveur et recommence
            return response()->json(['message' => 'L\'heure du téléphone est décalée.', 'server_time' => now()->getTimestamp()], 409);
        }
        if (! self::verify($key, $signature, $time."\n".$request->getContent())) {
            return $this->refuse(401, 'Signature du téléphone refusée : reliez de nouveau le téléphone depuis la console.');
        }
        $stored = $this->value('key');
        if ($stored === null) {
            $this->put('key', $key);

            return null;
        }

        return hash_equals($stored, $key) ? null : $this->refuse(401, 'Un autre téléphone est déjà relié avec ce code : créez un nouveau code de liaison dans la console.');
    }

    /**
     * Signature ECDSA (courbe P-256, SHA-256) du téléphone ; $key : clé publique (DER, base64), $signature : DER, base64.
     */
    public static function verify(string $key, string $signature, string $data): bool
    {
        $der = base64_decode($key, true);
        $raw = base64_decode($signature, true);
        if ($der === false || $raw === false || $der === '' || $raw === '' || strlen($der) > 200) {
            return false;
        }
        $public = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");
        if ($public === false) {
            return false;
        }
        $details = openssl_pkey_get_details($public);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            return false;
        }

        return openssl_verify($data, $raw, $public, OPENSSL_ALGO_SHA256) === 1;
    }

    // ───────────── Code de validation ─────────────

    public function pinSet(): bool
    {
        return $this->value('pin') !== null;
    }

    /**
     * Code choisi sur le téléphone (4 à 8 chiffres). Le changer demande l'ancien. null : enregistré ; sinon le refus.
     */
    public function setPin(string $pin, ?string $old): ?JsonResponse
    {
        if ($this->pinSet() && ($refusal = $this->checkPin($old)) !== null) {
            return $refusal;
        }
        $this->put('pin', Hash::make($pin));

        return null;
    }

    /**
     * Code demandé pour répondre depuis le téléphone. null : bon code ; sinon le refus (faux, bloqué, pas encore choisi).
     */
    public function checkPin(?string $pin): ?JsonResponse
    {
        if (($hash = $this->value('pin')) === null) {
            return $this->refuse(409, 'Choisissez d\'abord le code de validation dans l\'application Passerelle.', 'pin_missing');
        }
        if (RateLimiter::tooManyAttempts(self::LIMITER, self::PIN_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn(self::LIMITER) / 60);

            return $this->refuse(429, "Trop de codes faux : réessayez dans {$minutes} min, ou répondez depuis la console.", 'pin_locked');
        }
        if (! filled($pin) || ! Hash::check((string) $pin, $hash)) {
            RateLimiter::hit(self::LIMITER, self::PIN_LOCK);
            $left = RateLimiter::remaining(self::LIMITER, self::PIN_ATTEMPTS);

            return $this->refuse(403, $left > 0 ? "Code faux. Encore {$left} essai(s)." : 'Code faux. Réponse bloquée pendant 15 minutes.', 'pin_wrong');
        }
        RateLimiter::clear(self::LIMITER);

        return null;
    }

    // ───────────── Signe de vie ─────────────

    /** Le téléphone a parlé au serveur */
    public function seen(): void
    {
        $this->put('seen_at', now()->toIso8601String());
    }

    /**
     * Signe de vie : batterie, branchement, accès aux notifications.
     *
     * @param  array<string, mixed>  $data
     */
    public function beat(array $data): void
    {
        $this->writeHealth([
            ...$this->health(),
            'battery' => isset($data['battery']) ? (int) $data['battery'] : null,
            'charging' => isset($data['charging']) ? (bool) $data['charging'] : null,
            'listener' => isset($data['listener']) ? (bool) $data['listener'] : null,
            'version' => isset($data['version']) ? (string) $data['version'] : null,
        ]);
    }

    /**
     * État pour la console (ni le code de liaison ni le code de validation ne sont renvoyés).
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $health = $this->health();

        return [
            'linked' => $this->linked(),
            'seen_at' => $this->value('seen_at'),
            'protected' => $this->value('key') !== null,
            'pin_set' => $this->pinSet(),
            'monitored' => $health !== [],
            'battery' => $health['battery'] ?? null,
            'charging' => $health['charging'] ?? null,
            'version' => $health['version'] ?? null,
            'problems' => $this->problems($health),
            'app_url' => config('platform.billing.gateway_app_url') ?: null,
        ];
    }

    /**
     * Surveillance (chaque minute) : alerte du validateur au premier problème, rappel toutes les heures, message au
     * retour. Renvoie vrai si un message est parti.
     */
    public function watch(): bool
    {
        $health = $this->health();
        if (! $this->linked() || $health === []) {
            return false;
        }
        $problems = $this->problems($health);
        $codes = array_column($problems, 'code');
        $alerted = $health['alerted'] ?? [];

        if ($codes === []) {
            if ($alerted === []) {
                return false;
            }
            $this->writeHealth([...$health, 'alerted' => [], 'alerted_at' => null]);
            $this->alerts->phone([], recovered: true);

            return true;
        }
        $last = filled($health['alerted_at'] ?? null) ? Carbon::parse($health['alerted_at']) : null;
        $new = array_diff($codes, $alerted) !== [];
        if (! $new && ($last?->gt(now()->subMinutes(self::REMIND_MINUTES)) || $this->seenAt()?->lt(now()->subHours(self::GIVE_UP_HOURS)))) {
            return false;
        }
        $this->writeHealth([...$health, 'alerted' => $codes, 'alerted_at' => now()->toIso8601String()]);
        $this->alerts->phone(array_column($problems, 'label'), recovered: false);

        return true;
    }

    /**
     * @param  array<string, mixed>  $health
     * @return list<array{code: string, label: string}>
     */
    private function problems(array $health): array
    {
        if ($health === []) {
            return [];
        }
        $seen = $this->seenAt();
        // Muet : ce qu'il disait de sa batterie ne vaut plus rien
        if ($seen === null || $seen->lt(now()->subMinutes(self::SILENT_MINUTES))) {
            $since = $seen?->copy()->setTimezone(WaveNotifications::WAVE_TIMEZONE)->format('d/m à H:i');

            return [['code' => 'silent', 'label' => 'Le téléphone ne donne plus de nouvelles'.($since ? " depuis le {$since}" : '').' : éteint, sans réseau ou application arrêtée.']];
        }
        $problems = [];
        if (($health['listener'] ?? null) === false) {
            $problems[] = ['code' => 'listener', 'label' => 'L\'accès aux notifications a été retiré : les paiements Wave ne sont plus lus.'];
        }
        if (($health['battery'] ?? 100) < self::LOW_BATTERY && ($health['charging'] ?? null) === false) {
            $problems[] = ['code' => 'battery', 'label' => "Batterie à {$health['battery']} % et téléphone débranché : rebranchez-le."];
        }

        return $problems;
    }

    private function seenAt(): ?Carbon
    {
        $seen = $this->value('seen_at');

        return $seen !== null ? Carbon::parse($seen) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function health(): array
    {
        return json_decode((string) $this->value('health'), true) ?: [];
    }

    /**
     * @param  array<string, mixed>  $health
     */
    private function writeHealth(array $health): void
    {
        $this->put('health', json_encode($health));
    }

    // ───────────── Réglages gardés ─────────────

    /** Téléphone délié ou relié de nouveau : jeton, clé, code et signe de vie repartent de zéro */
    private function forget(): void
    {
        PlatformSetting::where('key', 'like', 'gateway.%')->delete();
        RateLimiter::clear(self::LIMITER);
        $this->saved = null;
    }

    private function value(string $key): ?string
    {
        $this->saved ??= PlatformSetting::group('gateway');
        $value = $this->saved[$key] ?? null;

        return filled($value) ? $value : null;
    }

    private function put(string $key, ?string $value): void
    {
        PlatformSetting::put("gateway.{$key}", $value);
        $this->saved = null;
    }

    private function refuse(int $status, string $message, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter(['message' => $message, 'code' => $code]), $status);
    }
}
