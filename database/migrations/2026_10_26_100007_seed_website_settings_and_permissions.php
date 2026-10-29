<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    private const PERMISSIONS = [
        'view-website-requests'   => 'Voir les demandes de réservation du site',
        'handle-website-requests' => 'Traiter les demandes du site (contacter, accepter, refuser)',
        'manage-website-catalog'  => 'Gérer les véhicules et agences publiés sur le site',
        'manage-website-content'  => 'Gérer le contenu et les paramètres du site',
    ];

    public function up(): void
    {
        // Global rental conditions, editable from the admin, overridable per vehicle.
        // Translatable texts are JSON {fr, ar, en}.
        $settings = [
            ['group' => 'rental_conditions', 'key' => 'min_driver_age',        'type' => 'integer', 'label' => 'Âge minimum du conducteur',            'value' => '21'],
            ['group' => 'rental_conditions', 'key' => 'min_license_years',     'type' => 'integer', 'label' => 'Ancienneté minimum du permis (ans)',   'value' => '2'],
            ['group' => 'rental_conditions', 'key' => 'default_deposit_amount', 'type' => 'integer', 'label' => 'Caution par défaut (MAD)',            'value' => '5000'],
            ['group' => 'rental_conditions', 'key' => 'mileage_policy',        'type' => 'string',  'label' => 'Kilométrage (unlimited / limited)',    'value' => 'unlimited'],
            ['group' => 'rental_conditions', 'key' => 'mileage_limit_per_day', 'type' => 'integer', 'label' => 'Kilométrage inclus par jour',          'value' => '0'],
            ['group' => 'rental_conditions', 'key' => 'required_documents',    'type' => 'json',    'label' => 'Documents requis',                     'value' => json_encode([
                'fr' => "Permis de conduire valide, CIN ou passeport, carte bancaire ou espèces pour la caution.",
                'ar' => "رخصة سياقة سارية المفعول، بطاقة التعريف الوطنية أو جواز السفر، بطاقة بنكية أو نقدًا للضمان.",
                'en' => "Valid driving licence, national ID card or passport, credit card or cash for the deposit.",
            ], JSON_UNESCAPED_UNICODE)],
            ['group' => 'rental_conditions', 'key' => 'fuel_policy',           'type' => 'json',    'label' => 'Politique carburant',                  'value' => json_encode([
                'fr' => "Le véhicule est rendu avec le même niveau de carburant qu'au départ.",
                'ar' => "تُعاد السيارة بنفس مستوى الوقود عند الاستلام.",
                'en' => "The vehicle is returned with the same fuel level as at pickup.",
            ], JSON_UNESCAPED_UNICODE)],
            ['group' => 'rental_conditions', 'key' => 'additional_terms',      'type' => 'json',    'label' => 'Conditions complémentaires',           'value' => json_encode(['fr' => '', 'ar' => '', 'en' => ''])],

            // Website notices (decisions of 2026-10-26)
            ['group' => 'website', 'key' => 'response_time_text',   'type' => 'json', 'label' => 'Délai de réponse affiché',          'value' => json_encode([
                'fr' => 'Un conseiller vous contacte sous 2 h ouvrées.',
                'ar' => 'سيتصل بك أحد مستشارينا خلال ساعتين من أوقات العمل.',
                'en' => 'An advisor will contact you within 2 business hours.',
            ], JSON_UNESCAPED_UNICODE)],
            ['group' => 'website', 'key' => 'delivery_fee_notice',  'type' => 'json', 'label' => 'Mention frais de livraison',        'value' => json_encode([
                'fr' => 'Des frais de livraison peuvent s\'appliquer.',
                'ar' => 'قد يتم تطبيق رسوم التوصيل.',
                'en' => 'Delivery fees may apply.',
            ], JSON_UNESCAPED_UNICODE)],
            ['group' => 'website', 'key' => 'one_way_fee_notice',   'type' => 'json', 'label' => 'Mention frais retour autre agence', 'value' => json_encode([
                'fr' => 'Le retour dans une autre agence peut entraîner des frais supplémentaires.',
                'ar' => 'قد يترتب على إرجاع السيارة في وكالة أخرى رسوم إضافية.',
                'en' => 'Returning the car to another agency may incur additional fees.',
            ], JSON_UNESCAPED_UNICODE)],
        ];

        // firstOrCreate: never overwrite a value already edited in the admin
        foreach ($settings as $setting) {
            Setting::firstOrCreate(['group' => $setting['group'], 'key' => $setting['key']], $setting);
        }
        Cache::forget('app_settings');

        foreach (self::PERMISSIONS as $name => $label) {
            Permission::updateOrCreate(
                ['name' => $name, 'guard_name' => 'api'],
                ['label' => $label, 'module' => 'Site web']
            );
        }

        $newPermissions = Permission::where('guard_name', 'api')->whereIn('name', array_keys(self::PERMISSIONS))->get();

        foreach (['super-admin', 'admin'] as $roleName) {
            Role::where('name', $roleName)->where('guard_name', 'api')->first()?->givePermissionTo($newPermissions);
        }

        // Roles that already manage the website keep an equivalent access
        Role::where('guard_name', 'api')
            ->whereHas('permissions', fn ($q) => $q->where('name', 'manage-website'))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($newPermissions));

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', array_keys(self::PERMISSIONS))->delete();
        Setting::where('group', 'rental_conditions')->delete();
        Setting::where('group', 'website')
            ->whereIn('key', ['response_time_text', 'delivery_fee_notice', 'one_way_fee_notice'])
            ->delete();
        Cache::forget('app_settings');
    }
};
