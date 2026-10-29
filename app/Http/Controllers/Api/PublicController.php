<?php

namespace App\Http\Controllers\Api;

use App\Core\Http\Controllers\BaseController;
use App\Modules\Setting\Services\SettingService;
use Illuminate\Http\JsonResponse;

/**
 * Vehicles, agencies and reservation requests of the public website are
 * served by App\Modules\Website\Controllers\PublicWebsiteController.
 */
class PublicController extends BaseController
{
    public function __construct(
        protected SettingService $settingService,
    ) {}

    /**
     * @OA\Get(path="/public/company", summary="Informations publiques de la société", tags={"Public"},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function company(): JsonResponse
    {
        return $this->success($this->settingService->getPublicSettings());
    }
}
