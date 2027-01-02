<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('departments', 'sort_order')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->integer('sort_order')->default(0)->after('is_active');
                $table->boolean('is_pos_menu')->default(false)->after('sort_order');
                $table->boolean('is_system')->default(false)->after('is_pos_menu');
            });
        }

        if (! Schema::hasTable('inventory_categories')) {
            Schema::create('inventory_categories', function (Blueprint $table) {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name', 120);
                $table->string('department_code', 32)->nullable();
                $table->boolean('is_excise_applicable')->default(false);
                $table->string('default_unit', 24)->nullable();
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('measurement_units')) {
            Schema::create('measurement_units', function (Blueprint $table) {
                $table->id();
                $table->string('code', 24)->unique();
                $table->string('name', 80);
                $table->string('symbol', 20)->nullable();
                $table->unsignedTinyInteger('decimal_places')->default(2);
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tax_slabs')) {
            Schema::create('tax_slabs', function (Blueprint $table) {
                $table->id();
                $table->decimal('rate_percent', 5, 2)->unique();
                $table->string('label', 120);
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        $now = now();

        $departments = [
            ['code' => 'bar', 'name' => 'Bar & Lounge', 'sort_order' => 1, 'is_pos_menu' => true, 'is_system' => true],
            ['code' => 'food', 'name' => 'Food & Restaurant', 'sort_order' => 2, 'is_pos_menu' => true, 'is_system' => true],
            ['code' => 'accommodation', 'name' => 'Accommodation (Rooms)', 'sort_order' => 3, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'sports', 'name' => 'Sports & Fitness', 'sort_order' => 4, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'hall', 'name' => 'Halls & Events', 'sort_order' => 5, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'card_room', 'name' => 'Card Room', 'sort_order' => 6, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'membership', 'name' => 'Membership & Front Desk', 'sort_order' => 7, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'admin', 'name' => 'Administration', 'sort_order' => 8, 'is_pos_menu' => false, 'is_system' => true],
            ['code' => 'general', 'name' => 'General Clubhouse Services', 'sort_order' => 9, 'is_pos_menu' => false, 'is_system' => false],
            ['code' => 'consumables', 'name' => 'Clubhouse Amenities & Consumables', 'sort_order' => 10, 'is_pos_menu' => false, 'is_system' => false],
        ];

        foreach ($departments as $dept) {
            $exists = DB::table('departments')->where('code', $dept['code'])->exists();
            if ($exists) {
                DB::table('departments')->where('code', $dept['code'])->update([
                    'sort_order' => $dept['sort_order'],
                    'is_pos_menu' => $dept['is_pos_menu'],
                    'is_system' => $dept['is_system'],
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('departments')->insert([
                    'code' => $dept['code'],
                    'name' => $dept['name'],
                    'is_active' => true,
                    'sort_order' => $dept['sort_order'],
                    'is_pos_menu' => $dept['is_pos_menu'],
                    'is_system' => $dept['is_system'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $categories = [
            ['code' => 'liquor', 'name' => 'IMFL / Imported Spirits (Whisky, Brandy, Rum, Vodka)', 'department_code' => 'bar', 'is_excise_applicable' => true, 'default_unit' => 'ml', 'sort_order' => 1],
            ['code' => 'beer_wine', 'name' => 'Beer, Wine & Cider', 'department_code' => 'bar', 'is_excise_applicable' => true, 'default_unit' => 'bottle', 'sort_order' => 2],
            ['code' => 'beverages', 'name' => 'Non-Alcoholic Beverages & Mixers', 'department_code' => 'bar', 'is_excise_applicable' => false, 'default_unit' => 'can', 'sort_order' => 3],
            ['code' => 'tobacco', 'name' => 'Tobacco & Cigars', 'department_code' => 'bar', 'is_excise_applicable' => false, 'default_unit' => 'pcs', 'sort_order' => 4],
            ['code' => 'food_raw', 'name' => 'Kitchen Raw Ingredients', 'department_code' => 'food', 'is_excise_applicable' => false, 'default_unit' => 'kg', 'sort_order' => 5],
            ['code' => 'consumables', 'name' => 'General Club Supplies / Amenities', 'department_code' => 'consumables', 'is_excise_applicable' => false, 'default_unit' => 'pcs', 'sort_order' => 6],
            ['code' => 'rooms', 'name' => 'Rooms & Linen Consumables', 'department_code' => 'accommodation', 'is_excise_applicable' => false, 'default_unit' => 'pcs', 'sort_order' => 7],
            ['code' => 'sports', 'name' => 'Sports & Court Consumables', 'department_code' => 'sports', 'is_excise_applicable' => false, 'default_unit' => 'pcs', 'sort_order' => 8],
            ['code' => 'halls', 'name' => 'Hall & Banquet Supplies', 'department_code' => 'hall', 'is_excise_applicable' => false, 'default_unit' => 'pcs', 'sort_order' => 9],
        ];

        foreach ($categories as $cat) {
            DB::table('inventory_categories')->insertOrIgnore([
                ...$cat,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $units = [
            ['code' => 'ml', 'name' => 'Milliliters (ml) — Spirits & Draft', 'symbol' => 'ml', 'decimal_places' => 0, 'sort_order' => 1],
            ['code' => 'bottle', 'name' => 'Bottles (Units) — Wine, Spirits, Champagne', 'symbol' => 'btl', 'decimal_places' => 2, 'sort_order' => 2],
            ['code' => 'can', 'name' => 'Cans (Units) — Beer, Soda, Tonics', 'symbol' => 'can', 'decimal_places' => 0, 'sort_order' => 3],
            ['code' => 'pcs', 'name' => 'Pieces / Packets', 'symbol' => 'pcs', 'decimal_places' => 2, 'sort_order' => 4],
            ['code' => 'kg', 'name' => 'Kilograms (kg)', 'symbol' => 'kg', 'decimal_places' => 3, 'sort_order' => 5],
            ['code' => 'gram', 'name' => 'Grams (g)', 'symbol' => 'g', 'decimal_places' => 2, 'sort_order' => 6],
            ['code' => 'litre', 'name' => 'Litres (L)', 'symbol' => 'L', 'decimal_places' => 3, 'sort_order' => 7],
            ['code' => 'portion', 'name' => 'Standard Portions', 'symbol' => 'portion', 'decimal_places' => 2, 'sort_order' => 8],
            ['code' => 'box', 'name' => 'Boxes / Cases', 'symbol' => 'box', 'decimal_places' => 2, 'sort_order' => 9],
            ['code' => 'pack', 'name' => 'Packs / Bundles', 'symbol' => 'pack', 'decimal_places' => 2, 'sort_order' => 10],
        ];

        foreach ($units as $unit) {
            DB::table('measurement_units')->insertOrIgnore([
                ...$unit,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $slabs = [
            ['rate_percent' => 0.00, 'label' => '0% (Nil / Exempted / Member Subscriptions)', 'sort_order' => 1],
            ['rate_percent' => 5.00, 'label' => '5% (Restaurant Food Services)', 'sort_order' => 2],
            ['rate_percent' => 12.00, 'label' => '12% (Accommodation / Standard Services)', 'sort_order' => 3],
            ['rate_percent' => 18.00, 'label' => '18% (Standard Club Services / Bar Pegs / Guest Passes)', 'sort_order' => 4],
            ['rate_percent' => 28.00, 'label' => '28% (Luxury / Specific Goods)', 'sort_order' => 5],
        ];

        foreach ($slabs as $slab) {
            DB::table('tax_slabs')->insertOrIgnore([
                ...$slab,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_slabs');
        Schema::dropIfExists('measurement_units');
        Schema::dropIfExists('inventory_categories');

        if (Schema::hasColumn('departments', 'sort_order')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->dropColumn(['sort_order', 'is_pos_menu', 'is_system']);
            });
        }
    }
};
