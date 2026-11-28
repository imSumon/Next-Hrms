<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeactivateSalaryRecordRequest;
use App\Http\Requests\ListSalaryRecordsRequest;
use App\Http\Requests\StorePayComponentRequest;
use App\Http\Requests\StorePaySubcategoryRequest;
use App\Http\Requests\UpdatePayComponentRequest;
use App\Http\Requests\UpdatePaySubcategoryRequest;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use App\Payroll\SalaryStructureRegistry;
use App\Tenancy\CompanyContext;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;

/**
 * PAY-M1b-2C: salary subcategories and salary heads (pay components) for the
 * active company. Routes require auth, RequireCompanyContext and the
 * manage_salary_structure grant for reads and writes. The company always comes
 * from the trusted CompanyContext. Each write is one SalaryStructureRegistry
 * call, which owns the transaction, locking, audit and safe error translation;
 * no controller transaction is added and no exception is caught here.
 */
class SalaryStructureController extends Controller
{
    public function __construct(private SalaryStructureRegistry $registry) {}

    public function jsonSubcategories(ListSalaryRecordsRequest $request, CompanyContext $context): JsonResponse
    {
        return response()->json([
            'data' => $this->registry->subcategories($context->companyId)->map(fn (PaySubcategory $subcategory): array => $this->subcategoryRow($subcategory))->values()->all(),
        ]);
    }

    public function jsonStoreSubcategory(StorePaySubcategoryRequest $request, CompanyContext $context): JsonResponse
    {
        $subcategory = $this->registry->createSubcategory($context->companyId, $request->payload());

        return response()->json($this->subcategoryRow($subcategory), 201);
    }

    /**
     * PAY-M1c-3A (D-M1c-01): name or display-order correction, also for an inactive subcategory.
     */
    public function jsonUpdateSubcategory(UpdatePaySubcategoryRequest $request, CompanyContext $context, string $subcategory): JsonResponse
    {
        $record = $this->registry->updateSubcategory($context->companyId, $subcategory, $request->payload());

        return response()->json($this->subcategoryRow($record));
    }

    public function jsonDeactivateSubcategory(DeactivateSalaryRecordRequest $request, CompanyContext $context, string $subcategory): JsonResponse
    {
        $record = $this->registry->deactivateSubcategory($context->companyId, $subcategory, (string) $request->payload()['reason']);

        return response()->json($this->subcategoryRow($record));
    }

    public function jsonComponents(ListSalaryRecordsRequest $request, CompanyContext $context): JsonResponse
    {
        return response()->json([
            'purposes' => collect(PayComponent::PURPOSES)->map(fn (array $pair, string $purpose): array => [
                'purpose' => $purpose,
                'kind' => $pair[0],
                'payroll_usage' => $pair[1],
            ])->values()->all(),
            'data' => $this->registry->heads($context->companyId)->map(fn (PayComponent $head): array => $this->componentRow($head))->values()->all(),
        ]);
    }

    public function jsonStoreComponent(StorePayComponentRequest $request, CompanyContext $context): JsonResponse
    {
        $head = $this->registry->createHead($context->companyId, $request->payload());

        return response()->json($this->componentRow($head), 201);
    }

    public function jsonUpdateComponent(UpdatePayComponentRequest $request, CompanyContext $context, string $component): JsonResponse
    {
        $head = $this->registry->updateHead($context->companyId, $component, $request->payload());

        return response()->json($this->componentRow($head));
    }

    public function jsonDeactivateComponent(DeactivateSalaryRecordRequest $request, CompanyContext $context, string $component): JsonResponse
    {
        $head = $this->registry->deactivateHead($context->companyId, $component, (string) $request->payload()['reason']);

        return response()->json($this->componentRow($head));
    }

    /**
     * @return array<string, mixed>
     */
    private function subcategoryRow(PaySubcategory $subcategory): array
    {
        return [
            'id' => $subcategory->id,
            'kind' => $subcategory->kind,
            'code' => $subcategory->code,
            'name' => $subcategory->name,
            'display_order' => $subcategory->display_order,
            'active' => $subcategory->active,
            'deactivated_at' => $this->timestamp($subcategory->deactivated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function componentRow(PayComponent $head): array
    {
        return [
            'id' => $head->id,
            'subcategory_id' => $head->subcategory_id,
            'subcategory_code' => $head->subcategory?->code,
            'code' => $head->code,
            'name' => $head->name,
            'kind' => $head->kind,
            'purpose' => $head->purpose,
            'payroll_usage' => $head->payroll_usage,
            'calculation' => $head->calculation,
            'display_order' => $head->display_order,
            'active' => $head->active,
            'deactivated_at' => $this->timestamp($head->deactivated_at),
        ];
    }

    private function timestamp(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format(DateTimeInterface::ATOM) : null;
    }
}
