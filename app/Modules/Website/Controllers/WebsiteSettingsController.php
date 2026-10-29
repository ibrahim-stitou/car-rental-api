<?php

namespace App\Modules\Website\Controllers;

use App\Core\Http\Controllers\BaseController;
use App\Models\WebsiteExtra;
use App\Modules\Website\Services\WebsiteSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Website content, global rental conditions and rentable extras.
 */
class WebsiteSettingsController extends BaseController
{
    public function __construct(protected WebsiteSettingsService $service) {}

    // ─── Content ────────────────────────────────────────────────────────────

    public function content(): JsonResponse
    {
        return $this->success($this->service->content());
    }

    /**
     * @OA\Put(path="/website/content", summary="Modifier le contenu du site (textes FR/AR/EN, contacts, SEO, options)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function updateContent(Request $request): JsonResponse
    {
        $translatable = ['title', 'subtitle', 'hero_description', 'about_title', 'about_description', 'meta_description',
            'response_time_text', 'delivery_fee_notice', 'one_way_fee_notice'];

        $rules = [
            'contact_email'   => 'nullable|email|max:200',
            'contact_phone'   => 'nullable|string|max:30',
            'contact_address' => 'nullable|string|max:255',
            'whatsapp_number' => 'nullable|string|max:30',
            'facebook_url'    => 'nullable|url|max:255',
            'instagram_url'   => 'nullable|url|max:255',
            'twitter_url'     => 'nullable|url|max:255',
            'meta_keywords'   => 'nullable|string|max:500',
            'primary_color'   => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'booking_enabled' => 'nullable|boolean',
            'show_prices'     => 'nullable|boolean',
        ];
        foreach ($translatable as $key) {
            $rules[$key]        = 'nullable|array:fr,ar,en';
            $rules["{$key}.*"]  = 'nullable|string|max:3000';
        }

        $data = $request->validate($rules);
        foreach (['booking_enabled', 'show_prices'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = (bool) $data[$flag];
            }
        }

        return $this->success($this->service->updateContent($data), 'Contenu du site enregistré');
    }

    // ─── Rental conditions ──────────────────────────────────────────────────

    public function conditions(): JsonResponse
    {
        return $this->success($this->service->conditions());
    }

    /**
     * @OA\Put(path="/website/conditions", summary="Modifier les conditions de location globales", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function updateConditions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'min_driver_age'         => 'sometimes|required|integer|min:18|max:99',
            'min_license_years'      => 'sometimes|required|integer|min:0|max:50',
            'default_deposit_amount' => 'sometimes|required|integer|min:0',
            'mileage_policy'         => 'sometimes|required|in:unlimited,limited',
            'mileage_limit_per_day'  => 'sometimes|nullable|integer|min:0',
            'required_documents'     => 'sometimes|array:fr,ar,en',
            'required_documents.*'   => 'nullable|string|max:2000',
            'fuel_policy'            => 'sometimes|array:fr,ar,en',
            'fuel_policy.*'          => 'nullable|string|max:2000',
            'additional_terms'       => 'sometimes|array:fr,ar,en',
            'additional_terms.*'     => 'nullable|string|max:5000',
        ]);

        foreach (['min_driver_age', 'min_license_years', 'default_deposit_amount', 'mileage_limit_per_day'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        return $this->success($this->service->updateConditions($data), 'Conditions de location enregistrées');
    }

    // ─── Extras ─────────────────────────────────────────────────────────────

    public function extras(): JsonResponse
    {
        return $this->success(WebsiteExtra::orderBy('sort_order')->orderBy('code')->get());
    }

    public function storeExtra(Request $request): JsonResponse
    {
        return $this->created($this->service->saveExtra($this->extraData($request)), 'Option ajoutée');
    }

    public function updateExtra(Request $request, string $id): JsonResponse
    {
        $extra = WebsiteExtra::findOrFail($id);

        return $this->success($this->service->saveExtra($this->extraData($request, $extra), $extra), 'Option modifiée');
    }

    public function destroyExtra(string $id): JsonResponse
    {
        $this->service->deleteExtra(WebsiteExtra::findOrFail($id));

        return $this->success(null, 'Option supprimée');
    }

    private function extraData(Request $request, ?WebsiteExtra $extra = null): array
    {
        $required = $extra ? 'sometimes|required' : 'required';

        return $request->validate([
            'code'          => [$extra ? 'sometimes' : 'required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', Rule::unique('website_extras', 'code')->ignore($extra?->id)],
            'label'         => "{$required}|array:fr,ar,en",
            'label.fr'      => "{$required}|string|max:100",
            'label.ar'      => 'nullable|string|max:100',
            'label.en'      => 'nullable|string|max:100',
            'description'   => 'nullable|array:fr,ar,en',
            'description.*' => 'nullable|string|max:500',
            'pricing'       => "{$required}|in:per_day,per_rental",
            'price'         => "{$required}|numeric|min:0",
            'max_quantity'  => 'nullable|integer|min:1|max:10',
            'is_active'     => 'nullable|boolean',
            'sort_order'    => 'nullable|integer|min:0',
        ]);
    }
}
