<?php

namespace App\Services\Marketing;

use App\Exceptions\BusinessRuleException;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Store;
use App\Services\WhatsApp\WhatsAppCloud;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Contenus déjà prêts à booster : publications de la page Facebook, et vidéo du téléphone. La vidéo arrive par
 * morceaux et passe directement au compte publicitaire du marchand chez Meta : rien n'est gardé ici.
 */
class BoostMedia
{
    /** Taille maximum d'une vidéo, et d'un morceau (sous la limite du serveur), en octets */
    public const MAX_BYTES = 200 * 1024 * 1024;

    public const PART_BYTES = 4 * 1024 * 1024;

    /** Meta reçoit les vidéos sur une adresse à part */
    private const VIDEO_HOST = 'https://graph-video.facebook.com/'.WhatsAppCloud::VERSION.'/';

    private const POST_FIELDS = 'id,message,full_picture,created_time,is_eligible_for_promotion';

    public function __construct(private readonly WhatsAppCloud $graph) {}

    /**
     * Dernières publications de la page qui peuvent être boostées (avec une image), et l'article publié depuis
     * l'application quand on le connaît.
     *
     * @return list<array{id: string, message: string, picture: string, at: ?string, product_id: ?int}>
     */
    public function posts(Store $store, string $token, string $page): array
    {
        $rows = $this->graph->graph('GET', $page.'/published_posts', $this->pageToken($store, $token, $page), ['fields' => self::POST_FIELDS, 'limit' => 25])['data'] ?? [];
        $products = SocialPost::forStore($store->id)->whereNotNull('product_id')->latest('id')->limit(100)->get()
            ->mapWithKeys(fn (SocialPost $p) => [(string) ($p->results['facebook']['id'] ?? '') => $p->product_id]);

        return collect($rows)->filter(fn ($r) => ($r['is_eligible_for_promotion'] ?? true) && filled($r['full_picture'] ?? null))->map(fn ($r) => [
            'id' => (string) $r['id'], 'message' => (string) ($r['message'] ?? ''), 'picture' => (string) $r['full_picture'],
            'at' => isset($r['created_time']) ? CarbonImmutable::parse($r['created_time'])->toIso8601String() : null,
            'product_id' => $products[(string) $r['id']] ?? null,
        ])->values()->all();
    }

    /**
     * @return array{id: string, message: string, picture: string}
     */
    public function post(Store $store, string $token, string $page, string $id): array
    {
        $row = str_starts_with($id, $page.'_') ? $this->graph->graph('GET', $id, $this->pageToken($store, $token, $page), ['fields' => self::POST_FIELDS]) : [];
        if (blank($row['full_picture'] ?? null) || ! ($row['is_eligible_for_promotion'] ?? true)) {
            throw new BusinessRuleException('Cette publication ne peut pas être boostée. Choisissez-en une autre, avec une photo ou une vidéo.');
        }

        return ['id' => $id, 'message' => (string) ($row['message'] ?? ''), 'picture' => (string) $row['full_picture']];
    }

    /** Jeton de la page : celui de la page reliée à la boutique, sinon donné par le compte de la pub */
    private function pageToken(Store $store, string $token, string $page): string
    {
        $linked = SocialAccount::forStore($store->id)->where('network', 'facebook')->where('status', 'active')->where('external_id', $page)->first();

        return (string) ($linked?->access_token ?: ($this->graph->graph('GET', $page, $token, ['fields' => 'access_token'])['access_token'] ?? $token));
    }

    /**
     * Début de l'envoi d'une vidéo.
     *
     * @return array{session: string, video_id: string, from: int, to: int}
     */
    public function start(Store $store, string $token, string $adAccount, int $bytes): array
    {
        $r = $this->video($token, $adAccount, ['upload_phase' => 'start', 'file_size' => $bytes]);
        $session = (string) ($r['upload_session_id'] ?? '');
        if ($session === '' || empty($r['video_id'])) {
            throw new RuntimeException('Meta n\'a pas accepté la vidéo.');
        }
        Cache::put(self::key($store, $session), ['account' => $adAccount], now()->addHours(3));

        return ['session' => $session, 'video_id' => (string) $r['video_id']] + $this->part($r);
    }

    /**
     * Un morceau de la vidéo ; après le dernier (from = to), l'envoi est terminé et Meta prépare la vidéo. Un morceau
     * renvoyé après une coupure de réseau n'est pas envoyé deux fois à Meta.
     *
     * @return array{from: int, to: int}
     */
    public function transfer(Store $store, string $token, string $session, int $from, UploadedFile $part): array
    {
        $key = self::key($store, $session);
        $upload = Cache::get($key) ?? throw new BusinessRuleException('L\'envoi de la vidéo a expiré : choisissez-la de nouveau.');
        $next = ($upload['from'] ?? null) === $from ? $upload['next'] : null;
        if ($next === null) {
            $next = $this->part($this->video($token, $upload['account'], ['upload_phase' => 'transfer', 'upload_session_id' => $session, 'start_offset' => $from], $part->getContent()));
            Cache::put($key, ['from' => $from, 'next' => $next] + $upload, now()->addHours(3));
        }
        if ($next['from'] === $next['to'] && empty($upload['done'])) {
            $this->video($token, $upload['account'], ['upload_phase' => 'finish', 'upload_session_id' => $session, 'title' => 'Boost Jibiat']);
            Cache::put($key, ['from' => $from, 'next' => $next, 'done' => true] + $upload, now()->addHours(3));
        }

        return $next;
    }

    /**
     * La vidéo chez Meta : prête ou non, et son image de couverture.
     *
     * @return array{id: string, ready: bool, cover: ?string}
     */
    public function videoState(string $token, string $id): array
    {
        $r = $this->graph->graph('GET', $id, $token, ['fields' => 'status,picture,thumbnails{uri,is_preferred}']);
        $status = $r['status']['video_status'] ?? '';
        if (in_array($status, ['error', 'expired', 'upload_failed'], true)) {
            throw new BusinessRuleException('Meta n\'a pas pu lire cette vidéo : choisissez-en une autre.');
        }
        $covers = collect($r['thumbnails']['data'] ?? []);
        $cover = ($covers->firstWhere('is_preferred', true) ?? $covers->first())['uri'] ?? $r['picture'] ?? null;

        return ['id' => $id, 'ready' => $status === 'ready' && filled($cover), 'cover' => $cover];
    }

    private static function key(Store $store, string $session): string
    {
        return "boost-video:{$store->id}:{$session}";
    }

    /** @return array{from: int, to: int} */
    private function part(array $r): array
    {
        $from = (int) ($r['start_offset'] ?? 0);

        return ['from' => $from, 'to' => min((int) ($r['end_offset'] ?? 0), $from + self::PART_BYTES)];
    }

    /** @return array<string, mixed> */
    private function video(string $token, string $adAccount, array $data, ?string $part = null): array
    {
        try {
            $request = Http::acceptJson()->withToken($token)->timeout(50);
            $response = $part === null
                ? $request->post(self::VIDEO_HOST.$adAccount.'/advideos', $data)
                : $request->attach('video_file_chunk', $part, 'video.mp4')->post(self::VIDEO_HOST.$adAccount.'/advideos', $data);
        } catch (ConnectionException) {
            throw new RuntimeException('Meta ne répond pas.');
        }
        if ($response->failed()) {
            throw new RuntimeException('Meta : '.($response->json('error.error_user_msg') ?? $response->json('error.message') ?? 'erreur '.$response->status()));
        }

        return $response->json() ?? [];
    }
}
