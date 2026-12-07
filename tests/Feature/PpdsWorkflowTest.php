<?php

namespace Tests\Feature;

use App\Models\DispenseRecord;
use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PpdsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_medicine_pages_use_live_inventory_data(): void
    {
        $this->actingAs(User::factory()->create());

        Medicine::create([
            'medicine_sku' => 'MED-LOW',
            'medicine_brand' => 'Low stock medicine',
            'generic_name' => 'Generic medicine',
            'dosage_mg' => 250,
            'stock_quantity' => 8,
            'unit_price' => 5.25,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('stats.total_medicines', 1)
                ->where('stats.total_stock', 8)
                ->where('stats.low_stock_medicines', 1)
                ->where('stats.total_dispensing_records', 0)
                ->has('lowStockMedicines', 1)
            );

        $this->get('/medicines?search=MED-LOW')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('medicines/index')
                ->where('search', 'MED-LOW')
                ->where('medicines.data.0.medicine_sku', 'MED-LOW')
            );
    }

    public function test_medicine_can_be_created_and_edited_through_the_inertia_routes(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/medicines/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('medicines/form')
                ->where('medicine', null)
            );

        $this->post('/medicines', [
            'medicine_sku' => 'med-001',
            'medicine_brand' => 'Pain Relief',
            'generic_name' => 'Acetaminophen',
            'dosage_mg' => 500,
            'unit_price' => 12.50,
        ])->assertRedirect(route('medicines.index'));

        $medicine = Medicine::firstOrFail();
        $this->assertSame('MED-001', $medicine->medicine_sku);
        $this->assertSame(0, $medicine->stock_quantity);

        $this->get(route('medicines.edit', $medicine))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('medicines/form')
                ->where('medicine.id', $medicine->id)
                ->where('medicine.medicine_brand', 'Pain Relief')
            );

        $this->put(route('medicines.update', $medicine), [
            'medicine_sku' => 'MED-001',
            'medicine_brand' => 'Pain Relief Plus',
            'generic_name' => 'Acetaminophen',
            'dosage_mg' => 500,
            'unit_price' => 13.00,
        ])->assertRedirect(route('medicines.index'));

        $this->putJson(route('medicines.update', $medicine), [
            'medicine_sku' => 'MED-001',
            'medicine_brand' => 'Pain Relief Plus',
            'generic_name' => 'Acetaminophen',
            'dosage_mg' => 500,
            'stock_quantity' => 30,
            'unit_price' => 13.00,
        ])->assertUnprocessable()->assertJsonValidationErrors('stock_quantity');

        $this->assertDatabaseHas('medicines', [
            'id' => $medicine->id,
            'medicine_brand' => 'Pain Relief Plus',
            'stock_quantity' => 0,
        ]);

        $this->from(route('medicines.create'))
            ->post(route('medicines.store'), [
                'medicine_sku' => 'MED-002',
                'medicine_brand' => 'Other pain relief',
                'generic_name' => 'Ibuprofen',
                'dosage_mg' => 200,
                'stock_quantity' => 10,
                'unit_price' => 5.00,
            ])
            ->assertRedirect(route('medicines.create'))
            ->assertSessionHasErrors('stock_quantity');
    }

    public function test_manual_stock_adjustments_record_balances_reason_and_user_and_prevent_negative_stock(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-ADJUST',
            'medicine_brand' => 'Adjustable medicine',
            'generic_name' => 'Adjustment generic',
            'dosage_mg' => 100,
            'stock_quantity' => 8,
            'unit_price' => 1.00,
        ]);

        $stockIn = [
            'direction' => 'in',
            'quantity' => 5,
            'reason' => 'supplier_delivery',
            'remarks' => 'Delivery invoice INV-42',
            'request_key' => '43e61bb4-ccab-4b79-9a9d-cd20e0fb0f31',
        ];
        $this->post(route('medicines.stock-movements.store', $medicine), $stockIn)
            ->assertRedirect(route('medicines.index'));
        $this->post(route('medicines.stock-movements.store', $medicine), $stockIn)
            ->assertRedirect(route('medicines.index'));

        $this->post(route('medicines.stock-movements.store', $medicine), [
            'direction' => 'out',
            'quantity' => 3,
            'reason' => 'damaged',
            'request_key' => '7f23cb3c-7f6d-4861-bafe-1abecaf4d11d',
        ])->assertRedirect(route('medicines.index'));

        $this->from(route('medicines.index'))
            ->post(route('medicines.stock-movements.store', $medicine), [
                'direction' => 'out',
                'quantity' => 11,
                'reason' => 'damaged',
                'request_key' => 'e7f337f0-b120-44c8-883f-4d602ca4287b',
            ])
            ->assertRedirect(route('medicines.index'))
            ->assertSessionHasErrors('quantity');

        $this->assertSame(10, $medicine->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'medicine_id' => $medicine->id,
            'user_id' => $user->id,
            'movement_type' => 'manual_in',
            'quantity' => 5,
            'previous_balance' => 8,
            'new_balance' => 13,
            'reason' => 'supplier_delivery',
            'remarks' => 'Delivery invoice INV-42',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'medicine_id' => $medicine->id,
            'movement_type' => 'manual_out',
            'quantity' => 3,
            'previous_balance' => 13,
            'new_balance' => 10,
            'reason' => 'damaged',
        ]);
        $this->assertSame(2, $medicine->stockMovements()->count());
    }

    public function test_stock_adjustments_reject_invalid_quantities_and_allow_the_configured_maximum(): void
    {
        $this->actingAs(User::factory()->create());
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-QUANTITY-LIMITS',
            'medicine_brand' => 'Quantity limits medicine',
            'generic_name' => 'Quantity limits generic',
            'dosage_mg' => 100,
            'stock_quantity' => 0,
            'unit_price' => 1.00,
        ]);
        $invalidQuantities = [
            ['value' => 0, 'key' => '08a0b743-ea7a-4b0d-a4b4-9a1485da1bb2'],
            ['value' => -1, 'key' => '2748ae1c-7935-4465-8ded-b81436089b60'],
            ['value' => 1.5, 'key' => '62176eb4-8616-4d24-a4e0-f58f4ca0a115'],
            ['value' => '1e2', 'key' => 'fc806f1a-a966-4152-baf0-06fa451c19be'],
            ['value' => 1000000, 'key' => 'fb84fa7d-e270-4855-8c12-72ba44885130'],
        ];

        foreach ($invalidQuantities as $invalid) {
            $this->postJson(route('medicines.stock-movements.store', $medicine), [
                'direction' => 'in',
                'quantity' => $invalid['value'],
                'reason' => 'new_purchase',
                'request_key' => $invalid['key'],
            ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }

        $this->assertSame(0, $medicine->fresh()->stock_quantity);
        $this->assertSame(0, $medicine->stockMovements()->count());

        $this->post(route('medicines.stock-movements.store', $medicine), [
            'direction' => 'in',
            'quantity' => 999999,
            'reason' => 'new_purchase',
            'request_key' => '3e536e39-7e8e-4e98-b6b0-650b5e427f7f',
        ])->assertRedirect(route('medicines.index'));

        $this->assertSame(999999, $medicine->fresh()->stock_quantity);

        $this->post(route('medicines.stock-movements.store', $medicine), [
            'direction' => 'out',
            'quantity' => 999999,
            'reason' => 'inventory_correction',
            'request_key' => 'aad45cf0-d8ab-4aad-9f48-6616a48adba3',
        ])->assertRedirect(route('medicines.index'));

        $this->assertSame(0, $medicine->fresh()->stock_quantity);

        $largerInventory = Medicine::create([
            'medicine_sku' => 'MED-OUT-OVER-MILLION',
            'medicine_brand' => 'Large inventory medicine',
            'generic_name' => 'Large inventory generic',
            'dosage_mg' => 100,
            'stock_quantity' => 1000000,
            'unit_price' => 1.00,
        ]);
        $this->post(route('medicines.stock-movements.store', $largerInventory), [
            'direction' => 'out',
            'quantity' => 1000000,
            'reason' => 'inventory_correction',
            'request_key' => '591e79a3-f7b5-48a5-9ccb-d50f041f7db5',
        ])->assertRedirect(route('medicines.index'));
        $this->assertSame(0, $largerInventory->fresh()->stock_quantity);
    }

    public function test_duplicate_dispensing_submission_deducts_stock_only_once(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Duplicate submission patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-DUPLICATE-SUBMISSION',
            'doctor_name' => 'Duplicate submission doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-DUPLICATE-SUBMISSION',
            'medicine_brand' => 'Duplicate submission medicine',
            'generic_name' => 'Duplicate submission generic',
            'dosage_mg' => 100,
            'stock_quantity' => 10,
            'unit_price' => 1.00,
        ]);
        $submission = [
            'submission_key' => '1df7c2d9-7171-47d8-a3e9-24387d6ff3dc',
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now(config('app.timezone'))->toDateString(),
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 4],
            ],
        ];

        $this->post(route('dispense-records.store'), $submission)
            ->assertRedirect(route('dispense-records.index'));
        $this->post(route('dispense-records.store'), $submission)
            ->assertRedirect(route('dispense-records.index'));

        $this->assertSame(6, $medicine->fresh()->stock_quantity);
        $this->assertSame(1, DispenseRecord::count());
        $this->assertSame(1, $medicine->stockMovements()->where('movement_type', 'dispense')->count());
    }

    public function test_medicine_index_includes_stock_movement_history_with_responsible_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-STOCK-HISTORY',
            'medicine_brand' => 'History medicine',
            'generic_name' => 'History generic',
            'dosage_mg' => 100,
            'stock_quantity' => 4,
            'unit_price' => 1.00,
        ]);
        app(\App\Services\DomainService::class)->adjustMedicineStock($medicine, [
            'direction' => 'in',
            'quantity' => 2,
            'reason' => 'supplier_delivery',
        ]);

        $this->get(route('medicines.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('medicines.data.0.stock_movements.0.movement_type', 'manual_in')
                ->where('medicines.data.0.stock_movements.0.user.name', $user->name)
            );
    }

    public function test_stock_movement_migration_backfills_existing_dispense_deductions(): void
    {
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-LEGACY-STOCK',
            'medicine_brand' => 'Legacy medicine',
            'generic_name' => 'Legacy generic',
            'dosage_mg' => 100,
            'stock_quantity' => 6,
            'unit_price' => 1.00,
        ]);
        $patient = Patient::create(['patient_name' => 'Legacy patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-LEGACY-STOCK',
            'doctor_name' => 'Legacy doctor',
        ]);
        $record = DispenseRecord::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now()->subDay()->toDateString(),
        ]);
        $item = $record->items()->create([
            'medicine_id' => $medicine->id,
            'quantity_dispensed' => 4,
            'unit_price' => '1.00',
            'total_price' => '4.00',
        ]);

        Schema::dropIfExists('stock_movements');
        $migration = require base_path('database/migrations/2026_12_07_000000_create_stock_movements_table.php');
        $migration->up();

        $movements = $medicine->stockMovements()->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame('opening', $movements[0]->movement_type);
        $this->assertSame(10, $movements[0]->new_balance);
        $this->assertSame('dispense', $movements[1]->movement_type);
        $this->assertSame(4, $movements[1]->quantity);
        $this->assertSame(10, $movements[1]->previous_balance);
        $this->assertSame(6, $movements[1]->new_balance);
        $this->assertSame($record->id, $movements[1]->dispense_record_id);
        $this->assertSame($item->id, $movements[1]->dispense_item_id);
    }

    public function test_medicine_duplicates_use_normalized_product_details_and_unique_skus(): void
    {
        $this->actingAs(User::factory()->create());

        $product = [
            'medicine_brand' => 'Brand A',
            'generic_name' => 'Losartan',
            'dosage_mg' => 50,
            'dosage_form' => 'Tablet',
            'unit_price' => 4.50,
        ];
        $createMedicine = function (string $sku, array $overrides = []) use ($product) {
            return $this->post('/medicines', [
                ...$product,
                ...$overrides,
                'medicine_sku' => $sku,
            ]);
        };

        $createMedicine('losartan-50')->assertRedirect(route('medicines.index'));
        $createMedicine('losartan-25', ['dosage_mg' => 25])
            ->assertRedirect(route('medicines.index'));
        $createMedicine('losartan-brand-b', ['medicine_brand' => 'Brand B'])
            ->assertRedirect(route('medicines.index'));
        $createMedicine('losartan-capsule', ['dosage_form' => 'Capsule'])
            ->assertRedirect(route('medicines.index'));

        $this->from('/medicines/create')->post('/medicines', [
            ...$product,
            'medicine_sku' => 'losartan-duplicate',
            'generic_name' => '  LOSARTAN ',
            'medicine_brand' => ' brand   a ',
            'dosage_form' => ' TABLET ',
        ])
            ->assertRedirect('/medicines/create')
            ->assertSessionHasErrors([
                'generic_name' => 'This medicine already exists with the same details.',
            ]);

        $this->from('/medicines/create')->post('/medicines', [
            ...$product,
            'medicine_sku' => 'LOSARTAN-50',
            'dosage_mg' => 75,
        ])
            ->assertRedirect('/medicines/create')
            ->assertSessionHasErrors('medicine_sku');

        $medicine = Medicine::where('medicine_sku', 'LOSARTAN-50')->firstOrFail();
        $editableProduct = $product;
        unset($editableProduct['stock_quantity']);
        $this->put(route('medicines.update', $medicine), [
            ...$editableProduct,
            'medicine_sku' => 'losartan-50',
            'generic_name' => ' LOSARTAN ',
            'medicine_brand' => ' BRAND   A ',
            'dosage_form' => ' TABLET ',
        ])->assertRedirect(route('medicines.index'));

        $this->from(route('medicines.edit', $medicine))->put(route('medicines.update', $medicine), [
            ...$editableProduct,
            'medicine_sku' => 'losartan-50',
            'dosage_mg' => 25,
        ])
            ->assertRedirect(route('medicines.edit', $medicine))
            ->assertSessionHasErrors([
                'generic_name' => 'This medicine already exists with the same details.',
            ]);
    }

    public function test_blank_brand_duplicates_are_checked_and_soft_deleted_details_are_ignored(): void
    {
        $this->actingAs(User::factory()->create());

        $product = [
            'medicine_brand' => '',
            'generic_name' => 'Metformin',
            'dosage_mg' => 500,
            'dosage_form' => 'Tablet',
            'unit_price' => 1.50,
        ];
        $this->post('/medicines', [
            ...$product,
            'medicine_sku' => 'METFORMIN-ONE',
        ])->assertRedirect(route('medicines.index'));

        $medicine = Medicine::where('medicine_sku', 'METFORMIN-ONE')->firstOrFail();

        $this->from('/medicines/create')->post('/medicines', [
            ...$product,
            'medicine_brand' => '   ',
            'medicine_sku' => 'METFORMIN-DUPLICATE',
        ])
            ->assertRedirect('/medicines/create')
            ->assertSessionHasErrors([
                'generic_name' => 'This medicine already exists with the same details.',
            ]);

        $medicine->delete();

        $this->post('/medicines', [
            ...$product,
            'medicine_sku' => 'METFORMIN-ACTIVE',
        ])->assertRedirect(route('medicines.index'));

        $this->assertSame(1, Medicine::count());
        $this->assertSame('', Medicine::firstOrFail()->medicine_brand);
    }

    public function test_medicine_price_must_be_between_zero_and_ten_thousand(): void
    {
        $this->actingAs(User::factory()->create());

        $medicineData = [
            'medicine_sku' => 'MED-PRICE',
            'medicine_brand' => 'Price validation medicine',
            'generic_name' => 'Generic medicine',
            'dosage_mg' => 100,
        ];

        foreach ([-0.01, 10000.01, 99999999999] as $price) {
            $this->from('/medicines/create')
                ->post('/medicines', [...$medicineData, 'unit_price' => $price])
                ->assertRedirect('/medicines/create')
                ->assertSessionHasErrors('unit_price');
        }

        $this->post('/medicines', [...$medicineData, 'unit_price' => 10000])
            ->assertRedirect(route('medicines.index'));

        $medicine = Medicine::firstOrFail();
        $this->assertSame(10000.0, (float) $medicine->unit_price);
        $editableMedicineData = $medicineData;
        unset($editableMedicineData['stock_quantity']);

        foreach ([-0.01, 10000.01, 99999999999] as $price) {
            $this->from(route('medicines.edit', $medicine))
                ->put(route('medicines.update', $medicine), [
                    ...$editableMedicineData,
                    'unit_price' => $price,
                ])
                ->assertRedirect(route('medicines.edit', $medicine))
                ->assertSessionHasErrors('unit_price');
        }

        $this->put(route('medicines.update', $medicine), [
            ...$editableMedicineData,
            'unit_price' => 0,
        ])->assertRedirect(route('medicines.index'));

        $this->assertSame(0.0, (float) $medicine->fresh()->unit_price);
    }

    public function test_medicine_stock_filters_counts_search_and_pagination_work_together(): void
    {
        $this->actingAs(User::factory()->create());
        config(['medicine.low_stock_threshold' => 10]);

        foreach ([11, 10, 1, 0, 20, 5, 0, 15, 12, 30, 40, 50] as $index => $stock) {
            Medicine::create([
                'medicine_sku' => sprintf('FILTER-%02d', $index + 1),
                'medicine_brand' => sprintf('Filter Medicine %02d', $index + 1),
                'generic_name' => 'Filter generic',
                'dosage_mg' => 100,
                'stock_quantity' => $stock,
                'unit_price' => 1.00,
            ]);
        }

        $this->get(route('medicines.index', ['search' => 'FILTER', 'stock_status' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stockCounts.all', 12)
                ->where('stockCounts.in_stock', 7)
                ->where('stockCounts.low_stock', 3)
                ->where('stockCounts.out_of_stock', 2)
                ->where('lowStockThreshold', 10)
            );

        $this->get(route('medicines.index', ['search' => 'FILTER', 'stock_status' => 'low_stock']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stockStatus', 'low_stock')
                ->where('medicines.total', 3)
                ->where('medicines.data.0.stock_quantity', 10)
                ->where('medicines.data.1.stock_quantity', 1)
                ->where('medicines.data.2.stock_quantity', 5)
            );

        $this->get(route('medicines.index', [
            'search' => 'FILTER',
            'stock_status' => 'out_of_stock',
            'page' => 1,
        ]))->assertInertia(fn (Assert $page) => $page
            ->where('stockStatus', 'out_of_stock')
            ->where('medicines.total', 2)
        );

        $this->get(route('medicines.index', [
            'search' => 'FILTER',
            'stock_status' => 'in_stock',
            'page' => 2,
        ]))->assertInertia(fn (Assert $page) => $page
            ->where('medicines.current_page', 2)
            ->where('medicines.total', 7)
            ->where('medicines.data', fn ($data) => count($data) === 2)
            ->where('medicines.links.2.url', fn ($url) => str_contains($url, 'stock_status=in_stock'))
        );
    }

    public function test_soft_deleting_medicine_preserves_dispensing_history(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Medicine History Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-MEDICINE-HISTORY',
            'doctor_name' => 'Medicine History Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-HISTORY',
            'medicine_brand' => 'Historical Medicine',
            'generic_name' => 'Historical generic',
            'dosage_mg' => 100,
            'stock_quantity' => 4,
            'unit_price' => 2.50,
        ]);
        $today = now(config('app.timezone'))->toDateString();
        $dispenseData = [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => $today,
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 1],
            ],
        ];

        $this->post(route('dispense-records.store'), $dispenseData)
            ->assertRedirect(route('dispense-records.index'));
        $record = DispenseRecord::firstOrFail();

        $this->delete(route('medicines.destroy', $medicine))
            ->assertRedirect(route('medicines.index'));

        $this->assertSoftDeleted('medicines', ['id' => $medicine->id]);
        $this->assertSame(3, Medicine::withTrashed()->findOrFail($medicine->id)->stock_quantity);

        $this->get(route('medicines.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('medicines.total', 0)
                ->where('stockCounts.all', 0)
            );

        $this->get(route('dispense-records.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('records.data.0.items.0.medicine.medicine_brand', 'Historical Medicine')
            );

        $this->get(route('dispense-records.edit', $record))
            ->assertInertia(fn (Assert $page) => $page
                ->where('medicines.0.deleted_at', fn ($deletedAt) => $deletedAt !== null)
            );

        $this->put(route('dispense-records.update', $record), $dispenseData)
            ->assertRedirect(route('dispense-records.index'));
        $this->assertSame(3, Medicine::withTrashed()->findOrFail($medicine->id)->stock_quantity);

        $this->from(route('dispense-records.create'))
            ->post(route('dispense-records.store'), $dispenseData)
            ->assertRedirect(route('dispense-records.create'))
            ->assertSessionHasErrors('items');
        $this->assertSame(1, DispenseRecord::count());
    }

    public function test_dispensing_creates_an_item_and_deducts_stock(): void
    {
        $this->actingAs(User::factory()->create());
        $today = now(config('app.timezone'))->toDateString();
        $patient = Patient::create(['patient_name' => 'Alex Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'dr-1001',
            'doctor_name' => 'Taylor Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-002',
            'medicine_brand' => 'Daily Tablet',
            'generic_name' => 'Generic tablet',
            'dosage_mg' => 100,
            'stock_quantity' => 10,
            'unit_price' => 2.50,
        ]);

        $this->get('/dispense-records/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dispense-records/form')
                ->has('patients', 1)
                ->has('doctors', 1)
                ->has('medicines', 1)
                ->where('minDispenseDate', $today)
            );

        $this->post('/dispense-records', [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => $today,
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 4],
            ],
        ])->assertRedirect(route('dispense-records.index'));

        $this->assertSame(6, $medicine->fresh()->stock_quantity);
        $record = DispenseRecord::with('items')->firstOrFail();
        $this->assertSame(10.0, (float) $record->items->first()->total_price);

        $this->get(route('dispense-records.edit', $record))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dispense-records/form')
                ->where('record.id', $record->id)
                ->has('record.items', 1)
            );

        $this->put(route('dispense-records.update', $record), [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => $today,
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 5],
            ],
        ])->assertRedirect(route('dispense-records.index'));

        $record->refresh()->load('items');
        $this->assertSame(5, $medicine->fresh()->stock_quantity);
        $this->assertSame(5, $record->items->first()->quantity_dispensed);
        $this->assertSame(
            ['dispense', 'reversal', 'dispense'],
            $medicine->stockMovements()->orderBy('id')->pluck('movement_type')->all(),
        );

        $this->put(route('dispense-records.update', $record), [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => $today,
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 5],
            ],
        ])->assertRedirect(route('dispense-records.index'));

        $this->assertSame(5, $medicine->fresh()->stock_quantity);
    }

    public function test_dispensing_more_than_available_stock_fails_without_changing_stock(): void
    {
        $this->actingAs(User::factory()->create());
        $today = now(config('app.timezone'))->toDateString();
        $patient = Patient::create(['patient_name' => 'Sam Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-1002',
            'doctor_name' => 'Jordan Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-003',
            'medicine_brand' => 'Limited Stock Tablet',
            'generic_name' => 'Generic tablet',
            'dosage_mg' => 100,
            'stock_quantity' => 3,
            'unit_price' => 1.25,
        ]);

        $this->from('/dispense-records/create')
            ->post('/dispense-records', [
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'dispense_date' => $today,
                'items' => [
                    ['medicine_id' => $medicine->id, 'quantity_dispensed' => 4],
                ],
            ])
            ->assertRedirect('/dispense-records/create')
            ->assertSessionHasErrors('items');

        $this->assertSame(3, $medicine->fresh()->stock_quantity);
        $this->assertSame(0, DispenseRecord::count());
    }

    public function test_dispensing_quantity_must_be_a_positive_integer_within_stock(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Quantity Validation Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-QUANTITY-VALIDATION',
            'doctor_name' => 'Quantity Validation Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-QUANTITY-VALIDATION',
            'medicine_brand' => 'Quantity Validation Medicine',
            'generic_name' => 'Generic medicine',
            'dosage_mg' => 100,
            'stock_quantity' => 42,
            'unit_price' => 4.50,
        ]);
        $dispenseDate = now(config('app.timezone'))->toDateString();
        $payload = [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => $dispenseDate,
        ];

        foreach ([0, -5, 1.5, '1e100'] as $quantity) {
            $this->postJson(route('dispense-records.store'), [
                ...$payload,
                'items' => [[
                    'medicine_id' => $medicine->id,
                    'quantity_dispensed' => $quantity,
                ]],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('items.0.quantity_dispensed');
        }

        $this->postJson(route('dispense-records.store'), [
            ...$payload,
            'items' => [[
                'medicine_id' => $medicine->id,
                'quantity_dispensed' => 43,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertSame(42, $medicine->fresh()->stock_quantity);
        $this->assertSame(0, DispenseRecord::count());

        $this->post(route('dispense-records.store'), [
            ...$payload,
            'items' => [[
                'medicine_id' => $medicine->id,
                'quantity_dispensed' => 42,
            ]],
        ])->assertRedirect(route('dispense-records.index'));

        $record = DispenseRecord::with('items')->firstOrFail();
        $this->assertSame('189.00', $record->items->first()->total_price);
        $this->assertSame(0, $medicine->fresh()->stock_quantity);
    }

    public function test_dispensing_date_is_limited_to_today_through_one_calendar_month(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 12:00:00', config('app.timezone')));
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Range Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-RANGE',
            'doctor_name' => 'Range Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-RANGE',
            'medicine_brand' => 'Range Medicine',
            'generic_name' => 'Generic medicine',
            'dosage_mg' => 100,
            'stock_quantity' => 10,
            'unit_price' => 1.00,
        ]);
        $validData = [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 1],
            ],
        ];

        $this->get(route('dispense-records.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('minDispenseDate', '2026-11-16')
                ->where('maxDispenseDate', '2026-12-16')
            );

        $this->post(route('dispense-records.store'), [
            ...$validData,
            'dispense_date' => '2026-11-16',
        ])->assertRedirect(route('dispense-records.index'));

        $record = DispenseRecord::firstOrFail();

        $this->post(route('dispense-records.store'), [
            ...$validData,
            'dispense_date' => '2026-12-16',
        ])->assertRedirect(route('dispense-records.index'));

        foreach (['2026-11-15', '2026-12-17'] as $date) {
            $this->from(route('dispense-records.create'))
                ->post(route('dispense-records.store'), [
                    ...$validData,
                    'dispense_date' => $date,
                ])
                ->assertRedirect(route('dispense-records.create'))
                ->assertSessionHasErrors('dispense_date');
        }

        $this->put(route('dispense-records.update', $record), [
            ...$validData,
            'dispense_date' => '2026-12-16',
        ])->assertRedirect(route('dispense-records.index'));

        foreach (['2026-11-15', '2026-12-17'] as $date) {
            $this->from(route('dispense-records.edit', $record))
                ->put(route('dispense-records.update', $record), [
                    ...$validData,
                    'dispense_date' => $date,
                ])
                ->assertRedirect(route('dispense-records.edit', $record))
                ->assertSessionHasErrors('dispense_date');
        }

        $this->assertSame('2026-12-16', $record->fresh()->dispense_date->toDateString());
        $this->assertSame(2, DispenseRecord::count());

        $this->travelTo(Carbon::parse('2026-11-17 12:00:00', config('app.timezone')));
        $this->get(route('dispense-records.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('minDispenseDate', '2026-11-17')
                ->where('maxDispenseDate', '2026-12-17')
            );
    }

    public function test_patients_and_doctors_can_be_created_and_updated_for_dispensing(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/patients', [
            'patient_name' => 'New Patient',
        ])->assertCreated()->assertJsonPath('patient.patient_name', 'New Patient');

        $patient = Patient::firstOrFail();
        $this->putJson("/patients/{$patient->id}", [
            'patient_name' => 'Updated Patient',
        ])->assertOk()->assertJsonPath('patient.patient_name', 'Updated Patient');

        $this->assertSame(1, Patient::count());
        $this->assertSame('Updated Patient', $patient->refresh()->patient_name);

        $this->postJson('/doctors', [
            'doctor_name' => 'Dr. New Doctor',
            'doctor_license_no' => 'lic-1001',
        ])->assertCreated()->assertJsonPath('doctor.doctor_license_no', 'LIC-1001');

        $doctor = Doctor::firstOrFail();
        $this->putJson("/doctors/{$doctor->id}", [
            'doctor_name' => 'Dr. Updated Doctor',
            'doctor_license_no' => 'lic-1002',
        ])->assertOk()->assertJsonPath('doctor.doctor_license_no', 'LIC-1002');

        $this->assertSame(1, Doctor::count());
        $this->assertSame('Dr. Updated Doctor', $doctor->refresh()->doctor_name);

        $this->postJson('/doctors', [
            'doctor_name' => 'Duplicate License Doctor',
            'doctor_license_no' => 'lic-1002',
        ])->assertUnprocessable()->assertJsonValidationErrors('doctor_license_no');
    }

    public function test_authenticated_users_can_soft_delete_a_patient_without_affecting_dispensing_history(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Archived Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-ARCHIVE-PATIENT',
            'doctor_name' => 'History Doctor',
        ]);
        $record = DispenseRecord::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now()->toDateString(),
        ]);

        $this->deleteJson(route('patients.destroy', $patient))
            ->assertOk()
            ->assertJsonPath('message', 'Patient deleted successfully.');

        $this->assertSoftDeleted('patients', ['id' => $patient->id]);
        $this->assertSame(0, Patient::count());
        $this->assertDatabaseHas('dispense_records', ['id' => $record->id, 'patient_id' => $patient->id]);
        $this->assertSame('Archived Patient', $record->fresh()->patient->patient_name);

        $this->get(route('dispense-records.create'))
            ->assertInertia(fn (Assert $page) => $page->has('patients', 0));
        $this->get(route('dispense-records.edit', $record))
            ->assertInertia(fn (Assert $page) => $page
                ->has('patients', 0)
            );
    }

    public function test_authenticated_users_can_soft_delete_a_doctor_without_affecting_dispensing_history(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'History Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-ARCHIVE-DOCTOR',
            'doctor_name' => 'Archived Doctor',
        ]);
        $record = DispenseRecord::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now()->toDateString(),
        ]);

        $this->deleteJson(route('doctors.destroy', $doctor))
            ->assertOk()
            ->assertJsonPath('message', 'Doctor deleted successfully.');

        $this->assertSoftDeleted('doctors', ['id' => $doctor->id]);
        $this->assertSame(0, Doctor::count());
        $this->assertDatabaseHas('dispense_records', ['id' => $record->id, 'doctor_id' => $doctor->id]);
        $this->assertSame('Archived Doctor', $record->fresh()->doctor->doctor_name);

        $this->get(route('dispense-records.create'))
            ->assertInertia(fn (Assert $page) => $page->has('doctors', 0));
        $this->get(route('dispense-records.edit', $record))
            ->assertInertia(fn (Assert $page) => $page
                ->has('doctors', 0)
            );
    }

    public function test_archived_patients_and_doctors_cannot_be_selected_for_dispensing(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Archived patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-ARCHIVED',
            'doctor_name' => 'Archived doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-ARCHIVED',
            'medicine_brand' => 'Archived validation medicine',
            'generic_name' => 'Generic medicine',
            'dosage_mg' => 100,
            'stock_quantity' => 5,
            'unit_price' => 1.00,
        ]);
        $record = DispenseRecord::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now()->toDateString(),
        ]);
        $patient->delete();
        $doctor->delete();

        $this->get(route('dispense-records.edit', $record))
            ->assertInertia(fn (Assert $page) => $page
                ->has('patients', 0)
                ->has('doctors', 0)
            );

        $data = [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'dispense_date' => now()->toDateString(),
            'items' => [
                ['medicine_id' => $medicine->id, 'quantity_dispensed' => 1],
            ],
        ];

        $this->from(route('dispense-records.create'))
            ->post(route('dispense-records.store'), $data)
            ->assertSessionHasErrors(['patient_id', 'doctor_id']);

        $this->from(route('dispense-records.edit', $record))
            ->put(route('dispense-records.update', $record), $data)
            ->assertSessionHasErrors(['patient_id', 'doctor_id']);
    }

    public function test_non_admin_users_can_delete_patients_and_doctors(): void
    {
        $this->actingAs(User::factory()->create());
        $patient = Patient::create(['patient_name' => 'Patient to Delete']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-NON-ADMIN',
            'doctor_name' => 'Non-admin Doctor',
        ]);

        $this->deleteJson(route('patients.destroy', $patient))
            ->assertOk()
            ->assertJsonPath('message', 'Patient deleted successfully.');
        $this->deleteJson(route('doctors.destroy', $doctor))
            ->assertOk()
            ->assertJsonPath('message', 'Doctor deleted successfully.');

        $this->deleteJson('/patients/999999')->assertNotFound();
        $this->deleteJson('/doctors/999999')->assertNotFound();
        $this->assertSoftDeleted('patients', ['id' => $patient->id]);
        $this->assertSoftDeleted('doctors', ['id' => $doctor->id]);
    }

    public function test_guests_cannot_delete_patients(): void
    {
        $patient = Patient::create(['patient_name' => 'Guest Protected Patient']);

        $this->deleteJson(route('patients.destroy', $patient))->assertUnauthorized();

        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'deleted_at' => null]);
    }

    public function test_guests_cannot_delete_doctors(): void
    {
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-GUEST-PROTECTED',
            'doctor_name' => 'Guest Protected Doctor',
        ]);

        $this->deleteJson(route('doctors.destroy', $doctor))->assertUnauthorized();

        $this->assertDatabaseHas('doctors', ['id' => $doctor->id, 'deleted_at' => null]);
    }

    public function test_patient_doctor_and_dispensing_pages_include_their_own_history_with_archived_labels(): void
    {
        $this->actingAs(User::factory()->create());

        $patient = Patient::create(['patient_name' => 'History Patient']);
        $archivedPatient = Patient::create(['patient_name' => 'Archived History Patient']);
        $doctor = Doctor::create([
            'doctor_license_no' => 'DR-HISTORY-ACTIVE',
            'doctor_name' => 'History Doctor',
        ]);
        $archivedDoctor = Doctor::create([
            'doctor_license_no' => 'DR-HISTORY-ARCHIVED',
            'doctor_name' => 'Archived History Doctor',
        ]);
        $medicine = Medicine::create([
            'medicine_sku' => 'MED-DETAIL-HISTORY',
            'medicine_brand' => 'History Brand',
            'generic_name' => 'History Generic',
            'dosage_mg' => 250,
            'dosage_form' => 'Tablet',
            'stock_quantity' => 20,
            'unit_price' => 3.50,
        ]);

        $createRecord = function (
            Patient $recordPatient,
            Doctor $recordDoctor,
            int $quantity,
            string $date,
        ) use ($medicine): DispenseRecord {
            $record = DispenseRecord::create([
                'patient_id' => $recordPatient->id,
                'doctor_id' => $recordDoctor->id,
                'dispense_date' => $date,
            ]);
            $record->items()->create([
                'medicine_id' => $medicine->id,
                'quantity_dispensed' => $quantity,
                'unit_price' => '3.50',
                'total_price' => number_format(3.50 * $quantity, 2, '.', ''),
            ]);

            return $record;
        };

        $patientRecord = $createRecord($patient, $doctor, 2, now()->subDays(2)->toDateString());
        $doctorRecord = $createRecord($archivedPatient, $doctor, 5, now()->subDay()->toDateString());
        $archivedDoctorRecord = $createRecord($patient, $archivedDoctor, 7, now()->toDateString());
        $archivedPatient->delete();
        $archivedDoctor->delete();
        $patientRecord->delete();

        $this->get(route('medicines.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('medicines.data.0.id', $medicine->id)
                ->has('medicines.data.0.dispense_items', 3)
                ->where('medicines.data.0.dispense_items.0.dispense_record.id', $archivedDoctorRecord->id)
                ->where('medicines.data.0.dispense_items.0.dispense_record.doctor.doctor_name', 'Archived History Doctor')
                ->where('medicines.data.0.dispense_items.0.quantity_dispensed', 7)
            );

        $medicine->delete();

        $this->get(route('patients.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('patients.data', 1)
                ->where('patients.data.0.id', $patient->id)
                ->has('patients.data.0.dispense_records', 2)
                ->where('patients.data.0.dispense_records.0.id', $archivedDoctorRecord->id)
                ->where('patients.data.0.dispense_records.0.doctor.doctor_name', 'Archived History Doctor')
                ->where('patients.data.0.dispense_records.0.items.0.medicine.medicine_brand', 'History Brand')
                ->where('patients.data.0.dispense_records.0.items.0.medicine.dosage_form', 'Tablet')
                ->where('patients.data.0.dispense_records.0.items.0.quantity_dispensed', 7)
            );

        $this->get(route('doctors.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('doctors.data', 1)
                ->where('doctors.data.0.id', $doctor->id)
                ->has('doctors.data.0.dispense_records', 2)
                ->where('doctors.data.0.dispense_records.0.id', $doctorRecord->id)
                ->where('doctors.data.0.dispense_records.0.patient.patient_name', 'Archived History Patient')
                ->where('doctors.data.0.dispense_records.1.id', $patientRecord->id)
                ->where('doctors.data.0.dispense_records.0.items.0.quantity_dispensed', 5)
            );

        $this->get(route('dispense-records.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('records.data', 2)
                ->where('records.data.0.id', $archivedDoctorRecord->id)
                ->where('records.data.0.patient.patient_name', 'History Patient')
                ->where('records.data.0.doctor.doctor_license_no', 'DR-HISTORY-ARCHIVED')
                ->where('records.data.0.items.0.medicine.medicine_brand', 'History Brand')
                ->where('records.data.0.items.0.unit_price', '3.50')
                ->where('records.data.0.items.0.total_price', '24.50')
                ->where('records.data.1.id', $doctorRecord->id)
            );
    }
}
