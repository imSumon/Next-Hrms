<?php

namespace App\Http\Controllers;

use App\Models\PayrollPolicyVersion;
use App\Payroll\Calculation\CalculationBasis;
use App\Payroll\Policy\PayrollPolicyRegistry;
use App\Tenancy\CompanyContext;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * PAY-M2A-S2: company payroll policy versions for the active company. Routes
 * require auth, RequireCompanyContext and the manage_payroll_policy grant for
 * reads and writes. The company always comes from the trusted CompanyContext.
 * Mutations read the JSON body only and refuse query parameters; each is one
 * PayrollPolicyRegistry call, which owns the transaction, locks, audit and
 * safe error translation.
 */
class PayrollPolicyController extends Controller
{
    /** HR-facing labels (decision document section 28.8). */
    private const BASIS_LABELS = [
        'calendar_days' => 'Actual calendar days',
        'fixed_30' => '30-day month (payable days)',
    ];

    public function __construct(private PayrollPolicyRegistry $registry) {}

    public function jsonIndex(Request $request, CompanyContext $context): JsonResponse
    {
        $this->refuseQuery($request);

        return response()->json([
            'calculation_bases' => array_map(fn (CalculationBasis $basis): array => [
                'value' => $basis->value,
                'label' => self::BASIS_LABELS[$basis->value],
                'default_for_new_drafts' => $basis === CalculationBasis::CalendarDays,
            ], CalculationBasis::cases()),
            'data' => $this->registry->versions($context->companyId)->map(fn (PayrollPolicyVersion $version): array => $this->row($version))->values()->all(),
        ]);
    }

    public function jsonShow(Request $request, CompanyContext $context, string $policy): JsonResponse
    {
        $this->refuseQuery($request);

        return response()->json($this->row($this->registry->find($context->companyId, $policy)));
    }

    public function jsonStore(Request $request, CompanyContext $context): JsonResponse
    {
        return response()->json($this->row($this->registry->createDraft($context->companyId, $this->body($request))), 201);
    }

    public function jsonUpdate(Request $request, CompanyContext $context, string $policy): JsonResponse
    {
        return response()->json($this->row($this->registry->updateDraft($context->companyId, $policy, $this->body($request))));
    }

    public function jsonPublish(Request $request, CompanyContext $context, string $policy): JsonResponse
    {
        return response()->json($this->row($this->registry->publish($context->companyId, $policy, $this->body($request))));
    }

    public function jsonWithdraw(Request $request, CompanyContext $context, string $policy): JsonResponse
    {
        return response()->json($this->row($this->registry->withdraw($context->companyId, $policy, $this->body($request))));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $this->refuseQuery($request);
        if (! $request->isJson()) {
            throw ValidationException::withMessages(['request' => 'Send the payroll policy request as JSON.']);
        }

        return $request->json()->all();
    }

    private function refuseQuery(Request $request): void
    {
        if ($request->query->count() > 0) {
            throw ValidationException::withMessages(['request' => 'This request does not accept query parameters.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PayrollPolicyVersion $version): array
    {
        return [
            'id' => $version->id,
            'version_number' => (int) $version->version_number,
            'state' => $version->state,
            'revision' => (int) $version->revision,
            'effective_from' => $version->effective_from?->format('Y-m-d'),
            'calculation_basis' => $version->calculation_basis,
            'calculation_basis_label' => self::BASIS_LABELS[$version->calculation_basis] ?? null,
            'round_net_to_whole_taka' => (bool) $version->round_net_to_whole_taka,
            'created_by_user_id' => $version->created_by_user_id,
            'created_at' => $this->time($version->created_at),
            'updated_by_user_id' => $version->updated_by_user_id,
            'updated_at' => $this->time($version->updated_at),
            'published_by_user_id' => $version->published_by_user_id,
            'published_at' => $this->time($version->published_at),
            'withdrawn_by_user_id' => $version->withdrawn_by_user_id,
            'withdrawn_at' => $this->time($version->withdrawn_at),
            'withdrawal_reason' => $version->withdrawal_reason,
        ];
    }

    private function time(?DateTimeInterface $value): ?string
    {
        return $value?->format(DateTimeInterface::ATOM);
    }
}
