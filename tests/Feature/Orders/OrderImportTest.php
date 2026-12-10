<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Place;
use App\Models\Store;
use App\Services\Orders\OrderImporter;
use App\Services\Places\Places;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * Courses sans passer par le catalogue : course rapide et import d'un fichier CSV ou Excel.
 */
class OrderImportTest extends TestCase
{
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = $this->createStore(['name' => 'Awa Mode']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->actingAs($this->store->owner);
    }

    private function upload(UploadedFile $file, array $data = [])
    {
        return $this->storeApi($this->store, 'POST', 'orders/import', ['file' => $file, ...$data]);
    }

    private function csv(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('courses.csv', $contents);
    }

    public function test_a_quick_course_is_a_confirmed_order_with_one_free_article(): void
    {
        $angre = Place::where('name', 'Angré')->value('id');
        $created = $this->storeApi($this->store, 'POST', 'orders/quick', [
            'phone' => '05 06 07 08 09', 'name' => 'Fatou', 'place_id' => $angre, 'address' => '8e tranche', 'description' => '2 robes', 'amount' => 15000,
        ])->assertCreated()->json('data');

        $order = Order::with('items')->findOrFail($created['id']);
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        // Montant tout compris : rien n'est ajouté par-dessus
        $this->assertSame([15000, 0, 15000], [$order->subtotal, $order->shipping_fee, $order->total]);
        $this->assertSame(['2 robes', 1, null], [$order->items[0]->title, $order->items[0]->quantity, $order->items[0]->variant_id]);
        $this->assertSame(['Fatou', '+2250506070809', '8e tranche', $angre], [$order->customer_name, $order->customer_phone, $order->shipping_address, $order->shipping_place_id]);

        // Sans contenu : « Colis » ; champs obligatoires contrôlés
        $bare = $this->storeApi($this->store, 'POST', 'orders/quick', ['phone' => '0102030405', 'place_id' => $angre, 'amount' => 0])->assertCreated()->json('data');
        $this->assertSame('Colis', Order::with('items')->findOrFail($bare['id'])->items[0]->title);
        $this->storeApi($this->store, 'POST', 'orders/quick', ['phone' => 'abc', 'amount' => -1])->assertJsonValidationErrors(['phone', 'place_id', 'amount']);
    }

    public function test_a_file_of_courses_is_previewed_then_created(): void
    {
        $file = "Nom;Téléphone;Commune;Quartier;Adresse;Montant;Description;Référence\r\n"
            ."Awa Koné;07 08 09 10 11;Cocody;Angré;Rue des jardins;15 000 F;2 robes;CMD-1\r\n"
            ."\r\n"
            ."Jean;544332211;Cocody;;Riviera 3;0;1 sac;CMD-2\r\n"
            ."Sans numéro;;Cocody;;;5000;;\r\n"
            ."Ailleurs;0102030405;Tombouctou;;;abc;;\r\n";

        // Aperçu : rien n'est créé, chaque ligne dit ce qui ne va pas
        $preview = $this->upload($this->csv($file), ['dry_run' => '1'])->assertOk()->json('data');
        $this->assertSame([2, 2, 15000], [$preview['valid'], $preview['invalid'], $preview['total']]);
        $this->assertSame([2, 'Angré, Cocody', 15000, []], [$preview['rows'][0]['line'], $preview['rows'][0]['place'], $preview['rows'][0]['amount'], $preview['rows'][0]['errors']]);
        $this->assertSame('+2250544332211', $preview['rows'][1]['phone']);
        $this->assertSame(['Téléphone manquant ou invalide.'], $preview['rows'][2]['errors']);
        $this->assertSame(['Lieu inconnu : « Tombouctou ».', 'Montant illisible.'], $preview['rows'][3]['errors']);
        $this->assertSame(0, Order::count());

        // Une ligne en erreur arrête tout, sauf si on demande de les passer
        $this->upload($this->csv($file))->assertOk()->assertJsonPath('data.created', 0)->assertJsonCount(3, 'data.errors');
        $this->assertSame(0, Order::count());
        $result = $this->upload($this->csv($file), ['skip_invalid' => '1'])->assertCreated()->json('data');
        $this->assertSame([2, [2, 4]], [$result['created'], array_column($result['orders'], 'line')]);

        $orders = Order::with('items')->orderBy('id')->get();
        $this->assertSame([OrderSource::Import, OrderStatus::Confirmed, 'CMD-1', 15000, '2 robes'],
            [$orders[0]->source, $orders[0]->status, $orders[0]->external_reference, $orders[0]->total, $orders[0]->items[0]->title]);
        $this->assertSame(['Jean', 0, '1 sac'], [$orders[1]->customer_name, $orders[1]->total, $orders[1]->items[0]->title]);
    }

    public function test_an_excel_file_is_read_and_bad_files_are_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'courses').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Client', 'Contact', 'Zone', 'Prix', 'Colis']));
        $writer->addRow(Row::fromValues(['Mariam', 708091011, 'Angré', 12500, 'Chaussures']));
        $writer->close();

        $result = $this->upload(new UploadedFile($path, 'courses.xlsx', null, null, true))->assertCreated()->json('data');
        $this->assertSame(1, $result['created']);
        $order = Order::with('items')->sole();
        $this->assertSame(['Mariam', '+2250708091011', 12500, 'Chaussures'], [$order->customer_name, $order->customer_phone, $order->total, $order->items[0]->title]);
        @unlink($path);

        // Colonnes obligatoires absentes, fichier vide, mauvais format, modèle téléchargeable
        $this->upload($this->csv("Nom;Montant\r\nAwa;1000\r\n"))->assertJsonValidationErrors('file');
        $this->upload($this->csv("Téléphone;Commune\r\n"))->assertJsonValidationErrors('file');
        $this->upload(UploadedFile::fake()->create('courses.pdf', 10, 'application/pdf'))->assertJsonValidationErrors('file');
        $template = $this->storeApi($this->store, 'GET', 'orders/import/template')->assertOk();
        $this->assertStringContainsString('Téléphone;Téléphone 2;Commune', $template->getContent());
        $this->assertSame(2, $this->upload($this->csv(OrderImporter::template()), ['dry_run' => '1'])->json('data.valid'));
    }
}
