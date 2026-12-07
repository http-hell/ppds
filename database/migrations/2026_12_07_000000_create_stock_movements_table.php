<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medicine_id')->constrained()->restrictOnDelete();
            $table->foreignId('dispense_record_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dispense_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('movement_type', 32);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('previous_balance');
            $table->unsignedInteger('new_balance');
            $table->string('reason', 255);
            $table->timestamps();

            $table->index(['medicine_id', 'created_at']);
            $table->unique(['dispense_item_id', 'movement_type']);
        });

        foreach (DB::table('medicines')->orderBy('id')->get() as $medicine) {
            $dispenses = DB::table('dispense_items')
                ->join('dispense_records', 'dispense_records.id', '=', 'dispense_items.dispense_record_id')
                ->where('dispense_items.medicine_id', $medicine->id)
                ->orderBy('dispense_records.dispense_date')
                ->orderBy('dispense_records.id')
                ->orderBy('dispense_items.id')
                ->get([
                    'dispense_items.id as dispense_item_id',
                    'dispense_items.quantity_dispensed',
                    'dispense_records.id as dispense_record_id',
                    'dispense_records.dispense_date',
                ]);
            $runningBalance = (int) $medicine->stock_quantity + $dispenses->sum('quantity_dispensed');
            $firstMovementDate = $dispenses->first()?->dispense_date ?? now();

            if ($runningBalance > 0) {
                DB::table('stock_movements')->insert([
                    'medicine_id' => $medicine->id,
                    'movement_type' => 'opening',
                    'quantity' => $runningBalance,
                    'previous_balance' => 0,
                    'new_balance' => $runningBalance,
                    'reason' => 'Opening balance reconstructed from existing stock and dispense history',
                    'created_at' => $firstMovementDate,
                    'updated_at' => $firstMovementDate,
                ]);
            }

            foreach ($dispenses as $dispense) {
                $previousBalance = $runningBalance;
                $runningBalance -= (int) $dispense->quantity_dispensed;

                DB::table('stock_movements')->insert([
                    'medicine_id' => $medicine->id,
                    'dispense_record_id' => $dispense->dispense_record_id,
                    'dispense_item_id' => $dispense->dispense_item_id,
                    'movement_type' => 'dispense',
                    'quantity' => $dispense->quantity_dispensed,
                    'previous_balance' => $previousBalance,
                    'new_balance' => $runningBalance,
                    'reason' => "Dispensed on record #{$dispense->dispense_record_id}",
                    'created_at' => $dispense->dispense_date,
                    'updated_at' => $dispense->dispense_date,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
