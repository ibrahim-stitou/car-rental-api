<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Public website presentation of an agency: slug, map position, opening
     * hours, contact shortcuts and a translatable description ({fr, ar, en}).
     * Fiscal and bank fields are never exposed publicly.
     */
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->string('slug')->nullable()->unique()->after('name');
            $table->boolean('show_on_website')->default(false)->after('is_active');
            $table->json('website_description')->nullable()->after('show_on_website');
            $table->decimal('latitude', 10, 7)->nullable()->after('website_description');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->string('google_maps_url', 500)->nullable()->after('longitude');
            $table->string('whatsapp', 30)->nullable()->after('google_maps_url');
            $table->json('opening_hours')->nullable()->after('whatsapp');
            $table->json('services')->nullable()->after('opening_hours');
            $table->unsignedInteger('website_sort_order')->default(0)->after('services');
            $table->index('show_on_website');
        });

        // Backfill unique slugs for existing agencies (soft-deleted ones included)
        $used = [];
        foreach (DB::table('agencies')->orderBy('created_at')->get(['id', 'name', 'city']) as $agency) {
            $base = Str::slug(trim($agency->name . ' ' . ($agency->city ?? ''))) ?: 'agence';
            $slug = $base;
            $i    = 2;
            while (in_array($slug, $used, true)) {
                $slug = $base . '-' . $i++;
            }
            $used[] = $slug;
            DB::table('agencies')->where('id', $agency->id)->update(['slug' => $slug]);
        }
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropIndex(['show_on_website']);
            $table->dropUnique(['slug']);
            $table->dropColumn([
                'slug', 'show_on_website', 'website_description', 'latitude', 'longitude',
                'google_maps_url', 'whatsapp', 'opening_hours', 'services', 'website_sort_order',
            ]);
        });
    }
};
