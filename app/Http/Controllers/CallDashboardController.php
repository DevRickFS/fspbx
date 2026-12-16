<?php

namespace App\Http\Controllers;

use App\Http\Requests\CallDashboardRequest;
use App\Services\CallDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CallDashboardController extends Controller
{
    public function __construct(protected CallDashboardService $callDashboardService) {}

    public function index(Request $request): Response|\Illuminate\Http\RedirectResponse
    {
        if (! userCheckPermission('call_dashboard_view')) {
            return redirect('/');
        }

        $domainUuid = (string) session('domain_uuid');
        [$start, $end, $timezone] = $this->callDashboardService->defaultPeriod($domainUuid);

        return Inertia::render('CallDashboard', [
            'startPeriod' => $start->toIso8601String(),
            'endPeriod' => $end->toIso8601String(),
            'timezone' => $timezone,
            'routes' => [
                'current_page' => route('call-dashboard.index'),
                'data_route' => route('call-dashboard.data'),
            ],
            'options' => $this->callDashboardService->filterOptions($domainUuid),
        ]);
    }

    public function data(CallDashboardRequest $request): JsonResponse
    {
        return response()->json(
            $this->callDashboardService->dashboard((string) session('domain_uuid'), $request->validated())
        );
    }
}
