<?php

namespace App\Services\Orders;

use App\Enums\OrderSource;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\Place;
use App\Models\Store;
use App\Models\User;
use App\Services\Places\PlaceMatcher;
use App\Services\Places\Places;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Jibiat\Socle\PhoneNumber;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;
use ZipArchive;

/**
 * Courses sans passer par le catalogue (comme « Course rapide » et « Importer des courses » de Jibiat) : un client,
 * un lieu, ce qu'il y a dans le colis et le montant à encaisser, tout compris. Chaque course devient une commande
 * confirmée avec un article hors catalogue, confiée au livreur ou à l'entreprise choisie. Une à la fois (quick), ou
 * depuis un fichier CSV ou Excel : aperçu contrôlé, puis création.
 */
class OrderImporter
{
    public const MAX_ROWS = 300;

    // Fichier piégé (bombe zip, lignes vides par millions, colonnes sans fin) : lecture bornée
    public const MAX_LINES = 2000;

    public const MAX_COLUMNS = 100;

    public const MAX_UNZIPPED_BYTES = 50 * 1024 * 1024;

    // En-tête normalisé (minuscules, sans accents ni espaces) → champ
    private const COLUMNS = [
        'name' => ['nom', 'nomclient', 'client', 'destinataire', 'nomdudestinataire', 'name'],
        'phone' => ['telephone', 'tel', 'telephoneclient', 'numero', 'contact', 'phone', 'mobile'],
        'phone2' => ['telephone2', 'tel2', 'autretelephone', 'autrenumero', 'phone2'],
        'commune' => ['commune', 'ville', 'zone', 'zonedelivraison', 'lieu'],
        'quartier' => ['quartier', 'souszone'],
        'address' => ['adresse', 'adressedelivraison', 'address'],
        'landmark' => ['repere', 'pointderepere', 'landmark'],
        'amount' => ['montant', 'montantaencaisser', 'montantarticles', 'prix', 'total', 'amount'],
        'description' => ['description', 'contenu', 'colis', 'articles', 'produits'],
        'reference' => ['reference', 'ref', 'commande', 'numerodecommande', 'numerocommande'],
        'date' => ['date', 'datedelivraison', 'datelivraison'],
        'note' => ['note', 'instruction', 'instructions', 'commentaire'],
    ];

    public function __construct(
        private readonly OrderDesk $desk,
        private readonly Places $places,
        private readonly PlaceMatcher $matcher,
    ) {}

    /**
     * Modèle à remplir (CSV « ; », lisible directement par Excel).
     */
    public static function template(): string
    {
        $rows = [
            ['Nom', 'Téléphone', 'Téléphone 2', 'Commune', 'Quartier', 'Adresse', 'Repère', 'Montant', 'Description', 'Référence', 'Date de livraison', 'Note'],
            ['Awa Koné', '07 08 09 10 11', '', 'Yopougon', 'Siporex', 'Rue des jardins', 'Face pharmacie', '15000', '2 robes', 'CMD-1001', '', 'Appeler avant'],
            ['Jean Kouadio', '05 44 33 22 11', '', 'Cocody', '', 'Riviera 3', '', '0', '1 sac (déjà payé)', 'CMD-1002', '', ''],
        ];

        return "\u{FEFF}".implode("\r\n", array_map(fn ($r) => implode(';', array_map(fn ($v) => str_contains($v, ';') ? '"'.$v.'"' : $v, $r)), $rows))."\r\n";
    }

    /**
     * Une course saisie en quelques champs : commande confirmée, un article hors catalogue au montant à encaisser.
     *
     * @param  array{phone: string, name?: ?string, phone2?: ?string, place_id: int, address?: ?string, landmark?: ?string, description?: ?string, amount: int, reference?: ?string, date?: ?string, note?: ?string}  $course
     * @param  array{planned_courier_id?: ?int, planned_carrier_connection_id?: ?int}  $deliverer
     */
    public function quick(Store $store, array $course, array $deliverer, ?User $actor, OrderSource $source = OrderSource::Manual): Order
    {
        return $this->desk->create($store, [
            'source' => $source->value,
            'customer_phone' => $course['phone'],
            'customer_name' => $course['name'] ?? null,
            'delivery_method' => 'delivery',
            'shipping_phone2' => $course['phone2'] ?? null,
            'shipping_place_id' => $course['place_id'],
            'shipping_address' => $course['address'] ?? null,
            'shipping_landmark' => $course['landmark'] ?? null,
            'scheduled_date' => $course['date'] ?? null,
            'internal_note' => $course['note'] ?? null,
            'external_reference' => $course['reference'] ?? null,
            // Le montant est tout compris : pas de frais de livraison ajoutés par-dessus
            'shipping_fee' => 0,
            'confirmed' => true,
            'planned_courier_id' => $deliverer['planned_courier_id'] ?? null,
            'planned_carrier_connection_id' => $deliverer['planned_carrier_connection_id'] ?? null,
            'items' => [['title' => mb_substr(trim((string) ($course['description'] ?? '')) ?: 'Colis', 0, 255), 'quantity' => 1, 'unit_price' => (int) $course['amount']]],
        ], $actor);
    }

    /**
     * Lit le fichier et contrôle chaque ligne, sans rien créer.
     *
     * @return array{rows: list<array<string, mixed>>, valid: int, invalid: int, total: int}
     */
    public function preview(Store $store, string $path, string $extension): array
    {
        $places = $this->places->forStore($store);
        $rows = [];
        foreach ($this->read($path, $extension) as $line => $raw) {
            $rows[] = $this->check($places, $line, $raw);
        }
        $valid = array_filter($rows, fn ($r) => $r['errors'] === []);

        return [
            'rows' => array_map(fn ($r) => collect($r)->except('course')->all(), $rows),
            'valid' => count($valid),
            'invalid' => count($rows) - count($valid),
            'total' => (int) array_sum(array_map(fn ($r) => $r['amount'] ?? 0, $valid)),
        ];
    }

    /**
     * Crée une commande par ligne valable. Une ligne en erreur arrête tout, sauf si on demande de les passer.
     *
     * @param  array{planned_courier_id?: ?int, planned_carrier_connection_id?: ?int}  $deliverer
     * @return array{created: int, orders: list<array{id: int, reference: string, line: int}>, errors: list<array{line: int, message: string}>}
     */
    public function import(Store $store, string $path, string $extension, array $deliverer, bool $skipInvalid, ?User $actor): array
    {
        $places = $this->places->forStore($store);
        $rows = [];
        foreach ($this->read($path, $extension) as $line => $raw) {
            $rows[] = $this->check($places, $line, $raw);
        }
        $errors = [];
        foreach ($rows as $row) {
            foreach ($row['errors'] as $message) {
                $errors[] = ['line' => $row['line'], 'message' => $message];
            }
        }
        if ($rows === []) {
            throw new BusinessRuleException('Le fichier ne contient aucune course.', 'file');
        }
        if ($errors !== [] && ! $skipInvalid) {
            return ['created' => 0, 'orders' => [], 'errors' => $errors];
        }

        $orders = [];
        foreach ($rows as $row) {
            if ($row['errors'] !== []) {
                continue;
            }
            try {
                $order = $this->quick($store, $row['course'], $deliverer, $actor, OrderSource::Import);
                $orders[] = ['id' => $order->id, 'reference' => $order->reference(), 'line' => $row['line']];
            } catch (BusinessRuleException $e) {
                // Limite de l'offre, livreur inactif… : la ligne est signalée, les suivantes sont tentées
                $errors[] = ['line' => $row['line'], 'message' => $e->getMessage()];
            }
        }

        return ['created' => count($orders), 'orders' => $orders, 'errors' => $errors];
    }

    /**
     * @param  Collection<int, Place>  $places
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function check(Collection $places, int $line, array $raw): array
    {
        $text = fn (string $field) => ($v = trim((string) ($raw[$field] ?? ''))) === '' ? null : $v;
        $errors = [];

        $phone = $this->phone($raw['phone'] ?? null);
        if ($phone === null) {
            $errors[] = 'Téléphone manquant ou invalide.';
        }
        $phone2 = $text('phone2') !== null ? $this->phone($raw['phone2']) : null;

        $where = trim(($text('quartier') ?? '').' '.($text('commune') ?? ''));
        $place = $where === '' ? null : $this->place($text('commune'), $text('quartier'), $places);
        if ($place === null) {
            $errors[] = $where === '' ? 'Commune manquante.' : "Lieu inconnu : « {$where} ».";
        }

        $amount = $this->amount($raw['amount'] ?? null);
        if ($amount === false) {
            $errors[] = 'Montant illisible.';
        }

        $date = $this->date($raw['date'] ?? null);
        if ($date === false) {
            $errors[] = 'Date illisible (jj/mm/aaaa).';
        } elseif ($date !== null && $date < today()->toDateString()) {
            $errors[] = 'Date de livraison passée.';
        }

        $course = [
            'phone' => $phone,
            'name' => mb_substr((string) $text('name'), 0, 120) ?: null,
            'phone2' => $phone2,
            'place_id' => $place?->id,
            'address' => mb_substr((string) $text('address'), 0, 255) ?: null,
            'landmark' => mb_substr((string) $text('landmark'), 0, 255) ?: null,
            'description' => $text('description'),
            'amount' => is_int($amount) ? $amount : 0,
            'reference' => mb_substr((string) $text('reference'), 0, 100) ?: null,
            'date' => is_string($date) ? $date : null,
            'note' => mb_substr((string) $text('note'), 0, 2000) ?: null,
        ];

        return [
            'line' => $line,
            'name' => $course['name'],
            'phone' => $phone ?? $text('phone'),
            'place' => $place?->label() ?? ($where ?: null),
            'description' => $course['description'],
            'amount' => $course['amount'],
            'date' => $course['date'],
            'errors' => $errors,
            'course' => $course,
        ];
    }

    /**
     * @param  Collection<int, Place>  $places
     */
    private function place(?string $commune, ?string $quartier, Collection $places): ?Place
    {
        $parent = $commune ? $this->matcher->search($commune, $places, 1)->first() : null;
        if ($quartier) {
            // Le quartier dans sa commune d'abord, sinon partout
            $inside = $parent ? $places->filter(fn (Place $p) => $p->parent_id === $parent->id) : collect();
            $child = ($inside->isNotEmpty() ? $this->matcher->search($quartier, $inside, 1)->first() : null)
                ?? ($parent === null ? $this->matcher->search($quartier, $places, 1)->first() : null);
            if ($child) {
                return $child;
            }
        }

        return $parent;
    }

    private function phone(mixed $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) (is_float($value) ? number_format($value, 0, '', '') : $value));
        // Excel retire le 0 initial des numéros saisis comme nombres
        if (strlen($digits) === 9) {
            $digits = '0'.$digits;
        }
        $candidate = str_starts_with(trim((string) $value), '+') ? '+'.$digits : $digits;

        return $digits !== '' && PhoneNumber::isValid($candidate) ? PhoneNumber::normalize($candidate) : null;
    }

    private function amount(mixed $value): int|false|null
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return $value >= 0 ? (int) round($value) : false;
        }

        $text = mb_strtolower(trim((string) $value));
        $thousands = preg_match('/\d\s*k$/', $text) === 1;
        $digits = preg_replace('/\D+/', '', preg_replace('/[.,]\d{1,2}\s*(f|fcfa|cfa|xof)?$/', '', $text));
        if ($digits === '' || str_starts_with($text, '-') || preg_match('/[a-z]/', preg_replace('/(k|f|fcfa|cfa|xof|francs?)/', '', $text))) {
            return false;
        }

        return (int) $digits * ($thousands ? 1000 : 1);
    }

    private function date(mixed $value): string|false|null
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date && $date->format($format) === $value) {
                return $date->toDateString();
            }
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>> lignes indexées par numéro de ligne du fichier
     */
    private function read(string $path, string $extension): array
    {
        $extension = strtolower($extension);
        if ($extension === 'xlsx') {
            $this->ensureReasonableXlsx($path);
            $reader = new XlsxReader;
        } elseif (in_array($extension, ['csv', 'txt'], true)) {
            $options = new CsvOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $options->FIELD_DELIMITER = $this->delimiter($path);
            $reader = new CsvReader($options);
        } else {
            throw new BusinessRuleException('Format non pris en charge : envoyez un fichier .csv ou .xlsx.', 'file');
        }

        try {
            $reader->open($path);
            $header = null;
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $line = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $line++;
                    if ($line > self::MAX_LINES) {
                        throw new BusinessRuleException('Fichier trop long : au plus '.self::MAX_LINES.' lignes (lignes vides comprises).', 'file');
                    }
                    $values = $row->toArray();
                    if (count($values) > self::MAX_COLUMNS) {
                        throw new BusinessRuleException('Trop de colonnes : au plus '.self::MAX_COLUMNS.'.', 'file');
                    }
                    if ($header === null) {
                        $header = $this->mapHeader($values);

                        continue;
                    }
                    if (count(array_filter($values, fn ($v) => trim((string) ($v instanceof DateTimeInterface ? 'x' : $v)) !== '')) === 0) {
                        continue;
                    }
                    if (count($rows) >= self::MAX_ROWS) {
                        throw new BusinessRuleException('Au plus '.self::MAX_ROWS.' courses par fichier.', 'file');
                    }
                    $mapped = [];
                    foreach ($header as $index => $field) {
                        $mapped[$field] = $values[$index] ?? null;
                    }
                    $rows[$line] = $mapped;
                }

                break; // première feuille seulement
            }
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (Throwable) {
            throw new BusinessRuleException('Fichier illisible : vérifiez qu\'il s\'agit bien d\'un fichier CSV ou Excel (.xlsx).', 'file');
        } finally {
            $reader->close();
        }

        return $rows;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string> index de colonne → champ
     */
    private function mapHeader(array $values): array
    {
        $aliases = [];
        foreach (self::COLUMNS as $field => $names) {
            foreach ($names as $name) {
                $aliases[$name] = $field;
            }
        }

        $header = [];
        foreach ($values as $index => $value) {
            $key = str_replace(' ', '', PlaceMatcher::normalize(preg_replace('/^\x{FEFF}/u', '', (string) $value)));
            if (isset($aliases[$key]) && ! in_array($aliases[$key], $header, true)) {
                $header[$index] = $aliases[$key];
            }
        }
        if (! in_array('phone', $header, true) || (! in_array('commune', $header, true) && ! in_array('quartier', $header, true))) {
            throw new BusinessRuleException('Colonnes obligatoires introuvables : « Téléphone » et « Commune » (téléchargez le modèle).', 'file');
        }

        return $header;
    }

    /** Un .xlsx est une archive : sa taille une fois dépliée est bornée avant de l'ouvrir */
    private function ensureReasonableXlsx(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new BusinessRuleException('Fichier illisible : vérifiez qu\'il s\'agit bien d\'un fichier Excel (.xlsx).', 'file');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        $zip->close();
        if ($total > self::MAX_UNZIPPED_BYTES) {
            throw new BusinessRuleException('Fichier Excel trop volumineux.', 'file');
        }
    }

    private function delimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        fclose($handle);

        return collect([';', ',', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
    }
}
