<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\Vehicle;
use App\Models\WebsiteExtra;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Demo data for the public website (local / staging only):
 *   php artisan db:seed --class=WebsiteDemoSeeder
 *
 * Publishes the active agencies and up to 6 active vehicles per agency, and
 * fills the missing website fields. Values already entered are never overwritten.
 */
class WebsiteDemoSeeder extends Seeder
{
    private const CITIES = [
        'casablanca' => [33.5731104, -7.5898434, 'Aéroport Mohammed V', 'مطار محمد الخامس', 'Mohammed V Airport'],
        'marrakech'  => [31.6294723, -7.9810845, 'Aéroport Marrakech-Ménara', 'مطار مراكش المنارة', 'Marrakech Menara Airport'],
        'tanger'     => [35.7594651, -5.8339543, 'Aéroport Tanger Ibn Battouta', 'مطار طنجة ابن بطوطة', 'Tangier Ibn Battouta Airport'],
        'larache'    => [35.1932137, -6.1556768, 'Aéroport Tanger Ibn Battouta', 'مطار طنجة ابن بطوطة', 'Tangier Ibn Battouta Airport'],
        'rabat'      => [34.0208840, -6.8416500, 'Aéroport Rabat-Salé', 'مطار الرباط سلا', 'Rabat-Salé Airport'],
        'agadir'     => [30.4277547, -9.5981072, 'Aéroport Agadir Al Massira', 'مطار أكادير المسيرة', 'Agadir Al Massira Airport'],
        'fes'        => [34.0181246, -5.0078451, 'Aéroport Fès-Saïss', 'مطار فاس سايس', 'Fes-Saiss Airport'],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('WebsiteDemoSeeder ignoré en production.');
            return;
        }

        $this->seedExtras();

        Agency::where('is_active', true)->each(function (Agency $agency) {
            $this->publishAgency($agency);

            Vehicle::where('agency_id', $agency->id)
                ->where('is_active', true)
                ->orderBy('created_at')
                ->limit(6)
                ->get()
                ->each(fn (Vehicle $vehicle, int $index) => $this->publishVehicle($vehicle, $index));
        });
    }

    private function seedExtras(): void
    {
        $extras = [
            ['code' => 'additional_driver', 'pricing' => 'per_day',    'price' => 50,  'max_quantity' => 2, 'label' => ['fr' => 'Conducteur supplémentaire', 'ar' => 'سائق إضافي', 'en' => 'Additional driver']],
            ['code' => 'child_seat',        'pricing' => 'per_day',    'price' => 30,  'max_quantity' => 2, 'label' => ['fr' => 'Siège enfant', 'ar' => 'مقعد أطفال', 'en' => 'Child seat']],
            ['code' => 'booster_seat',      'pricing' => 'per_day',    'price' => 20,  'max_quantity' => 2, 'label' => ['fr' => 'Rehausseur', 'ar' => 'مقعد رافع', 'en' => 'Booster seat']],
            ['code' => 'gps',               'pricing' => 'per_day',    'price' => 40,  'max_quantity' => 1, 'label' => ['fr' => 'GPS', 'ar' => 'جهاز تحديد المواقع', 'en' => 'GPS']],
            ['code' => 'full_insurance',    'pricing' => 'per_day',    'price' => 120, 'max_quantity' => 1, 'label' => ['fr' => 'Assurance tous risques', 'ar' => 'تأمين شامل', 'en' => 'Full insurance']],
            ['code' => 'full_tank',         'pricing' => 'per_rental', 'price' => 500, 'max_quantity' => 1, 'label' => ['fr' => 'Plein de carburant', 'ar' => 'خزان وقود ممتلئ', 'en' => 'Full tank']],
        ];

        foreach ($extras as $order => $extra) {
            WebsiteExtra::firstOrCreate(['code' => $extra['code']], $extra + ['sort_order' => $order, 'is_active' => true]);
        }
    }

    private function publishAgency(Agency $agency): void
    {
        $city = self::CITIES[Str::slug((string) $agency->city)] ?? self::CITIES['casablanca'];

        $agency->fill(array_filter([
            'latitude'            => $agency->latitude ?? $city[0],
            'longitude'           => $agency->longitude ?? $city[1],
            'whatsapp'            => $agency->whatsapp ?? $agency->phone,
            'opening_hours'       => $agency->opening_hours ?? $this->defaultOpeningHours(),
            'services'            => $agency->services ?? ['airport_delivery', 'hotel_delivery', 'one_way'],
            'website_description' => $agency->website_description ?? [
                'fr' => "Notre agence de {$agency->city} vous accueille pour la location de voitures récentes, avec livraison possible à l'aéroport et à votre hôtel.",
                'ar' => "تستقبلكم وكالتنا في {$agency->city} لكراء سيارات حديثة، مع إمكانية التوصيل إلى المطار والفندق.",
                'en' => "Our {$agency->city} agency offers recent rental cars, with delivery available to the airport and your hotel.",
            ],
        ], fn ($value) => $value !== null));
        $agency->show_on_website = true;
        $agency->save();

        if (! $agency->pickupPoints()->exists()) {
            $agency->pickupPoints()->create([
                'name' => ['fr' => $city[2], 'ar' => $city[3], 'en' => $city[4]],
                'type' => 'airport',
            ]);
            $agency->pickupPoints()->create([
                'name'       => ['fr' => 'Livraison à votre hôtel', 'ar' => 'التوصيل إلى فندقك', 'en' => 'Delivery to your hotel'],
                'type'       => 'hotel',
                'sort_order' => 1,
            ]);
        }
    }

    private function publishVehicle(Vehicle $vehicle, int $index): void
    {
        $name = trim("{$vehicle->brand} {$vehicle->model}");

        $vehicle->website_title             ??= ['fr' => $name, 'ar' => $name, 'en' => $name];
        $vehicle->website_short_description ??= [
            'fr' => "{$name} {$vehicle->year}, idéale pour vos déplacements en ville comme sur la route.",
            'ar' => "{$name} {$vehicle->year}، مثالية لتنقلاتكم داخل المدينة وعلى الطريق.",
            'en' => "{$name} {$vehicle->year}, ideal for city trips and long drives alike.",
        ];
        $vehicle->website_long_description  ??= [
            'fr' => "Profitez d'une {$name} récente et entretenue : climatisation, confort et consommation maîtrisée.",
            'ar' => "استمتعوا بسيارة {$name} حديثة ومصانة: تكييف وراحة واستهلاك معتدل للوقود.",
            'en' => "Enjoy a recent, well-maintained {$name}: air conditioning, comfort and efficient fuel use.",
        ];
        $vehicle->doors         ??= in_array($vehicle->category, ['van', 'suv'], true) ? 5 : 4;
        $vehicle->luggage_large ??= in_array($vehicle->category, ['van', 'suv'], true) ? 3 : 2;
        $vehicle->luggage_small ??= 2;
        $vehicle->features      ??= ['bluetooth', 'usb', 'abs', 'airbags'];
        $vehicle->show_on_website      = true;
        $vehicle->website_featured     = $vehicle->website_featured || $index < 2;
        $vehicle->website_sort_order   = $index;
        $vehicle->website_published_at ??= now();
        $vehicle->save();
    }

    private function defaultOpeningHours(): array
    {
        $day = [['open' => '08:30', 'close' => '19:30']];

        return [
            'monday' => $day, 'tuesday' => $day, 'wednesday' => $day, 'thursday' => $day,
            'friday' => $day, 'saturday' => [['open' => '09:00', 'close' => '18:00']],
            'sunday' => [['open' => '10:00', 'close' => '14:00']],
        ];
    }
}
