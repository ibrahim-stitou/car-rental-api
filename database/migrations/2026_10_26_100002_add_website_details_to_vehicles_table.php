<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Public website sheet of a vehicle. Translatable texts are JSON {fr, ar, en}.
     * The legacy plain-text `website_description` column is kept untouched (the
     * current admin form still writes it) and copied into `website_long_description.fr`.
     * Rental conditions are nullable: null means "use the global rental conditions".
     */
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('website_slug')->nullable()->unique()->after('show_on_website');
            $table->json('website_title')->nullable()->after('website_slug');
            $table->json('website_short_description')->nullable()->after('website_title');
            $table->json('website_long_description')->nullable()->after('website_short_description');
            $table->unsignedTinyInteger('doors')->nullable()->after('seats');
            $table->unsignedTinyInteger('luggage_large')->nullable()->after('doors');
            $table->unsignedTinyInteger('luggage_small')->nullable()->after('luggage_large');
            $table->boolean('has_ac')->default(true)->after('luggage_small');
            $table->json('features')->nullable()->after('has_ac');
            $table->boolean('website_featured')->default(false)->after('website_price_override');
            $table->unsignedInteger('website_sort_order')->default(0)->after('website_featured');
            $table->timestamp('website_published_at')->nullable()->after('website_sort_order');
            $table->unsignedTinyInteger('min_driver_age')->nullable()->after('website_published_at');
            $table->unsignedTinyInteger('min_license_years')->nullable()->after('min_driver_age');
            $table->enum('mileage_policy', ['unlimited', 'limited'])->nullable()->after('min_license_years');
            $table->unsignedInteger('mileage_limit_per_day')->nullable()->after('mileage_policy');
            $table->decimal('website_deposit_amount', 10, 2)->nullable()->after('mileage_limit_per_day');
            $table->index('website_featured');
        });

        // The slug never contains the registration number (not public data)
        $used     = [];
        $vehicles = DB::table('vehicles')->orderBy('created_at')
            ->get(['id', 'brand', 'model', 'year', 'website_description', 'show_on_website']);

        foreach ($vehicles as $vehicle) {
            $base = Str::slug("{$vehicle->brand} {$vehicle->model} {$vehicle->year}") ?: 'vehicule';
            $slug = $base;
            $i    = 2;
            while (in_array($slug, $used, true)) {
                $slug = $base . '-' . $i++;
            }
            $used[] = $slug;

            $update = ['website_slug' => $slug];
            if (filled($vehicle->website_description)) {
                $update['website_long_description'] = json_encode(['fr' => $vehicle->website_description], JSON_UNESCAPED_UNICODE);
            }
            if ($vehicle->show_on_website) {
                $update['website_published_at'] = now();
            }
            DB::table('vehicles')->where('id', $vehicle->id)->update($update);
        }
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropIndex(['website_featured']);
            $table->dropUnique(['website_slug']);
            $table->dropColumn([
                'website_slug', 'website_title', 'website_short_description', 'website_long_description',
                'doors', 'luggage_large', 'luggage_small', 'has_ac', 'features',
                'website_featured', 'website_sort_order', 'website_published_at',
                'min_driver_age', 'min_license_years', 'mileage_policy', 'mileage_limit_per_day',
                'website_deposit_amount',
            ]);
        });
    }
};
